<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\ConnectionResolverInterface as Resolver;
use Hypervel\Database\Migrations\MigrationRepositoryInterface;
use Hypervel\Database\Migrations\MigrationTarget;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Database\PdoConnection;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use UnitEnum;

use function Hypervel\Support\enum_value;

class DatabaseMigratorTest extends TestCase
{
    use VerifiesDoubles;

    private MigrationTarget $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bindConfig([]);
    }

    public function testRedirectPreservesTheWriterAcrossTheMigrationAndRepository(): void
    {
        $this->bindConfig([
            'pgsql' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql-direct'],
            'pgsql-direct' => ['driver' => 'pgsql'],
        ]);
        $resolver = new DatabaseMigratorTestResolver;
        $resolver->connections['pgsql-direct::write'] = $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $repository = new DatabaseMigratorTestRepository;
        $migrator = $this->migrator($resolver, $repository);

        $migrator->usingConnection('pgsql::write', function () use ($migrator, $repository, $connection): void {
            $this->assertSame('pgsql-direct::write', $repository->source);
            $this->assertSame('pgsql-direct::write', CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY));
            $this->assertSame($connection, $migrator->resolveConnection(null));
            $this->assertSame($connection, $migrator->resolveConnection('pgsql-direct::write'));
        });
    }

    public function testResolveConnectionPassesThroughWhenDirectConnectionIsNotConfigured(): void
    {
        $this->bindConfig(['sqlite' => ['driver' => 'sqlite']]);
        $resolver = new DatabaseMigratorTestResolver;
        $resolver->connections['sqlite'] = $connection = new PdoConnection(new PDO('sqlite::memory:'));

        $this->assertSame($connection, $this->migrator($resolver)->resolveConnection('sqlite'));
    }

    public function testCustomConnectionResolverCallbackKeepsPriority(): void
    {
        $resolver = new DatabaseMigratorTestResolver;
        $connection = new PdoConnection(new PDO('sqlite::memory:'));

        Migrator::resolveConnectionsUsing(function (Resolver $resolver, ?string $name) use ($connection): Connection {
            $this->assertSame('pgsql', $name);

            return $connection;
        });

        $this->assertSame($connection, $this->migrator($resolver)->resolveConnection('pgsql'));
    }

    public function testSetConnectionNullPreservesDefaultConnectionBehaviorWithoutDirectConnection(): void
    {
        $this->bindConfig(['sqlite' => ['driver' => 'sqlite']], 'sqlite');
        $resolver = new DatabaseMigratorTestResolver;
        $repository = new DatabaseMigratorTestRepository;

        $migrator = $this->migrator($resolver, $repository);
        $migrator->setConnection(null);

        $this->assertSame('sqlite', $migrator->getConnection());
        $this->assertSame('sqlite', $repository->source);
        $this->assertSame('sqlite', CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY));
        // Only the coroutine default changes; the worker-shared resolver default is left alone.
        $this->assertSame('pgsql', $resolver->getDefaultConnection());
    }

    public function testRunMethodPreservesWriteConnectionName(): void
    {
        CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, 'pgsql');
        $resolver = Double::for(Resolver::class)->strict();
        $migrator = $this->migrator($resolver);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getNameWithReadWriteType')->returns('pgsql::write');

        $migration = new class($this) {
            /**
             * Create a migration that checks its active connection name.
             */
            public function __construct(private TestCase $test)
            {
            }

            /**
             * Check the connection selected for the migration.
             */
            public function up(): void
            {
                $this->test->assertSame('pgsql::write', CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY));
            }
        };

        $migrator->runMethodPublic($connection, $migration, 'up');

        $this->assertSame('pgsql', CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY));
    }

    public function testFlushStateRestoresStaticState(): void
    {
        $reflection = new ReflectionClass(Migrator::class);
        $reflection->setStaticPropertyValue('connectionResolverCallback', static fn () => null);
        $reflection->setStaticPropertyValue('requiredPathCache', ['migration.php' => null]);
        $reflection->setStaticPropertyValue('withoutMigrations', ['2024_01_01_000000_create_users_table']);

        Migrator::flushState();

        $this->assertNull($reflection->getStaticPropertyValue('connectionResolverCallback'));
        $this->assertSame([], $reflection->getStaticPropertyValue('requiredPathCache'));
        $this->assertSame([], $reflection->getStaticPropertyValue('withoutMigrations'));
    }

    public function testResolveMigrationConnectionNameRejectsMissingEffectiveDefault(): void
    {
        $this->bindConfig([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Migration connection name cannot be empty.');

        $this->target->resolve(null);
    }

    public function testResolveMigrationConnectionNameReturnsOriginalWhenNoMigrationsConnectionConfigured(): void
    {
        $this->bindConfig([
            'pgsql' => ['driver' => 'pgsql'],
        ]);

        $this->assertSame('pgsql', $this->target->resolve('pgsql'));
    }

    public function testResolveMigrationConnectionNameReturnsMigrationsConnectionWhenConfigured(): void
    {
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
            'pgsql' => ['driver' => 'pgsql'],
        ]);

        $this->assertSame('pgsql', $this->target->resolve('pgsql-pooled'));
        $this->assertSame('pgsql', $this->target->resolve('pgsql'));
    }

    public function testResolveMigrationConnectionNameAllowsATerminalSelfReference(): void
    {
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
            'pgsql' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
        ]);

        $this->assertSame('pgsql', $this->target->resolve('pgsql-pooled'));
        $this->assertSame('pgsql', $this->target->resolve('pgsql'));
    }

    public function testResolveMigrationConnectionNameIsDriverAgnostic(): void
    {
        $this->bindConfig([
            'mysql-pooled' => ['driver' => 'mysql', 'migrations_connection' => 'mysql'],
            'mysql' => ['driver' => 'mysql'],
        ]);

        $this->assertSame('mysql', $this->target->resolve('mysql-pooled'));
    }

    public function testMigrationTargetReadsLiteralNamesWithoutGlobalConfig(): void
    {
        $this->bindConfig([
            'reporting.primary' => ['migrations_connection' => 'direct'],
            'reporting' => ['primary' => ['migrations_connection' => 'wrong']],
        ]);
        Container::setInstance(null);

        $this->assertSame('direct', $this->target->resolve('reporting.primary'));
    }

    public function testResolveMigrationConnectionNameReturnsOriginalWhenTargetConnectionUnknown(): void
    {
        // If the named connection doesn't exist in config, we pass through;
        // the resolver (not our helper) surfaces the "not configured" error.
        $this->bindConfig([]);

        $this->assertSame('ghost', $this->target->resolve('ghost'));
    }

    public function testResolveMigrationConnectionNameNullPrefersContextOverConfigDefault(): void
    {
        // Regression for the "effective default" fix. Scenario:
        //   DB::usingConnection('tenant-pooled', fn () => Artisan::call('migrate'))
        // Context holds 'tenant-pooled' via the outer scope. config.default is
        // something unrelated ('pgsql'). The Migrator helper must route via
        // the Context value — otherwise programmatic migrations inside a
        // scoped override silently hit the configured default instead.
        $this->bindConfig(
            connections: [
                'pgsql' => ['driver' => 'pgsql'],
                'tenant-pooled' => [
                    'driver' => 'pgsql',
                    'migrations_connection' => 'tenant-direct',
                ],
                'tenant-direct' => ['driver' => 'pgsql'],
            ],
            default: 'pgsql',
        );

        CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, 'tenant-pooled');

        $this->assertSame(
            'tenant-direct',
            $this->target->resolve(null),
            'Null input must resolve via the Context override, not the configured default',
        );
    }

    public function testResolveMigrationConnectionNameNullReturnsContextValueWhenNoMigrationsConnection(): void
    {
        // Edge case: Context override is set, but that connection has no
        // migrations_connection key. Helper returns the Context value unchanged
        // — no unexpected swap.
        $this->bindConfig(
            connections: [
                'plain-conn' => ['driver' => 'pgsql'],
            ],
            default: null,
        );

        CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, 'plain-conn');

        $this->assertSame(
            'plain-conn',
            $this->target->resolve(null),
        );
    }

    public function testResolveMigrationConnectionNameNullFallsBackToConfigWhenNoContext(): void
    {
        // Regression guard: the config-default fallback path still works when
        // no Context override is present. This is the CLI migration path
        // (fresh coroutine, no outer scope).
        $this->bindConfig(
            connections: [
                'tenant-pooled' => [
                    'driver' => 'pgsql',
                    'migrations_connection' => 'tenant-direct',
                ],
                'tenant-direct' => ['driver' => 'pgsql'],
            ],
            default: 'tenant-pooled',
        );

        // Context is not set.
        $this->assertSame(
            'tenant-direct',
            $this->target->resolve(null),
        );
    }

    public function testResolveMigrationConnectionNameRejectsAnEmptySource(): void
    {
        $this->bindConfig([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Migration connection name cannot be empty.');

        $this->target->resolve('');
    }

    #[TestWith(['reporting::read', null])]
    #[TestWith(['reporting', 'direct::read'])]
    #[TestWith([null, null])]
    public function testMigrationCannotUseAReadAlias(?string $source, ?string $target): void
    {
        $this->bindConfig(['reporting' => ['migrations_connection' => $target]], 'primary');
        CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, 'reporting::read');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('::read] cannot be used here');
        $this->target->resolve($source);
    }

    public function testResolveMigrationConnectionNameRejectsAnEmptyTarget(): void
    {
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => ''],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'The migrations_connection value for database connection [pgsql-pooled] cannot be empty.'
        );

        $this->target->resolve('pgsql-pooled');
    }

    public function testResolveMigrationConnectionNameRejectsANonStringTarget(): void
    {
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => ['pgsql']],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Configuration value for key [database.connections.pgsql-pooled.migrations_connection] must be a string, array given.'
        );

        $this->target->resolve('pgsql-pooled');
    }

    #[DataProvider('nonTerminalMigrationConnectionRoutes')]
    public function testResolveMigrationConnectionNameRejectsANonTerminalRoute(
        array $connections,
        string $message,
    ): void {
        $this->bindConfig($connections);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        $this->target->resolve('first');
    }

    /**
     * Get non-terminal migration connection routes.
     */
    public static function nonTerminalMigrationConnectionRoutes(): array
    {
        return [
            'chain' => [
                [
                    'first' => ['driver' => 'pgsql', 'migrations_connection' => 'second'],
                    'second' => ['driver' => 'pgsql', 'migrations_connection' => 'third'],
                    'third' => ['driver' => 'pgsql'],
                ],
                'Database connection [first] routes migrations to [second], but [second] routes migrations to [third]. Migration connections must resolve directly to a terminal connection.',
            ],
            'cycle' => [
                [
                    'first' => ['driver' => 'pgsql', 'migrations_connection' => 'second'],
                    'second' => ['driver' => 'pgsql', 'migrations_connection' => 'first'],
                ],
                'Database connection [first] routes migrations to [second], but [second] routes migrations to [first]. Migration connections must resolve directly to a terminal connection.',
            ],
        ];
    }

    public function testSetConnectionWritesContextRepositorySourceAndStoredName(): void
    {
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
            'pgsql' => ['driver' => 'pgsql'],
        ]);

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();

        $repository->expects('setSource')->with('pgsql');

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);
        $migrator->setConnection('pgsql-pooled');

        $this->assertSame('pgsql', $migrator->getConnection());
        $this->assertSame(
            'pgsql',
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            'setConnection should write the swapped name to coroutine Context',
        );
    }

    public function testSetConnectionRejectsNullWithoutAnEffectiveDefault(): void
    {
        $this->bindConfig([]);

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $repository->expects('setSource')->never();

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Migration connection name cannot be empty.');

        $migrator->setConnection(null);
    }

    public function testSetConnectionDoesNotSwapWhenNoMigrationsConnectionKey(): void
    {
        $this->bindConfig([
            'pgsql' => ['driver' => 'pgsql'],
        ]);

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();

        $repository->expects('setSource')->with('pgsql');

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);
        $migrator->setConnection('pgsql');

        $this->assertSame('pgsql', $migrator->getConnection());
        $this->assertSame(
            'pgsql',
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
        );
    }

    public function testResolveConnectionUsesStoredConnectionOnlyWhenArgumentIsNull(): void
    {
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
            'pgsql' => ['driver' => 'pgsql'],
        ]);

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $resolvedConnection = Double::for(Connection::class)->strict();

        $repository->expects('setSource')->with('pgsql');
        $resolver->expects('connection')->with('pgsql')->returns($resolvedConnection);

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);
        $migrator->setConnection('pgsql-pooled');

        $this->assertSame($resolvedConnection, $migrator->resolveConnection(null));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Migration connection name cannot be empty.');
        $migrator->resolveConnection('');
    }

    public function testResolveConnectionPreservesExplicitZeroConnection(): void
    {
        $this->bindConfig(
            connections: [
                '0' => ['driver' => 'pgsql'],
                'pgsql' => ['driver' => 'pgsql'],
            ],
            default: 'pgsql',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $resolvedConnection = Double::for(Connection::class)->strict();

        $resolver->expects('connection')->with('0')->returns($resolvedConnection);

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $this->assertSame($resolvedConnection, $migrator->resolveConnection('0'));
    }

    public function testResolveConnectionSwapsPerMigrationConnectionOverride(): void
    {
        // A migration file can return a specific connection name from its
        // getConnection(). If that connection has migrations_connection set,
        // the override should still route through the sibling.
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
            'pgsql' => ['driver' => 'pgsql'],
        ]);

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $resolvedConnection = Double::for(Connection::class)->strict();

        $resolver->expects('connection')->with('pgsql')->returns($resolvedConnection);

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $this->assertSame($resolvedConnection, $migrator->resolveConnection('pgsql-pooled'));
    }

    public function testResolveConnectionPassesSwappedNameToCustomCallback(): void
    {
        $this->bindConfig([
            'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
            'pgsql' => ['driver' => 'pgsql'],
        ]);

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $resolvedConnection = Double::for(Connection::class)->strict();

        $capturedName = null;
        Migrator::resolveConnectionsUsing(function (Resolver $r, ?string $name) use (&$capturedName, $resolvedConnection) {
            $capturedName = $name;
            return $resolvedConnection;
        });

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);
        $result = $migrator->resolveConnection('pgsql-pooled');

        $this->assertSame('pgsql', $capturedName, 'Custom callback should receive the swapped connection name');
        $this->assertSame($resolvedConnection, $result);
    }

    public function testSetConnectionWithNullAndPooledDefaultRoutesToDirect(): void
    {
        // Regression: null name must resolve via database.default. When the
        // app default is pooled, setConnection(null) should end up at the
        // direct sibling, not leave migrations running against the pooler.
        $this->bindConfig(
            connections: [
                'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
                'pgsql' => ['driver' => 'pgsql'],
            ],
            default: 'pgsql-pooled',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $repository->expects('setSource')->with('pgsql');

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);
        $migrator->setConnection(null);

        $this->assertSame('pgsql', $migrator->getConnection());
        $this->assertSame(
            'pgsql',
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
        );
    }

    public function testResolveConnectionWithNullAndPooledDefaultRoutesToDirect(): void
    {
        // Regression: fresh Migrator (no setConnection called) handling a
        // per-migration override of null (or missing getConnection()). The
        // helper's null fallback via database.default should still route
        // to the direct sibling.
        $this->bindConfig(
            connections: [
                'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
                'pgsql' => ['driver' => 'pgsql'],
            ],
            default: 'pgsql-pooled',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $resolvedConnection = Double::for(Connection::class)->strict();

        $resolver->expects('connection')->with('pgsql')->returns($resolvedConnection);

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $this->assertSame($resolvedConnection, $migrator->resolveConnection(null));
    }

    public function testUsingConnectionRestoresDistinctStoredAndContextState(): void
    {
        $this->bindConfig(
            connections: [
                'stored' => ['driver' => 'pgsql'],
                'context-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'context-direct'],
                'context-direct' => ['driver' => 'pgsql'],
                'inner-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'inner-direct'],
                'inner-direct' => ['driver' => 'pgsql'],
            ],
            default: 'stored',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $repository->expects('setSource')->times(2)->with('stored');
        $repository->expects('setSource')->with('inner-direct');

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);
        $migrator->setConnection('stored');
        CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, 'context-pooled');

        $innerStored = null;
        $innerContext = null;
        $migrator->usingConnection('inner-pooled', function () use ($migrator, &$innerStored, &$innerContext): void {
            $innerStored = $migrator->getConnection();
            $innerContext = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
        });

        $this->assertSame('inner-direct', $innerStored);
        $this->assertSame('inner-direct', $innerContext);
        $this->assertSame('stored', $migrator->getConnection());
        $this->assertSame(
            'context-pooled',
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
        );
    }

    public function testUsingConnectionRestoresDistinctStoredAndContextStateAfterAnException(): void
    {
        $this->bindConfig(
            connections: [
                'stored' => ['driver' => 'pgsql'],
                'context-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'context-direct'],
                'context-direct' => ['driver' => 'pgsql'],
                'inner-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'inner-direct'],
                'inner-direct' => ['driver' => 'pgsql'],
            ],
            default: 'stored',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $repository->expects('setSource')->times(2)->with('stored');
        $repository->expects('setSource')->with('inner-direct');

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);
        $migrator->setConnection('stored');
        CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, 'context-pooled');
        $failure = new RuntimeException('migration callback failed');

        try {
            $migrator->usingConnection('inner-pooled', static fn (): never => throw $failure);
            $this->fail('Expected the migration callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame('stored', $migrator->getConnection());
        $this->assertSame(
            'context-pooled',
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
        );
    }

    public function testUsingConnectionWithNullAndPooledDefaultRoutesAndRestores(): void
    {
        // Combined regression for issues 1 and 2: null input must route via
        // database.default, AND the restoration must bring back the exact
        // prior Context value (here: null/cleared).
        $this->bindConfig(
            connections: [
                'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
                'pgsql' => ['driver' => 'pgsql'],
            ],
            default: 'pgsql-pooled',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();

        $repository->expects('setSource')->with('pgsql');
        $repository->expects('setSource')->with(null);

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $innerStored = null;
        $innerContext = null;
        $migrator->usingConnection(null, function () use (&$innerStored, &$innerContext, $migrator) {
            $innerStored = $migrator->getConnection();
            $innerContext = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
        });

        $this->assertSame('pgsql', $innerStored);
        $this->assertSame('pgsql', $innerContext);
        $this->assertNull(
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            'Context must be cleared after usingConnection if there was no prior override',
        );
        $this->assertNull($migrator->getConnection());
    }

    public function testGetMigrationConnectionsDiscoversNamedAnonymousAndContextDeclaredTargets(): void
    {
        $this->bindConfig(
            connections: [
                'default-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'default-direct'],
                'default-direct' => ['driver' => 'pgsql'],
                'analytics-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'analytics-direct'],
                'reporting-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'analytics-direct'],
                'analytics-direct' => ['driver' => 'pgsql'],
                'context-target' => ['driver' => 'pgsql'],
                'wrong-target' => ['driver' => 'pgsql'],
            ],
            default: 'default-pooled',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $repository->expects('setSource')->with('default-direct');
        $repository->expects('setSource')->with(null);
        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $connections = $migrator->getMigrationConnections([
            __DIR__ . '/Fixtures/migrations/one',
            __DIR__ . '/Fixtures/migrations/connection_targets',
        ]);

        $this->assertSame(
            ['default-direct', 'analytics-direct', 'context-target'],
            $connections,
        );
        $this->assertNull($migrator->getConnection());
        $this->assertNull(CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY));
    }

    public function testGetMigrationConnectionsIncludesTheDefaultWithoutMigrationFiles(): void
    {
        $this->bindConfig(
            connections: [
                'default-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'default-direct'],
                'default-direct' => ['driver' => 'pgsql'],
            ],
            default: 'default-pooled',
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();
        $repository->expects('setSource')->with('default-direct');
        $repository->expects('setSource')->with(null);
        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $this->assertSame(
            ['default-direct'],
            $migrator->getMigrationConnections(__DIR__ . '/Fixtures/migrations/missing'),
        );
    }

    public function testNestedUsingConnectionPreservesEachLevelsState(): void
    {
        // Regression guard: each frame must snapshot and restore its own
        // prior state. Outer sets 'pgsql-pooled' → 'pgsql'. Inner sets
        // 'mysql-pooled' → 'mysql'. When inner unwinds, Context/stored
        // should return to outer's values ('pgsql'), not be forgotten or
        // left at 'mysql'.
        $this->bindConfig(
            connections: [
                'pgsql-pooled' => ['driver' => 'pgsql', 'migrations_connection' => 'pgsql'],
                'pgsql' => ['driver' => 'pgsql'],
                'mysql-pooled' => ['driver' => 'mysql', 'migrations_connection' => 'mysql'],
                'mysql' => ['driver' => 'mysql'],
            ],
            default: null,
        );

        $resolver = Double::for(Resolver::class)->strict();
        $repository = Double::for(MigrationRepositoryInterface::class)->strict();

        // Outer enter: setSource('pgsql'). Inner enter: setSource('mysql').
        // Inner exit: setSource back to 'pgsql' (outer's stored). Outer exit:
        // setSource back to null.
        $repository->expects('setSource')->with('pgsql')->times(2);
        $repository->expects('setSource')->with('mysql');
        $repository->expects('setSource')->with(null);

        $migrator = new Migrator($repository, $resolver, new Filesystem, $this->target);

        $observations = [];

        $migrator->usingConnection('pgsql-pooled', function () use ($migrator, &$observations) {
            $observations['outer-entered'] = [
                'stored' => $migrator->getConnection(),
                'context' => CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            ];

            $migrator->usingConnection('mysql-pooled', function () use ($migrator, &$observations) {
                $observations['inner-entered'] = [
                    'stored' => $migrator->getConnection(),
                    'context' => CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
                ];
            });

            $observations['after-inner'] = [
                'stored' => $migrator->getConnection(),
                'context' => CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            ];
        });

        $observations['after-outer'] = [
            'stored' => $migrator->getConnection(),
            'context' => CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
        ];

        $this->assertSame(['stored' => 'pgsql', 'context' => 'pgsql'], $observations['outer-entered']);
        $this->assertSame(['stored' => 'mysql', 'context' => 'mysql'], $observations['inner-entered']);
        $this->assertSame(['stored' => 'pgsql', 'context' => 'pgsql'], $observations['after-inner']);
        $this->assertSame(['stored' => null, 'context' => null], $observations['after-outer']);
    }

    /**
     * Create a migrator with the given connection resolver.
     */
    protected function migrator(Resolver $resolver, ?MigrationRepositoryInterface $repository = null): DatabaseMigratorTestMigrator
    {
        return new DatabaseMigratorTestMigrator($repository ?? new DatabaseMigratorTestRepository, $resolver, new Filesystem, $this->target);
    }

    /**
     * Configure the migration connection targets.
     */
    protected function bindConfig(array $connections, ?string $default = null): void
    {
        $this->target = new MigrationTarget(new Repository([
            'database' => [
                'default' => $default,
                'connections' => $connections,
            ],
        ]));
    }
}

class DatabaseMigratorTestMigrator extends Migrator
{
    /**
     * Run a migration method on its resolved connection.
     */
    public function runMethodPublic(Connection $connection, object $migration, string $method): void
    {
        $this->runMethod($connection, $migration, $method);
    }
}

class DatabaseMigratorTestResolver implements Resolver
{
    public ?string $default = 'pgsql';

    public array $connections = [];

    /**
     * Get a database connection instance.
     */
    public function connection(UnitEnum|string|null $name = null): Connection
    {
        return $this->connections[$name ?? $this->default];
    }

    /**
     * Get the default connection name.
     */
    public function getDefaultConnection(): ?string
    {
        return $this->default;
    }

    /**
     * Set the default connection name.
     */
    public function setDefaultConnection(UnitEnum|string|null $name): void
    {
        $this->default = $name instanceof UnitEnum ? (string) enum_value($name) : $name;
    }
}

class DatabaseMigratorTestRepository implements MigrationRepositoryInterface
{
    public ?string $source = null;

    /**
     * Get the completed migrations.
     */
    public function getRan(): array
    {
        return [];
    }

    /**
     * Get the list of migrations.
     */
    public function getMigrations(int $steps): array
    {
        return [];
    }

    /**
     * Get the list of the migrations by batch.
     */
    public function getMigrationsByBatch(int $batch): array
    {
        return [];
    }

    /**
     * Get the last migration batch.
     */
    public function getLast(): array
    {
        return [];
    }

    /**
     * Get the completed migrations with their batch numbers.
     */
    public function getMigrationBatches(): array
    {
        return [];
    }

    /**
     * Log that a migration was run.
     */
    public function log(string $file, int $batch): void
    {
    }

    /**
     * Remove a migration from the log.
     */
    public function delete(object $migration): void
    {
    }

    /**
     * Get the next migration batch number.
     */
    public function getNextBatchNumber(): int
    {
        return 1;
    }

    /**
     * Create the migration repository data store.
     */
    public function createRepository(): void
    {
    }

    /**
     * Determine if the migration repository exists.
     */
    public function repositoryExists(): bool
    {
        return true;
    }

    /**
     * Delete the migration repository data store.
     */
    public function deleteRepository(): void
    {
    }

    /**
     * Set the information source to gather data.
     */
    public function setSource(?string $name): void
    {
        $this->source = $name;
    }
}
