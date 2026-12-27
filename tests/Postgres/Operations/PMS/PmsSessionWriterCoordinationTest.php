<?php

namespace Tests\Postgres\Operations\PMS;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Operations\Housekeeping\Repositories\RoomRepository;
use Modules\Operations\PMS\Services\RoomBlockService;
use PDO;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Tests\PostgresTestCase;

/** Actual PostgreSQL session revocation/authorization ordering for the bounded F4 contract. */
class PmsSessionWriterCoordinationTest extends PostgresTestCase
{
    use CreatesPmsData;

    public function test_actual_security_writers_against_already_authorized_pms_mutation(): void
    {
        $base = config('database.connections.pgsql');
        $this->assertSame('ivorq_testing', $base['database']);
        $this->assertContains($base['host'], ['127.0.0.1', 'localhost']);
        $database = 'ivorq_d04_f3_proof_'.strtolower(Str::random(10));
        $dir = sys_get_temp_dir().'/'.$database;
        $this->assertTrue(mkdir($dir, 0700));
        $admin = new PDO('pgsql:host='.$base['host'].';port='.$base['port'].';dbname=postgres',
            $base['username'], $base['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec('CREATE DATABASE "'.$database.'"');
        try {
            config()->set('database.connections.pgsql.database', $database);
            DB::purge('pgsql');
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]), Artisan::output());
            $proof = [];
            foreach ([['all', 'web'], ['all', 'api'], ['one', 'web'], ['one', 'api'], ['membership', 'web'], ['membership', 'api'], ['activate', 'web']] as [$mode, $channel]) {
                foreach (['pms', 'revoker'] as $first) {
                    $property = $this->createProperty($this->createCompany());
                    $actor = $this->createPropertyAdmin($property);
                    $this->actingAs($actor);
                    app(CurrentPropertyService::class)->setId($property->id);
                    setPermissionsTeamId($property->id);
                    $room = app(RoomRepository::class)->create(['property_id' => $property->id, 'room_number' => 'F3', 'room_type' => 'standard']);
                    $block = app(RoomBlockService::class)->create([
                        'room_id' => $room->id, 'block_type' => 'out_of_order',
                        'start_at' => CarbonImmutable::now('UTC')->addDays(2)->format('Y-m-d H:i:s'),
                        'end_at' => CarbonImmutable::now('UTC')->addDays(3)->format('Y-m-d H:i:s'),
                        'notes' => 'Before F3',
                    ]);
                    $adminId = $actor->id;
                    $targetId = $actor->id;
                    $replacementId = null;
                    if (in_array($mode, ['membership', 'activate'], true)) {
                        $adminId = $this->createPropertyAdmin($property)->id;
                        $replacement = $this->createProperty($property->company);
                        if ($mode === 'activate') {
                            $target = \Database\Factories\UserFactory::new()->withProperty($property)->create(['is_active' => false]);
                        } else {
                            $target = $actor;
                        }
                        $targetId = $target->id;
                        $target->properties()->attach($replacement->id, ['is_default' => false, 'status' => 'active', 'joined_at' => now()]);
                        $replacementId = $replacement->id;
                    }
                    if ($mode === 'membership') {
                        $permission = \Modules\Foundation\Authorization\Models\Permission::query()->firstOrCreate(['name' => 'fixture.lifecycle.direct', 'guard_name' => 'web']);
                        foreach ([$property->id, $replacementId] as $permissionProperty) {
                            DB::table('model_has_permissions')->insert(['permission_id' => $permission->id, 'model_id' => $actor->id, 'model_type' => $actor->getMorphClass(), 'property_id' => $permissionProperty]);
                        }
                    }
                    $proof[] = $this->race($database, $dir, $property->id, $property->company_id, $actor->id, $block->id, $mode, $channel, $first, $adminId, $targetId, $replacementId);
                }
            }
            $proof[] = $this->scopeGrowthProbe();
            $out = getenv('IVORQ_D04_C1_PROOF_OUTPUT');
            if (is_string($out) && $out !== '') {
                file_put_contents($out, json_encode($proof, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            }
        } finally {
            app(CurrentPropertyService::class)->clear();
            DB::purge('pgsql');
            config()->set('database.connections.pgsql.database', $base['database']);
            $admin->exec('DROP DATABASE IF EXISTS "'.$database.'" WITH (FORCE)');
            foreach (glob($dir.'/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir);
        }
    }

    private function race(string $database, string $dir, string $property, string $company, string $actor, string $block, string $mode, string $channel, string $first, string $adminId, string $targetId, ?string $replacementId): array
    {
        $prefix = $dir.'/'.$mode.'-'.$channel.'-'.$first;
        $processes = [];
        $c = [];
        $before = (array) DB::table('room_blocks')->where('id', $block)->sole();
        $auditBefore = DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count();
        try {
            foreach (['pms', 'revoker'] as $role) {
                $p = $prefix.'-'.$role;
                $c[$role] = ['database' => $database, 'property_id' => $property, 'company_id' => $company,
                    'actor_id' => $role === 'pms' ? $actor : $adminId, 'target_id' => $targetId, 'replacement_id' => $replacementId, 'block_id' => $block, 'mode' => $mode, 'channel' => $channel,
                    'role' => $role, 'hold' => $role === $first, 'ready' => $p.'-ready.json', 'go' => $p.'-go',
                    'held' => $p.'-held.json', 'continue' => $p.'-continue', 'result' => $p.'-result.json',
                    'target_ready' => $prefix.'-pms-ready.json'];
                file_put_contents($p.'-config.json', json_encode($c[$role], JSON_THROW_ON_ERROR));
                $processes[$role] = proc_open([PHP_BINARY, __DIR__.'/Support/PmsSessionWriterCoordinationWorker.php', $p.'-config.json'], [
                    0 => ['pipe', 'r'], 1 => ['file', $p.'-stdout.log', 'w'], 2 => ['file', $p.'-stderr.log', 'w'],
                ], $pipes, base_path());
                $this->assertIsResource($processes[$role]);
                fclose($pipes[0]);
                $ready[$role] = $this->awaitFile($c[$role]['ready']);
                $this->assertTrue($ready[$role]['valid']);
            }
            $this->assertNotSame($ready['pms']['pg_pid'], $ready['revoker']['pg_pid']);
            $this->assertNotSame($ready['pms']['credential_id'], $ready['revoker']['credential_id']);
            $credential = DB::table('user_sessions')->where('id', $ready['pms']['credential_id'])->sole();
            $this->assertSame($channel, $credential->channel);
            if ($mode === 'membership') {
                $this->assertGreaterThan(0, DB::table('model_has_roles')->where('model_id', $actor)->where('property_id', $property)->count());
                $this->assertSame(2, DB::table('model_has_permissions')->where('model_id', $actor)->count());
            }
            $second = $first === 'pms' ? 'revoker' : 'pms';
            touch($c[$first]['go']);
            $gate = $this->awaitFile($c[$first]['held']);
            $this->assertSame($ready[$first]['pg_pid'], $gate['pg_pid']);
            $this->assertGreaterThan(0, $gate['transaction_level']);
            $this->assertStringContainsString(
                $first === 'pms' ? 'from "room_blocks"' : ($mode === 'one' ? 'from "user_sessions"' : 'from "users"'),
                strtolower($gate['sql']),
            );
            $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
            $this->assertSame($auditBefore, DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count());
            touch($c[$second]['go']);
            $observed = $this->blocking($ready[$second]['pg_pid'], $ready[$first]['pg_pid']);
            // The lock must be on the targeted identity/session row, not a
            // late security audit INSERT (the incidental F3 ordering).
            $lifecycle = in_array($mode, ['membership', 'activate'], true);
            $expectedTable = $lifecycle ? 'properties' : ($mode === 'all' ? 'users' : 'user_sessions');
            $this->assertStringContainsString('from "'.$expectedTable.'"', strtolower($observed->query));
            $this->assertStringContainsString($lifecycle || $second === 'pms' ? 'for no key update' : 'for update', strtolower($observed->query));
            $this->assertFileDoesNotExist($c[$second]['result']);
            $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
            $this->assertTrue(DB::table('user_sessions')->where('id', $credential->id)->exists());
            $this->assertSame($ready['pms']['auth_epoch'], (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
            touch($c[$first]['continue']);
            $pms = $this->awaitFile($c['pms']['result']);
            $revoked = $this->awaitFile($c['revoker']['result']);
            $this->assertTrue($revoked['ok'], json_encode($revoked));
            if ($first === 'pms' || $mode === 'activate') {
                $this->assertTrue($pms['ok'], json_encode($pms));
                $this->assertSame('F3 fixture amended', DB::table('room_blocks')->where('id', $block)->value('notes'));
                $disposition = $mode === 'activate' ? 'ACTIVATION_AND_PMS_SERIALIZED' : 'PMS_COMMITTED_BEFORE_WAITING_REVOCATION';
            } else {
                $this->assertFalse($pms['ok'], json_encode($pms));
                $this->assertSame(403, $pms['http_status'] ?? null);
                $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
                $this->assertSame($auditBefore, DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count());
                $disposition = 'REVOCATION_COMMITTED_BEFORE_DENIED_PMS';
            }
            if ($mode === 'membership' || $mode === 'activate') {
                $this->assertTrue((bool) DB::table('users')->where('id', $targetId)->value('is_active'));
                $this->assertSame(1, DB::table('property_user')->where('user_id', $targetId)->where('status', 'active')->where('is_default', true)->count());
                $this->assertTrue(DB::table('user_sessions')->where('id', $ready['revoker']['credential_id'])->exists());
                if ($mode === 'membership') {
                    $this->assertSame($ready['pms']['auth_epoch'] + 1, (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
                    $this->assertFalse(DB::table('user_sessions')->where('id', $credential->id)->exists());
                    if ($credential->token_id !== null) {
                        $this->assertFalse(DB::table('personal_access_tokens')->where('id', $credential->token_id)->exists());
                    }
                    $this->assertDatabaseHas('property_user', ['user_id' => $targetId, 'property_id' => $property, 'status' => 'inactive', 'is_default' => false]);
                    $this->assertDatabaseHas('property_user', ['user_id' => $targetId, 'property_id' => $replacementId, 'status' => 'active', 'is_default' => true]);
                    $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $actor)->where('property_id', $property)->count());
                    $this->assertSame(0, DB::table('model_has_permissions')->where('model_id', $actor)->where('property_id', $property)->count());
                    $this->assertSame(1, DB::table('model_has_permissions')->where('model_id', $actor)->where('property_id', $replacementId)->count());
                    $this->assertSame(1, DB::table('identity_security_events')->where('subject_user_id', $targetId)->where('actor_user_id', $adminId)->where('event_type', 'PROPERTY_MEMBERSHIP_REMOVED')->count());
                    $this->assertSame(1, DB::table('identity_security_events')->where('subject_user_id', $targetId)->where('event_type', 'SESSIONS_REVOKED')->where('reason_code', 'MEMBERSHIP_CHANGED')->count());
                } else {
                    $this->assertSame($ready['pms']['auth_epoch'], (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
                    $this->assertTrue(DB::table('user_sessions')->where('id', $credential->id)->exists());
                    $this->assertDatabaseHas('property_user', ['user_id' => $targetId, 'property_id' => $property, 'status' => 'active', 'is_default' => true]);
                    $this->assertSame(1, DB::table('identity_security_events')->where('subject_user_id', $targetId)->where('actor_user_id', $adminId)->where('event_type', 'USER_REACTIVATED')->count());
                }
            } else {
                if ($mode === 'one') {
                    $this->assertFalse($revoked['revoked_current']);
                    $this->assertSame($ready['pms']['auth_epoch'], (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
                    $this->assertTrue(DB::table('user_sessions')->where('id', $ready['revoker']['credential_id'])->exists());
                }
                $this->assertFalse(DB::table('user_sessions')->where('id', $credential->id)->exists());
                if ($credential->token_id !== null) {
                    $this->assertFalse(DB::table('personal_access_tokens')->where('id', $credential->token_id)->exists());
                }
                if ($mode === 'all') {
                    $this->assertSame($ready['pms']['auth_epoch'] + 1, (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
                    $this->assertFalse(DB::table('user_sessions')->where('id', $ready['revoker']['credential_id'])->exists());
                }
                $this->assertSame(1, DB::table('identity_security_events')->where('subject_user_id', $actor)
                    ->where('event_type', $mode === 'all' ? 'SESSIONS_REVOKED' : 'SESSION_REVOKED')->count());
            }
            return ['mode' => $mode, 'channel' => $channel, 'pms_backend' => $ready['pms']['pg_pid'],
                'revoker_backend' => $ready['revoker']['pg_pid'], 'first' => $first, 'first_held' => $gate['sql'], 'disposition' => $disposition,
                'observed_block' => $observed === null ? null : (array) $observed,
                'pms_committed' => $pms['ok'], 'pms_http_status' => $pms['http_status'] ?? null, 'revocation_committed' => true];
        } finally {
            foreach ($c as $config) {
                touch($config['continue']);
            }
            foreach ($processes as $process) {
                if (is_resource($process)) {
                    if (proc_get_status($process)['running']) {
                        proc_terminate($process);
                    }
                    proc_close($process);
                }
            }
        }
    }

    /** A separate committed fixture write between preflight and the first Property lock. */
    private function scopeGrowthProbe(): array
    {
        $company = $this->createCompany();
        $property = $this->createProperty($company);
        $replacement = $this->createProperty($company);
        $new = $this->createProperty($company);
        $actor = $this->createPropertyAdmin($property);
        $target = $this->createPropertyAdmin($property);
        $target->properties()->attach($replacement->id, ['is_default' => false, 'status' => 'active', 'joined_at' => now()]);
        $beforeEpoch = $target->fresh()->auth_epoch;
        config()->set('database.connections.scope_fixture', config('database.connections.pgsql'));
        $injected = false;
        $enabled = true;
        $sqls = [];
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$enabled, &$injected, &$sqls, $target, $new): void {
            if (! $enabled || $query->connectionName !== 'pgsql') {
                return;
            }
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'for no key update') || str_contains($sql, 'for update')) {
                $sqls[] = $sql;
            }
            if (! $injected && str_contains($sql, 'select "property_user"."property_id"')
                && in_array($target->id, $query->bindings, true)) {
                $injected = true;
                DB::connection('scope_fixture')->table('property_user')->insert([
                    'property_id' => $new->id, 'user_id' => $target->id, 'status' => 'active',
                    'is_default' => false, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        try {
            try {
                app(\Modules\Foundation\User\Services\UserLifecycleService::class)
                    ->removeMembership($actor, $target->id, $property->id, $replacement->id);
                $this->fail('Expanded membership scope was accepted');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertSame('MEMBERSHIP_SCOPE_CHANGED_RETRY', $exception->getMessage());
            }
            $this->assertTrue($injected);
            $this->assertCount(2, $sqls);
            $this->assertStringContainsString('order by "id" asc for no key update', $sqls[0]);
            $this->assertStringContainsString('from "users"', $sqls[1]);
            $this->assertSame($beforeEpoch, $target->fresh()->auth_epoch);
            $this->assertSame(3, DB::table('property_user')->where('user_id', $target->id)->where('status', 'active')->count());
            $this->assertDatabaseHas('property_user', ['user_id' => $target->id, 'property_id' => $property->id, 'is_default' => true, 'status' => 'active']);
            $this->assertSame(0, DB::table('identity_security_events')->where('subject_user_id', $target->id)->count());
            return ['mode' => 'scope_growth_fixture', 'disposition' => '409_NO_MUTATION', 'ordered_lock_sql' => $sqls];
        } finally {
            $enabled = false;
            DB::purge('scope_fixture');
        }
    }

    private function awaitFile(string $file): array
    {
        $deadline = microtime(true) + 40;
        while (! is_file($file) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertFileExists($file);
        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    private function blocking(int $waiting, int $blocker): object
    {
        $deadline = microtime(true) + 15;
        do {
            $row = DB::selectOne('SELECT pid, wait_event_type, wait_event, query FROM pg_stat_activity WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid))', [$waiting, $blocker]);
            if ($row !== null) {
                $this->assertSame('Lock', $row->wait_event_type);
                return $row;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail('Expected real PostgreSQL blocker was not observed.');
    }
}
