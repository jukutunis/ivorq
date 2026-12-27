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

/** Regression of actual remaining writer ordering following the bounded F6 correction. */
class PmsRemainingWriterDiagnosticTest extends PostgresTestCase
{
    use CreatesPmsData;

    public function test_actual_remaining_writers_serialize_against_pms_mutation(): void
    {
        $base = config('database.connections.pgsql');
        $this->assertSame('ivorq_testing', $base['database']);
        $this->assertContains($base['host'], ['127.0.0.1', 'localhost']);
        $database = 'ivorq_d04_f6_proof_'.strtolower(Str::random(10));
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
            foreach ([['token', 'api'], ['logout', 'api'], ['sync', 'web'], ['sync', 'api'], ['delete', 'web'], ['delete', 'api']] as [$mode, $channel]) {
                foreach (['pms', 'revoker'] as $first) {
                    $property = $this->createProperty($this->createCompany());
                    $actor = $this->createPropertyAdmin($property);
                    $this->actingAs($actor);
                    app(CurrentPropertyService::class)->setId($property->id);
                    setPermissionsTeamId($property->id);
                    $room = app(RoomRepository::class)->create(['property_id' => $property->id, 'room_number' => 'F6', 'room_type' => 'standard']);
                    $block = app(RoomBlockService::class)->create([
                        'room_id' => $room->id, 'block_type' => 'out_of_order',
                        'start_at' => CarbonImmutable::now('UTC')->addDays(2)->format('Y-m-d H:i:s'),
                        'end_at' => CarbonImmutable::now('UTC')->addDays(3)->format('Y-m-d H:i:s'),
                        'notes' => 'Before F6',
                    ]);
                    $adminId = $actor->id;
                    $customRoleId = null;
                    if (in_array($mode, ['sync', 'delete'], true)) {
                        $adminId = $this->createPropertyAdmin($property)->id;
                        $role = \Modules\Foundation\Authorization\Models\Role::query()->create([
                            'name' => 'fixture-pms-custom', 'guard_name' => 'web', 'property_id' => $property->id,
                        ]);
                        $role->syncPermissions(['pms.room-block.edit']);
                        setPermissionsTeamId($property->id);
                        $actor->syncRoles([$role]);
                        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
                        $customRoleId = $role->id;
                        $this->assertTrue($actor->fresh()->hasPermissionTo('pms.room-block.edit'));
                    }
                    $proof[] = $this->race($database, $dir, $property->id, $property->company_id, $actor->id, $block->id, $mode, $channel, $first, $adminId, $customRoleId);
                }
            }
            $proof[] = $this->permissionCacheCommitProbe();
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

    private function race(string $database, string $dir, string $property, string $company, string $actor, string $block, string $mode, string $channel, string $first, string $adminId, ?string $customRoleId): array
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
                    'actor_id' => $role === 'pms' ? $actor : $adminId, 'custom_role_id' => $customRoleId, 'block_id' => $block, 'mode' => $mode, 'channel' => $channel,
                    'role' => $role, 'hold' => $role === $first, 'ready' => $p.'-ready.json', 'go' => $p.'-go',
                    'held' => $p.'-held.json', 'continue' => $p.'-continue', 'result' => $p.'-result.json',
                    'target_ready' => $prefix.'-pms-ready.json'];
                file_put_contents($p.'-config.json', json_encode($c[$role], JSON_THROW_ON_ERROR));
                $processes[$role] = proc_open([PHP_BINARY, __DIR__.'/Support/PmsRemainingWriterDiagnosticWorker.php', $p.'-config.json'], [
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
            $this->assertSame((int) $credential->auth_epoch, $ready['pms']['auth_epoch']);
            $permissionWriter = in_array($mode, ['sync', 'delete'], true);
            $wait = null;
            if ($first === 'pms') {
                touch($c['pms']['go']);
                $gate = $this->awaitFile($c['pms']['held']);
                $this->assertSame($ready['pms']['pg_pid'], $gate['pg_pid']);
                $this->assertGreaterThan(0, $gate['transaction_level']);
                $this->assertStringContainsString('from "room_blocks"', strtolower($gate['sql']));
                $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
                touch($c['revoker']['go']);
                $wait = $this->blocking($ready['revoker']['pg_pid'], $ready['pms']['pg_pid']);
                $this->assertStringContainsString(
                    $permissionWriter ? 'from "properties"' : 'delete from "personal_access_tokens"',
                    strtolower($wait->query),
                );
                if ($permissionWriter) {
                    $this->assertStringContainsString('for no key update', strtolower($wait->query));
                    $this->assertTrue(DB::table('role_has_permissions')->where('role_id', $customRoleId)->exists());
                } else {
                    $this->assertTrue(DB::table('personal_access_tokens')->where('id', $credential->token_id)->exists());
                }
                $this->assertTrue(DB::table('user_sessions')->where('id', $credential->id)->exists());
                $this->assertFileDoesNotExist($c['revoker']['result']);
                $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
                $this->assertSame($auditBefore, DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count());
                $disposition = 'PMS_FIRST_WRITER_WAITS_ON_ACTUAL_GATE';
                touch($c['pms']['continue']);
            } elseif ($permissionWriter) {
                touch($c['revoker']['go']);
                $gate = $this->awaitFile($c['revoker']['held']);
                $this->assertSame($ready['revoker']['pg_pid'], $gate['pg_pid']);
                $this->assertGreaterThan(0, $gate['transaction_level']);
                $this->assertStringContainsString('from "properties"', strtolower($gate['sql']));
                $this->assertStringContainsString('for no key update', strtolower($gate['sql']));
                touch($c['pms']['go']);
                $wait = $this->blocking($ready['pms']['pg_pid'], $ready['revoker']['pg_pid']);
                $this->assertStringContainsString('from "properties"', strtolower($wait->query));
                $this->assertStringContainsString('for no key update', strtolower($wait->query));
                $this->assertFileDoesNotExist($c['pms']['result']);
                $this->assertTrue(DB::table('role_has_permissions')->where('role_id', $customRoleId)->exists());
                $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
                $this->assertSame($auditBefore, DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count());
                touch($c['revoker']['continue']);
                $disposition = 'ROLE_WRITER_FIRST_PMS_WAITS_THEN_DENIED';
            } else {
                // Actual token-only and ordinary API logout services are
                // autocommit writers. Revoke after real credential validation,
                // before starting the cached request's PMS command.
                touch($c['revoker']['go']);
                $revoked = $this->awaitFile($c['revoker']['result']);
                $this->assertTrue($revoked['ok'], json_encode($revoked));
                $this->assertWriterEffect($mode, $credential, $customRoleId);
                $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
                touch($c['pms']['go']);
                $disposition = 'TOKEN_WRITER_COMMITTED_BEFORE_PMS_DENIED';
            }
            $pms = $this->awaitFile($c['pms']['result']);
            $revoked = $this->awaitFile($c['revoker']['result']);
            $this->assertTrue($revoked['ok'], json_encode($revoked));
            $accepted = $first === 'pms';
            $this->assertSame($accepted, $pms['ok'], json_encode($pms));
            if ($accepted) {
                $this->assertSame('F6 fixture amended', DB::table('room_blocks')->where('id', $block)->value('notes'));
            } else {
                $this->assertSame(403, $pms['http_status'] ?? null);
                $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
                $this->assertSame($auditBefore, DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count());
            }
            $this->assertWriterEffect($mode, $credential, $customRoleId);
            $this->assertSame($ready['pms']['auth_epoch'], (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
            $this->assertDatabaseHas('property_user', ['user_id' => $actor, 'property_id' => $property, 'status' => 'active']);
            $this->assertTrue(DB::table('user_sessions')->where('id', $ready['revoker']['credential_id'])->exists());
            return ['mode' => $mode, 'channel' => $channel, 'first' => $first, 'pms_backend' => $ready['pms']['pg_pid'],
                'writer_backend' => $ready['revoker']['pg_pid'], 'disposition' => $disposition,
                'observed_block' => $wait === null ? null : (array) $wait, 'pms_committed' => $pms['ok'],
                'pms_http_status' => $pms['http_status'] ?? null, 'writer_committed' => true];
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

    /** DB-owned outer commit must invalidate a cache refilled after the inner mutation. */
    private function permissionCacheCommitProbe(): array
    {
        $property = $this->createProperty($this->createCompany());
        $admin = $this->createPropertyAdmin($property);
        $this->actingAs($admin);
        app(CurrentPropertyService::class)->setId($property->id);
        setPermissionsTeamId($property->id);
        $roles = app(\Modules\Foundation\Authorization\Services\RoleService::class);
        $registrar = app(\Spatie\Permission\PermissionRegistrar::class);
        $cache = $registrar->getCacheRepository();
        $key = $registrar->cacheKey;
        foreach (['sync', 'delete'] as $mode) {
            $role = $roles->create('fixture-cache-commit-'.$mode, $property->id);
            $role->syncPermissions(['pms.room-block.edit']);
            $this->assertSame(0, DB::transactionLevel());
            DB::transaction(function () use ($roles, $role, $property, $mode, $cache, $key): void {
                if ($mode === 'sync') {
                    $this->assertCount(0, $roles->syncPermissionsForProperty($role->id, $property->id, [])->permissions);
                } else {
                    $this->assertTrue($roles->deleteForProperty($role->id, $property->id));
                }
                // Synthetic sentinel represents a shared cache refill before
                // the outer commit, after Spatie's immediate invalidation.
                $cache->put($key, ['precommit-fixture' => true], 60);
                $this->assertSame(['precommit-fixture' => true], $cache->get($key));
                $this->assertSame(1, DB::transactionLevel());
            });
            $this->assertFalse($cache->has($key));
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::table('role_has_permissions')->where('role_id', $role->id)->exists());
        }
        return ['mode' => 'generic_role_cache', 'disposition' => 'SYNC_AND_DELETE_CACHE_REFILL_INVALIDATED_AFTER_OUTER_COMMIT'];
    }

    private function assertWriterEffect(string $mode, object $credential, ?string $roleId): void
    {
        if (in_array($mode, ['token', 'logout'], true)) {
            $this->assertFalse(DB::table('personal_access_tokens')->where('id', $credential->token_id)->exists());
            $this->assertSame($mode === 'token', DB::table('user_sessions')->where('id', $credential->id)->exists());
        } else {
            $this->assertSame($mode === 'sync', DB::table('roles')->where('id', $roleId)->exists());
            $this->assertFalse(DB::table('role_has_permissions')->where('role_id', $roleId)->exists());
            $this->assertTrue(DB::table('user_sessions')->where('id', $credential->id)->exists());
            if ($credential->token_id !== null) {
                $this->assertTrue(DB::table('personal_access_tokens')->where('id', $credential->token_id)->exists());
            }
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
