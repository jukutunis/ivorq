<?php

namespace Tests\Postgres\Operations\Housekeeping;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Operations\Housekeeping\Services\HousekeepingRoomCatalogService;
use Modules\Operations\Housekeeping\Services\RoomService;
use PDO;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Operations\Concerns\CreatesOperationsData;
use Tests\PostgresTestCase;

class HousekeepingRoomCatalogConcurrencyTest extends PostgresTestCase
{
    use CreatesOperationsData;

    public function test_catalogue_mutation_and_certificate_serialize_and_duplicate_certification_replays(): void
    {
        $base = config('database.connections.pgsql');
        $this->assertSame('ivorq_testing', $base['database']);
        $this->assertContains($base['host'], ['127.0.0.1', 'localhost']);
        $database = 'ivorq_d04_p01_proof_'.strtolower(Str::random(10));
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.$database;
        $this->assertTrue(mkdir($dir, 0700));
        $admin = new PDO('pgsql:host='.$base['host'].';port='.$base['port'].';dbname=postgres',
            $base['username'], $base['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec('CREATE DATABASE "'.$database.'"');
        try {
            config()->set('database.connections.pgsql.database', $database);
            DB::purge('pgsql');
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]), Artisan::output());
            $proofs = [];
            foreach ([['certify', 'amend'], ['amend', 'certify'], ['certify', 'certify']] as $actions) {
                $property = $this->createProperty($this->createCompany());
                $actorA = $this->createPropertyAdmin($property);
                $actorB = $this->createPropertyAdmin($property);
                $this->actingAs($actorA);
                app(CurrentPropertyService::class)->setId($property->id);
                $room = app(RoomService::class)->create(['property_id' => $property->id, 'room_number' => '451', 'room_type' => 'standard']);
                $preview = app(HousekeepingRoomCatalogService::class)->inspect();
                $from = CarbonImmutable::now('UTC')->addDay()->toDateString();
                $until = CarbonImmutable::now('UTC')->addDays(10)->toDateString();
                $proofs[] = $this->race($database, $dir, $property->id, $room->id, $actorA->id, $actorB->id, $actions, $preview, $from, $until);
            }
            fwrite(STDOUT, "\nD04-P01 real PostgreSQL races: ".json_encode($proofs, JSON_THROW_ON_ERROR)."\n");
            $output = getenv('IVORQ_D04_P01_PROOF_OUTPUT');
            if (is_string($output) && $output !== '') {
                file_put_contents($output, json_encode($proofs, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            }
        } finally {
            app(CurrentPropertyService::class)->clear();
            DB::purge('pgsql');
            config()->set('database.connections.pgsql.database', $base['database']);
            $admin->exec('DROP DATABASE IF EXISTS "'.$database.'" WITH (FORCE)');
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir);
        }
    }

    private function awaitFile(string $file): array
    {
        $deadline = microtime(true) + 45;
        while (! is_file($file) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertFileExists($file);

        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    private function race(string $database, string $dir, string $property, string $room, string $actorA, string $actorB,
        array $actions, array $preview, string $from, string $until): array
    {
        $scenario = implode('-', $actions);
        $prefix = $dir.DIRECTORY_SEPARATOR.$scenario;
        $processes = [];
        try {
            foreach (['A' => [$actorA, $actions[0], true], 'B' => [$actorB, $actions[1], false]] as $name => $settings) {
                $config = ['database' => $database, 'property_id' => $property, 'room_id' => $room,
                    'actor_id' => $settings[0], 'action' => $settings[1], 'hold' => $settings[2],
                    'revision' => $preview['revision'], 'digest' => $preview['source_digest'], 'from' => $from, 'until' => $until,
                    'ready' => $prefix.'-'.$name.'-ready.json', 'go' => $prefix.'-'.$name.'-go',
                    'gated' => $prefix.'-'.$name.'-gated.json', 'continue' => $prefix.'-'.$name.'-continue',
                    'result' => $prefix.'-'.$name.'-result.json'];
                $file = $prefix.'-'.$name.'-config.json';
                file_put_contents($file, json_encode($config, JSON_THROW_ON_ERROR));
                $process = proc_open([PHP_BINARY, __DIR__.'/Support/HousekeepingRoomCatalogWorker.php', $file], [
                    0 => ['pipe', 'r'], 1 => ['file', $prefix.'-'.$name.'-stdout.log', 'w'],
                    2 => ['file', $prefix.'-'.$name.'-stderr.log', 'w'],
                ], $pipes, base_path());
                $this->assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = $process;
            }
            $a = $this->awaitFile($prefix.'-A-ready.json');
            $b = $this->awaitFile($prefix.'-B-ready.json');
            $this->assertNotSame($a['php_pid'], $b['php_pid']);
            $this->assertNotSame($a['pg_pid'], $b['pg_pid']);
            touch($prefix.'-A-go');
            $gate = $this->awaitFile($prefix.'-A-gated.json');
            $this->assertGreaterThan(0, $gate['transaction_level']);
            touch($prefix.'-B-go');
            $observation = null;
            $deadline = microtime(true) + 20;
            do {
                $observation = DB::selectOne('SELECT wait_event_type, wait_event, EXISTS (SELECT 1 FROM unnest(pg_blocking_pids(pid)) AS blocker_pid WHERE blocker_pid=?) AS blocked_by_expected FROM pg_stat_activity WHERE pid=?', [$a['pg_pid'], $b['pg_pid']]);
                if ($observation && $observation->blocked_by_expected === true) {
                    break;
                }
                usleep(25000);
            } while (microtime(true) < $deadline);
            $this->assertTrue($observation?->blocked_by_expected === true);
            $this->assertSame('standard', DB::table('rooms')->where('id', $room)->value('room_type'));
            $this->assertSame(1, DB::table('housekeeping_catalog_changes')->where('property_id', $property)->count());
            $this->assertSame(0, DB::table('housekeeping_catalog_certifications')->where('property_id', $property)->count());
            $this->assertFileDoesNotExist($prefix.'-B-result.json');
            touch($prefix.'-A-continue');
            $ra = $this->awaitFile($prefix.'-A-result.json');
            $rb = $this->awaitFile($prefix.'-B-result.json');
            $this->assertTrue($ra['ok'], $ra['message'] ?? 'A failed');
            $catalog = app(HousekeepingRoomCatalogService::class);
            $certCount = DB::table('housekeeping_catalog_certifications')->where('property_id', $property)->count();
            if ($scenario === 'amend-certify') {
                $this->assertFalse($rb['ok']);
                $this->assertSame(409, $rb['http_status']);
                $this->assertSame(0, $certCount);
            } else {
                $this->assertTrue($rb['ok'], $rb['message'] ?? 'B failed');
                $this->assertSame(1, $certCount);
            }
            if ($scenario === 'certify-certify') {
                $this->assertSame($ra['certificate']['certificate_id'], $rb['certificate']['certificate_id']);
                $this->assertSame(1, $catalog->inspect()['revision']);
                $this->assertSame(HousekeepingRoomCatalogService::CERTIFIED, $catalog->project($from, $until)['state']);
            } else {
                $this->assertSame('deluxe', DB::table('rooms')->where('id', $room)->value('room_type'));
                $this->assertSame(2, $catalog->inspect()['revision']);
                $this->assertSame(HousekeepingRoomCatalogService::UNKNOWN, $catalog->project($from, $until)['state']);
            }

            return ['scenario' => $scenario, 'a_pid' => $a['pg_pid'], 'b_pid' => $b['pg_pid'], 'observed_lock' => (array) $observation,
                'a_ok' => $ra['ok'], 'b_ok' => $rb['ok'], 'b_status' => $rb['http_status'] ?? null,
                'certifications' => $certCount, 'revision' => $catalog->inspect()['revision'], 'preview_state' => $catalog->project($from, $until)['state']];
        } finally {
            touch($prefix.'-A-continue');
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
}
