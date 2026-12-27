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
            foreach ([['all', 'web'], ['all', 'api'], ['one', 'web'], ['one', 'api']] as [$mode, $channel]) {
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
                    $proof[] = $this->race($database, $dir, $property->id, $property->company_id, $actor->id, $block->id, $mode, $channel, $first);
                }
            }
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

    private function race(string $database, string $dir, string $property, string $company, string $actor, string $block, string $mode, string $channel, string $first): array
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
                    'actor_id' => $actor, 'block_id' => $block, 'mode' => $mode, 'channel' => $channel,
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
            $second = $first === 'pms' ? 'revoker' : 'pms';
            touch($c[$first]['go']);
            $gate = $this->awaitFile($c[$first]['held']);
            $this->assertSame($ready[$first]['pg_pid'], $gate['pg_pid']);
            $this->assertGreaterThan(0, $gate['transaction_level']);
            $this->assertStringContainsString(
                $first === 'pms' ? 'from "room_blocks"' : ($mode === 'all' ? 'from "users"' : 'from "user_sessions"'),
                strtolower($gate['sql']),
            );
            $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
            $this->assertSame($auditBefore, DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count());
            touch($c[$second]['go']);
            $observed = $this->blocking($ready[$second]['pg_pid'], $ready[$first]['pg_pid']);
            // The lock must be on the targeted identity/session row, not a
            // late security audit INSERT (the incidental F3 ordering).
            $expectedTable = $mode === 'all' ? 'users' : 'user_sessions';
            $this->assertStringContainsString('from "'.$expectedTable.'"', strtolower($observed->query));
            $this->assertStringContainsString($second === 'pms' ? 'for no key update' : 'for update', strtolower($observed->query));
            $this->assertFileDoesNotExist($c[$second]['result']);
            $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
            $this->assertTrue(DB::table('user_sessions')->where('id', $credential->id)->exists());
            $this->assertSame($ready['pms']['auth_epoch'], (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
            touch($c[$first]['continue']);
            $pms = $this->awaitFile($c['pms']['result']);
            $revoked = $this->awaitFile($c['revoker']['result']);
            $this->assertTrue($revoked['ok'], json_encode($revoked));
            if ($first === 'pms') {
                $this->assertTrue($pms['ok'], json_encode($pms));
                $this->assertSame('F3 fixture amended', DB::table('room_blocks')->where('id', $block)->value('notes'));
                $disposition = 'PMS_COMMITTED_BEFORE_WAITING_REVOCATION';
            } else {
                $this->assertFalse($pms['ok'], json_encode($pms));
                $this->assertSame(403, $pms['http_status'] ?? null);
                $this->assertSame($before, (array) DB::table('room_blocks')->where('id', $block)->sole());
                $this->assertSame($auditBefore, DB::table('audit_logs')->where('property_id', $property)->where('event', 'like', 'pms\_%')->count());
                $disposition = 'REVOCATION_COMMITTED_BEFORE_DENIED_PMS';
            }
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
