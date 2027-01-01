<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Closure;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Database\Schema\SchemaProxy;
use Hypervel\Foundation\Testing\Concerns\InteractsWithParallelDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_key_exists;
use function array_replace;
use function getenv;
use function putenv;

class InteractsWithParallelDatabaseTest extends TestCase
{
    use InteractsWithParallelDatabase;
    use VerifiesDoubles;

    #[DataProvider('namedConnectionServers')]
    public function testNamedConnectionUsesTheWorkerDatabaseOnTheSameServer(
        array $primary,
        array $overrides,
        bool $expected
    ): void {
        $config = $this->app->make('config');
        $default = $primary + ['driver' => 'mysql', 'database' => 'app_test_1', 'host' => '127.0.0.1'];
        $config->set('database.default', 'primary');
        $config->set('database.connections.primary', $default);
        $config->set('database.connections.reporting', array_replace($default, $overrides));

        $this->assertSame($expected, $this->usesParallelDatabase(DB::connection('reporting')));
    }

    public static function namedConnectionServers(): iterable
    {
        yield 'copied connection' => [[], [], true];
        yield 'separate server on another port' => [[], ['port' => 3307], false];
        yield 'explicit default port' => [[], ['port' => 3306], true];
        yield 'same hosts in a different order' => [
            ['host' => ['primary', 'replica']],
            ['host' => ['replica', 'primary']],
            true,
        ];
        yield 'copied connection with a separate write host' => [
            ['read' => ['host' => 'reader'], 'write' => ['host' => 'writer']],
            [],
            true,
        ];
    }

    public function testParallelTestDatabaseAppendsTokenToName(): void
    {
        $result = $this->parallelTestDatabase('testing', '3');

        $this->assertSame('testing_test_3', $result);
    }

    public function testParallelTestDatabaseStripsOnlyTheCurrentTokenSuffix(): void
    {
        $first = $this->parallelTestDatabase('analytics_test_data', '1');
        $second = $this->parallelTestDatabase('analytics_test_data_test_1', '1');

        $this->assertSame('analytics_test_data_test_1', $first);
        $this->assertSame('analytics_test_data_test_1', $second);
    }

    #[DataProvider('databaseUrlConfigurations')]
    public function testConfigureParallelDatabaseNameNormalizesDatabaseUrls(
        array $configuration,
        array $expected
    ): void {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $configurationPath = "database.connections.{$connection}";
        $config->set($configurationPath, $configuration);

        $this->withParallelEnvironment('7', false, function () use ($config, $configurationPath, $expected): void {
            $this->configureParallelDatabaseName($this->app);

            $normalized = $config->get($configurationPath);

            foreach ($expected as $key => $value) {
                $this->assertSame($value, $normalized[$key]);
            }

            $this->assertArrayNotHasKey('url', $normalized);
        });
    }

    public static function databaseUrlConfigurations(): iterable
    {
        yield 'MySQL URL fields and query options override discrete fields' => [
            [
                'url' => 'mysql://reader%3A:secret%2F@url-host:3307/url_database?charset=utf8mb4&options=foo%2Fbar',
                'driver' => 'pgsql',
                'host' => 'discrete-host',
                'port' => 5432,
                'database' => 'discrete_database',
                'username' => 'discrete-user',
                'password' => 'discrete-password',
                'prefix' => 'app_',
                'charset' => 'latin1',
            ],
            [
                'driver' => 'mysql',
                'host' => 'url-host',
                'port' => 3307,
                'database' => 'url_database_test_7',
                'username' => 'reader:',
                'password' => 'secret/',
                'prefix' => 'app_',
                'charset' => 'utf8mb4',
                'options' => 'foo/bar',
            ],
        ];

        yield 'host-only PostgreSQL URL preserves the discrete database' => [
            [
                'url' => 'postgresql://worker:secret@postgres-host:5432',
                'database' => 'separate_database',
                'prefix' => 'app_',
            ],
            [
                'driver' => 'pgsql',
                'host' => 'postgres-host',
                'port' => 5432,
                'database' => 'separate_database_test_7',
                'username' => 'worker',
                'password' => 'secret',
                'prefix' => 'app_',
            ],
        ];

        yield 'absolute SQLite URL' => [
            ['url' => 'sqlite:////tmp/test-database.sqlite'],
            [
                'driver' => 'sqlite',
                'database' => '/tmp/test-database.sqlite_test_7',
            ],
        ];
    }

    public function testParallelDatabaseUsesTheLiteralConnectionAndPreservesItsSibling(): void
    {
        $config = $this->app->make('config');
        $sibling = ['read' => ['driver' => 'mysql', 'database' => 'other']];
        $config->set('database.default', 'primary.read::write');
        $config->set('database.connections', [
            'primary' => $sibling,
            'primary.read' => ['driver' => 'mysql', 'database' => 'reports'],
        ]);

        $this->withParallelEnvironment('7', false, function () use ($config, $sibling): void {
            $this->configureParallelDatabaseName($this->app);
            $connections = $config->array('database.connections');
            $this->assertSame('reports_test_7', $connections['primary.read']['database']);
            $this->assertSame($sibling, $connections['primary']);
        });
    }

    public function testARelativeSqliteFilenameIsRejectedBeforeAWorkerDatabaseIsNamed(): void
    {
        $config = $this->app->make('config');
        $configurationPath = 'database.connections.' . $config->get('database.default');
        $config->set($configurationPath, ['url' => 'sqlite:///storage/test-database.sqlite']);

        $this->withParallelEnvironment('7', false, function (): void {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('SQLite database [storage/test-database.sqlite] must be an absolute path.');

            $this->configureParallelDatabaseName($this->app);
        });
    }

    public function testConfigureParallelDatabaseNameIsNoOpWithoutTestToken(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", 'testing.sqlite');

        $this->withParallelEnvironment(null, false, fn () => $this->configureParallelDatabaseName($this->app));

        $this->assertSame('testing.sqlite', $config->get("database.connections.{$connection}.database"));
    }

    public function testConfigureParallelDatabaseNameSkipsInMemorySqlite(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", ':memory:');

        $this->configureParallelDatabaseName($this->app);

        $this->assertSame(':memory:', $config->get("database.connections.{$connection}.database"));
    }

    public function testConfigureParallelDatabaseNameSkipsSqliteMemoryUri(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", 'file::memory:');

        $this->withParallelEnvironment('7', false, function () use ($config, $connection): void {
            $this->configureParallelDatabaseName($this->app);

            $this->assertSame(
                'file::memory:',
                $config->get("database.connections.{$connection}.database")
            );
        });
    }

    public function testConfigureParallelDatabaseNameSkipsSqliteMemoryUrl(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $configurationPath = "database.connections.{$connection}";
        $configuration = ['url' => 'sqlite:///:memory:'];
        $config->set($configurationPath, $configuration);

        $this->withParallelEnvironment('7', false, function () use ($config, $configurationPath, $configuration): void {
            $this->configureParallelDatabaseName($this->app);

            $this->assertSame($configuration, $config->get($configurationPath));
        });
    }

    public function testConfigureParallelDatabaseNameRejectsSqliteFileUri(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", 'file:/tmp/database.sqlite?mode=rwc');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'SQLite URI databases cannot be automatically managed during parallel testing. '
            . 'Configure a plain filesystem path or run with --without-databases.'
        );

        $this->withParallelEnvironment(
            '7',
            false,
            fn () => $this->configureParallelDatabaseName($this->app)
        );
    }

    public function testConfigureParallelDatabaseNameHonorsWithoutDatabasesOption(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $database = $config->get("database.connections.{$connection}.database");

        $this->withParallelEnvironment('7', true, function () use ($config, $connection, $database): void {
            $this->configureParallelDatabaseName($this->app);

            $this->assertSame(
                $database,
                $config->get("database.connections.{$connection}.database")
            );
        });
    }

    public function testConfigureParallelDatabaseNameAcceptsInheritedReadWriteDatabaseIdentity(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $configurationPath = "database.connections.{$connection}";
        $config->set($configurationPath, [
            'driver' => 'mysql',
            'database' => 'testing',
            'read' => ['host' => ['read-one', 'read-two']],
            'write' => [
                ['host' => 'write-one'],
                ['host' => 'write-two'],
            ],
        ]);

        $this->withParallelEnvironment('7', false, function () use ($config, $configurationPath): void {
            $this->configureParallelDatabaseName($this->app);

            $this->assertSame('testing_test_7', $config->get("{$configurationPath}.database"));
        });
    }

    #[DataProvider('unsupportedReadWriteConfigurations')]
    public function testConfigureParallelDatabaseNameRejectsEndpointSpecificDatabaseIdentity(
        array $configuration
    ): void {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}", $configuration);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Read/write connections with endpoint-specific databases or URLs cannot be automatically managed during parallel testing. '
            . 'Configure a single database identity or run with --without-databases.'
        );

        $this->withParallelEnvironment(
            '7',
            false,
            fn () => $this->configureParallelDatabaseName($this->app)
        );
    }

    #[DataProvider('unsupportedReadWriteConfigurations')]
    public function testEnsureParallelDatabaseExistsRejectsEndpointSpecificDatabaseIdentity(
        array $configuration
    ): void {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}", $configuration);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Read/write connections with endpoint-specific databases or URLs cannot be automatically managed during parallel testing. '
            . 'Configure a single database identity or run with --without-databases.'
        );

        $this->withParallelEnvironment(
            '7',
            false,
            fn () => $this->ensureParallelDatabaseExists()
        );
    }

    public static function unsupportedReadWriteConfigurations(): iterable
    {
        yield 'associative read database' => [[
            'driver' => 'mysql',
            'database' => 'testing',
            'read' => ['database' => 'reader'],
        ]];

        yield 'associative write URL' => [[
            'driver' => 'mysql',
            'database' => 'testing',
            'write' => ['url' => 'mysql://writer:secret@write-host/writer'],
        ]];

        yield 'list read database' => [[
            'driver' => 'mysql',
            'database' => 'testing',
            'read' => [
                ['host' => 'read-one'],
                ['database' => 'reader'],
            ],
        ]];

        yield 'query-derived read database' => [[
            'url' => 'mysql://worker:secret@host/testing?read[database]=reader',
        ]];
    }

    public function testConfigureParallelDatabaseNameSkipsEmptyDatabase(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", '');

        $this->configureParallelDatabaseName($this->app);

        $this->assertSame('', $config->get("database.connections.{$connection}.database"));
    }

    public function testConfigureParallelDatabaseNameSkipsUnconfiguredConnection(): void
    {
        $config = $this->app->make('config');
        $config->set('database.default', 'nonexistent');

        // Should not throw — just skip
        $this->configureParallelDatabaseName($this->app);
    }

    public function testEnsureParallelDatabaseExistsIsNoOpWithoutTestToken(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", 'testing.sqlite');
        $this->expectNoSchemaConnection();

        $this->withParallelEnvironment(null, false, fn () => $this->ensureParallelDatabaseExists());
    }

    public function testEnsureParallelDatabaseExistsSkipsLateConfiguredSqliteMemoryUri(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", 'file::memory:');

        $this->expectNoSchemaConnection();

        $this->withParallelEnvironment('7', false, fn () => $this->ensureParallelDatabaseExists());
    }

    public function testEnsureParallelDatabaseExistsRejectsLateConfiguredSqliteFileUri(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", 'file:/tmp/database.sqlite?mode=rwc');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'SQLite URI databases cannot be automatically managed during parallel testing. '
            . 'Configure a plain filesystem path or run with --without-databases.'
        );

        $this->withParallelEnvironment(
            '7',
            false,
            fn () => $this->ensureParallelDatabaseExists()
        );
    }

    public function testEnsureParallelDatabaseExistsHonorsWithoutDatabasesOption(): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $config->set("database.connections.{$connection}.database", 'file:/tmp/database.sqlite?mode=rwc');

        $this->expectNoSchemaConnection();

        $this->withParallelEnvironment('7', true, fn () => $this->ensureParallelDatabaseExists());
    }

    #[TestWith([false], 'succeeds')]
    #[TestWith([true], 'create fails')]
    public function testEnsureParallelDatabaseExistsRecoversFromTheCurrentSuffixedDatabase(bool $createThrows): void
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.default');
        $configurationPath = "database.connections.{$connection}";
        $config->set($configurationPath, [
            'driver' => 'mysql',
            'database' => 'analytics_test_data_test_7',
        ]);

        $queryException = new QueryException(
            $connection,
            'select 1',
            [],
            new PDOException('Database does not exist.')
        );
        $createFailure = new RuntimeException('Access denied for CREATE DATABASE.');
        $schemaBuilder = Double::for(SchemaBuilder::class)->strict();
        $schemaBuilder->expects('hasTable')
            ->with('__parallel_check')
            ->throws($queryException);

        if ($createThrows) {
            $schemaBuilder->expects('createDatabase')
                ->with('analytics_test_data_test_7')
                ->throws($createFailure);
        } else {
            $schemaBuilder->expects('createDatabase')
                ->with('analytics_test_data_test_7')
                ->returns(true);
        }

        $databaseConnection = Double::for(Connection::class)->strict();
        $databaseConnection->expects('getSchemaBuilder')
            ->times(2)
            ->returns($schemaBuilder);
        $connectionCalls = 0;
        $databaseManager = Double::for(DatabaseManager::class)->strict();
        $databaseManager->expects('connection')
            ->times(2)
            ->with($connection)
            ->resolves(function () use (
                &$connectionCalls,
                $config,
                $configurationPath,
                $databaseConnection
            ): Connection {
                ++$connectionCalls;

                if ($connectionCalls === 2) {
                    $this->assertSame(
                        'analytics_test_data',
                        $config->get("{$configurationPath}.database")
                    );
                }

                return $databaseConnection;
            });
        $databaseManager->expects('purge')->times(2)->with($connection);
        $this->app->instance('db', $databaseManager);
        DB::clearResolvedInstance();

        $caught = null;

        try {
            $this->withParallelEnvironment('7', false, fn () => $this->ensureParallelDatabaseExists());
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($createThrows ? $createFailure : null, $caught);
        $this->assertSame(
            'analytics_test_data_test_7',
            $config->get("{$configurationPath}.database")
        );
    }

    /**
     * Verify that parallel setup never opens a schema connection.
     */
    private function expectNoSchemaConnection(): void
    {
        $schema = Double::for(SchemaProxy::class)->strict();
        $schema->expects('connection')->never();
        $this->app->instance('db.schema', $schema);
    }

    /**
     * Run a callback with an isolated parallel-testing environment.
     */
    private function withParallelEnvironment(
        ?string $token,
        bool $withoutDatabases,
        Closure $callback
    ): void {
        $previousProcessToken = getenv('TEST_TOKEN');
        $previousServerTokenExists = array_key_exists('TEST_TOKEN', $_SERVER);
        $previousServerToken = $_SERVER['TEST_TOKEN'] ?? null;
        $previousEnvironmentTokenExists = array_key_exists('TEST_TOKEN', $_ENV);
        $previousEnvironmentToken = $_ENV['TEST_TOKEN'] ?? null;
        $previousWithoutDatabasesExists = array_key_exists(
            'HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES',
            $_SERVER
        );
        $previousWithoutDatabases = $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] ?? null;

        if ($token === null) {
            putenv('TEST_TOKEN');
            unset($_SERVER['TEST_TOKEN'], $_ENV['TEST_TOKEN']);
        } else {
            putenv("TEST_TOKEN={$token}");
            $_SERVER['TEST_TOKEN'] = $token;
            $_ENV['TEST_TOKEN'] = $token;
        }

        if ($withoutDatabases) {
            $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = 1;
        } else {
            unset($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
        }

        try {
            $callback();
        } finally {
            $previousProcessToken === false
                ? putenv('TEST_TOKEN')
                : putenv("TEST_TOKEN={$previousProcessToken}");

            if ($previousServerTokenExists) {
                $_SERVER['TEST_TOKEN'] = $previousServerToken;
            } else {
                unset($_SERVER['TEST_TOKEN']);
            }

            if ($previousEnvironmentTokenExists) {
                $_ENV['TEST_TOKEN'] = $previousEnvironmentToken;
            } else {
                unset($_ENV['TEST_TOKEN']);
            }

            if ($previousWithoutDatabasesExists) {
                $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = $previousWithoutDatabases;
            } else {
                unset($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
            }
        }
    }
}
