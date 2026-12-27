<?php

namespace Tests\Postgres\Operations\PMS;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Operations\Engineering\Services\EngineeringAvailabilityEvidenceService as Evidence;
use Modules\Foundation\Authorization\Models\Permission;
use PDO;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Operations\Concerns\CreatesPmsData;
use Modules\Operations\Engineering\Services\EngineeringRoomAvailabilityBlockService as EngBlocks;
use Modules\Operations\Housekeeping\Services\HousekeepingRoomCatalogService as Catalog;
use Modules\Operations\Housekeeping\Repositories\RoomRepository;
use Modules\Operations\PMS\Services\ReservationService;
use Modules\Operations\PMS\Services\RoomBlockService;
use Tests\PostgresTestCase;

class DatedCapacityIntegratedConcurrencyTest extends PostgresTestCase
{
    use CreatesPmsData;

    public function test_existing_owner_writers_share_property_gate_without_claiming_dated_commercial_authority(): void
    {
        $base = config('database.connections.pgsql');
        $this->assertSame('ivorq_testing', $base['database']);
        $this->assertContains($base['host'], ['127.0.0.1', 'localhost']);
        $database = 'ivorq_d04_c1_proof_'.strtolower(Str::random(10));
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
            foreach ([
                ['eng-block', 'pms-confirm'], ['eng-release', 'pms-confirm'],
                ['hk-type', 'pms-confirm'], ['hk-retire', 'pms-confirm'], ['hk-create', 'pms-confirm'],
                ['eng-block', 'pms-block-create'], ['eng-release', 'pms-block-amend'],
                ['hk-type', 'pms-block-delete'],
            ] as $pair) {
                foreach ([$pair, array_reverse($pair)] as $actions) {
                    $property = $this->createProperty($this->createCompany());
                    $actorA = $this->createPropertyAdmin($property);
                    $actorB = $this->createPropertyAdmin($property);
                    $this->actingAs($actorA);
                    app(CurrentPropertyService::class)->setId($property->id);
                    setPermissionsTeamId($property->id);
                    foreach ([EngBlocks::BLOCK_PERMISSION, EngBlocks::RELEASE_PERMISSION,
                        \Modules\Operations\Engineering\Services\EngineeringRoomAvailabilityProjectionService::ENGINEERING_VIEW_PERMISSION] as $permission) {
                        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
                        $actorA->givePermissionTo($permission);
                        $actorB->givePermissionTo($permission);
                    }
                    $room = in_array('hk-create', $actions, true) ? null : app(RoomRepository::class)
                        ->create(['property_id' => $property->id, 'room_number' => '101', 'room_type' => 'standard'])->id;
                    $from = CarbonImmutable::now('UTC')->addDays(2)->startOfDay();
                    $until = $from->addDays(2);
                    $reservation = app(ReservationService::class)->create([
                        'primary_guest_id' => $this->makePmsGuest($property)->id, 'arrival_date' => $from->toDateString(),
                        'departure_date' => $until->toDateString(), 'reserved_room_type' => 'standard',
                    ]);
                    $pmsBlock = null;
                    if (array_intersect(['pms-block-amend', 'pms-block-delete'], $actions)) {
                        $pmsBlock = app(RoomBlockService::class)->create([
                            'room_id' => $room, 'block_type' => 'out_of_order',
                            'start_at' => $from->format('Y-m-d H:i:s'), 'end_at' => $until->format('Y-m-d H:i:s'),
                        ])->id;
                    }
                    session(['active_company_id' => $property->company_id, 'current_property_id' => $property->id, 'active_property_id' => $property->id]);
                    if (in_array('eng-release', $actions, true)) {
                        app(EngBlocks::class)->block($actorA, $room, 'Fixture active maintenance', null, null, 'initial-block');
                    }
                    if ($room !== null) {
                        $catalog = app(Catalog::class);
                        $hk = $catalog->inspect();
                        $catalog->certify($from->toDateString(), $until->toDateString(), $hk['revision'], $hk['source_digest']);
                        $evidence = app(Evidence::class);
                        $eng = $evidence->inspect($actorA);
                        $evidence->certify($actorA, $from->format('Y-m-d\TH:i:s\Z'), $until->format('Y-m-d\TH:i:s\Z'), $eng['revision'], $eng['source_digest']);
                    }
                    $proofs[] = $this->race($database, $dir, $property->id, $room, $actorA->id, $actorB->id, $actions, [
                        'company_id' => $property->company_id, 'reservation_id' => $reservation->id, 'pms_block_id' => $pmsBlock,
                        'date_from' => $from->toDateString(), 'date_until' => $until->toDateString(),
                        'actor' => $actorA, 'from' => $from->format('Y-m-d\TH:i:s\Z'), 'until' => $until->format('Y-m-d\TH:i:s\Z'),
                    ]);
                    session()->forget(['active_company_id', 'current_property_id', 'active_property_id']);
                }
            }
            $revocations = [];
            foreach ([
                ['eng-block', 'membership'], ['hk-type', 'membership'],
                ['pms-block-amend', 'membership'], ['pms-block-amend', 'epoch'],
                ['pms-block-create', 'epoch'], ['pms-block-release', 'epoch'],
                ['pms-block-expire', 'epoch'], ['pms-block-expire-overdue', 'epoch'],
                ['pms-confirm', 'epoch'], ['pms-reservation-update', 'epoch'],
                ['pms-reservation-delete', 'epoch'], ['pms-reservation-create', 'epoch'],
                ['pms-reservation-cancel', 'epoch'], ['pms-no-show', 'epoch'],
                ['pms-guest-link', 'epoch'], ['pms-guest-unlink', 'epoch'],
                ['pms-block-amend', 'web-session'], ['pms-confirm', 'api-session'],
            ] as [$action, $mode]) {
                $property = $this->createProperty($this->createCompany());
                $actor = $this->createPropertyAdmin($property);
                $this->actingAs($actor);
                app(CurrentPropertyService::class)->setId($property->id);
                setPermissionsTeamId($property->id);
                Permission::firstOrCreate(['name' => EngBlocks::BLOCK_PERMISSION, 'guard_name' => 'web']);
                $actor->givePermissionTo(EngBlocks::BLOCK_PERMISSION);
                $room = app(RoomRepository::class)->create(['property_id' => $property->id, 'room_number' => 'REV-1', 'room_type' => 'standard'])->id;
                $pmsBlock = app(RoomBlockService::class)->create([
                    'room_id' => $room, 'block_type' => 'out_of_order',
                    'start_at' => CarbonImmutable::now('UTC')->addDays(2)->format('Y-m-d H:i:s'),
                    'end_at' => CarbonImmutable::now('UTC')->addDays(4)->format('Y-m-d H:i:s'),
                ])->id;
                $guest = $this->makePmsGuest($property);
                $other = $this->makePmsGuest($property);
                $from = CarbonImmutable::now('UTC')->addDays(6)->startOfDay();
                $until = $from->addDays(2);
                $reservation = app(ReservationService::class)->create([
                    'primary_guest_id' => $guest->id, 'arrival_date' => $from->toDateString(),
                    'departure_date' => $until->toDateString(), 'reserved_room_type' => 'standard',
                ]);
                if ($action === 'pms-no-show') {
                    app(ReservationService::class)->confirm($reservation->id);
                }
                if ($action === 'pms-guest-unlink') {
                    app(\Modules\Operations\PMS\Services\GuestService::class)->addAccompanyingGuest($reservation->id, $other->id);
                }
                $revocations[] = $this->revocationProbe($database, $dir, $property->id, $property->company_id, $room, $pmsBlock, $actor->id, $action, $mode, [
                    'reservation_id' => $reservation->id, 'primary_guest_id' => $guest->id, 'other_guest_id' => $other->id,
                    'date_from' => $from->toDateString(), 'date_until' => $until->toDateString(),
                ]);
            }
            fwrite(STDOUT, "\nD04-C1 membership-revocation characterization: ".json_encode($revocations, JSON_THROW_ON_ERROR)."\n");
            fwrite(STDOUT, "\nD04-C1 real PostgreSQL races: ".json_encode($proofs, JSON_THROW_ON_ERROR)."\n");
            $output = getenv('IVORQ_D04_C1_PROOF_OUTPUT');
            if (is_string($output) && $output !== '') {
                file_put_contents($output, json_encode(['races' => $proofs, 'revocation_probes' => $revocations], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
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

    private function race(string $database, string $dir, string $property, ?string $room, string $actorA, string $actorB,
        array $actions, array $fixture): array
    {
        $scenario = implode('-', $actions);
        $prefix = $dir.DIRECTORY_SEPARATOR.$scenario;
        $processes = [];
        $snapshot = $this->snapshot($property);
        try {
            foreach (['A' => [$actorA, $actions[0], true], 'B' => [$actorB, $actions[1], false]] as $name => $settings) {
                $config = ['database' => $database, 'property_id' => $property, 'room_id' => $room,
                    'company_id' => $fixture['company_id'], 'actor_id' => $settings[0], 'action' => $settings[1], 'hold' => $settings[2],
                    'reservation_id' => $fixture['reservation_id'], 'pms_block_id' => $fixture['pms_block_id'],
                    'date_from' => $fixture['date_from'], 'date_until' => $fixture['date_until'],
                    'ready' => $prefix.'-'.$name.'-ready.json', 'go' => $prefix.'-'.$name.'-go',
                    'gated' => $prefix.'-'.$name.'-gated.json', 'continue' => $prefix.'-'.$name.'-continue',
                    'result' => $prefix.'-'.$name.'-result.json'];
                $file = $prefix.'-'.$name.'-config.json';
                file_put_contents($file, json_encode($config, JSON_THROW_ON_ERROR));
                $process = proc_open([PHP_BINARY, __DIR__.'/Support/DatedCapacityIntegratedWorker.php', $file], [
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
            $this->assertSame($snapshot, $this->snapshot($property), 'No partial committed owner mutation while first gate is held.');
            $this->assertFileDoesNotExist($prefix.'-B-result.json');
            touch($prefix.'-A-continue');
            $ra = $this->awaitFile($prefix.'-A-result.json');
            $rb = $this->awaitFile($prefix.'-B-result.json');
            $results = [$actions[0] => $ra, $actions[1] => $rb];
            $this->assertTrue($observation->blocked_by_expected);
            foreach ($results as $action => $result) {
                $expectedDenial = $action === 'pms-block-delete'
                    || ($action === 'pms-confirm' && (in_array($actions[0], ['hk-type', 'hk-retire'], true) || $actions[1] === 'hk-create'));
                $this->assertSame(! $expectedDenial, $result['ok'], $scenario.': '.($result['message'] ?? 'unexpected success'));
                if ($expectedDenial) {
                    if ($action === 'pms-block-delete') {
                        $this->assertSame(409, $result['http_status']);
                    } else {
                        $this->assertArrayHasKey('availability', $result['validation_errors']);
                    }
                }
            }
            $reservation = DB::table('reservations')->where('id', $fixture['reservation_id'])->first();
            $expectedConfirmed = isset($results['pms-confirm']) && $results['pms-confirm']['ok'];
            $this->assertSame($expectedConfirmed ? 'confirmed' : 'tentative', $reservation->status);
            $after = $this->snapshot($property);
            $expectedEngRevision = count($snapshot['engineering_changes']) + (int) (bool) array_intersect(['eng-block', 'eng-release'], $actions);
            $expectedHkRevision = count($snapshot['hk_changes']) + (int) (bool) array_intersect(['hk-type', 'hk-retire', 'hk-create'], $actions);
            $this->assertCount($expectedEngRevision, $after['engineering_changes']);
            $this->assertCount($expectedHkRevision, $after['hk_changes']);
            $this->assertSame($snapshot['external_counts'], $after['external_counts']);
            $this->assertSame($snapshot['hk_certs'], $after['hk_certs']);
            $this->assertSame($snapshot['eng_certs'], $after['eng_certs']);
            $hk = app(Catalog::class)->project($fixture['date_from'], $fixture['date_until'])['state'];
            $this->assertSame($expectedHkRevision !== count($snapshot['hk_changes']) ? Catalog::UNKNOWN : Catalog::CERTIFIED, $hk);
            $eng = $room === null ? Evidence::UNKNOWN : app(Evidence::class)->project($fixture['actor'], $room, $fixture['from'], $fixture['until'])['state'];
            $this->assertSame($expectedEngRevision !== count($snapshot['engineering_changes']) || $expectedHkRevision !== count($snapshot['hk_changes'])
                ? Evidence::UNKNOWN : Evidence::CLEAR, $eng);
            if (isset($results['pms-block-create'])) {
                $this->assertCount(1, $after['pms_blocks']);
                $this->assertSame($room, $after['pms_blocks'][0]['room_id']);
                $this->assertSame($room, $after['engineering_blocks'][0]['room_id']);
                $this->assertSame('ACTIVE', $after['engineering_blocks'][0]['block_status']);
            }
            if (isset($results['pms-block-amend'])) {
                $this->assertSame('Fixture amendment', $after['pms_blocks'][0]['notes']);
                $this->assertSame('RELEASED', $after['engineering_blocks'][0]['block_status']);
            }
            if (isset($results['pms-block-delete'])) {
                $this->assertSame($snapshot['pms_blocks'], $after['pms_blocks']);
            }
            if (isset($results['hk-retire'])) {
                $this->assertNotNull($after['rooms'][0]['deleted_at']);
            }
            if (isset($results['hk-type'])) {
                $this->assertSame('deluxe', $after['rooms'][0]['room_type']);
            }
            if (isset($results['hk-create'])) {
                $this->assertCount(1, $after['rooms']);
                $this->assertSame('standard', $after['rooms'][0]['room_type']);
            }

            return ['scenario' => $scenario, 'a_pid' => $a['pg_pid'], 'b_pid' => $b['pg_pid'], 'observed_lock' => (array) $observation,
                'a_ok' => $ra['ok'], 'b_ok' => $rb['ok'], 'reservation_status' => $reservation->status,
                'engineering_revision' => $expectedEngRevision, 'hk_revision' => $expectedHkRevision,
                'engineering_state' => $eng, 'catalog_state' => $hk, 'pms_blocks' => count($after['pms_blocks'])];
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
    /** Fixture membership change or real logout-all epoch revocation after the actual Property gate. */
    private function revocationProbe(string $database, string $dir, string $property, string $company, string $room, string $block, string $actor, string $action, string $mode, array $fixture): array
    {
        $prefix = $dir.'/revoked-'.$action.'-'.$mode;
        $before = $this->snapshot($property);
        $audit = fn () => DB::table('audit_logs')->where('property_id', $property)
            ->where('event', 'like', 'pms\_%')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $beforeAudit = $audit();
        $parentPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $config = ['database' => $database, 'property_id' => $property, 'company_id' => $company,
            'room_id' => $room, 'pms_block_id' => $block, 'actor_id' => $actor, 'action' => $action, 'hold' => true, 'revocation' => $mode,
            'ready' => $prefix.'-ready.json', 'go' => $prefix.'-go', 'gated' => $prefix.'-gated.json',
            'continue' => $prefix.'-continue', 'result' => $prefix.'-result.json'] + $fixture;
        $file = $prefix.'-config.json';
        file_put_contents($file, json_encode($config, JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __DIR__.'/Support/DatedCapacityIntegratedWorker.php', $file], [
            0 => ['pipe', 'r'], 1 => ['file', $prefix.'-stdout.log', 'w'], 2 => ['file', $prefix.'-stderr.log', 'w'],
        ], $pipes, base_path());
        $this->assertIsResource($process);
        fclose($pipes[0]);
        try {
            $ready = $this->awaitFile($config['ready']);
            $this->assertNotSame($parentPid, $ready['pg_pid']);
            touch($config['go']);
            $gate = $this->awaitFile($config['gated']);
            $this->assertSame($ready['pg_pid'], $gate['pg_pid']);
            $this->assertGreaterThan(0, $gate['transaction_level']);
            $this->assertSame($before, $this->snapshot($property));
            if ($mode === 'membership') {
                $this->assertSame(1, DB::table('property_user')->where('user_id', $actor)->where('property_id', $property)->update(['status' => 'inactive']));
            } elseif (in_array($mode, ['web-session', 'api-session'], true)) {
                // Same epoch and membership; remove only the isolated credential evidence,
                // not the actor or the role. This is a fixture mutation, not a revokeOne writer race.
                $this->assertTrue($ready['credential_valid_before_gate']);
                $credential = DB::table('user_sessions')->where('id', $ready['credential_id'])
                    ->where('user_id', $actor)->where('property_id', $property)->sole();
                $this->assertSame($mode === 'web-session' ? 'web' : 'api', $credential->channel);
                $oldEpoch = (int) DB::table('users')->where('id', $actor)->value('auth_epoch');
                $this->assertSame($oldEpoch, (int) $credential->auth_epoch);
                $this->assertSame(1, DB::table('user_sessions')->where('id', $credential->id)->delete());
                $this->assertSame($oldEpoch, (int) DB::table('users')->where('id', $actor)->value('auth_epoch'));
                $this->assertSame('active', DB::table('property_user')->where('user_id', $actor)
                    ->where('property_id', $property)->value('status'));
                if ($mode === 'api-session') {
                    $this->assertTrue(DB::table('personal_access_tokens')->where('id', $credential->token_id)->exists());
                }
            } else {
                $target = \Modules\Foundation\User\Models\User::query()->findOrFail($actor);
                $oldEpoch = (int) $target->auth_epoch;
                // Ordinary-user logout-all has no owner-activation Property binding;
                // use the real AuthService, not synthetic audit context that would
                // take an unrelated FK lock on the held Property.
                app(\Modules\Foundation\Authentication\Services\AuthService::class)->logoutAllDevices($target);
                $this->assertSame($oldEpoch + 1, (int) $target->fresh()->auth_epoch);
                $this->assertSame(1, DB::table('identity_security_events')->where('subject_user_id', $actor)
                    ->where('event_type', 'SESSIONS_REVOKED')->where('reason_code', 'LOGOUT_ALL')->count());
            }
            touch($config['continue']);
            $result = $this->awaitFile($config['result']);
            $after = $this->snapshot($property);
            $this->assertFalse($result['ok'], $action.' '.$mode.' accepted after revocation');
            $this->assertSame(403, $result['http_status'] ?? null);
            $this->assertSame($before, $after);
            $this->assertSame($beforeAudit, $audit());
            $disposition = 'DENIED_AFTER_GATE';
            return ['action' => $action, 'revocation' => $mode, 'worker_pid' => $ready['pg_pid'], 'fixture_parent_pid' => $parentPid,
                'actual_property_gate' => $gate['sql'], 'outcome' => $disposition, 'http_status' => $result['http_status'] ?? null,
                'credential_valid_before_gate' => $ready['credential_valid_before_gate'] ?? false];
        } finally {
            touch($config['continue']);
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
    }

    private function snapshot(string $property): array
    {
        $tables = ['rooms' => 'rooms', 'reservations' => 'reservations', 'pms_blocks' => 'room_blocks',
            'engineering_blocks' => 'engineering_room_availability_blocks', 'engineering_changes' => 'engineering_availability_changes',
            'hk_changes' => 'housekeeping_catalog_changes', 'hk_certs' => 'housekeeping_catalog_certifications',
            'eng_certs' => 'engineering_availability_certifications', 'guests' => 'guests',
            'guest_links' => 'reservation_guests'];
        $result = [];
        foreach ($tables as $key => $table) {
            $result[$key] = DB::table($table)->where('property_id', $property)
                ->orderBy(in_array($key, ['engineering_changes', 'hk_changes'], true) ? 'revision' : 'id')->get()->map(fn ($row) => (array) $row)->all();
        }
        foreach (['stays', 'front_desk_stays', 'front_desk_room_assignments', 'folios', 'folio_items', 'guest_deposits', 'journal_candidates', 'gl_journal_entries', 'payment_proposals', 'payment_executions', 'property_business_dates', 'gl_financial_periods'] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
                $result['external_counts'][$table] = DB::table($table)->count();
            }
        }
        return $result;
    }

}
