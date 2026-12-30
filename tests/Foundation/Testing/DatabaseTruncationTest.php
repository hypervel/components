<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Hypervel\Config\Repository;
use Hypervel\Console\OutputStyle;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Schema\Builder;
use Hypervel\Database\Schema\PostgresBuilder;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Testing\Attributes\Seed;
use Hypervel\Foundation\Testing\Attributes\Seeder;
use Hypervel\Foundation\Testing\Concerns\InteractsWithConsole;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDO;
use RuntimeException;

use function array_filter;
use function array_map;
use function in_array;

class DatabaseTruncationTest extends TestCase
{
    use DatabaseTruncation;
    use InteractsWithConsole;
    use VerifiesDoubles;

    private ?Container $app;

    private ?array $tablesToTruncate = null;

    private ?array $exceptTables = null;

    private array $connectionsToTruncate = [null];

    private bool $runSeeder = false;

    private string|false $seederClass = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app = new Container;
        $this->app->instance('config', new Repository([
            'database' => [
                'migrations' => [
                    'table' => 'migrations',
                    'update_date_on_publish' => true,
                ],
            ],
        ]));
    }

    protected function tearDown(): void
    {
        $this->app = null;
        static::$allTables = [];
        ResetRefreshDatabaseState::run();
        $this->tablesToTruncate = null;
        $this->exceptTables = null;
        $this->connectionsToTruncate = [null];

        parent::tearDown();
    }

    /**
     * Determine whether to run the default seeder.
     */
    protected function shouldSeed(): bool
    {
        return $this->runSeeder;
    }

    /**
     * Get the seeder selected by the test.
     */
    protected function seeder(): string|false
    {
        return $this->seederClass;
    }

    public function testTruncateTables(): void
    {
        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => null, 'name' => 'foo', 'schema_qualified_name' => 'foo'],
            ['schema' => null, 'name' => 'bar', 'schema_qualified_name' => 'bar'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['foo', 'bar'], $truncatedTables);
    }

    public function testTruncateTablesWithTablesToTruncateProperty(): void
    {
        $this->tablesToTruncate = ['foo', 'bar', 'qux'];

        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => null, 'name' => 'migrations', 'schema_qualified_name' => 'migrations'],
            ['schema' => null, 'name' => 'foo', 'schema_qualified_name' => 'foo'],
            ['schema' => null, 'name' => 'bar', 'schema_qualified_name' => 'bar'],
            ['schema' => null, 'name' => 'baz', 'schema_qualified_name' => 'baz'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['foo', 'bar'], $truncatedTables);
    }

    public function testTruncateTablesWithExceptTablesProperty(): void
    {
        $this->exceptTables = ['baz', 'qux'];

        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => null, 'name' => 'migrations', 'schema_qualified_name' => 'migrations'],
            ['schema' => null, 'name' => 'foo', 'schema_qualified_name' => 'foo'],
            ['schema' => null, 'name' => 'bar', 'schema_qualified_name' => 'bar'],
            ['schema' => null, 'name' => 'baz', 'schema_qualified_name' => 'baz'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['foo', 'bar'], $truncatedTables);
    }

    public function testTruncateTablesLeavesPartitionsToTheirPartitionedTable(): void
    {
        $this->exceptTables = ['baz'];

        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'bar', 'schema_qualified_name' => 'public.bar'],
            ['schema' => 'public', 'name' => 'baz', 'schema_qualified_name' => 'public.baz'],
            ['schema' => 'public', 'name' => 'baz_1', 'schema_qualified_name' => 'public.baz_1', 'partition_of' => 'public.baz'],
            ['schema' => 'public', 'name' => 'foo', 'schema_qualified_name' => 'public.foo'],
            ['schema' => 'public', 'name' => 'foo_1', 'schema_qualified_name' => 'public.foo_1', 'partition_of' => 'public.foo'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['public.bar', 'public.foo'], $truncatedTables);
    }

    public function testTruncateTablesWithSchema(): void
    {
        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'migrations', 'schema_qualified_name' => 'public.migrations'],
            ['schema' => 'public', 'name' => 'foo', 'schema_qualified_name' => 'public.foo'],
            ['schema' => 'public', 'name' => 'bar', 'schema_qualified_name' => 'public.bar'],
            ['schema' => 'private', 'name' => 'migrations', 'schema_qualified_name' => 'private.migrations'],
            ['schema' => 'private', 'name' => 'foo', 'schema_qualified_name' => 'private.foo'],
            ['schema' => 'private', 'name' => 'baz', 'schema_qualified_name' => 'private.baz'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['public.foo', 'public.bar', 'private.foo', 'private.baz'], $truncatedTables);
    }

    public function testTruncateTablesWithSchemaTablesToTruncateProperty(): void
    {
        $this->tablesToTruncate = ['foo', 'public.bar'];

        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'migrations', 'schema_qualified_name' => 'public.migrations'],
            ['schema' => 'public', 'name' => 'foo', 'schema_qualified_name' => 'public.foo'],
            ['schema' => 'public', 'name' => 'bar', 'schema_qualified_name' => 'public.bar'],
            ['schema' => 'public', 'name' => 'baz', 'schema_qualified_name' => 'public.baz'],
            ['schema' => 'private', 'name' => 'migrations', 'schema_qualified_name' => 'private.migrations'],
            ['schema' => 'private', 'name' => 'foo', 'schema_qualified_name' => 'private.foo'],
            ['schema' => 'private', 'name' => 'bar', 'schema_qualified_name' => 'private.bar'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['public.foo', 'public.bar', 'private.foo'], $truncatedTables);
    }

    public function testTruncateTablesWithSchemaAndExceptTablesProperty(): void
    {
        $this->exceptTables = ['foo', 'public.bar'];

        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'migrations', 'schema_qualified_name' => 'public.migrations'],
            ['schema' => 'public', 'name' => 'foo', 'schema_qualified_name' => 'public.foo'],
            ['schema' => 'public', 'name' => 'bar', 'schema_qualified_name' => 'public.bar'],
            ['schema' => 'public', 'name' => 'baz', 'schema_qualified_name' => 'public.baz'],
            ['schema' => 'private', 'name' => 'migrations', 'schema_qualified_name' => 'private.migrations'],
            ['schema' => 'private', 'name' => 'foo', 'schema_qualified_name' => 'private.foo'],
            ['schema' => 'private', 'name' => 'bar', 'schema_qualified_name' => 'private.bar'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['public.baz', 'private.bar'], $truncatedTables);
    }

    public function testTruncateTablesWithSchemaNamedZeroAndExceptTablesProperty(): void
    {
        $this->exceptTables = ['0.bar'];

        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'migrations', 'schema_qualified_name' => 'public.migrations'],
            ['schema' => 'public', 'name' => 'bar', 'schema_qualified_name' => 'public.bar'],
            ['schema' => '0', 'name' => 'bar', 'schema_qualified_name' => '0.bar'],
            ['schema' => '0', 'name' => 'baz', 'schema_qualified_name' => '0.baz'],
        ]);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertSame(['public.bar', '0.baz'], $truncatedTables);
    }

    public function testTruncateTablesWithAnEmptySearchPathTruncatesNothing(): void
    {
        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'foo', 'schema_qualified_name' => 'public.foo'],
            ['schema' => 'private', 'name' => 'bar', 'schema_qualified_name' => 'private.bar'],
        ], schemas: []);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertSame([], $truncatedTables);
    }

    public function testTruncateTablesWithConnectionPrefix(): void
    {
        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'my_migrations', 'schema_qualified_name' => 'public.my_migrations'],
            ['schema' => 'public', 'name' => 'my_foo', 'schema_qualified_name' => 'public.my_foo'],
            ['schema' => 'public', 'name' => 'my_baz', 'schema_qualified_name' => 'public.my_baz'],
            ['schema' => 'private', 'name' => 'my_migrations', 'schema_qualified_name' => 'private.my_migrations'],
            ['schema' => 'private', 'name' => 'my_foo', 'schema_qualified_name' => 'private.my_foo'],
        ], 'my_');

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['public.my_foo', 'public.my_baz', 'private.my_foo'], $truncatedTables);
    }

    public function testTruncateTablesOnPgsqlWithSearchPath(): void
    {
        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'migrations', 'schema_qualified_name' => 'public.migrations'],
            ['schema' => 'public', 'name' => 'foo', 'schema_qualified_name' => 'public.foo'],
            ['schema' => 'public', 'name' => 'bar', 'schema_qualified_name' => 'public.bar'],
            ['schema' => 'my_schema', 'name' => 'foo', 'schema_qualified_name' => 'my_schema.foo'],
            ['schema' => 'my_schema', 'name' => 'baz', 'schema_qualified_name' => 'my_schema.baz'],
            ['schema' => 'private', 'name' => 'migrations', 'schema_qualified_name' => 'private.migrations'],
            ['schema' => 'private', 'name' => 'foo', 'schema_qualified_name' => 'private.foo'],
            ['schema' => 'private', 'name' => 'baz', 'schema_qualified_name' => 'private.baz'],
        ], '', PostgresBuilder::class, ['my_schema', 'public']);

        $this->truncateTablesForConnection($connection, 'test');

        $this->assertEquals(['public.foo', 'public.bar', 'my_schema.foo', 'my_schema.baz'], $truncatedTables);
    }

    // Database/DatabaseSchemaBuilderTest covers testTruncateTablesInChunks where the row checks run.

    public function testTruncationRestoresTheDispatcherWhenItFails(): void
    {
        $failure = new RuntimeException('Truncation failed.');
        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => 'public', 'name' => 'foo', 'schema_qualified_name' => 'public.foo'],
        ], failure: $failure);

        try {
            $this->truncateTablesForConnection($connection, 'test');
            $this->fail('Expected the truncation failure to be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(['public.foo'], $truncatedTables);
    }

    public function testRestoreSkipsDatabaseResolutionWhenNoInMemoryConnectionIsCached(): void
    {
        $this->restoreInMemoryDatabases();

        $this->assertFalse($this->app->resolved('db'));
    }

    public function testCachesAndRestoresConfiguredInMemoryConnections(): void
    {
        $defaultPdo = Double::for(PDO::class)->strict();
        $namedPdo = Double::for(PDO::class)->strict();
        $sourceDefault = Double::for(PdoConnection::class)->strict();
        $sourceNamed = Double::for(PdoConnection::class)->strict();
        $sourceDefault->expects('getPdo')->returns($defaultPdo);
        $sourceNamed->expects('getPdo')->returns($namedPdo);

        $sourceDatabase = Double::for(DatabaseManager::class)->strict();
        $sourceDatabase->expects('connection')->with(null)->returns($sourceDefault);
        $sourceDatabase->expects('connection')->with('named')->returns($sourceNamed);
        $sourceDatabase->expects('connection')->never()->with('file');

        $this->app->instance('config', new Repository([
            'database' => [
                'default' => 'default',
                'connections' => [
                    'default' => ['driver' => 'sqlite', 'database' => ':memory:'],
                    'named' => ['driver' => 'sqlite', 'database' => 'file::memory:?cache=shared'],
                    'file' => ['driver' => 'sqlite', 'database' => '/tmp/database.sqlite'],
                ],
            ],
        ]));
        $this->app->instance('db', $sourceDatabase);
        $this->connectionsToTruncate = [null, 'named', 'file'];

        $this->cacheInMemoryDatabases();

        $dispatcher = Double::for(DispatcherContract::class)->strict();
        $restoredDefault = Double::for(PdoConnection::class)->strict();
        $restoredNamed = Double::for(PdoConnection::class)->strict();
        $restoredDefault->expects('setPdo')->with(Argument::same($defaultPdo))->returns($restoredDefault);
        $restoredDefault->expects('setEventDispatcher')->with(Argument::same($dispatcher))->returns($restoredDefault);
        $restoredNamed->expects('setPdo')->with(Argument::same($namedPdo))->returns($restoredNamed);
        $restoredNamed->expects('setEventDispatcher')->with(Argument::same($dispatcher))->returns($restoredNamed);

        $restoredDatabase = Double::for(DatabaseManager::class)->strict();
        $restoredDatabase->expects('connection')->with(null)->returns($restoredDefault);
        $restoredDatabase->expects('connection')->with('named')->returns($restoredNamed);
        $restoredDatabase->expects('connection')->never()->with('file');

        $this->app->instance('db', $restoredDatabase);
        $this->app->instance(DispatcherContract::class, $dispatcher);

        $this->restoreInMemoryDatabases();

        $this->connectionsToTruncate = ['named', 'file'];

        $this->assertTrue($this->usingInMemoryDatabasesForTruncation());

        $this->connectionsToTruncate = ['missing'];

        $this->assertFalse($this->usingInMemoryDatabasesForTruncation());
        $this->assertSame([
            'default' => $defaultPdo,
            'named' => $namedPdo,
        ], RefreshDatabaseState::$inMemoryConnections);
    }

    public function testCachingInMemoryConnectionRequiresPdoConnection(): void
    {
        $this->app->instance('config', new Repository([
            'database' => [
                'default' => 'default',
                'connections' => [
                    'default' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
        ]));

        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with(null)->returns(Double::for(Connection::class)->strict());
        $this->app->instance('db', $database);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('In-memory SQLite database testing requires a PDO-backed connection.');

        $this->cacheInMemoryDatabases();
    }

    public function testRestoringInMemoryConnectionRequiresPdoConnection(): void
    {
        $this->app->instance('config', new Repository([
            'database' => [
                'default' => 'default',
                'connections' => [
                    'default' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
        ]));
        RefreshDatabaseState::$inMemoryConnections = ['default' => Double::for(PDO::class)->strict()];

        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with(null)->returns(Double::for(Connection::class)->strict());
        $this->app->instance('db', $database);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('In-memory SQLite database testing requires a PDO-backed connection.');

        $this->restoreInMemoryDatabases();
    }

    public function testDatabaseMigrationsCannotBeCombinedWithDatabaseTruncation(): void
    {
        $testCase = new class {
            use DatabaseMigrations;
            use DatabaseTruncation;

            public function truncate(): void
            {
                $this->truncateDatabaseTables();
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('DatabaseTruncation cannot be combined with DatabaseMigrations.');

        $testCase->truncate();
    }

    public function testLazilyRefreshDatabaseCannotBeCombinedWithDatabaseTruncation(): void
    {
        $testCase = new class {
            use DatabaseTruncation;
            use LazilyRefreshDatabase;

            public function truncate(): void
            {
                $this->truncateDatabaseTables();
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('DatabaseTruncation cannot be combined with LazilyRefreshDatabase.');

        $testCase->truncate();
    }

    public function testAutomaticSeedingCannotCombineRefreshDatabaseWithDatabaseTruncation(): void
    {
        $testCase = new #[Seed] class {
            use DatabaseTruncation;
            use RefreshDatabase;

            public function truncate(): void
            {
                $this->truncateDatabaseTables();
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            'Automatic database seeding is not supported when DatabaseTruncation is combined with RefreshDatabase or DatabaseTransactions.'
        );

        $testCase->truncate();
    }

    public function testAutomaticSeederCannotCombineDatabaseTransactionsWithDatabaseTruncation(): void
    {
        $testCase = new #[Seeder('DatabaseSeeder')] class {
            use DatabaseTransactions;
            use DatabaseTruncation;

            public function truncate(): void
            {
                $this->truncateDatabaseTables();
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            'Automatic database seeding is not supported when DatabaseTruncation is combined with RefreshDatabase or DatabaseTransactions.'
        );

        $testCase->truncate();
    }

    public function testMigratesWhenRetainedStateHasNoSelectedInMemoryPdo(): void
    {
        $pdo = Double::for(PDO::class)->strict();
        $connection = Double::for(PdoConnection::class)->strict();
        $connection->expects('getPdo')->returns($pdo);
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with(null)->returns($connection);
        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('call')->with('migrate:fresh', [
            '--drop-views' => false,
            '--drop-types' => false,
            '--seed' => false,
        ], Argument::type(OutputStyle::class))->returns(0);
        $kernel->expects('setArtisan')->with(null);
        $this->app->instance(KernelContract::class, $kernel);
        $this->app->instance('db', $database);
        $this->app->instance('config', new Repository([
            'database' => [
                'default' => 'testing',
                'connections' => ['testing' => ['driver' => 'sqlite', 'database' => ':memory:']],
            ],
        ]));
        RefreshDatabaseState::$migrated = true;
        RefreshDatabaseState::$inMemoryConnections = [];

        $this->truncateDatabaseTables();

        $this->assertTrue(RefreshDatabaseState::$migrated);
        $this->assertSame(['testing' => $pdo], RefreshDatabaseState::$inMemoryConnections);
    }

    public function testAdoptsAMissingInMemoryPdoBeforeTheTruncationHook(): void
    {
        $pdo = Double::for(PDO::class)->strict();
        $connection = Double::for(PdoConnection::class)->strict();
        $connection->expects('getPdo')->returns($pdo);

        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with(null)->returns($connection);

        $app = new Container;
        $app->instance('config', new Repository([
            'database' => [
                'default' => 'default',
                'connections' => [
                    'default' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
        ]));
        $app->instance('db', $database);

        RefreshDatabaseState::$migrated = true;
        RefreshDatabaseState::$inMemoryConnections = [];

        $testCase = new class($app) {
            use DatabaseTruncation;
            use RefreshDatabase;

            public bool $cacheAvailableBeforeHook = false;

            public function __construct(public Container $app)
            {
            }

            public function truncate(): void
            {
                $this->truncateDatabaseTables();
            }

            protected function beforeTruncatingDatabase(): void
            {
                $this->cacheAvailableBeforeHook = isset(
                    RefreshDatabaseState::$inMemoryConnections['default']
                );
            }

            protected function truncateTablesForAllConnections(): void
            {
            }
        };

        $testCase->truncate();

        $this->assertTrue($testCase->cacheAvailableBeforeHook);
        $this->assertSame(['default' => $pdo], RefreshDatabaseState::$inMemoryConnections);
    }

    public function testTruncationMigratesOnceAndRunsSelectedSeeders(): void
    {
        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('call')
            ->with('migrate:fresh', [
                '--drop-views' => false,
                '--drop-types' => false,
                '--seed' => false,
            ], Argument::type(OutputStyle::class))
            ->returns(0);
        $kernel->expects('setArtisan')->with(null);
        $kernel->expects('call')
            ->with('db:seed', [], Argument::type(OutputStyle::class))
            ->returns(0);
        $kernel->expects('call')
            ->with('db:seed', ['--class' => 'CustomSeeder'], Argument::type(OutputStyle::class))
            ->returns(0);

        $schema = Double::for(Builder::class)->strict();
        $schema->expects('withoutForeignKeyConstraints')->times(2);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getSchemaBuilder')->times(2)->returns($schema);
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->times(2)->with(null)->returns($connection);

        $this->app->instance(KernelContract::class, $kernel);
        $this->app->instance('db', $database);
        $this->app->instance('config', new Repository([
            'database' => [
                'default' => 'testing',
                'migrations' => ['table' => 'migrations'],
                // Empty database name skips in-memory PDO caching and parallel DB setup under TEST_TOKEN.
                'connections' => ['testing' => ['driver' => 'sqlite', 'database' => '']],
            ],
        ]));
        RefreshDatabaseState::$migrated = false;

        $this->truncateDatabaseTables();

        $this->runSeeder = true;
        $this->truncateDatabaseTables();

        $this->runSeeder = false;
        $this->seederClass = 'CustomSeeder';
        $this->truncateDatabaseTables();
    }

    public function testTruncateTablesForAllConnectionsResolvesDefaultConnectionName(): void
    {
        $this->app->instance('config', new Repository([
            'database' => [
                'default' => 'testing',
                'migrations' => ['table' => 'migrations'],
            ],
        ]));
        $this->exceptTables = ['testing' => ['baz']];

        $connection = $this->arrangeConnection($truncatedTables, [
            ['schema' => null, 'name' => 'migrations', 'schema_qualified_name' => 'migrations'],
            ['schema' => null, 'name' => 'foo', 'schema_qualified_name' => 'foo'],
            ['schema' => null, 'name' => 'bar', 'schema_qualified_name' => 'bar'],
            ['schema' => null, 'name' => 'baz', 'schema_qualified_name' => 'baz'],
        ], withoutForeignKeyConstraints: true);

        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with(null)->returns($connection);
        $this->app->instance('db', $database);

        $this->truncateTablesForAllConnections();

        $this->assertSame(['foo', 'bar'], $truncatedTables);
        $this->assertArrayHasKey('testing', static::$allTables);
    }

    /**
     * Arrange a connection that records truncated tables.
     *
     * A null schema listing selects every table, as on drivers without schemas. An empty
     * listing is an empty PostgreSQL search path, which selects no tables.
     *
     * @param null|class-string<Builder> $builder
     */
    private function arrangeConnection(
        ?array &$actual,
        array $allTables,
        string $prefix = '',
        ?string $builder = null,
        ?array $schemas = null,
        ?RuntimeException $failure = null,
        bool $withoutForeignKeyConstraints = false
    ): Connection {
        $actual = [];
        $allTables = array_map(fn (array $table): array => $table + ['partition_of' => null], $allTables);

        $schema = Double::for($builder ?? Builder::class)->passthru();

        if ($withoutForeignKeyConstraints) {
            $schema->expects('withoutForeignKeyConstraints')->resolves(
                static fn (callable $callback): mixed => $callback()
            );
        }

        if ($schemas === []) {
            $schema->expects('getTables')->never();
        } else {
            $schema->expects('getTables')->with($schemas)->returns(
                $schemas === null
                    ? $allTables
                    : array_filter($allTables, fn (array $table): bool => in_array($table['schema'], $schemas, true))
            );
        }

        $schema->expects('getCurrentSchemaListing')->returns($schemas);
        $withoutPrefix = false;
        $schema->expects('truncateTables')->resolves(
            function (array $tables) use (&$actual, &$withoutPrefix, $failure): void {
                $this->assertTrue($withoutPrefix);
                $actual = $tables;

                if ($failure !== null) {
                    throw $failure;
                }
            }
        );

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns($prefix);
        $dispatcher = new Dispatcher;
        $connection->expects('getEventDispatcher')->returns($dispatcher);
        $connection->expects('unsetEventDispatcher');
        $connection->expects('setEventDispatcher')->with(Argument::same($dispatcher));
        $connection->allows('getSchemaBuilder')->returns($schema);
        $connection->expects('withoutTablePrefix')->resolves(
            function (callable $callback) use ($connection, &$withoutPrefix): void {
                $withoutPrefix = true;

                try {
                    $callback($connection);
                } finally {
                    $withoutPrefix = false;
                }
            }
        );

        return $connection;
    }
}
