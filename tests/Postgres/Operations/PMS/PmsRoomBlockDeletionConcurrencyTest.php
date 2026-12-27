<?php

namespace Tests\Postgres\Operations\PMS;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Operations\PMS\Models\RoomBlock;
use Modules\Operations\PMS\Services\AvailabilityService;
use Modules\Operations\PMS\Services\ReservationService;
use Modules\Operations\PMS\Services\RoomBlockService;
use PDO;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Tests\PostgresTestCase;

class PmsRoomBlockDeletionConcurrencyTest extends PostgresTestCase
{
    use CreatesPmsData;

    public function test_delete_denial_serializes_with_amend_release_and_confirm_in_both_orders(): void
    {
        $base = config('database.connections.pgsql');
        $this->assertSame('ivorq_testing', $base['database']);
        $this->assertContains($base['host'], ['127.0.0.1', 'localhost']);
        $database = 'ivorq_pms_c1_proof_'.strtolower(Str::random(10));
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
            foreach (['amend', 'release', 'confirm'] as $otherAction) {
                foreach ([true, false] as $deleteFirst) {
                    // Exactly one eligible room per scenario, isolated from other race fixtures.
                    $property = $this->createProperty($this->createCompany());
                    $actorA = $this->createPropertyAdmin($property);
                    $actorB = $this->createPropertyAdmin($property);
                    $this->actingAs($actorA);
                    app(CurrentPropertyService::class)->setId($property->id);
                    $room = $this->makePmsRoom($property);
                    $block = app(RoomBlockService::class)->create([
                        'room_id' => $room->id, 'block_type' => 'out_of_order',
                        'start_at' => '2027-01-10 00:00:00', 'end_at' => '2027-01-14 00:00:00',
                    ]);
                    $guest = $this->makePmsGuest($property);
                    $reservation = app(ReservationService::class)->create([
                        'primary_guest_id' => $guest->id, 'arrival_date' => '2027-01-10',
                        'departure_date' => '2027-01-12', 'reserved_room_type' => 'standard',
                    ]);
                    $proofs[] = $this->race($database, $dir, $property->id, $block->id, $reservation->id,
                        $actorA->id, $actorB->id, $otherAction, $deleteFirst);
                }
            }
            fwrite(STDOUT, "\nC1 independent PostgreSQL race evidence: ".json_encode($proofs, JSON_THROW_ON_ERROR)."\n");
            $proofOutput = getenv('IVORQ_C1_PROOF_OUTPUT');
            if (is_string($proofOutput) && $proofOutput !== '') {
                file_put_contents($proofOutput, json_encode($proofs, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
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

    private function blockRow(string $id): array
    {
        return (array) DB::table('room_blocks')->where('id', $id)->firstOrFail();
    }

    private function auditCount(string $id): int
    {
        return DB::table('audit_logs')->where('auditable_id', $id)->count();
    }

    private function activityCount(string $id): int
    {
        return DB::table('activity_logs')->where('subject_id', $id)->count();
    }

    private function awaitFile(string $file): array
    {
        $deadline = microtime(true) + 45;
        while (! is_file($file) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertFileExists($file, 'Barrier timed out: '.$file);

        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    private function race(string $database, string $dir, string $property, string $block, string $reservation,
        string $actorA, string $actorB, string $otherAction, bool $deleteFirst): array
    {
        $scenario = $otherAction.($deleteFirst ? '-delete-first' : '-delete-second');
        $prefix = $dir.DIRECTORY_SEPARATOR.$scenario;
        $actions = $deleteFirst ? ['delete', $otherAction] : [$otherAction, 'delete'];
        $blockBefore = $this->blockRow($block);
        $reservationBefore = (array) DB::table('reservations')->where('id', $reservation)->firstOrFail();
        $auditBefore = $this->auditCount($block);
        $activityBefore = $this->activityCount($block);
        $reservationAuditBefore = $this->auditCount($reservation);
        $reservationActivityBefore = $this->activityCount($reservation);
        $processes = [];
        try {
            foreach (['A' => [$actorA, $actions[0], true], 'B' => [$actorB, $actions[1], false]] as $name => $settings) {
                $config = ['database' => $database, 'property_id' => $property, 'block_id' => $block,
                    'reservation_id' => $reservation, 'actor_id' => $settings[0], 'action' => $settings[1], 'hold' => $settings[2],
                    'ready' => $prefix.'-'.$name.'-ready.json', 'go' => $prefix.'-'.$name.'-go',
                    'gated' => $prefix.'-'.$name.'-gated.json', 'continue' => $prefix.'-'.$name.'-continue',
                    'result' => $prefix.'-'.$name.'-result.json'];
                $file = $prefix.'-'.$name.'-config.json';
                file_put_contents($file, json_encode($config, JSON_THROW_ON_ERROR));
                $process = proc_open([PHP_BINARY, __DIR__.'/Support/PmsRoomBlockDeletionWorker.php', $file], [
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
            $this->assertSame($a['pg_pid'], $gate['pg_pid']);
            $this->assertGreaterThan(0, $gate['transaction_level']);
            $this->assertStringContainsString('for no key update', strtolower($gate['sql']));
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
            $this->assertTrue($observation?->blocked_by_expected === true, 'B must demonstrably wait on A Property gate.');
            $this->assertSame($blockBefore, $this->blockRow($block));
            $this->assertSame($reservationBefore, (array) DB::table('reservations')->where('id', $reservation)->firstOrFail());
            $this->assertFileDoesNotExist($prefix.'-B-result.json');
            touch($prefix.'-A-continue');
            $resultA = $this->awaitFile($prefix.'-A-result.json');
            $resultB = $this->awaitFile($prefix.'-B-result.json');
            $delete = $deleteFirst ? $resultA : $resultB;
            $other = $deleteFirst ? $resultB : $resultA;
            $otherActor = $deleteFirst ? $actorB : $actorA;
            $this->assertFalse($delete['ok']);
            $this->assertSame(409, $delete['http_status'] ?? null);
            $this->assertSame(RoomBlock::DELETION_DISABLED, $delete['message']);
            $after = $this->blockRow($block);
            $this->assertNull($after['deleted_at']);
            $this->assertSame($blockBefore['property_id'], $after['property_id']);
            $this->assertSame($blockBefore['room_id'], $after['room_id']);
            $this->assertSame($blockBefore['start_at'], $after['start_at']);
            if ($otherAction === 'amend') {
                $this->assertTrue($other['ok'], $other['message'] ?? 'Amend failed.');
                $this->assertSame('2027-01-13 00:00:00', $after['end_at']);
                $this->assertSame('active', $after['status']);
                $this->assertSame($otherActor, $after['updated_by']);
                $this->assertSame($auditBefore, $this->auditCount($block), $scenario);
                $this->assertSame($activityBefore, $this->activityCount($block), $scenario);
            } elseif ($otherAction === 'release') {
                $this->assertTrue($other['ok'], $other['message'] ?? 'Release failed.');
                $this->assertSame('released', $after['status']);
                $this->assertSame($otherActor, $after['released_by']);
                $this->assertNotNull($after['released_at']);
                $this->assertSame($blockBefore['end_at'], $after['end_at']);
                $this->assertSame($auditBefore, $this->auditCount($block), $scenario);
                $this->assertSame($activityBefore + 1, $this->activityCount($block), $scenario);
            } else {
                $this->assertFalse($other['ok']);
                $this->assertSame(ValidationException::class, $other['error']);
                $this->assertArrayHasKey('availability', $other['validation_errors']);
                $this->assertSame($blockBefore, $after);
                $this->assertSame($auditBefore, $this->auditCount($block), $scenario);
                $this->assertSame($activityBefore, $this->activityCount($block), $scenario);
            }
            $this->assertSame($reservationBefore, (array) DB::table('reservations')->where('id', $reservation)->firstOrFail());
            $this->assertSame($reservationAuditBefore, $this->auditCount($reservation), $scenario);
            $this->assertSame($reservationActivityBefore, $this->activityCount($reservation), $scenario);
            $this->assertSame($otherAction === 'release' ? 1 : 0,
                app(AvailabilityService::class)->availableCount('standard', '2027-01-10', '2027-01-12', $reservation));

            return ['scenario' => $scenario, 'a_pid' => $a['pg_pid'], 'b_pid' => $b['pg_pid'],
                'observed_lock' => (array) $observation, 'delete_status' => 409, 'other_success' => $other['ok'],
                'persisted_status' => $after['status'], 'deleted_at' => $after['deleted_at'],
                'reservation_status' => $reservationBefore['status'],
                'block_audit_delta' => $this->auditCount($block) - $auditBefore,
                'block_activity_delta' => $this->activityCount($block) - $activityBefore,
                'reservation_activity_delta' => $this->activityCount($reservation) - $reservationActivityBefore];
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
