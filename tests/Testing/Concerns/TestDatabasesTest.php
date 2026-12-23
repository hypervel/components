<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Concerns;

use Exception;
use Hypervel\Config\Repository as Config;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\QueryException;
use Hypervel\Support\Facades\Facade;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testing\Concerns\TestDatabases;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

use function array_replace;

class TestDatabasesTest extends TestCase
{
    use VerifiesDoubles;

    private mixed $originalParallelTesting;

    protected function setUp(): void
    {
        $this->originalParallelTesting = $_SERVER['HYPERVEL_PARALLEL_TESTING'] ?? null;

        parent::setUp();

        Container::setInstance($container = new Container);
        Facade::setFacadeApplication($container);

        $container->instance('config', new Config([
            'database' => [
                'default' => 'mysql',
                'connections' => [
                    'mysql' => [
                        'driver' => 'mysql',
                        'database' => 'my_database',
                    ],
                ],
            ],
        ]));

        $container->singleton(ParallelTesting::class, fn ($app) => new ParallelTesting($app));

        $_SERVER['HYPERVEL_PARALLEL_TESTING'] = 1;
    }

    protected function tearDown(): void
    {
        if ($this->originalParallelTesting === null) {
            unset($_SERVER['HYPERVEL_PARALLEL_TESTING']);
        } else {
            $_SERVER['HYPERVEL_PARALLEL_TESTING'] = $this->originalParallelTesting;
        }

        parent::tearDown();
    }

    public function testSwitchToDatabaseWithoutUrl(): void
    {
        $container = Container::getInstance();

        $db = Double::for(DatabaseManager::class)->strict();
        $db->expects('purge');
        $container->instance('db', $db);

        $config = $container->make('config');

        $this->switchToDatabase('my_database_test_1');

        $this->assertSame(
            'my_database_test_1',
            $config->get('database.connections.mysql.database')
        );
    }

    #[DataProvider('databaseUrls')]
    public function testSwitchToDatabaseWithUrl(
        string $testDatabase,
        array $configuration,
        array $expected
    ): void {
        $container = Container::getInstance();

        $db = Double::for(DatabaseManager::class)->strict();
        $db->expects('purge');
        $container->instance('db', $db);

        $config = $container->make('config');
        $config->set('database.connections.mysql', $configuration);

        $this->switchToDatabase($testDatabase);

        $normalized = $config->get('database.connections.mysql');

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $normalized[$key]);
        }

        $this->assertSame($testDatabase, $normalized['database']);
        $this->assertArrayNotHasKey('url', $normalized);
    }

    public static function databaseUrls(): iterable
    {
        yield 'MySQL URL' => [
            'my_database_test_1',
            [
                'url' => 'mysql://root:@127.0.0.1/my_database?charset=utf8mb4&options=foo%2Fbar',
                'prefix' => 'app_',
            ],
            [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'username' => 'root',
                'password' => '',
                'charset' => 'utf8mb4',
                'options' => 'foo/bar',
                'prefix' => 'app_',
            ],
        ];

        yield 'MySQL URL without query parameters' => [
            'my_database_test_1',
            [
                'url' => 'mysql://my-user:@localhost/my_database',
            ],
            [
                'driver' => 'mysql',
                'host' => 'localhost',
                'username' => 'my-user',
                'password' => '',
            ],
        ];

        yield 'PostgreSQL URL' => [
            'my-database_test_1',
            [
                'url' => 'postgresql://my_database_user:@127.0.0.1/my-database?charset=utf8',
            ],
            [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'username' => 'my_database_user',
                'password' => '',
                'charset' => 'utf8',
            ],
        ];
    }

    public function testEnsureTestDatabaseExistsChecksTheDatabaseOnce(): void
    {
        $instance = new TestDatabasesTestDatabases('existing_database_test_1');

        $this->assertSame(['existing_database_test_1', false], $instance->ensureTestDatabaseExists('existing_database'));
        $this->assertSame(['existing_database_test_1', false], $instance->ensureTestDatabaseExists('existing_database'));
        $this->assertSame(['existing_database_test_1'], $instance->usedDatabases);
    }

    public function testEnsureTestDatabaseExistsChecksTheDatabaseOnceAfterCreatingIt(): void
    {
        $instance = new TestDatabasesTestDatabases('missing_database_test_1', exists: false);

        $this->assertSame(['missing_database_test_1', true], $instance->ensureTestDatabaseExists('missing_database'));
        $this->assertSame(['missing_database_test_1', false], $instance->ensureTestDatabaseExists('missing_database'));
        $this->assertSame(['missing_database_test_1', 'missing_database'], $instance->usedDatabases);
    }

    public function testEnsureTestDatabaseExistsChecksTheSameDatabaseNameOnEachConnection(): void
    {
        $instance = new TestDatabasesTestDatabases('shared_database_test_1');

        $instance->ensureTestDatabaseExists('shared_database');
        Container::getInstance()->make('config')->set('database.default', 'pgsql');
        $instance->ensureTestDatabaseExists('shared_database');

        $this->assertSame(['shared_database_test_1', 'shared_database_test_1'], $instance->usedDatabases);
    }

    public function testWorkerMigratesOnlyWhenTheDatabaseChangesOrStateIsReset(): void
    {
        $databases = new class {
            use TestDatabases {
                ensureSchemaIsUpToDate as public;
            }
        };

        $container = Container::getInstance();
        $config = $container->make('config');
        $migrations = [];
        $kernel = Double::for(Kernel::class)->strict();
        $kernel->allows('call')->with('migrate')->resolves(function () use ($config, &$migrations): int {
            $migrations[] = $config->string('database.connections.mysql.database');
            return 0;
        });
        $container->instance(Kernel::class, $kernel);

        ResetRefreshDatabaseState::run();

        try {
            $databases->ensureSchemaIsUpToDate();
            $databases->ensureSchemaIsUpToDate();
            $config->set('database.connections.mysql.database', 'other_database');
            $databases->ensureSchemaIsUpToDate();
            ResetRefreshDatabaseState::run();
            $databases->ensureSchemaIsUpToDate();

            $this->assertSame(['my_database', 'other_database', 'other_database'], $migrations);
        } finally {
            ResetRefreshDatabaseState::run();
        }
    }

    public function testDatabaseNameDoesNotReuseCustomNameFromPreviousCall(): void
    {
        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => '1');

        $this->assertSame('custom_database_test_1', $this->testDatabase('custom_database'));
        $this->assertSame('my_database_test_1', $this->testDatabase('my_database'));
    }

    public function testDatabaseNameDoesNotDoubleAppendToken(): void
    {
        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => '1');

        $this->assertSame('my_database_test_1', $this->testDatabase('my_database_test_1'));
    }

    public function testSqliteMemoryUriIsNotManaged(): void
    {
        $callbackCalled = false;

        $this->whenNotUsingInMemoryDatabase(
            'sqlite',
            'file::memory:',
            false,
            function () use (&$callbackCalled): void {
                $callbackCalled = true;
            }
        );

        $this->assertFalse($callbackCalled);
    }

    public function testSqliteFileUriIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'SQLite URI databases cannot be automatically managed during parallel testing. '
            . 'Configure a plain filesystem path or run with --without-databases.'
        );

        $this->whenNotUsingInMemoryDatabase(
            'sqlite',
            'file:/tmp/database.sqlite?mode=rwc',
            false,
            static function (): void {
            }
        );
    }

    public function testSqliteFileUriIsIgnoredWhenDatabaseManagementIsDisabled(): void
    {
        $callbackCalled = false;

        $this->whenNotUsingInMemoryDatabase(
            'sqlite',
            'file:/tmp/database.sqlite?mode=rwc',
            true,
            function () use (&$callbackCalled): void {
                $callbackCalled = true;
            },
            [],
            false,
        );

        $this->assertFalse($callbackCalled);
    }

    public function testInheritedReadWriteDatabaseIdentityIsManaged(): void
    {
        $callbackDatabase = null;

        $this->whenNotUsingInMemoryDatabase(
            'mysql',
            'testing',
            false,
            function (string $database) use (&$callbackDatabase): void {
                $callbackDatabase = $database;
            },
            [
                'read' => ['host' => ['read-one', 'read-two']],
                'write' => [
                    ['host' => 'write-one'],
                    ['host' => 'write-two'],
                ],
            ],
        );

        $this->assertSame('testing', $callbackDatabase);
    }

    public function testInMemorySqliteWithEndpointDatabaseIsRejectedBeforeConnectionResolution(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Read/write connections with endpoint-specific databases or URLs cannot be automatically managed during parallel testing. '
            . 'Configure a single database identity or run with --without-databases.'
        );

        $this->whenNotUsingInMemoryDatabase(
            'sqlite',
            ':memory:',
            false,
            static function (): void {
            },
            ['read' => ['database' => 'persistent.sqlite']],
            false,
        );
    }

    #[DataProvider('unsupportedReadWriteConfigurations')]
    public function testEndpointSpecificDatabaseIdentityIsRejectedBeforeConnectionResolution(
        array $configuration
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Read/write connections with endpoint-specific databases or URLs cannot be automatically managed during parallel testing. '
            . 'Configure a single database identity or run with --without-databases.'
        );

        $this->whenNotUsingInMemoryDatabase(
            'mysql',
            'testing',
            false,
            static function (): void {
            },
            $configuration,
            false,
        );
    }

    public static function unsupportedReadWriteConfigurations(): iterable
    {
        yield 'associative read database' => [[
            'read' => ['database' => 'reader'],
        ]];

        yield 'associative write URL' => [[
            'write' => ['url' => 'mysql://writer:secret@write-host/writer'],
        ]];

        yield 'list read database' => [[
            'read' => [
                ['host' => 'read-one'],
                ['database' => 'reader'],
            ],
        ]];

        yield 'query-derived read database' => [[
            'url' => 'mysql://worker:secret@host/testing?read[database]=reader',
        ]];
    }

    #[DataProvider('unsupportedPostgresConnectViaDatabaseConfigurations')]
    public function testPostgresConnectViaDatabaseIsRejectedBeforeConnectionResolution(
        array $configuration
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'PostgreSQL connections using connect_via_database cannot be automatically managed during parallel testing. '
            . 'Remove connect_via_database or run with --without-databases.'
        );

        $this->whenNotUsingInMemoryDatabase(
            'pgsql',
            'testing',
            false,
            static function (): void {
            },
            $configuration,
            false,
        );
    }

    public static function unsupportedPostgresConnectViaDatabaseConfigurations(): iterable
    {
        yield 'top-level alias' => [[
            'connect_via_database' => 'testing_pool',
        ]];

        yield 'associative write alias' => [[
            'write' => ['connect_via_database' => 'testing_pool'],
        ]];

        yield 'list read alias' => [[
            'read' => [
                ['host' => 'read-one'],
                ['connect_via_database' => 'testing_pool'],
            ],
        ]];

        yield 'query-derived alias' => [[
            'url' => 'pgsql://worker:secret@host/testing?connect_via_database=testing_pool',
        ]];
    }

    public function testPostgresPortOnlyOverrideAndWithoutDatabasesRemainSupported(): void
    {
        $callbackDatabase = null;

        $this->whenNotUsingInMemoryDatabase(
            'pgsql',
            'testing',
            false,
            function (string $database) use (&$callbackDatabase): void {
                $callbackDatabase = $database;
            },
            ['connect_via_port' => 6432, 'connect_via_database' => null],
        );

        $this->assertSame('testing', $callbackDatabase);

        $called = false;

        $this->whenNotUsingInMemoryDatabase(
            'pgsql',
            'testing',
            true,
            function () use (&$called): void {
                $called = true;
            },
            ['connect_via_database' => 'testing_pool'],
            false,
        );

        $this->assertFalse($called);
    }

    protected function switchToDatabase(string $database): void
    {
        $instance = new class {
            use TestDatabases;
        };

        $method = new ReflectionMethod($instance, 'switchToDatabase');
        $method->invoke($instance, $database);
    }

    protected function testDatabase(string $database): string
    {
        $instance = new class {
            use TestDatabases;
        };

        $method = new ReflectionMethod($instance, 'testDatabase');

        return $method->invoke($instance, $database);
    }

    protected function whenNotUsingInMemoryDatabase(
        string $driver,
        string $database,
        bool $withoutDatabases,
        callable $callback,
        array $configuration = [],
        bool $expectsConnectionLookup = true,
    ): void {
        $db = Double::for(Connection::class)->strict();

        if ($expectsConnectionLookup) {
            $db->allows('getConfig')->with('database')->returns($database);

            if (! $withoutDatabases) {
                $db->allows('getConfig')->with('driver')->returns($driver);
            }
        } else {
            $db->expects('getConfig')->never();
        }

        Container::getInstance()->instance('db', $db);
        Container::getInstance()->make('config')->set(
            'database.connections.mysql',
            array_replace([
                'driver' => $driver,
                'database' => $database,
            ], $configuration),
        );
        Container::getInstance()
            ->make(ParallelTesting::class)
            ->resolveOptionsUsing(
                fn (string $option): bool => $option === 'without_databases' && $withoutDatabases
            );

        $instance = new class {
            use TestDatabases;
        };

        $method = new ReflectionMethod($instance, 'whenNotUsingInMemoryDatabase');
        $method->invoke($instance, $callback);
    }
}

class TestDatabasesTestDatabases
{
    use TestDatabases {
        ensureTestDatabaseExists as public;
    }

    public array $usedDatabases = [];

    public function __construct(
        protected string $testDatabaseName,
        protected bool $exists = true,
    ) {
    }

    protected function testDatabase(string $database): string
    {
        return $this->testDatabaseName;
    }

    protected function usingDatabase(string $database, callable $callable): void
    {
        $this->usedDatabases[] = $database;

        if ($database === $this->testDatabaseName && ! $this->exists) {
            throw new QueryException('testing', 'select 1', [], new Exception);
        }
    }
}
