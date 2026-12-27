<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Closure;
use Exception;
use Generator;
use Hypervel\ConnectionPool\Events\ConnectionReleasing;
use Hypervel\ConnectionPool\PoolOptions;
use Hypervel\Contracts\ConnectionPool\Connection as PoolConnection;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Events\ConnectionEstablished;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Pool\DatabasePool;
use Hypervel\Database\Pool\PooledConnection;
use Hypervel\Database\QueryException;
use Hypervel\Database\SessionConfigurator;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Event;
use Hypervel\Testing\ParallelTesting;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function array_replace_recursive;
use function count;
use function hrtime;
use function is_int;
use function str_replace;
use function touch;
use function usleep;

/**
 * Tests for PooledConnection — the adapter that wraps a database Connection
 * for use with Hypervel's connection pool infrastructure.
 *
 * Uses in-memory SQLite via the pool to avoid requiring an external database.
 */
class PooledConnectionTest extends DatabaseTestCase
{
    use VerifiesDoubles;

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        // Suppress expected log output from transaction rollback tests
        $app->make('config')->set('app.stdout_log.level', []);

        $app->make('config')->set('database.connections.pool_test', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 2,
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat_interval' => null,
                'heartbeat_timeout' => 1.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => null,
            ],
        ]);
    }

    public function testReleaseUsesTheCurrentEventDispatcher(): void
    {
        config(['database.connections.pool_test.pool.events' => [ConnectionReleasing::class]]);
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $pool->borrow();
        $listenerCalls = 0;
        Event::listen(ConnectionReleasing::class, function () use (&$listenerCalls): void {
            ++$listenerCalls;
        });

        try {
            Event::fake([ConnectionReleasing::class]);
            $pooledConnection->release();

            Event::assertDispatched(ConnectionReleasing::class, fn (ConnectionReleasing $event): bool => $event->connection === $pooledConnection);
            $this->assertSame(0, $listenerCalls);
        } finally {
            $pool->close();
        }
    }

    public function testPassiveObserversDoNotCausePooledLifecycleEventsToDispatch(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $events = $this->app->make(Dispatcher::class);
        $establishedConnections = [];
        $releasedConnections = [];
        $events->observe(
            ConnectionEstablished::class,
            static function (ConnectionEstablished $event) use (&$establishedConnections): void {
                $establishedConnections[] = $event->connection;
            }
        );
        $events->observe(
            ConnectionReleasing::class,
            static function (ConnectionReleasing $event) use (&$releasedConnections): void {
                $releasedConnections[] = $event->connection;
            }
        );
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $this->app->make('db')->connection('pool_test');
            $pooledConnection->release();

            $this->assertSame([], $establishedConnections);
            $this->assertSame([], $releasedConnections);
        } finally {
            $pool->close();
        }
    }

    public function testGetConnectionReturnsConnection(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $connection = $pooledConnection->getConnection();

        $this->assertInstanceOf(Connection::class, $connection);
    }

    public function testPoolParsesUrlConfigurationBeforeCreatingConnection(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('PooledConnectionTest-url');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);

        $databasePath = $directory . '/database.sqlite';
        touch($databasePath);

        try {
            $this->app->make('config')->set('database.connections.url_pool_test', [
                'url' => 'sqlite:///' . $databasePath,
                'pool' => [
                    'min_retained_connections' => 1,
                    'max_connections' => 1,
                    'heartbeat_interval' => null,
                ],
            ]);

            $pool = new DatabasePool($this->app, 'url_pool_test');

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();

            $this->assertSame('sqlite', $connection->getConfig('driver'));
            $this->assertSame($databasePath, $connection->getConfig('database'));

            $pooledConnection->release();
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testDerivedReadPoolForInMemorySqliteIsRejected(): void
    {
        $this->app->make('config')->set('database.connections.memory_read_pool_test', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'write' => [],
            'read' => [
                'database' => ':memory:',
            ],
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Database connection [memory_read_pool_test::read] cannot use a derived read pool for in-memory SQLite.'
        );

        new DatabasePool($this->app, 'memory_read_pool_test::read');
    }

    public function testDerivedReadPoolForInMemorySqliteReadUrlIsRejected(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('PooledConnectionTest-read-url-memory');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);

        $writePath = $directory . '/write.sqlite';
        touch($writePath);

        try {
            $this->app->make('config')->set('database.connections.memory_read_url_pool_test', [
                'driver' => 'sqlite',
                'database' => $writePath,
                'write' => [],
                'read' => [
                    'url' => 'sqlite:///:memory:',
                ],
                'pool' => [
                    'min_retained_connections' => 1,
                    'max_connections' => 1,
                    'heartbeat_interval' => null,
                ],
            ]);

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageIs(
                'Database connection [memory_read_url_pool_test::read] cannot use a derived read pool for in-memory SQLite.'
            );

            new DatabasePool($this->app, 'memory_read_url_pool_test::read');
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testDerivedReadPoolForFileBackedSqliteUsesReadConfig(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('PooledConnectionTest-file-read');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);

        $readPath = $directory . '/read.sqlite';
        $writePath = $directory . '/write.sqlite';
        touch($readPath);
        touch($writePath);
        $pool = null;
        $pooledConnection = null;

        try {
            $this->app->make('config')->set('database.connections.file_read_pool_test', [
                'driver' => 'sqlite',
                'prefix' => 'base_',
                'read' => [
                    'database' => $readPath,
                    'prefix' => 'read_',
                ],
                'write' => [
                    'database' => $writePath,
                    'prefix' => 'write_',
                ],
                'pool' => [
                    'min_retained_connections' => 1,
                    'max_connections' => 1,
                    'heartbeat_interval' => null,
                ],
            ]);

            $pool = new DatabasePool($this->app, 'file_read_pool_test::read');

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();

            $this->assertSame('file_read_pool_test', $connection->getName());
            $this->assertSame($readPath, $connection->getConfig('database'));
            $this->assertSame($readPath, $connection->getDatabaseName());
            $this->assertSame('read_', $connection->getTablePrefix());
            $this->assertSame('read', $connection->getConfig(Connection::READ_WRITE_TYPE_CONFIG_KEY));

            $connection->setDatabaseName('tenant_database');
            $connection->setTablePrefix('tenant_');
            $releasedConnection = $pooledConnection;
            $pooledConnection->release();
            $pooledConnection = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();

            $this->assertSame($releasedConnection, $pooledConnection);
            $this->assertSame($readPath, $connection->getDatabaseName());
            $this->assertSame('read_', $connection->getTablePrefix());
            $this->assertSame('read', $connection->getConfig(Connection::READ_WRITE_TYPE_CONFIG_KEY));
        } finally {
            $pooledConnection?->release();
            $pool?->close();
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testGetConnectionReturnsSameInstanceWhileValid(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $first = $pooledConnection->getConnection();
        $second = $pooledConnection->getConnection();

        $this->assertSame($first, $second);
    }

    public function testConnectionEstablishedEventFiredOnReconnect(): void
    {
        $connection = $this->app->make('db')->connection('pool_test');

        $count = 0;
        $this->app->make(Dispatcher::class)->listen(
            ConnectionEstablished::class,
            function () use (&$count) {
                ++$count;
            }
        );

        $connection->reconnect();

        $this->assertSame(1, $count, 'ConnectionEstablished should fire on reconnect');
    }

    public function testConnectionLifecycleEventsAreNotDeferred(): void
    {
        config(['database.connections.pool_test.pool.events' => [ConnectionReleasing::class]]);
        $pool = new DatabasePool($this->app, 'pool_test');
        $calls = [];
        Event::listen(ConnectionEstablished::class, static fn (ConnectionEstablished $event) => $event->connection->enableQueryLog());
        Event::listen(ConnectionReleasing::class, static function () use ($pool, &$calls): void {
            $calls[] = 'releasing with ' . $pool->getIdleCount() . ' idle';
        });
        Event::listen('ordinary', static function () use (&$calls): void {
            $calls[] = 'ordinary';
        });

        try {
            Event::defer(function () use ($pool, &$calls): void {
                /** @var PooledConnection $pooledConnection */
                $pooledConnection = $pool->borrow();
                $connection = $pooledConnection->getConnection();
                $pooledConnection->dispatchConnectionEstablishedEvent();
                Event::dispatch('ordinary');

                $this->assertTrue($connection->logging());

                $pooledConnection->release();

                $this->assertSame(['releasing with 0 idle'], $calls);
            });

            $this->assertSame(['releasing with 0 idle', 'ordinary'], $calls);
        } finally {
            $pool->close();
        }
    }

    public function testReconnectCreatesNewConnection(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $before = $pooledConnection->getConnection();
        $pooledConnection->reconnect();
        $after = $pooledConnection->getConnection();

        // For in-memory SQLite with shared PDO, the Connection object is
        // different but they share the same PDO
        $this->assertNotSame($before, $after);
    }

    public function testReconnectSetsEventDispatcherOnConnection(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $connection = $pooledConnection->getConnection();
        $dispatcher = $connection->getEventDispatcher();

        $this->assertInstanceOf(Dispatcher::class, $dispatcher);
    }

    public function testCheckReturnsFalseWhenNoConnection(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $pooledConnection->close();

        $this->assertFalse($pooledConnection->check());
    }

    public function testCheckReturnsTrueForFreshConnection(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $this->assertTrue($pooledConnection->check());
    }

    public function testCloseDisconnectsAndNullsConnection(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $result = $pooledConnection->close();

        $this->assertTrue($result);
        $this->assertFalse($pooledConnection->check());
    }

    public function testReconnectingForgetsTheRecordedDateFormat(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $pooledConnection->release();

        $this->assertSame('Y-m-d H:i:s', $pool->recordedDateFormat());

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $pooledConnection->reconnect();
        $this->assertNull($pool->recordedDateFormat());
        $pooledConnection->release();
        $this->assertSame('Y-m-d H:i:s', $pool->recordedDateFormat());
    }

    public function testCloseForgetsTheConnectionWhenTransactionCleanupFails(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $connection = $pooledConnection->getConnection();
        $failure = new RuntimeException('Transaction cleanup failed.');
        $connection->beginTransaction();
        $connection->afterRollBack(static fn () => throw $failure);

        try {
            $pooledConnection->close();
            $this->fail('Expected transaction cleanup to fail.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($failure, $throwable);
        }

        $this->assertFalse($pooledConnection->check());

        $pooledConnection->release();
        $pool->close();
    }

    public function testCloseForgetsTheConnectionWhenTransactionCleanupIsCanceled(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $connection = $pooledConnection->getConnection();
        $cancellation = new CanceledException('Transaction cleanup was canceled.');
        $connection->beginTransaction();
        $connection->afterRollBack(static fn () => throw $cancellation);

        try {
            $pooledConnection->close();
            $this->fail('Expected transaction cleanup cancellation to propagate.');
        } catch (CanceledException $throwable) {
            $this->assertSame($cancellation, $throwable);
        }

        $this->assertFalse($pooledConnection->check());

        $pooledConnection->release();
        $pool->close();
    }

    public function testGetActiveConnectionReconnectsWhenStale(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);

        $pooledConnection->close();

        // getActiveConnection should trigger reconnect
        $connection = $pooledConnection->getActiveConnection();

        $this->assertInstanceOf(Connection::class, $connection);
    }

    public function testReleaseResetsConnectionState(): void
    {
        config(['database.connections.pool_test.pool.events' => [ConnectionReleasing::class]]);
        $pool = new DatabasePool($this->app, 'pool_test');

        // Get a connection through the pool to test proper release
        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        $connection = $pooledConnection->getConnection();

        // Add some state that should be reset
        $callbackCalled = false;
        $callback = function () use (&$callbackCalled): void {
            $callbackCalled = true;
        };
        $connection->beforeExecuting($callback);
        $connection->setReadWriteType('write');

        // Borrower code that runs during release must not leave state for the next borrower either.
        $rollbacks = 0;
        $connection->beginTransaction();
        $connection->afterRollBack(function () use ($connection, $callback, &$rollbacks): void {
            ++$rollbacks;
            $connection->whenTransactionRunsLongerThan(-1, $callback);
        });
        Event::listen(ConnectionReleasing::class, fn (ConnectionReleasing $event) => $event->connection->getConnection()->beforeExecuting($callback));

        $pooledConnection->release();

        $this->assertSame(1, $rollbacks);

        // After release, getting the connection again from pool should work
        /** @var PooledConnection $newPooledConnection */
        $newPooledConnection = $pool->borrow();
        $this->assertSame($connection, $newPooledConnection->getConnection());
        $this->assertSame('pool_test', $connection->getNameWithReadWriteType());
        $connection->transaction(fn () => $connection->select('select 1'));
        $this->assertFalse($callbackCalled);
        $newPooledConnection->release();
    }

    #[DataProvider('transactionOwners')]
    public function testReleaseRollsBackOpenTransactions(bool $raw): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $connection = $pooledConnection->getConnection();

        // Create a table and start a transaction
        $connection->getSchemaBuilder()->create('test_rollback', function ($table) {
            $table->id();
            $table->string('name');
        });

        $pdo = $connection->getPdo();

        if ($raw) {
            $pdo->beginTransaction();
        } else {
            $connection->beginTransaction();
        }

        $connection->table('test_rollback')->insert(['name' => 'should_be_rolled_back']);

        $this->assertSame($raw ? 0 : 1, $connection->transactionLevel());

        // Release should roll back
        $pooledConnection->release();

        $this->assertFalse($pdo->inTransaction());
        $this->assertSame($raw ? 0 : 1, $pool->getManagedCount());

        // Get a new connection and verify the data was rolled back
        /** @var PooledConnection $newPooledConnection */
        $newPooledConnection = $pool->borrow();
        $newConnection = $newPooledConnection->getConnection();

        $this->assertSame(0, $newConnection->transactionLevel());
        $this->assertSame(0, $newConnection->table('test_rollback')->count());

        $newPooledConnection->release();
    }

    /**
     * Provide framework-managed and native transactions.
     */
    public static function transactionOwners(): array
    {
        return ['framework' => [false], 'raw PDO' => [true]];
    }

    public function testCleanReleasePreservesMatchingPhysicalSessionState(): void
    {
        $configurator = new PoolSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $firstPooledConnection = $pooledConnection;
            $connection = $firstPooledConnection->getConnection();
            $pdo = $connection->getPdo();
            $applyCalls = $configurator->applyCalls;
            $pooledConnection->release();
            $pooledConnection = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $nextConnection = $pooledConnection->getConnection();

            $this->assertSame($firstPooledConnection, $pooledConnection);
            $this->assertSame($connection, $nextConnection);
            $this->assertSame($pdo, $nextConnection->getPdo());
            $this->assertSame($applyCalls, $configurator->applyCalls);

            $configurator->desiredState = 'changed';
            $nextConnection->getPdo();

            $this->assertSame($applyCalls + 1, $configurator->applyCalls);
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testAbandonedTransactionRollbackInvalidatesPhysicalSessionState(): void
    {
        $configurator = new PoolSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $connection = $pooledConnection->getConnection();
            $connection->beginTransaction();
            $applyCalls = $configurator->applyCalls;
            $pooledConnection->release();
            $pooledConnection = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $pooledConnection->getConnection()->getPdo();

            $this->assertSame($applyCalls + 1, $configurator->applyCalls);
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testUnknownSessionIsMarkedInvalidAtFinalReleaseBoundary(): void
    {
        $configurator = new PoolSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $configurator->desiredState = 'fail';
            $configurator->applyCallback = static fn () => throw new Exception('Configuration failed.');

            try {
                $pooledConnection->getConnection()->getPdo();
                $this->fail('Expected configuration exception was not thrown.');
            } catch (Exception $exception) {
                $this->assertSame('Configuration failed.', $exception->getMessage());
            }

            $releasedConnection = $pooledConnection;
            $pooledConnection->release();
            $pooledConnection = null;

            $this->assertTrue($this->isInvalid($releasedConnection));
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testUnknownReadSessionIsDetectedWithoutResolvingUnopenedPdos(): void
    {
        $configurator = new PoolSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $connection = $pooledConnection->getConnection();
            $readPdo = new PDO('sqlite::memory:');
            $connection->setReadPdo($readPdo);
            $configurator->desiredState = 'fail';
            $configurationException = new Exception('Configuration failed.');
            $configurator->applyCallback = static fn () => throw $configurationException;
            $caughtException = null;

            try {
                $connection->getReadPdo();
            } catch (Exception $exception) {
                $caughtException = $exception;
            }

            $this->assertSame($configurationException, $caughtException);

            $connection->setPdo(static fn () => throw new Exception('Write PDO must not be resolved.'));
            $releasedConnection = $pooledConnection;
            $pooledConnection->release();
            $pooledConnection = null;

            $this->assertTrue($this->isInvalid($releasedConnection));
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testUnknownStateCaughtByReleaseListenerIsStillMarkedInvalid(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $configurator = new PoolSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'pool_test');
        $configurator->desiredState = 'fail';
        $configurator->applyCallback = static fn () => throw new Exception('Configuration failed.');
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static function (ConnectionReleasing $event): void {
                try {
                    $event->connection->getConnection()->getPdo();
                } catch (Exception) {
                }
            }
        );

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $releasedConnection = $pooledConnection;
            $pooledConnection->release();
            $pooledConnection = null;

            $this->assertTrue($this->isInvalid($releasedConnection));
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testInvalidNormalConnectionReconnectsAndConfiguresAFreshPdo(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('PooledConnectionTest-session-reconnect');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $databasePath = $directory . '/database.sqlite';
        touch($databasePath);
        $this->app->make('config')->set('database.connections.session_reconnect_test', [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ],
        ]);
        $configurator = new PoolSessionConfigurator('session_reconnect_test');
        $configurationException = new Exception('Configuration failed.');
        $configurator->applyCallback = static fn () => throw $configurationException;
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'session_reconnect_test');
        $pooledConnection = null;

        try {
            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();
            $caughtException = null;

            try {
                $connection->getPdo();
            } catch (Exception $exception) {
                $caughtException = $exception;
            }

            $this->assertSame($configurationException, $caughtException);

            $oldPdo = $connection->getRawPdo();
            $firstPooledConnection = $pooledConnection;
            $pooledConnection->release();
            $pooledConnection = null;
            $configurator->desiredState = 'recovered';
            $configurator->applyCallback = null;

            /** @var PooledConnection $nextPooledConnection */
            $nextPooledConnection = $pool->borrow();
            $pooledConnection = $nextPooledConnection;
            $newPdo = $nextPooledConnection->getConnection()->getPdo();

            $this->assertSame($firstPooledConnection, $nextPooledConnection);
            $this->assertNotSame($oldPdo, $newPdo);
            $this->assertSame(2, $configurator->applyCalls);
        } finally {
            $pooledConnection?->release();
            $pool->close();
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testLeakedForeignKeySuppressionScopeReconnectsANormalPoolWithoutAConfigurator(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('PooledConnectionTest-suppression-reconnect');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $databasePath = $directory . '/database.sqlite';
        touch($databasePath);
        $this->app->make('config')->set('database.connections.suppression_reconnect_test', [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ],
        ]);
        $pool = new DatabasePool($this->app, 'suppression_reconnect_test');
        $pooledConnection = null;

        try {
            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();
            $oldPdo = $connection->getPdo();
            $connection->beginForeignKeyConstraintSuppression();
            $firstPooledConnection = $pooledConnection;
            $pooledConnection->release();
            $pooledConnection = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $newPdo = $pooledConnection->getConnection()->getPdo();

            $this->assertSame($firstPooledConnection, $pooledConnection);
            $this->assertNotSame($oldPdo, $newPdo);
        } finally {
            $pooledConnection?->release();
            $pool->close();
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testFailedRefreshPreservesTheCurrentGenerationAndMarksItInvalid(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('PooledConnectionTest-session-refresh-failure');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $databasePath = $directory . '/database.sqlite';
        touch($databasePath);
        $this->app->make('config')->set('database.connections.session_refresh_failure_test', [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ],
        ]);
        $configurator = new PoolSessionConfigurator('session_refresh_failure_test');
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'session_refresh_failure_test');
        $pooledConnection = null;

        try {
            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();
            $oldPdo = $connection->getPdo();
            $configurationException = new Exception('Replacement configuration failed.');
            $configurator->desiredState = 'failed-refresh';
            $configurator->applyCallback = static fn () => throw $configurationException;

            try {
                $connection->getPdo();
                $this->fail('Expected existing-session configuration exception was not thrown.');
            } catch (Exception $exception) {
                $this->assertSame($configurationException, $exception);
            }

            try {
                $connection->getPdo();
                $this->fail('Expected replacement configuration exception was not thrown.');
            } catch (Exception $exception) {
                $this->assertSame($configurationException, $exception);
            }

            $this->assertSame($oldPdo, $connection->getRawPdo());
            $this->assertNull($connection->getRawReadPdo());
            $this->assertTrue($this->isInvalid($pooledConnection));

            $firstPooledConnection = $pooledConnection;
            $pooledConnection->release();
            $pooledConnection = null;
            $configurator->desiredState = 'recovered';
            $configurator->applyCallback = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $newPdo = $pooledConnection->getConnection()->getPdo();

            $this->assertSame($firstPooledConnection, $pooledConnection);
            $this->assertNotSame($oldPdo, $newPdo);
            $this->assertSame(4, $configurator->applyCalls);
        } finally {
            $pooledConnection?->release();
            $pool->close();
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testSharedInMemorySqliteUnknownSessionFailsClosedWithoutDiscardingTheDatabase(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $connection = $pooledConnection->getConnection();
            $sharedPdo = $connection->getPdo();
            $sharedPdo->exec('create table records (id integer primary key)');
            $sharedPdo->exec('insert into records (id) values (1)');
            $connection->beginForeignKeyConstraintSuppression();

            $pooledConnection->release();
            $pooledConnection = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();

            try {
                $pooledConnection->getConnection();
                $this->fail('Expected unknown session exception was not thrown.');
            } catch (RuntimeException $exception) {
                $this->assertSame(
                    'The shared in-memory SQLite database session is unknown and its sole connection cannot be replaced without discarding the database.',
                    $exception->getMessage()
                );
            }

            $this->assertSame($sharedPdo, $pool->getSharedInMemorySqlitePdo());
            $this->assertSame(1, (int) $sharedPdo->query('select count(*) from records')->fetchColumn());
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testHeartbeatDoesNotComputeOrInvalidateSessionState(): void
    {
        $configurator = new PoolSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pool = new DatabasePool($this->app, 'pool_test');
        $this->assertSame(0, $configurator->stateCalls);
        $this->assertSame(0, $configurator->applyCalls);

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $pooledConnection->getConnection()->getPdo();
            $stateCallsBeforePing = $configurator->stateCalls;
            $applyCallsBeforePing = $configurator->applyCalls;

            $this->assertSame(1, $stateCallsBeforePing);
            $this->assertSame(1, $applyCallsBeforePing);
            $this->assertTrue($pooledConnection->ping(1.0));
            $this->assertSame($stateCallsBeforePing, $configurator->stateCalls);
            $this->assertSame($applyCallsBeforePing, $configurator->applyCalls);

            $pooledConnection->getConnection()->getPdo();
            $this->assertSame($stateCallsBeforePing + 1, $configurator->stateCalls);
            $this->assertSame($applyCallsBeforePing, $configurator->applyCalls);
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testReleaseDispatchesConnectionReleasingWhenConfigured(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);

        $pool = new DatabasePool($this->app, 'pool_test');

        $fired = false;
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            function () use (&$fired) {
                $fired = true;
            }
        );

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $pooledConnection->release();

        $this->assertTrue($fired, 'ConnectionReleasing event should be dispatched when configured');
    }

    public function testOrdinaryReleaseListenerFailureStillReturnsAnInvalidConnection(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $pool = new DatabasePool($this->app, 'pool_test');
        $pool->borrow()->release();
        $this->assertSame('Y-m-d H:i:s', $pool->recordedDateFormat());

        $failure = new RuntimeException('Release listener failed.');
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static fn () => throw $failure
        );
        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $pooledConnection->release();

        $this->assertTrue($this->isInvalid($pooledConnection));
        $this->assertSame(1, $pool->getIdleCount());
        $this->assertNull($pool->recordedDateFormat());

        $pool->close();
    }

    #[TestWith([false], 'first ordinary failure')]
    #[TestWith([true], 'later wrapped cancellation')]
    public function testReleasePreservesCleanupFailurePrecedence(bool $releaseCanceled): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $listenerFailure = new RuntimeException('Release listener failed.');
        $loggingFailure = new RuntimeException('Release failure logging failed.');
        $poolReleaseFailure = new RuntimeException('Pool release failed.', previous: $releaseCanceled ? new CanceledException : null);
        $logger = Double::for(StdoutLoggerInterface::class)->strict();
        $logger->expects('error')->throws($loggingFailure);
        $this->app->instance(StdoutLoggerInterface::class, $logger);
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static fn () => throw $listenerFailure
        );
        $pool = new FailingReleaseDatabasePool($this->app, 'pool_test');
        $pool->releaseFailure = $poolReleaseFailure;

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $pooledConnection->release();
            $this->fail('Expected release failure logging to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($releaseCanceled ? $poolReleaseFailure : $loggingFailure, $exception);
        }

        $this->assertSame(1, $pool->getIdleCount());

        $pool->close();
    }

    #[DataProvider('releaseCleanupFailures')]
    public function testRawTransactionIsDiscardedDespiteCleanupFailure(bool $cancel): void
    {
        config(['database.connections.pool_test.pool.events' => [ConnectionReleasing::class]]);
        $failure = $cancel
            ? new CanceledException('Release listener canceled.')
            : new RuntimeException('Transaction logging failed.');

        if (! $cancel) {
            $logger = Double::for(StdoutLoggerInterface::class)->strict();
            $logger->expects('error')->throws($failure);
            $this->app->instance(StdoutLoggerInterface::class, $logger);
        }

        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $pool->borrow();
        $pdo = $pooledConnection->getConnection()->getPdo();
        Event::listen(ConnectionReleasing::class, static function () use ($pdo, $cancel, $failure): void {
            $pdo->beginTransaction();

            if ($cancel) {
                throw $failure;
            }
        });

        try {
            try {
                $pooledConnection->release();
                $this->fail('Expected the cleanup failure to propagate.');
            } catch (Throwable $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertFalse($pdo->inTransaction());
            $this->assertSame(0, $pool->getManagedCount());
            $this->assertSame(0, $pool->getBorrowedCount());
        } finally {
            $pool->close();
        }
    }

    #[DataProvider('releaseCleanupFailures')]
    public function testPhysicalTransactionInspectionFailureDiscardsTheConnection(bool $cancel): void
    {
        config(['database.connections.neutral' => ['driver' => 'neutral', 'database' => 'app']]);
        $connection = new NeutralPoolConnection(1, 'app', '', ['driver' => 'neutral']);
        $this->app->make('db.factory')->extend('neutral', static fn () => $connection);
        $pool = new DatabasePool($this->app, 'neutral');
        $pooledConnection = $pool->borrow();
        $failure = $cancel
            ? new CanceledException('Transaction inspection canceled.')
            : new RuntimeException('Transaction inspection failed.');
        $connection->transactionFailure = $failure;

        try {
            try {
                $pooledConnection->release();
                $this->fail('Expected the inspection failure to propagate.');
            } catch (Throwable $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertSame(1, $connection->disconnectCalls);
            $this->assertSame(0, $pool->getManagedCount());
            $this->assertSame(0, $pool->getBorrowedCount());
        } finally {
            $pool->close();
        }
    }

    /**
     * Provide ordinary failures and coroutine cancellation during cleanup.
     */
    public static function releaseCleanupFailures(): array
    {
        return ['ordinary error' => [false], 'cancellation' => [true]];
    }

    public function testRollbackCancellationStillRunsReleaseListenersAndReturnsTheConnection(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $notified = false;
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static function () use (&$notified): void {
                $notified = true;
            }
        );
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $connection = $pooledConnection->getConnection();
        $cancellation = new CanceledException('Rollback was canceled.');
        $connection->beginTransaction();
        $connection->afterRollBack(static fn () => throw $cancellation);

        try {
            $pooledConnection->release();
            $this->fail('Expected rollback cancellation to propagate.');
        } catch (CanceledException $throwable) {
            $this->assertSame($cancellation, $throwable);
        }

        $this->assertTrue($notified);
        $this->assertTrue($this->isInvalid($pooledConnection));
        $this->assertSame(1, $pool->getIdleCount());

        $pool->close();
    }

    public function testFailedPhysicalRollbackSkipsReleaseListenersAndDiscardsTheConnection(): void
    {
        config(['database.connections.failing_rollback' => array_replace_recursive(
            config('database.connections.pool_test'),
            ['driver' => 'failing_rollback', 'pool' => ['max_connections' => 1, 'events' => [ConnectionReleasing::class]]],
        )]);
        $pdo = new FailingRollbackPdo('sqlite::memory:');
        $this->app->make('db.factory')->extend(
            'failing_rollback',
            static fn (array $config): SQLiteConnection => new SQLiteConnection($pdo, ':memory:', '', $config),
        );
        $notified = false;
        Event::listen(ConnectionReleasing::class, static function () use (&$notified): void {
            $notified = true;
        });
        $pool = new DatabasePool($this->app, 'failing_rollback');

        try {
            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $pooledConnection->getConnection()->beginTransaction();
            $pdo->failNextRollback = true;
            $pooledConnection->release();

            $this->assertFalse($notified);
            $this->assertSame(0, $pool->getManagedCount());
        } finally {
            $pool->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReleaseListenerCancellationStillReturnsTheConnectionAndEscapesExactly(bool $cleanupThrows): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $cancellation = new CanceledException('Release listener was canceled.');
        $failure = $cleanupThrows ? new RuntimeException('Release listener cleanup failed.', previous: $cancellation) : $cancellation;
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static fn () => throw $failure
        );
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();

        try {
            $pooledConnection->release();
            $this->fail('Expected release listener cancellation to propagate.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }

        $this->assertTrue($this->isInvalid($pooledConnection));
        $this->assertSame(1, $pool->getIdleCount());

        $pool->close();
    }

    #[TestWith(['listener'])]
    #[TestWith(['reset'])]
    #[TestWith(['replacement'])]
    #[TestWith(['warning'])]
    public function testReleaseAttemptsEveryResetWhenOtherCleanupFails(string $canceledStep): void
    {
        $this->app->make('config')->set('database.connections.neutral_pool_test', [
            'driver' => 'neutral',
            'database' => 'first',
            'prefix' => '',
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'events' => [ConnectionReleasing::class],
            ],
        ]);
        $generation = 0;
        $this->app->make('db.factory')->extend(
            'neutral',
            static function (array $config) use (&$generation): NeutralPoolConnection {
                return new NeutralPoolConnection(++$generation, $config['database'], $config['prefix'], $config);
            },
        );
        $cancellation = new CanceledException('Release was canceled.');
        $failure = static fn (string $step): Throwable => $step === $canceledStep ? $cancellation : new RuntimeException("Release {$step} failed.");
        $logger = Double::for(StdoutLoggerInterface::class)->strict();
        $logger->expects('warning')->throws($failure('warning'));
        $this->app->instance(StdoutLoggerInterface::class, $logger);
        $replacement = null;
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static function (ConnectionReleasing $event) use (&$replacement, $failure): never {
                $replacement = $event->connection->getConnection();
                $replacement->resetFailure = $failure('replacement');

                throw $failure('listener');
            }
        );
        $pool = new DatabasePool($this->app, 'neutral_pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        /** @var NeutralPoolConnection $connection */
        $connection = $pooledConnection->getConnection();
        $connection->resetFailure = $failure('reset');
        (new ReflectionProperty(Connection::class, 'errorCount'))->setValue($connection, 101);

        // A failed refresh leaves the holder invalid, so the listener reconnects it.
        (new ReflectionProperty(PooledConnection::class, 'invalid'))->setValue($pooledConnection, true);

        try {
            $pooledConnection->release();
            $this->fail('Expected the release cancellation to propagate.');
        } catch (Throwable $throwable) {
            $this->assertSame($cancellation, $throwable);
        }

        $this->assertInstanceOf(NeutralPoolConnection::class, $replacement);
        $this->assertNotSame($connection, $replacement);
        $this->assertSame(1, $connection->resetCalls);
        $this->assertSame(1, $replacement->resetCalls);
        $this->assertTrue($this->isInvalid($pooledConnection));
        $this->assertSame(1, $pool->getIdleCount());

        $pool->close();
    }

    public function testPoolReleaseCancellationEscapesAfterReturningTheConnectionOnce(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $connection = $pooledConnection->getConnection();
        $cancellation = new CanceledException('Pool release was canceled.');
        $this->stageRollbackCallback($connection, static fn () => throw $cancellation);
        $pool->close();

        try {
            $pooledConnection->release();
            $this->fail('Expected pool release cancellation to propagate.');
        } catch (CanceledException $throwable) {
            $this->assertSame($cancellation, $throwable);
        }

        $this->assertSame(0, $pool->getManagedCount());
    }

    public function testOperationCancellationRemainsPrimaryOverPoolReleaseCancellation(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $operationCancellation = new CanceledException('Release listener was canceled.');
        $cleanupCancellation = new CanceledException('Pool release was canceled.');
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static fn () => throw $operationCancellation
        );
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $this->stageRollbackCallback(
            $pooledConnection->getConnection(),
            static fn () => throw $cleanupCancellation
        );
        $pool->close();

        try {
            $pooledConnection->release();
            $this->fail('Expected release listener cancellation to propagate.');
        } catch (CanceledException $throwable) {
            $this->assertSame($operationCancellation, $throwable);
        }

        $this->assertSame(0, $pool->getManagedCount());
    }

    public function testPoolReleaseCancellationSupersedesAnOrdinaryListenerFailure(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.events', [
            ConnectionReleasing::class,
        ]);
        $listenerFailure = new RuntimeException('Release listener failed.');
        $cleanupCancellation = new CanceledException('Pool release was canceled.');
        $this->app->make(Dispatcher::class)->listen(
            ConnectionReleasing::class,
            static fn () => throw $listenerFailure
        );
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $this->stageRollbackCallback(
            $pooledConnection->getConnection(),
            static fn () => throw $cleanupCancellation
        );
        $pool->close();

        try {
            $pooledConnection->release();
            $this->fail('Expected pool release cancellation to propagate.');
        } catch (CanceledException $throwable) {
            $this->assertSame($cleanupCancellation, $throwable);
        }

        $this->assertSame(0, $pool->getManagedCount());
    }

    public function testReuseCheckDoesNotResetLastUseTime(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $pooledConnection->getConnection();

        $initialTime = $pooledConnection->getLastUseTime();

        $pooledConnection->release();

        usleep(10000); // 10ms

        /** @var PooledConnection $nextPooledConnection */
        $nextPooledConnection = $pool->borrow();
        $nextPooledConnection->getConnection();

        $this->assertSame($pooledConnection, $nextPooledConnection);
        $this->assertSame($initialTime, $nextPooledConnection->getLastUseTime());

        $nextPooledConnection->release();
    }

    public function testInvalidConnectionReconnectsEvenWithFreshReleaseTime(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $originalConnection = $pooledConnection->getConnection();

        (new ReflectionProperty(PooledConnection::class, 'invalid'))->setValue($pooledConnection, true);
        (new ReflectionProperty(PooledConnection::class, 'lastReleaseTime'))->setValue($pooledConnection, hrtime(true) / 1e9);

        $this->assertNotSame($originalConnection, $pooledConnection->getActiveConnection());
    }

    public function testExpiredLifetimeDoesNotReconnectDuringActiveBorrow(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.max_lifetime', 1.0);

        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $originalConnection = $pooledConnection->getConnection();

        $this->assertSame(1.0, $pool->getOptions()->maxLifetime);

        $originalConnection->beginTransaction();
        $this->ageConnectionGeneration($pooledConnection);

        $this->assertTrue($pooledConnection->check());
        $this->assertSame($originalConnection, $pooledConnection->getActiveConnection());
        $this->assertSame(1, $originalConnection->transactionLevel());

        $originalConnection->rollBack();
    }

    public function testExpiredIdleTimeDoesNotReconnectDuringActiveBorrow(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.max_idle_time', 1.0);

        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $originalConnection = $pooledConnection->getConnection();

        $this->ageActiveConnectionUse($pooledConnection);

        $this->assertTrue($pooledConnection->check());
        $this->assertSame($originalConnection, $pooledConnection->getActiveConnection());
    }

    public function testExpiredLifetimeReconnectsWhenBorrowedFromPoolAgainWithoutHeartbeat(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.max_lifetime', 1.0);

        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $originalConnection = $pooledConnection->getConnection();
        $pooledConnection->release();

        $this->ageConnectionGeneration($pooledConnection);

        /** @var PooledConnection $nextPooledConnection */
        $nextPooledConnection = $pool->borrow();

        $this->assertSame($pooledConnection, $nextPooledConnection);
        $this->assertNotSame($originalConnection, $nextPooledConnection->getConnection());

        $nextPooledConnection->release();
    }

    public function testNullIdleTimeoutKeepsAnAgedReleasedConnection(): void
    {
        config()->set('database.connections.pool_test.pool.max_idle_time', null);
        $pool = new DatabasePool($this->app, 'pool_test');

        try {
            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $originalConnection = $pooledConnection->getConnection();
            $pooledConnection->release();

            (new ReflectionProperty(PooledConnection::class, 'lastReleaseTime'))->setValue($pooledConnection, 1.0);
            (new ReflectionProperty(PooledConnection::class, 'lastUseTime'))->setValue($pooledConnection, 1.0);

            $this->assertFalse($pooledConnection->isIdleExpired());
            $this->assertTrue($pooledConnection->check());

            /** @var PooledConnection $nextPooledConnection */
            $nextPooledConnection = $pool->borrow();

            try {
                $this->assertSame($pooledConnection, $nextPooledConnection);
                $this->assertSame($originalConnection, $nextPooledConnection->getConnection());
            } finally {
                $nextPooledConnection->release();
            }
        } finally {
            $pool->close();
        }
    }

    public function testDisabledMaxLifetimeDoesNotRecycleAgedConnectionGeneration(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $originalConnection = $pooledConnection->getConnection();

        $this->assertNull($pool->getOptions()->maxLifetime);

        $this->ageConnectionGeneration($pooledConnection);

        $this->assertFalse($pooledConnection->isLifetimeExpired());
        $this->assertTrue($pooledConnection->check());
        $this->assertSame($originalConnection, $pooledConnection->getActiveConnection());
    }

    public function testPingDoesNotExtendConnectionLifetime(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $pooledConnection->getConnection()->getPdo();

        $createdAt = $pooledConnection->getCreatedAt();

        $this->assertTrue($pooledConnection->ping(1.0));
        $this->assertSame($createdAt, $pooledConnection->getCreatedAt());
    }

    public function testPingCancellationStopsTheHeartbeatChildAndEscapesExactly(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $pingStarted = new Channel(1);
        $blocker = new Channel(1);
        $connection = new CancellablePingConnection(1, ':memory:', '', [], $pingStarted, $blocker);
        (new ReflectionProperty(PooledConnection::class, 'connection'))->setValue($pooledConnection, $connection);
        $parentCancellation = null;

        $parent = EngineCoroutine::create(function () use ($pooledConnection, &$parentCancellation): void {
            try {
                $pooledConnection->ping(10.0);
            } catch (CanceledException $exception) {
                $parentCancellation = $exception;
            }
        });

        $this->assertTrue($pingStarted->pop());
        $this->assertTrue(EngineCoroutine::cancelById($parent->getId(), throwException: true));
        $this->assertInstanceOf(CanceledException::class, $parentCancellation);
        $this->assertInstanceOf(CanceledException::class, $connection->cancellation);
        $this->assertIsInt($connection->coroutineId);
        $this->assertFalse(EngineCoroutine::exists($connection->coroutineId));
    }

    public function testPingCancellationDuringStartupReportingStopsThePublishedHeartbeatChild(): void
    {
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $this->app->instance(ExceptionHandlerContract::class, $handler);
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $connection = new NeutralPoolConnection(1, ':memory:', '', []);
        (new ReflectionProperty(PooledConnection::class, 'connection'))->setValue($pooledConnection, $connection);
        $hookFailure = new RuntimeException('The startup hook failed.');
        $reportStarted = new Channel(1);
        $releaseReport = new Channel(1);
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $parentCoroutineId = null;
        $parentCancellation = null;
        $childCoroutineId = null;

        $handler->expects('report')
            ->with(Argument::same($hookFailure))
            ->resolves(static function () use ($reportStarted, $releaseReport, $cleanupStarted, $releaseCleanup, &$childCoroutineId): void {
                $childCoroutineId = EngineCoroutine::id();
                $reportStarted->push(true);

                try {
                    $releaseReport->pop();
                } finally {
                    $cleanupStarted->push(true);
                    $releaseCleanup->pop();
                }
            });

        FrameworkCoroutine::afterCreated(static function () use ($hookFailure): void {
            throw $hookFailure;
        });

        $canceller = EngineCoroutine::create(static function () use ($reportStarted, &$parentCoroutineId): void {
            $reportStarted->pop();

            if (is_int($parentCoroutineId)) {
                EngineCoroutine::cancelById($parentCoroutineId, throwException: true);
            }
        });

        $parent = EngineCoroutine::create(function () use ($pooledConnection, &$parentCoroutineId, &$parentCancellation): void {
            $parentCoroutineId = EngineCoroutine::id();

            try {
                $pooledConnection->ping(10.0);
            } catch (CanceledException $exception) {
                $parentCancellation = $exception;
            }
        });

        try {
            $this->assertTrue($cleanupStarted->pop(1));
            $this->assertNull($parentCancellation);
            $releaseCleanup->push(true);
            FrameworkCoroutine::join([$parent->getId()], 1);
            $this->assertInstanceOf(CanceledException::class, $parentCancellation);
            $this->assertSame(0, $connection->pingCalls);
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(EngineCoroutine::exists($childCoroutineId));
        } finally {
            $releaseCleanup->close();
            $releaseReport->push(true, 0.001);

            if (is_int($childCoroutineId) && EngineCoroutine::exists($childCoroutineId)) {
                EngineCoroutine::cancelById($childCoroutineId, throwException: true);
                FrameworkCoroutine::join([$childCoroutineId], 1);
            }
        }

        $this->assertFalse(EngineCoroutine::exists($parent->getId()));
        $this->assertFalse(EngineCoroutine::exists($canceller->getId()));
    }

    public function testPingTimeoutWaitsForHeartbeatCleanupBeforeReturningFalse(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $blocker = new Channel(1);
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $childCoroutineId = null;
        $result = null;
        $connection = Double::for(NeutralPoolConnection::class)->strict();
        $connection->expects('ping')->resolves(static function () use ($blocker, $cleanupStarted, $releaseCleanup, &$childCoroutineId): bool {
            $childCoroutineId = EngineCoroutine::id();

            try {
                $blocker->pop();

                return true;
            } finally {
                $cleanupStarted->push(true);
                $releaseCleanup->pop();
            }
        });
        (new ReflectionProperty(PooledConnection::class, 'connection'))->setValue($pooledConnection, $connection);
        $parent = EngineCoroutine::create(static function () use ($pooledConnection, &$result): void {
            $result = $pooledConnection->ping(0.001);
        });

        try {
            $this->assertTrue($cleanupStarted->pop(1));
            $this->assertNull($result);
            $releaseCleanup->push(true);
            FrameworkCoroutine::join([$parent->getId()], 1);
            $this->assertFalse($result);
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(EngineCoroutine::exists($childCoroutineId));
        } finally {
            $releaseCleanup->close();
            $blocker->close();
            FrameworkCoroutine::join([$parent->getId()], 1);
        }
    }

    public function testConnectionGenerationLifetimeIsJitteredWithinConfiguredUpperBound(): void
    {
        $this->app->make('config')->set('database.connections.pool_test.pool.max_lifetime', 60.0);

        $pool = new DatabasePool($this->app, 'pool_test');
        $before = hrtime(true) / 1e9;
        $pooledConnection = $this->createPooledConnection($pool);
        $after = hrtime(true) / 1e9;

        $createdAt = $pooledConnection->getCreatedAt();
        $lifetimeExpiresAt = (new ReflectionProperty(PooledConnection::class, 'lifetimeExpiresAt'))
            ->getValue($pooledConnection);

        $this->assertGreaterThanOrEqual($before, $createdAt);
        $this->assertLessThanOrEqual($after, $createdAt);
        $this->assertGreaterThanOrEqual(
            $createdAt + (60.0 * PoolOptions::MIN_LIFETIME_JITTER_BASIS / PoolOptions::LIFETIME_JITTER_SCALE),
            $lifetimeExpiresAt
        );
        $this->assertLessThanOrEqual($createdAt + 60.0, $lifetimeExpiresAt);
        $this->assertFalse($pooledConnection->isLifetimeExpired($lifetimeExpiresAt - 0.001));
        $this->assertTrue($pooledConnection->isLifetimeExpired($lifetimeExpiresAt));
    }

    public function testConnectionRefreshResetsLifetime(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pooledConnection = $this->createPooledConnection($pool);
        $connection = $pooledConnection->getConnection();

        $this->ageConnectionGeneration($pooledConnection);
        $expiredAt = $pooledConnection->getCreatedAt();

        $connection->reconnect();

        $this->assertGreaterThan($expiredAt, $pooledConnection->getCreatedAt());
    }

    public function testReleaseChecksErrorCountAndResetsTheConnectionAfterReleaseListeners(): void
    {
        config(['database.connections.pool_test.pool.events' => [ConnectionReleasing::class]]);
        $listenerConnections = [];
        Event::listen(ConnectionReleasing::class, function (ConnectionReleasing $event) use (&$listenerConnections): void {
            $listenerConnections[] = $connection = $event->connection->getConnection();
            $connection->enableQueryLog();
            (new ReflectionProperty(Connection::class, 'errorCount'))->setValue($connection, 100);

            try {
                $connection->select('select * from missing_table');
            } catch (QueryException) {
            }
        });
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $connection = $pooledConnection->getConnection();

        $pooledConnection->release();

        // The listener's failed query is the 101st error.
        $this->assertSame([$connection], $listenerConnections);
        $this->assertSame(0, $connection->getErrorCount());
        $this->assertFalse($connection->logging());
        $this->assertTrue($this->isInvalid($pooledConnection));

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $replacement = $pooledConnection->getConnection();

        $this->assertNotSame($connection, $replacement);

        // A failed refresh leaves the holder invalid, so the listener reconnects it during release.
        (new ReflectionProperty(PooledConnection::class, 'invalid'))->setValue($pooledConnection, true);
        $pooledConnection->release();

        $this->assertCount(2, $listenerConnections);
        $this->assertNotSame($replacement, $listenerConnections[1]);
        $this->assertSame(0, $listenerConnections[1]->getErrorCount());
        $this->assertFalse($listenerConnections[1]->logging());
        $this->assertTrue($this->isInvalid($pooledConnection));
    }

    public function testReleaseResetsErrorCountForNextBorrowWindow(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $connection = $pooledConnection->getConnection();

        (new ReflectionProperty(Connection::class, 'errorCount'))->setValue($connection, 1);

        $pooledConnection->release();

        $this->assertSame(0, $connection->getErrorCount());

        /** @var PooledConnection $nextPooledConnection */
        $nextPooledConnection = $pool->borrow();

        $this->assertSame($connection, $nextPooledConnection->getConnection());

        $nextPooledConnection->release();
    }

    public function testClosingAnUnusedSharedMemoryPoolClosesItsPhysicalSession(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');
        $pdo = WeakReference::create($pool->getSharedInMemorySqlitePdo());

        $pool->close();

        $this->assertNull($pdo->get());
    }

    public function testSharedPdoPersistsAcrossInMemorySqliteBorrows(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        $this->assertNotNull($pool->getSharedInMemorySqlitePdo());

        /** @var PooledConnection $firstConnection */
        $firstConnection = $pool->borrow();
        $firstPdo = $firstConnection->getConnection()->getPdo();
        $firstConnection->release();

        /** @var PooledConnection $secondConnection */
        $secondConnection = $pool->borrow();
        $secondPdo = $secondConnection->getConnection()->getPdo();

        $this->assertSame($firstPdo, $secondPdo, 'In-memory SQLite borrows should share the same PDO');
        $secondConnection->release();
    }

    public function testSharedPdoDataVisibleAcrossConnections(): void
    {
        $pool = new DatabasePool($this->app, 'pool_test');

        /** @var PooledConnection $firstPooledConnection */
        $firstPooledConnection = $pool->borrow();
        $firstConnection = $firstPooledConnection->getConnection();

        $firstConnection->getSchemaBuilder()->create('shared_test', function ($table) {
            $table->id();
            $table->string('value');
        });
        $firstConnection->table('shared_test')->insert(['value' => 'hello']);
        $firstPooledConnection->release();

        /** @var PooledConnection $secondPooledConnection */
        $secondPooledConnection = $pool->borrow();
        $secondConnection = $secondPooledConnection->getConnection();

        $this->assertSame(1, $secondConnection->table('shared_test')->count());
        $this->assertSame('hello', $secondConnection->table('shared_test')->value('value'));

        $secondPooledConnection->release();
    }

    public function testReconnectHonoursFactoryExtensions(): void
    {
        // Use a file-based SQLite connection so reconnect() takes the
        // factory->make() path rather than the shared-PDO path used by
        // pooled in-memory SQLite.
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('PooledConnectionTest-extension');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);

        $databasePath = $directory . '/extension.sqlite';
        touch($databasePath);
        $pooledConnection = null;

        try {
            $this->app->make('config')->set('database.connections.extension_test', [
                'driver' => 'sqlite',
                'database' => $databasePath,
                'prefix' => '',
                'pool' => [
                    'min_retained_connections' => 1,
                    'max_connections' => 1,
                    'connect_timeout' => 10.0,
                    'wait_timeout' => 3.0,
                    'heartbeat_interval' => null,
                    'max_idle_time' => 60.0,
                ],
            ]);

            /** @var ConnectionFactory $factory */
            $factory = $this->app->make('db.factory');
            $resolutions = 0;
            $factory->extend('sqlite', static function (array $config) use (&$resolutions): SQLiteConnection {
                ++$resolutions;

                return new SQLiteConnection(
                    new PDO('sqlite:' . $config['database']),
                    $config['database'],
                    $config['prefix'],
                    $config
                );
            });

            $pool = new DatabasePool($this->app, 'extension_test');
            $pooledConnection = $this->createPooledConnectionForName($pool, 'extension_test');
            $connection = $pooledConnection->getConnection();
            $firstPdo = $connection->getPdo();

            // Reconnecting through the pool should consult the factory extension.
            $connection->setPdo(null);
            $connection->reconnectIfMissingConnection();

            $this->assertSame($connection, $pooledConnection->getConnection());
            $this->assertNotSame($firstPdo, $connection->getPdo());
            $this->assertSame(2, $resolutions);
        } finally {
            $pooledConnection?->close();
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testConfigFirstNonPdoExtensionSupportsTheCompletePoolLifecycle(): void
    {
        $this->app->make('config')->set('database.connections.neutral_pool_test', [
            'driver' => 'neutral',
            'database' => 'first',
            'prefix' => '',
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ],
        ]);

        /** @var ConnectionFactory $factory */
        $factory = $this->app->make('db.factory');
        $resolutions = 0;
        $factory->extend('neutral', static function (array $config) use (&$resolutions): NeutralPoolConnection {
            return new NeutralPoolConnection(++$resolutions, $config['database'], $config['prefix'], $config);
        });

        $pool = new DatabasePool($this->app, 'neutral_pool_test');
        $pooledConnection = null;

        try {
            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();

            $this->assertInstanceOf(NeutralPoolConnection::class, $connection);
            $this->assertSame(1, $connection->generation);
            $this->assertTrue($pooledConnection->ping(1.0));
            $this->assertSame(1, $connection->pingCalls);

            $connection->dropResources();
            $connection->reconnectIfMissingConnection();

            $this->assertSame($connection, $pooledConnection->getConnection());
            $this->assertSame(2, $connection->generation);
            $this->assertSame(2, $resolutions);
            $this->assertSame(1, $connection->disconnectCalls);

            $pooledConnection->release();
            $pooledConnection = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $this->assertSame($connection, $pooledConnection->getConnection());

            $pooledConnection->release();
            $pooledConnection = null;
            $pool->close();

            $this->assertSame(2, $connection->disconnectCalls);
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testReadExtensionRetainsCompleteConfigurationAndReadPoolOptionsThroughReconnect(): void
    {
        $readPoolOptions = [
            'min_retained_connections' => 1,
            'max_connections' => 2,
            'connect_timeout' => 1.25,
            'heartbeat_interval' => null,
        ];
        $config = [
            'driver' => 'neutral',
            'database' => 'analytics',
            'host' => 'base.test',
            'read' => [
                ['host' => 'read-one.test', 'username' => 'reader-one', 'pool' => $readPoolOptions],
                ['host' => 'read-two.test', 'username' => 'reader-two', 'pool' => $readPoolOptions],
            ],
            'write' => ['host' => 'write.test'],
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 5,
                'connect_timeout' => 10.0,
                'heartbeat_interval' => null,
            ],
        ];
        config(['database.connections.neutral_read_pool_test' => $config]);

        /** @var ConnectionFactory $factory */
        $factory = $this->app->make('db.factory');
        $receivedConfigurations = [];
        $factory->extend('neutral', static function (array $config) use (&$receivedConfigurations): NeutralPoolConnection {
            $receivedConfigurations[] = $config;

            return new NeutralPoolConnection(count($receivedConfigurations), $config['database'], $config['prefix'], $config);
        });
        $pool = new DatabasePool($this->app, 'neutral_read_pool_test::read');
        $pooledConnection = null;
        $expected = $config + [
            'prefix' => '',
            'name' => 'neutral_read_pool_test',
            Connection::READ_WRITE_TYPE_CONFIG_KEY => 'read',
            'connect_timeout' => 1.25,
        ];

        try {
            $this->assertSame(2, $pool->getOptions()->maxConnections);
            $this->assertSame(1.25, $pool->getOptions()->connectTimeout);

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();

            $this->assertInstanceOf(NeutralPoolConnection::class, $connection);
            $this->assertSame([$expected], $receivedConfigurations);
            $this->assertSame($expected + ['mask_bindings_in_exception_messages' => false], $connection->getConfig());

            $connection->dropResources();
            $connection->reconnectIfMissingConnection();

            $this->assertSame($connection, $pooledConnection->getConnection());
            $this->assertSame(2, $connection->generation);
            $this->assertSame([$expected, $expected], $receivedConfigurations);
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    public function testReleaseClearsCapturedMySqlInsertIdBeforeReborrow(): void
    {
        $this->app->make('config')->set('database.connections.mysql_insert_id_pool_test', [
            'driver' => 'mysql_insert_id',
            'database' => 'unused',
            'prefix' => '',
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ],
        ]);

        /** @var ConnectionFactory $factory */
        $factory = $this->app->make('db.factory');
        $factory->extend(
            'mysql_insert_id',
            static fn (array $config): PoolMySqlConnection => new PoolMySqlConnection(
                new PDO('sqlite::memory:'),
                $config['database'],
                $config['prefix'],
                $config
            )
        );

        $pool = new DatabasePool($this->app, 'mysql_insert_id_pool_test');
        $pooledConnection = null;

        try {
            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $connection = $pooledConnection->getConnection();
            $this->assertInstanceOf(PoolMySqlConnection::class, $connection);
            $connection->rememberLastInsertId(42);
            $this->assertSame(42, $connection->getLastInsertId());

            $pooledConnection->release();
            $pooledConnection = null;

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $pool->borrow();
            $this->assertSame($connection, $pooledConnection->getConnection());

            $exception = null;

            try {
                $connection->getLastInsertId();
            } catch (RuntimeException $runtimeException) {
                $exception = $runtimeException;
            }

            $this->assertNotNull($exception);
            $this->assertSame('No last insert ID has been captured for this connection.', $exception->getMessage());
        } finally {
            $pooledConnection?->release();
            $pool->close();
        }
    }

    /**
     * Create a pooled wrapper without registering it in the pool.
     */
    private function createPooledConnection(DatabasePool $pool): PooledConnection
    {
        return $this->createPooledConnectionForName($pool, 'pool_test');
    }

    /**
     * Create a PooledConnection for a named connection config.
     */
    private function createPooledConnectionForName(DatabasePool $pool, string $name): PooledConnection
    {
        $config = $this->app->make('config')->get("database.connections.{$name}");
        $config['name'] = $name;

        return new PooledConnection($this->app, $pool, $config);
    }

    private function stageRollbackCallback(Connection $connection, callable $callback): void
    {
        $manager = $connection->getTransactionManager();
        $this->assertNotNull($manager);
        $connectionName = $connection->getName() ?? '';

        $manager->begin($connectionName, 1);
        $manager->addCallbackForRollback($callback, $connectionName);
    }

    private function ageConnectionGeneration(PooledConnection $connection): void
    {
        (new ReflectionProperty(PooledConnection::class, 'createdAt'))->setValue($connection, hrtime(true) / 1e9 - 5.0);

        $lifetimeExpiresAt = new ReflectionProperty(PooledConnection::class, 'lifetimeExpiresAt');

        if ($lifetimeExpiresAt->getValue($connection) !== null) {
            $lifetimeExpiresAt->setValue($connection, hrtime(true) / 1e9 - 1.0);
        }
    }

    private function ageActiveConnectionUse(PooledConnection $connection): void
    {
        (new ReflectionProperty(PooledConnection::class, 'lastUseTime'))->setValue($connection, hrtime(true) / 1e9 - 5.0);
    }

    private function isInvalid(PooledConnection $connection): bool
    {
        return (new ReflectionProperty(PooledConnection::class, 'invalid'))->getValue($connection);
    }
}

class PoolSessionConfigurator implements SessionConfigurator
{
    public string $desiredState = 'state';

    public int $stateCalls = 0;

    public int $applyCalls = 0;

    public ?Closure $applyCallback = null;

    public function __construct(
        private readonly string $connectionName = 'pool_test',
    ) {
    }

    public function state(PdoConnection $connection): ?string
    {
        ++$this->stateCalls;

        return $connection->getName() === $this->connectionName
            ? $this->desiredState
            : null;
    }

    public function apply(PDO $pdo, string $state, PdoConnection $connection): void
    {
        ++$this->applyCalls;

        if ($this->applyCallback instanceof Closure) {
            ($this->applyCallback)($pdo, $state, $connection);
        }
    }
}

class FailingReleaseDatabasePool extends DatabasePool
{
    public ?RuntimeException $releaseFailure = null;

    /**
     * Release a connection back to the pool.
     */
    public function release(PoolConnection $connection): void
    {
        parent::release($connection);

        if ($this->releaseFailure !== null) {
            throw $this->releaseFailure;
        }
    }
}

class NeutralPoolConnection extends Connection
{
    public ?Throwable $transactionFailure = null;

    public ?Throwable $resetFailure = null;

    public int $pingCalls = 0;

    public int $disconnectCalls = 0;

    public int $resetCalls = 0;

    private bool $hasResources = true;

    public function __construct(
        public int $generation,
        string $database,
        string $tablePrefix,
        array $config,
    ) {
        parent::__construct($database, $tablePrefix, $config);
    }

    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        return [];
    }

    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        yield from [];
    }

    public function statement(string $query, array $bindings = []): bool
    {
        return true;
    }

    public function affectingStatement(string $query, array $bindings = []): int
    {
        return 0;
    }

    public function unprepared(string $query): bool
    {
        return true;
    }

    public function ping(): bool
    {
        ++$this->pingCalls;

        return $this->hasResources;
    }

    public function inTransaction(): bool
    {
        if ($this->transactionFailure !== null) {
            throw $this->transactionFailure;
        }

        return false;
    }

    public function getServerVersion(): string
    {
        return 'test';
    }

    public function resetForPool(): void
    {
        ++$this->resetCalls;
        parent::resetForPool();

        if ($this->resetFailure !== null) {
            throw $this->resetFailure;
        }
    }

    protected function getDefaultDriverName(): string
    {
        return 'neutral';
    }

    public function dropResources(): void
    {
        $this->hasResources = false;
    }

    protected function escapeString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    protected function hasDriverResources(): bool
    {
        return $this->hasResources;
    }

    protected function disconnectDriverResources(): void
    {
        ++$this->disconnectCalls;
        $this->forgetDriverResources();
    }

    protected function forgetDriverResources(): void
    {
        $this->hasResources = false;
    }

    protected function replaceDriverResources(Connection $fresh): void
    {
        /** @var self $fresh */
        $generation = $fresh->generation;
        $hasResources = $fresh->hasResources;

        try {
            $this->disconnectDriverResources();
        } finally {
            $this->generation = $generation;
            $this->hasResources = $hasResources;
        }
    }
}

class FailingRollbackPdo extends PDO
{
    public bool $failNextRollback = false;

    public function rollBack(): bool
    {
        if ($this->failNextRollback) {
            $this->failNextRollback = false;

            throw new PDOException('Rollback failed.');
        }

        return parent::rollBack();
    }
}

class PoolMySqlConnection extends MySqlConnection
{
    public function rememberLastInsertId(int|string $lastInsertId): void
    {
        $this->lastInsertId = $lastInsertId;
    }
}

class CancellablePingConnection extends NeutralPoolConnection
{
    public ?CanceledException $cancellation = null;

    public ?int $coroutineId = null;

    public function __construct(
        int $generation,
        string $database,
        string $tablePrefix,
        array $config,
        private readonly Channel $pingStarted,
        private readonly Channel $blocker,
    ) {
        parent::__construct($generation, $database, $tablePrefix, $config);
    }

    public function ping(): bool
    {
        $this->coroutineId = EngineCoroutine::id();
        $this->pingStarted->push(true);

        try {
            $this->blocker->pop();
        } catch (CanceledException $exception) {
            $this->cancellation = $exception;
            throw $exception;
        }

        return true;
    }
}
