<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Foundation\User\Models\User;
use Modules\Operations\Housekeeping\Repositories\RoomRepository;
use Modules\Operations\Engineering\Services\EngineeringAvailabilityEvidenceService;
use Modules\Operations\Engineering\Services\EngineeringRoomAvailabilityBlockService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;

$config = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_DATABASE') !== 'ivorq_testing'
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || ! preg_match('/^ivorq_d04_c1_proof_[a-z0-9]{10}$/D', $config['database'])) {
    throw new RuntimeException('ISOLATED_D04_C1_DB_GUARD_BLOCKED');
}
putenv('DB_DATABASE='.$config['database']);
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $config['database'];
$basePath = dirname(__DIR__, 5);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== $config['database']) {
    throw new RuntimeException('ISOLATED_D04_C1_RUNTIME_GUARD_BLOCKED');
}

$write = static function (string $file, array $payload): void {
    file_put_contents($file.'.tmp', json_encode($payload, JSON_THROW_ON_ERROR));
    rename($file.'.tmp', $file);
};
$wait = static function (string $file): void {
    $deadline = microtime(true) + 45;
    while (! is_file($file) && microtime(true) < $deadline) {
        usleep(20000);
    }
    if (! is_file($file)) {
        throw new RuntimeException('D04_C1_BARRIER_TIMEOUT');
    }
};
$result = ['ok' => false, 'php_pid' => getmypid(), 'action' => $config['action']];
try {
    $actor = User::query()->findOrFail($config['actor_id']);
    Auth::setUser($actor);
    session(['active_company_id' => $config['company_id'], 'current_property_id' => $config['property_id'], 'active_property_id' => $config['property_id']]);
    app(CurrentPropertyService::class)->setId($config['property_id']);
    $credential = null;
    $mode = $config['revocation'] ?? null;
    if (in_array($mode, ['web-session', 'api-session'], true)) {
        $tokens = app(\Modules\Foundation\Authentication\Services\TokenService::class);
        $token = null;
        if ($mode === 'web-session') {
            $store = app('session')->driver();
            $store->start();
            $store->put('auth_epoch', (int) $actor->auth_epoch);
            $store->put('current_property_id', $config['property_id']);
            $store->put('active_company_id', $config['company_id']);
            $store->put('active_property_id', $config['property_id']);
            request()->setLaravelSession($store);
            $tokens->recordWebSession($actor, $config['property_id'], $store->getId(), 'isolated-c2-web');
            $credential = DB::table('user_sessions')->where('user_id', $actor->id)->where('channel', 'web')->sole();
        } else {
            $secret = $tokens->createForPasswordAuthentication($actor, $config['property_id'], 'isolated-c2-api');
            $token = \Laravel\Sanctum\PersonalAccessToken::findToken($secret);
            unset($secret);
            if (! $token) {
                throw new RuntimeException('Isolated API credential not found.');
            }
            $actor->withAccessToken($token);
            $credential = DB::table('user_sessions')->where('user_id', $actor->id)->where('token_id', $token->id)->sole();
        }
        if (! app(\Modules\Foundation\Authentication\Services\AuthenticatedSecurityService::class)->valid($actor, request(), $token)) {
            throw new RuntimeException('Isolated credential not valid before Property gate.');
        }
    }
    DB::statement("SET lock_timeout TO '40s'");
    $pgPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    $result['pg_pid'] = $pgPid;
    if ($config['hold']) {
        $captured = false;
        // Pause the real service immediately after its actual Property row gate returns.
        DB::listen(static function (QueryExecuted $query) use (&$captured, $config, $pgPid, $write, $wait): void {
            $sql = strtolower($query->sql);
            if ($captured || ! str_contains($sql, 'from "properties"')
                || ! (str_contains($sql, 'for update') || str_contains($sql, 'for no key update')) || ! in_array($config['property_id'], $query->bindings, true)) {
                return;
            }
            $captured = true;
            $write($config['gated'], ['pg_pid' => $pgPid, 'transaction_level' => DB::transactionLevel(),
                'sql' => $query->sql]);
            $wait($config['continue']);
        });
    }
    $write($config['ready'], ['php_pid' => getmypid(), 'pg_pid' => $pgPid,
        'credential_id' => $credential?->id, 'credential_valid_before_gate' => $credential !== null]);
    $wait($config['go']);
    $pms = app(\Modules\Operations\PMS\Services\ReservationService::class);
    $pmsBlocks = app(\Modules\Operations\PMS\Services\RoomBlockService::class);
    $rooms = app(RoomRepository::class);
    $eng = app(EngineeringRoomAvailabilityBlockService::class);
    switch ($config['action']) {
        case 'pms-confirm':
            $result['reservation_id'] = $pms->confirm($config['reservation_id'])->id;
            break;
        case 'pms-block-create':
            $result['pms_block_id'] = $pmsBlocks->create([
                'room_id' => $config['room_id'], 'block_type' => 'out_of_order',
                'start_at' => $config['date_from'].' 00:00:00', 'end_at' => $config['date_until'].' 00:00:00',
            ])->id;
            break;
        case 'pms-block-amend':
            $result['pms_block_id'] = $pmsBlocks->update($config['pms_block_id'], ['notes' => 'Fixture amendment'])->id;
            break;
        case 'pms-block-release':
            $result['pms_block_id'] = $pmsBlocks->release($config['pms_block_id'])->id;
            break;
        case 'pms-block-expire':
            $result['pms_block_id'] = $pmsBlocks->expire($config['pms_block_id'])->id;
            break;
        case 'pms-block-expire-overdue':
            $result['expired'] = $pmsBlocks->expireOverdue();
            break;
        case 'pms-reservation-create':
            $result['reservation_id'] = $pms->create([
                'primary_guest_id' => $config['primary_guest_id'],
                'arrival_date' => $config['date_from'], 'departure_date' => $config['date_until'],
                'reserved_room_type' => 'standard',
            ])->id;
            break;
        case 'pms-reservation-update':
            $result['reservation_id'] = $pms->update($config['reservation_id'], ['remarks' => 'Revoked'])->id;
            break;
        case 'pms-reservation-delete':
            $result['deleted'] = $pms->delete($config['reservation_id']);
            break;
        case 'pms-reservation-cancel':
            $result['reservation_id'] = $pms->cancel($config['reservation_id'])->id;
            break;
        case 'pms-no-show':
            $result['reservation_id'] = $pms->noShow($config['reservation_id'])->id;
            break;
        case 'pms-guest-link':
            app(\Modules\Operations\PMS\Services\GuestService::class)->addAccompanyingGuest($config['reservation_id'], $config['other_guest_id']);
            break;
        case 'pms-guest-unlink':
            app(\Modules\Operations\PMS\Services\GuestService::class)->removeAccompanyingGuest($config['reservation_id'], $config['other_guest_id']);
            break;
        case 'pms-block-delete':
            $pmsBlocks->delete($config['pms_block_id']);
            break;
        case 'eng-block':
            $result['block_id'] = $eng->block($actor, $config['room_id'], 'Fixture actual maintenance', null, null, 'integrated-block')->id;
            break;
        case 'eng-release':
            $block = \Modules\Operations\Engineering\Models\EngineeringRoomAvailabilityBlock::withoutGlobalScopes()
                ->where('property_id', $config['property_id'])->where('room_id', $config['room_id'])->where('block_status', 'ACTIVE')->sole();
            $reason = 'Fixture actual technical release';
            $context = 'integrated-release';
            app(\Modules\Foundation\Authorization\Services\SensitiveActionConfirmationService::class)->confirm(
                $actor, EngineeringRoomAvailabilityBlockService::RELEASE_INTENT, 'password', $config['company_id'], $config['property_id'],
                $eng->releaseEvidenceHash($block, $reason, $context));
            $result['block_id'] = $eng->release($actor, $block->id, $reason, $context)->id;
            break;
        case 'hk-type':
            $result['room_type'] = $rooms->update($config['room_id'], ['room_type' => 'deluxe'])->room_type->value;
            break;
        case 'hk-retire':
            $result['retired'] = $rooms->delete($config['room_id']);
            break;
        case 'hk-create':
            $result['room_id'] = $rooms->create(['property_id' => $config['property_id'], 'room_number' => 'NEW-1', 'room_type' => 'standard'])->id;
            break;
        default:
            throw new RuntimeException('Unknown isolated D04-C1 action.');
    }
    $result['ok'] = true;
} catch (Throwable $exception) {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $result['error'] = $exception::class;
    $result['message'] = $exception->getMessage();
    if ($exception instanceof HttpException) {
        $result['http_status'] = $exception->getStatusCode();
    }
    if ($exception instanceof ValidationException) {
        $result['validation_errors'] = $exception->errors();
    }
}
$write($config['result'], $result);
