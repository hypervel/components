<?php

declare(strict_types=1);

use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Engine\Coroutine;
use Hypervel\Grpc\GrpcServiceProvider;
use Hypervel\Server\ServerFactory;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application as TestbenchApplication;
use Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc\TenancyGrpcTenantHeaderTrust;
use Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc\TenancyGrpcTenantRepository;
use Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc\TenancyGrpcTokenTenantSource;
use Swoole\Constant;

use function Hypervel\Support\swoole_hook_flags;

require_once __DIR__ . '/../../../../../vendor/autoload.php';

$dotenvPath = dirname(__DIR__, 5);

if (file_exists($dotenvPath . '/.env')) {
    Dotenv\Dotenv::createUnsafeImmutable($dotenvPath)->load();
}

Bootstrapper::bootstrap();

putenv('APP_RUNNING_IN_CONSOLE=false');
$_ENV['APP_RUNNING_IN_CONSOLE'] = 'false';
$_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';

$port = 19530;

$app = TestbenchApplication::create(
    options: [
        'extra' => [
            'dont-discover' => ['*'],
        ],
    ],
);

$config = $app->make('config');
$config->set('server.servers', []);

// Merge gRPC defaults while its listener is disabled, then register
// the enabled provider before tenancy wires route middleware.
(new GrpcServiceProvider($app))->register();
$config->set('grpc.server', array_replace_recursive(
    $config->array('grpc.server'),
    [
        'enabled' => true,
        'name' => 'tenancy-grpc-test',
        'host' => '127.0.0.1',
        'port' => $port,
        'routes' => __DIR__ . '/routes.php',
    ],
));
$config->set('tenancy', array_replace_recursive(
    require dirname(__DIR__, 5) . '/src/tenancy/config/tenancy.php',
    [
        'access_denial_status' => 403,
        'data_operations' => [
            'lock_store' => 'tenancy-grpc-lock',
        ],
        'redis' => [
            'purge_connections' => [],
        ],
        'resolvers' => [
            'header' => [
                'name' => 'x-tenant',
                'trust' => TenancyGrpcTenantHeaderTrust::class,
            ],
        ],
        'roles' => [
            'grpc-header' => [
                'guard' => 'grpc-header',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'header',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'grpc-token' => [
                'guard' => 'grpc-token',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'landlord' => [
                'guard' => 'grpc-landlord',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'domain',
                'port' => $port,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ],
        'surfaces' => [
            'landlord' => ['admin.localhost'],
        ],
        'urls' => [
            'origin_role' => null,
        ],
    ],
));

$config->set([
    'app.url' => 'http://localhost',
    'auth.guards.grpc-header' => [
        'driver' => 'fixture',
        'provider' => null,
    ],
    'auth.guards.grpc-token' => [
        'driver' => 'fixture',
        'provider' => null,
    ],
    'auth.guards.grpc-landlord' => [
        'driver' => 'fixture',
        'provider' => null,
    ],
    'cache.stores.tenancy-grpc-lock' => [
        'driver' => 'database',
        'connection' => null,
        'table' => 'cache',
        'lock_table' => 'cache_locks',
    ],
]);

$app->instance(
    TenantRepository::class,
    new TenancyGrpcTenantRepository,
);
$app->singleton(
    TokenTenantSource::class,
    TenancyGrpcTokenTenantSource::class,
);

$app->register(DomainParserServiceProvider::class);
$app->register(GrpcServiceProvider::class);
$app->register(TenancyServiceProvider::class);

$config->set('server.mode', SWOOLE_BASE);
$config->set(
    'server.settings.' . Constant::OPTION_WORKER_NUM,
    1,
);

echo "Starting tenancy gRPC test server on 127.0.0.1:{$port}...\n";

Coroutine::set(['hook_flags' => swoole_hook_flags()]);

$serverFactory = $app->make(ServerFactory::class)
    ->setEventDispatcher($app->make('events'))
    ->setLogger(
        $app->make(StdoutLoggerInterface::class),
    );

$serverFactory->configure($app->make('config')->array('server'));

echo "Tenancy gRPC test server running. Press Ctrl+C to stop.\n";

$serverFactory->start();
