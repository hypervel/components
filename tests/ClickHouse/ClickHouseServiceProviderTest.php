<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\ClickHouseManager;
use Hypervel\ClickHouse\ClickHouseServiceProvider;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Console\Migrations\FreshDatabaseConnections;
use Hypervel\Database\DatabaseCliManager;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function dirname;
use function Hypervel\Coroutine\parallel;
use function json_decode;
use function usleep;

class ClickHouseServiceProviderTest extends TestCase
{
    /**
     * Register the package through its public provider.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [ClickHouseServiceProvider::class];
    }

    /**
     * Configure a deliberately unopened connection before provider boot.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.clickhouse', [
            'driver' => 'clickhouse',
            'host' => 'unopened.invalid',
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
            'pool' => ['testing_enabled' => true],
        ]);
    }

    #[TestWith(['write', [['host' => 'writer.invalid'], ['url' => 'clickhouse://replacement.invalid/analytics']]])]
    #[TestWith(['cluster', 'replicas'])]
    public function testFreshDatabaseCleanupRejectsAChangedWriteTarget(string $option, array|string $value): void
    {
        $database = $this->app->make('db');
        $config = $this->app->make('config');
        $config->set('database.connections.clickhouse.write', ['host' => 'writer.invalid']);
        $connections = new FreshDatabaseConnections;
        $connections->record($database, $config, ['clickhouse'], false, false);

        $database->purge('clickhouse');
        $config->set("database.connections.clickhouse.{$option}", $value);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to wipe the replacement database on connection [clickhouse].');
        $connections->resolve($database, 'clickhouse');
    }

    public function testConfigurationIsMergedAndPublished(): void
    {
        $this->assertSame('clickhouse', config('clickhouse.default'));
        $this->assertSame([
            dirname(__DIR__, 2) . '/src/clickhouse/config/clickhouse.php' => $this->app->configPath('clickhouse.php'),
        ], ServiceProvider::pathsToPublish(ClickHouseServiceProvider::class, 'clickhouse-config'));
    }

    #[WithConfig('clickhouse.default', 'custom')]
    public function testApplicationDefaultIsNotOverwritten(): void
    {
        $this->assertSame('custom', config('clickhouse.default'));
    }

    public function testCanonicalManagerAndFacadeUseTheSameDatabaseConnection(): void
    {
        $manager = $this->app->make('clickhouse');

        $this->assertInstanceOf(ClickHouseManager::class, $manager);
        $this->assertSame($manager, $this->app->make(ClickHouseManager::class));
        $this->assertSame($manager, ClickHouse::getFacadeRoot());
        $this->assertSame(DB::connection('clickhouse'), ClickHouse::connection());
        $this->assertInstanceOf(Builder::class, ClickHouse::table('events'));
        $this->assertTrue(ClickHouse::ping());

        $log = ClickHouse::connection()->pretend(fn (): array => ClickHouse::table('events')->where('tenant_id', 17)->get()->all());

        $this->assertCount(1, $log);
        $this->assertSame([17], $log[0]['bindings']);
        $this->assertTrue(ClickHouse::ping());
    }

    public function testFactoryCreatesIndependentLazyConnections(): void
    {
        $factory = $this->app->make(ConnectionFactory::class);
        $config = config('database.connections.clickhouse');
        $first = $factory->make($config, 'first');
        $second = $factory->make($config, 'second');

        try {
            $this->assertInstanceOf(Connection::class, $first);
            $this->assertInstanceOf(Connection::class, $second);
            $this->assertNotSame($first, $second);
            $this->assertSame('first', $first->getName());
            $this->assertSame('second', $second->getName());
            $this->assertTrue($first->ping());
            $this->assertTrue($second->ping());
        } finally {
            $first->disconnect();
            $second->disconnect();
        }
    }

    public function testSharedManagerKeepsConnectionOwnershipInTheFrameworkCoroutinePool(): void
    {
        $manager = $this->app->make(ClickHouseManager::class);

        [$first, $second] = parallel([
            function () use ($manager): Connection {
                $connection = $manager->connection();
                usleep(5000);
                $this->assertSame($connection, DB::connection('clickhouse'));
                $this->assertSame($connection, ClickHouse::connection());

                return $connection;
            },
            function () use ($manager): Connection {
                $connection = $manager->connection();
                usleep(5000);
                $this->assertSame($connection, DB::connection('clickhouse'));
                $this->assertSame($connection, ClickHouse::connection());

                return $connection;
            },
        ]);

        $this->assertNotSame($first, $second);
        $this->assertTrue($first->isReusable());
        $this->assertTrue($second->isReusable());
    }

    public function testNativeClientRegistrationDoesNotOpenAConnection(): void
    {
        $configuration = $this->app->make(DatabaseCliManager::class)->resolve(config('database.connections.clickhouse'));

        $this->assertSame('clickhouse-client', $configuration->command);
        $this->assertContains('--host=unopened.invalid', $configuration->arguments);
        $this->assertContains('--port=9000', $configuration->arguments);
        $this->assertSame(['CLICKHOUSE_USER' => 'default', 'CLICKHOUSE_PASSWORD' => ''], $configuration->environment);
    }

    public function testEndpointValidationRunsAtConnectionResolutionWithoutIo(): void
    {
        $config = config('database.connections.clickhouse');
        $config['tls'] = ['certificate' => 'client.pem'];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be supplied together');

        $this->app->make(ConnectionFactory::class)->make($config, 'invalid');
    }

    public function testBothComposerManifestsDiscoverTheProvider(): void
    {
        foreach ([dirname(__DIR__, 2) . '/composer.json', dirname(__DIR__, 2) . '/src/clickhouse/composer.json'] as $path) {
            $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

            $this->assertContains(ClickHouseServiceProvider::class, $manifest['extra']['hypervel']['providers']);
        }
    }
}
