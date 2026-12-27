<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Foundation\Authentication\Services\AuthenticatedSecurityService;
use Modules\Foundation\Authentication\Services\AuthService;
use Modules\Foundation\Authentication\Services\TokenService;
use Modules\Foundation\User\Models\User;
use Modules\Foundation\Authorization\Services\RoleService;
use Modules\Operations\PMS\Services\RoomBlockService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;

$c = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_DATABASE') !== 'ivorq_testing'
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || ! preg_match('/^ivorq_d04_f6_proof_[a-z0-9]{10}$/D', $c['database'])) {
    throw new RuntimeException('ISOLATED_D04_F6_DB_GUARD_BLOCKED');
}
putenv('DB_DATABASE='.$c['database']);
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $c['database'];
$base = dirname(__DIR__, 5);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== $c['database']) {
    throw new RuntimeException('ISOLATED_D04_F6_RUNTIME_GUARD_BLOCKED');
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
        throw new RuntimeException('D04_F6_BARRIER_TIMEOUT');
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
        $secret = $tokens->createForPasswordAuthentication($actor, $c['property_id'], 'isolated-f6-pms');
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
        $device = 'isolated-f6-'.$c['role'];
        $tokens->recordWebSession($actor, $c['property_id'], $store->getId(), $device);
        $credential = DB::table('user_sessions')->where('user_id', $actor->id)->where('device_name', $device)->sole();
    }
    if (! app(AuthenticatedSecurityService::class)->valid($actor, request(), $token)) {
        throw new RuntimeException('D04_F6_CREDENTIAL_NOT_VALID');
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
        $roleWriter = $c['role'] === 'revoker' && in_array($c['mode'], ['sync', 'delete'], true)
            && str_contains($sql, 'from "properties"') && str_contains($sql, 'for no key update')
            && in_array($c['property_id'], $q->bindings, true);
        if ($pms || $roleWriter) {
            $captured = true;
            $write($c['held'], ['pg_pid' => $pid, 'sql' => $q->sql, 'transaction_level' => DB::transactionLevel()]);
            $wait($c['continue']);
        }
    });
    $write($c['ready'], ['pg_pid' => $pid, 'credential_id' => $credential->id,
        'auth_epoch' => (int) $actor->auth_epoch, 'token_id' => $credential->token_id, 'valid' => true]);
    $wait($c['go']);
    if ($c['role'] === 'pms') {
        app(RoomBlockService::class)->update($c['block_id'], ['notes' => 'F6 fixture amended']);
    } else {
        $target = json_decode(file_get_contents($c['target_ready']), true, 512, JSON_THROW_ON_ERROR);
        if ($c['mode'] === 'token') {
            if (! $tokens->revoke($actor, (int) $target['token_id'])) {
                throw new RuntimeException('F6_TOKEN_NOT_DELETED');
            }
        } elseif ($c['mode'] === 'logout') {
            app(AuthService::class)->logout($actor, (int) $target['token_id']);
        } elseif ($c['mode'] === 'sync') {
            $role = app(RoleService::class)->syncPermissionsForProperty($c['custom_role_id'], $c['property_id'], []);
            if ($role->permissions->isNotEmpty()) {
                throw new RuntimeException('F6_ROLE_NOT_EMPTIED');
            }
        } elseif ($c['mode'] === 'delete') {
            if (! app(RoleService::class)->deleteForProperty($c['custom_role_id'], $c['property_id'])) {
                throw new RuntimeException('F6_ROLE_NOT_DELETED');
            }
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
