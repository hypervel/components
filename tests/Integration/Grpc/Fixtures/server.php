<?php

declare(strict_types=1);

use Hypervel\Engine\Coroutine;
use Hypervel\Grpc\GrpcServiceProvider;
use Hypervel\Grpc\Health\HealthStatusProvider;
use Hypervel\Server\ServerFactory;
use Hypervel\Support\Env;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application as TestbenchApplication;
use Hypervel\Tests\Integration\Grpc\Fixtures\TestHealthStatusProvider;
use Swoole\Constant;

use function Hypervel\Support\swoole_hook_flags;

require_once __DIR__ . '/../../../../vendor/autoload.php';

$dotenvPath = dirname(__DIR__, 4);
if (file_exists($dotenvPath . '/.env')) {
    Dotenv\Dotenv::createUnsafeImmutable($dotenvPath)->load();
}

Bootstrapper::bootstrap();

$_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';

$port = (int) (Env::get('GRPC_TEST_SERVER_PORT') ?: 19520);
$certificate = Env::get('GRPC_TEST_SERVER_CERT');
$privateKey = Env::get('GRPC_TEST_SERVER_KEY');
$compression = Env::get('GRPC_TEST_SERVER_COMPRESSION');

$app = TestbenchApplication::create();

$config = $app->make('config');

if ($certificate) {
    $config->set('server.servers', []);
} else {
    // Exercise gRPC alongside an HTTP listener with server-wide compression.
    $config->set('server.servers.0.host', '127.0.0.1');
    $config->set('server.servers.0.port', 0);
    $config->set('server.settings.http_compression', true);
    $config->set('server.settings.http_compression_min_length', 20);
}

// Merge package defaults while the gRPC listener is still disabled, then
// register the enabled provider after its test-only route path is known.
(new GrpcServiceProvider($app))->register();
$config->set('grpc.server', array_replace_recursive(
    $config->array('grpc.server'),
    [
        'enabled' => true,
        'name' => 'grpc-test',
        'host' => '127.0.0.1',
        'port' => $port,
        'routes' => __DIR__ . '/routes.php',
        'compression' => $compression,
        'tls' => [
            'local_cert' => $certificate ?: null,
            'local_pk' => $privateKey ?: null,
        ],
    ],
));
$app->instance(HealthStatusProvider::class, new TestHealthStatusProvider);
$app->register(GrpcServiceProvider::class);

$config->set('server.mode', SWOOLE_BASE);
$config->set('server.settings.' . Constant::OPTION_WORKER_NUM, 1);

echo "Starting Hypervel gRPC test server on 127.0.0.1:{$port}...\n";

Coroutine::set(['hook_flags' => swoole_hook_flags()]);

$serverFactory = $app->make(ServerFactory::class)
    ->setEventDispatcher($app->make('events'))
    ->setLogger($app->make(Hypervel\Contracts\Log\StdoutLoggerInterface::class));

$serverFactory->configure($app->make('config')->array('server'));

echo "Hypervel gRPC test server running. Press Ctrl+C to stop.\n";

$serverFactory->start();
