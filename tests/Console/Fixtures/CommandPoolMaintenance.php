<?php

declare(strict_types=1);

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Coordinator\Timer;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$APP_BASE_PATH = $argv[1];
$app = require $APP_BASE_PATH . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->make('config')->set([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $argv[2],
    'database.connections.sqlite.pool.heartbeat_interval' => 60.0,
]);

Artisan::command('test:pool-maintenance', function (): void {
    DB::selectOne('select 1');
    $this->callSilent('config:show', ['config' => 'app.name']);
    usleep(1000);
    echo 'maintenance timers: ' . Timer::stats()['num'] . PHP_EOL;

    (new Timer)->after(0.05, static function (bool $closing): void {
        echo $closing ? 'application timer interrupted' : 'application timer completed';
    });
});

exit(Artisan::call('test:pool-maintenance'));
