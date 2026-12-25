<?php

namespace Tests\Postgres\Operations\Engineering;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Operations\Engineering\Services\EngineeringAvailabilityEvidenceService as Evidence;
use Modules\Foundation\Authorization\Models\Permission;
use PDO;
use Shared\Services\CurrentPropertyService;
use Tests\Postgres\Operations\Engineering\Concerns\CreatesEngineeringRoomAvailabilityData;
use Tests\PostgresTestCase;

class EngineeringAvailabilityEvidenceConcurrencyTest extends PostgresTestCase
{
    use CreatesEngineeringRoomAvailabilityData;

    public function test_catalogue_mutation_and_certificate_serialize_and_duplicate_certification_replays(): void
    {
        $base = config('database.connections.pgsql');
        $this->assertSame('ivorq_testing', $base['database']);
        $this->assertContains($base['host'], ['127.0.0.1', 'localhost']);
        $database = 'ivorq_d04_p02_proof_'.strtolower(Str::random(10));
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
            foreach ([['certify', 'block'], ['block', 'certify'], ['certify', 'amend'], ['amend', 'certify'], ['certify', 'release'], ['release', 'certify'], ['certify', 'certify']] as $actions) {
                $this->setUpEngineeringRoomAvailabilityFixture();
                $property = $this->property;
                $actorA = $this->engineeringActor;
                $actorB = $this->user('Second owner', 'alternate@example.test');
                $this->attachProperty($actorB, $property);
                $actorB->givePermissionTo($this->roomAvailabilityPermissions());
                Permission::firstOrCreate(['name' => 'housekeeping.room.edit', 'guard_name' => 'web']);
                foreach ([$actorA, $actorB] as $actor) {
                    $actor->givePermissionTo('housekeeping.room.edit');
                }
                $room = $this->room($property, '451');
                if (in_array('release', $actions, true)) {
                    app(\Modules\Operations\Engineering\Services\EngineeringRoomAvailabilityBlockService::class)
                        ->block($actorA, $room, 'Release fixture', null, null, 'release-fixture');
                }
                $preview = app(Evidence::class)->inspect($actorA);
                $from = CarbonImmutable::now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z');
                $until = CarbonImmutable::now('UTC')->addDays(10)->format('Y-m-d\TH:i:s\Z');
                $proofs[] = $this->race($database, $dir, $property->id, $room, $actorA->id, $actorB->id, $actions, $preview, $from, $until);
            }
            fwrite(STDOUT, "\nD04-P02 real PostgreSQL races: ".json_encode($proofs, JSON_THROW_ON_ERROR)."\n");
            $output = getenv('IVORQ_D04_P02_PROOF_OUTPUT');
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
                    'company_id' => $this->property->company_id, 'actor_id' => $settings[0], 'action' => $settings[1], 'hold' => $settings[2],
                    'revision' => $preview['revision'], 'digest' => $preview['source_digest'], 'from' => $from, 'until' => $until,
                    'ready' => $prefix.'-'.$name.'-ready.json', 'go' => $prefix.'-'.$name.'-go',
                    'gated' => $prefix.'-'.$name.'-gated.json', 'continue' => $prefix.'-'.$name.'-continue',
                    'result' => $prefix.'-'.$name.'-result.json'];
                $file = $prefix.'-'.$name.'-config.json';
                file_put_contents($file, json_encode($config, JSON_THROW_ON_ERROR));
                $process = proc_open([PHP_BINARY, __DIR__.'/Support/EngineeringAvailabilityEvidenceWorker.php', $file], [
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
            $this->assertSame('deluxe', DB::table('rooms')->where('id', $room)->value('room_type'));
            $this->assertSame($preview['revision'], DB::table('engineering_availability_changes')->where('property_id', $property)->count());
            $this->assertSame(0, DB::table('engineering_availability_certifications')->where('property_id', $property)->count());
            $this->assertFileDoesNotExist($prefix.'-B-result.json');
            touch($prefix.'-A-continue');
            $ra = $this->awaitFile($prefix.'-A-result.json');
            $rb = $this->awaitFile($prefix.'-B-result.json');
            $this->assertTrue($ra['ok'], $ra['message'] ?? 'A failed');
            $evidence = app(Evidence::class);
            $certCount = DB::table('engineering_availability_certifications')->where('property_id', $property)->count();
            if (in_array($scenario, ['amend-certify', 'block-certify', 'release-certify'], true)) {
                $this->assertFalse($rb['ok']);
                $this->assertSame(409, $rb['http_status']);
                $this->assertSame(0, $certCount);
            } else {
                $this->assertTrue($rb['ok'], $rb['message'] ?? 'B failed');
                $this->assertSame(1, $certCount);
            }
            $projection = $evidence->project($this->engineeringActor, $room, $from, $until);
            $revision = $evidence->inspect($this->engineeringActor)['revision'];
            if ($scenario === 'certify-certify') {
                $this->assertSame($ra['certificate'], $rb['certificate']);
                $this->assertSame(0, $revision);
                $this->assertSame(Evidence::CLEAR, $projection['state']);
            } else {
                $this->assertSame(Evidence::UNKNOWN, $projection['state']);
                $this->assertSame($preview['revision'] + ((str_contains($scenario, 'block') || str_contains($scenario, 'release')) ? 1 : 0), $revision);
                if (str_contains($scenario, 'amend')) {
                    $this->assertSame('standard', DB::table('rooms')->where('id', $room)->value('room_type'));
                    $this->assertSame(1, DB::table('housekeeping_catalog_changes')->where('property_id', $property)->count());
                    $fresh = $evidence->inspect($this->engineeringActor);
                    $evidence->certify($this->engineeringActor, $from, $until, $fresh['revision'], $fresh['source_digest']);
                    $this->assertSame(Evidence::CLEAR, $evidence->project($this->engineeringActor, $room, $from, $until)['state']);
                }
            }

            return ['scenario' => $scenario, 'a_pid' => $a['pg_pid'], 'b_pid' => $b['pg_pid'], 'observed_lock' => (array) $observation,
                'a_ok' => $ra['ok'], 'b_ok' => $rb['ok'], 'b_status' => $rb['http_status'] ?? null,
                'certifications' => $certCount, 'revision' => $revision, 'preview_state' => $projection['state']];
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
