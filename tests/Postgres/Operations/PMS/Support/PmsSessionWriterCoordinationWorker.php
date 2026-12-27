<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Foundation\Authentication\Services\AuthenticatedSecurityService;
use Modules\Foundation\Authentication\Services\AuthService;
use Modules\Foundation\Authentication\Services\SessionGovernanceService;
use Modules\Foundation\Authentication\Services\TokenService;
use Modules\Foundation\User\Models\User;
use Modules\Foundation\User\Services\UserLifecycleService;
use Modules\Operations\PMS\Services\RoomBlockService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;

$c = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_DATABASE') !== 'ivorq_testing'
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || ! preg_match('/^ivorq_d04_f3_proof_[a-z0-9]{10}$/D', $c['database'])) {
    throw new RuntimeException('ISOLATED_D04_F3_DB_GUARD_BLOCKED');
}
putenv('DB_DATABASE='.$c['database']);
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $c['database'];
$base = dirname(__DIR__, 5);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== $c['database']) {
    throw new RuntimeException('ISOLATED_D04_F3_RUNTIME_GUARD_BLOCKED');
}
$write = static function (string $file, array $payload): void {
    file_put_contents($file.'.tmp', json_encode($payload, JSON_THROW_ON_ERROR));
    rename($file.'.tmp', $file);
};
$wait = static function (string $file): void {
    $limit = microtime(true) + 45;
    while (! is_file($file) && microtime(true) < $limit) {
        usleep(20000);
    }
    if (! is_file($file)) {
        throw new RuntimeException('D04_F3_BARRIER_TIMEOUT');
    }
};
$result = ['ok' => false];
try {
    $actor = User::query()->findOrFail($c['actor_id']);
    Auth::setUser($actor);
    app(CurrentPropertyService::class)->setId($c['property_id']);
    $token = null;
    $tokens = app(TokenService::class);
    // The two actual service actors use separate ordinary credentials.
    if ($c['role'] === 'pms' && $c['channel'] === 'api') {
        $secret = $tokens->createForPasswordAuthentication($actor, $c['property_id'], 'isolated-f3-pms');
        $token = PersonalAccessToken::findToken($secret);
        unset($secret);
        $actor->withAccessToken($token);
        $credential = DB::table('user_sessions')->where('token_id', $token->id)->sole();
    } else {
        $store = app('session')->driver();
        $store->start();
        $store->put('auth_epoch', (int) $actor->auth_epoch);
        $store->put('current_property_id', $c['property_id']);
        $store->put('active_property_id', $c['property_id']);
        $store->put('active_company_id', $c['company_id']);
        request()->setLaravelSession($store);
        $device = 'isolated-f3-'.$c['role'];
        $tokens->recordWebSession($actor, $c['property_id'], $store->getId(), $device);
        $credential = DB::table('user_sessions')->where('user_id', $actor->id)->where('device_name', $device)->sole();
    }
    if (! app(AuthenticatedSecurityService::class)->valid($actor, request(), $token)) {
        throw new RuntimeException('D04_F3_CREDENTIAL_NOT_VALID');
    }
    DB::statement("SET lock_timeout TO '35s'");
    $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    $result['pg_pid'] = $pid;
    $captured = false;
    DB::listen(static function (QueryExecuted $q) use (&$captured, $c, $pid, $write, $wait): void {
        if ($captured || ! $c['hold'] || DB::transactionLevel() < 1) {
            return;
        }
        $sql = strtolower($q->sql);
        // A real child lock is reached only after lockForMutation has returned.
        $pms = $c['role'] === 'pms' && str_contains($sql, 'from "room_blocks"')
            && str_contains($sql, 'for update') && in_array($c['block_id'], $q->bindings, true);
        $revoke = $c['role'] === 'revoker' && str_contains($sql, 'for update')
            && (($c['mode'] === 'all' && str_contains($sql, 'from "users"'))
                || ($c['mode'] === 'one' && str_contains($sql, 'from "user_sessions"'))
                || (in_array($c['mode'], ['membership', 'activate'], true) && str_contains($sql, 'from "users"')
                    && in_array($c['target_id'], $q->bindings, true)));
        if ($pms || $revoke) {
            $captured = true;
            $write($c['held'], ['pg_pid' => $pid, 'sql' => $q->sql, 'transaction_level' => DB::transactionLevel()]);
            $wait($c['continue']);
        }
    });
    $write($c['ready'], ['pg_pid' => $pid, 'credential_id' => $credential->id,
        'auth_epoch' => (int) $actor->auth_epoch, 'valid' => true]);
    $wait($c['go']);
    if ($c['role'] === 'pms') {
        app(RoomBlockService::class)->update($c['block_id'], ['notes' => 'F3 fixture amended']);
    } else {
        if ($c['mode'] === 'all') {
            app(AuthService::class)->logoutAllDevices($actor);
        } elseif ($c['mode'] === 'membership') {
            app(UserLifecycleService::class)->removeMembership($actor, $c['target_id'], $c['property_id'], $c['replacement_id']);
        } elseif ($c['mode'] === 'activate') {
            app(UserLifecycleService::class)->activate($actor, $c['target_id'], $c['property_id']);
        } else {
            $target = json_decode(file_get_contents($c['target_ready']), true, 512, JSON_THROW_ON_ERROR);
            $result['revoked_current'] = app(SessionGovernanceService::class)
                ->revokeOne($actor, $target['credential_id'], request());
        }
    }
    $result['ok'] = true;
} catch (Throwable $e) {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $result['error'] = $e::class;
    $result['message'] = $e->getMessage();
    if ($e instanceof HttpException) {
        $result['http_status'] = $e->getStatusCode();
    }
}
$write($c['result'], $result);
