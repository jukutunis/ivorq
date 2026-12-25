<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Foundation\User\Models\User;
use Modules\Operations\Housekeeping\Repositories\RoomRepository;
use Modules\Operations\Housekeeping\Services\HousekeepingRoomCatalogService;
use Shared\Services\CurrentPropertyService;
use Symfony\Component\HttpKernel\Exception\HttpException;

$config = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_DATABASE') !== 'ivorq_testing'
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || ! preg_match('/^ivorq_d04_p01_proof_[a-z0-9]{10}$/D', $config['database'])) {
    throw new RuntimeException('ISOLATED_D04_P01_DB_GUARD_BLOCKED');
}
putenv('DB_DATABASE='.$config['database']);
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $config['database'];
$basePath = dirname(__DIR__, 5);
require $basePath.'/vendor/autoload.php';
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== $config['database']) {
    throw new RuntimeException('ISOLATED_D04_P01_RUNTIME_GUARD_BLOCKED');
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
        throw new RuntimeException('D04_P01_BARRIER_TIMEOUT');
    }
};
$result = ['ok' => false, 'php_pid' => getmypid(), 'action' => $config['action']];
try {
    Auth::setUser(User::query()->findOrFail($config['actor_id']));
    app(CurrentPropertyService::class)->setId($config['property_id']);
    DB::statement("SET lock_timeout TO '40s'");
    $pgPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    $result['pg_pid'] = $pgPid;
    if ($config['hold']) {
        $captured = false;
        // Pause the real service immediately after its actual Property FOR UPDATE returns.
        DB::listen(static function (QueryExecuted $query) use (&$captured, $config, $pgPid, $write, $wait): void {
            $sql = strtolower($query->sql);
            if ($captured || ! str_contains($sql, 'from "properties"')
                || ! str_contains($sql, 'for update') || ! in_array($config['property_id'], $query->bindings, true)) {
                return;
            }
            $captured = true;
            $write($config['gated'], ['pg_pid' => $pgPid, 'transaction_level' => DB::transactionLevel(),
                'sql' => $query->sql]);
            $wait($config['continue']);
        });
    }
    $write($config['ready'], ['php_pid' => getmypid(), 'pg_pid' => $pgPid]);
    $wait($config['go']);
    if ($config['action'] === 'certify') {
        $result['certificate'] = app(HousekeepingRoomCatalogService::class)->certify(
            $config['from'], $config['until'], $config['revision'], $config['digest']);
    } elseif ($config['action'] === 'amend') {
        $room = app(RoomRepository::class)->update($config['room_id'], ['room_type' => 'deluxe']);
        $result['room_type'] = $room->room_type->value;
    } else {
        throw new RuntimeException('Unknown isolated catalogue action.');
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
