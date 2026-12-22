<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis\RedisPoolHeartbeatTest;

use Hypervel\ConnectionPool\Connection as BaseConnection;
use Hypervel\ConnectionPool\PoolOptions;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\ConnectionPool\Connection;
use Hypervel\Contracts\ConnectionPool\ConnectionPool;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Coordinator\Timer;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\Pool\RedisPool;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Redis\RedisSentinelFactory;
use Hypervel\Support\ClassInvoker;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis;
use RedisCluster;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_replace;
use function count;
use function hrtime;
use function Hypervel\Coroutine\run;
use function is_array;
use function is_int;

class RedisPoolHeartbeatTest extends TestCase
{
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    /**
     * @var InspectableRedisPool[]
     */
    protected array $pools = [];

    /**
     * Close the test pools and clean up the test environment.
     */
    protected function tearDown(): void
    {
        foreach ($this->pools as $pool) {
            run(fn () => $pool->close());
        }

        parent::tearDown();
    }

    public function testSynchronousPoolStartsMaintenanceWhenBorrowedByACommand(): void
    {
        $pool = $this->createPool(['heartbeat_interval' => 60.0, 'idle_check_interval' => 60.0]);
        $pool->start();
        $pool->borrow()->release();
        $this->assertSame(0, Timer::stats()['num']);

        for ($invocation = 0; $invocation < 2; ++$invocation) {
            try {
                run(function () use ($pool): void {
                    CoordinatorManager::initialize(Constants::COMMAND_EXIT);
                    try {
                        $pool->borrow()->release();
                        $this->assertSame(2, Timer::stats()['num']);
                    } finally {
                        CoordinatorManager::until(Constants::COMMAND_EXIT)->resume();
                    }

                    $pool->borrow()->release();
                });
            } finally {
                CoordinatorManager::clear(Constants::COMMAND_EXIT);
            }

            $this->assertSame(0, Timer::stats()['num']);
        }
    }

    public function testBorrowDuringWorkerExitDoesNotStartMaintenance(): void
    {
        $pool = $this->createPool(['heartbeat_interval' => 60.0, 'idle_check_interval' => 60.0]);
        $pool->start();
        $pool->borrow()->release();

        $createdCoroutines = null;
        run(function () use ($pool, &$createdCoroutines): void {
            CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
            try {
                $lastCoroutine = SwooleCoroutine::stats()['coroutine_last_cid'];
                $pool->borrow()->release();
                $createdCoroutines = SwooleCoroutine::stats()['coroutine_last_cid'] - $lastCoroutine;
            } finally {
                CoordinatorManager::clear(Constants::WORKER_EXIT);
            }
        });
        $this->assertSame(0, $createdCoroutines);
    }

    public function testDisabledHeartbeatDoesNotStartTimer(): void
    {
        run(function () {
            $pool = $this->createPool([
                'heartbeat_interval' => null,
            ]);
            $pool->start();

            $this->assertSame(0, $pool->heartbeatTimerCount());
        });
    }

    public function testEnabledHeartbeatStartsTimerAndCloseClearsIt(): void
    {
        run(function () {
            $pool = $this->createPool([
                'heartbeat_interval' => 60.0,
            ]);

            try {
                $this->assertSame(0, $pool->heartbeatTimerCount());
                $pool->start();
                $pool->start();
                $this->assertSame(1, $pool->heartbeatTimerCount());
            } finally {
                $pool->close();
            }

            $pool->start();

            $this->assertSame(0, $pool->heartbeatTimerCount());
        });
    }

    public function testHeartbeatStartupCanBeRetriedAfterTimerCreationFails(): void
    {
        run(function (): void {
            $pool = $this->createPool(['heartbeat_interval' => 60.0]);
            $property = new ReflectionProperty(RedisPool::class, 'heartbeatTimer');
            $timer = $property->getValue($pool);
            $failure = new RuntimeException('Timer creation failed.');
            $failingTimer = Double::for(Timer::class)->strict();
            $failingTimer->expects('tick')->throws($failure);
            $property->setValue($pool, $failingTimer);
            $caught = null;

            try {
                $pool->start();
            } catch (Throwable $exception) {
                $caught = $exception;
            } finally {
                $property->setValue($pool, $timer);
            }

            $this->assertSame($failure, $caught);

            try {
                $pool->start();
                $this->assertSame(1, $pool->heartbeatTimerCount());
            } finally {
                $pool->close();
            }
        });
    }

    public function testReentrantHeartbeatStartupCreatesOnlyOneTimer(): void
    {
        run(function (): void {
            $pool = $this->createPool(['heartbeat_interval' => 60.0]);
            FrameworkCoroutine::afterCreated(static fn () => $pool->start());

            try {
                $pool->start();
                $this->assertSame(1, $pool->heartbeatTimerCount());
            } finally {
                $pool->close();
            }
        });
    }

    public function testCloseDuringHeartbeatStartupClearsTheUnpublishedTimer(): void
    {
        run(function (): void {
            $pool = $this->createPool(['heartbeat_interval' => 60.0]);
            $timers = Timer::stats()['num'];
            FrameworkCoroutine::afterCreated(static fn () => $pool->close());

            try {
                $pool->start();
                $pool->start();

                $this->assertTrue($pool->isClosed());
                $this->assertSame(0, $pool->heartbeatTimerCount());
                $this->assertSame($timers, Timer::stats()['num']);
            } finally {
                $pool->close();
            }
        });
    }

    public function testHeartbeatTrimsExpiredIdleConnectionsToTheManagedCountFloor(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 3,
                'heartbeat_interval' => null,
                'max_idle_time' => 1.0,
            ]);

            $connections = [
                $pool->borrow(),
                $pool->borrow(),
                $pool->borrow(),
            ];

            foreach ($connections as $connection) {
                $connection->release();
                $this->ageReleasedConnection($connection);
            }

            $pool->runHeartbeatForTest();

            $this->assertSame(1, $pool->getManagedCount());
            $this->assertSame(1, $pool->getIdleCount());
        });
    }

    public function testHeartbeatDiscardsLifetimeExpiredIdleConnectionBeforeCheckingHeartbeat(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_lifetime' => 1.0,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);

            $connection->release();
            $this->ageConnectionGeneration($connection);

            $pool->runHeartbeatForTest();

            $this->assertSame(0, $connection->heartbeatChecks);
            $this->assertSame(0, $pool->getManagedCount());
            $this->assertSame(0, $pool->getIdleCount());
        });
    }

    public function testHeartbeatDoesNotRecycleBorrowedLifetimeExpiredConnection(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_lifetime' => 1.0,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);

            $client = $connection->nativeClientForTest();
            $this->ageConnectionGeneration($connection);

            $pool->runHeartbeatForTest();

            $connection->getConnection();

            $this->assertSame($client, $connection->nativeClientForTest());
            $this->assertSame(1, $pool->getManagedCount());
            $this->assertSame(0, $pool->getIdleCount());

            $connection->release();
        });
    }

    public function testNullIdleTimeoutKeepsAnAgedReleasedConnection(): void
    {
        run(function (): void {
            $pool = $this->createPool(['max_idle_time' => null]);
            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);
            $client = $connection->nativeClientForTest();
            $connection->release();

            (new ReflectionProperty(BaseConnection::class, 'lastReleaseTime'))->setValue($connection, 1.0);
            (new ReflectionProperty(BaseConnection::class, 'lastUseTime'))->setValue($connection, 1.0);

            $this->assertFalse($connection->isIdleExpired());
            $this->assertTrue($connection->check());
            $pool->runHeartbeatForTest();

            $nextConnection = $pool->borrow();

            try {
                $nextConnection->getConnection();
                $this->assertSame($connection, $nextConnection);
                $this->assertSame($client, $connection->nativeClientForTest());
                $this->assertSame(1, $connection->reconnectCount);
            } finally {
                $nextConnection->release();
            }
        });
    }

    public function testMaxLifetimeDisabledDoesNotRecycleAgedConnectionGeneration(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_lifetime' => null,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);
            $client = $connection->nativeClientForTest();

            $connection->release();
            $this->ageConnectionGeneration($connection);

            $nextConnection = $pool->borrow();
            $nextConnection->getConnection();

            $this->assertSame($connection, $nextConnection);
            $this->assertSame($client, $connection->nativeClientForTest());
            $this->assertSame(1, $connection->reconnectCount);

            $nextConnection->release();
        });
    }

    public function testHeartbeatRefreshedIdleConnectionIsReused(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_idle_time' => 1.0,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);
            $client = $connection->nativeClientForTest();

            $connection->release();
            $this->ageReleaseTimeButKeepLastUseFresh($connection);

            $nextConnection = $pool->borrow();
            $nextConnection->getConnection();

            $this->assertSame($connection, $nextConnection);
            $this->assertSame($client, $connection->nativeClientForTest());
            $this->assertSame(1, $connection->reconnectCount);

            $nextConnection->release();
        });
    }

    public function testLifetimeExpiredConnectionReconnectsBeforeReuse(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_lifetime' => 1.0,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);
            $client = $connection->nativeClientForTest();

            $connection->release();
            $this->ageConnectionGeneration($connection);

            $nextConnection = $pool->borrow();
            $nextConnection->getConnection();

            $this->assertSame($connection, $nextConnection);
            $this->assertNotSame($client, $connection->nativeClientForTest());
            $this->assertSame(2, $connection->reconnectCount);

            $nextConnection->release();
        });
    }

    public function testConnectionGenerationLifetimeIsJitteredWithinConfiguredUpperBound(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_lifetime' => 60.0,
            ]);

            $before = hrtime(true) / 1e9;
            $connection = $pool->borrow();
            $after = hrtime(true) / 1e9;
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);

            $createdAt = $connection->getCreatedAt();
            $lifetimeExpiresAt = (new ReflectionProperty(RedisConnection::class, 'lifetimeExpiresAt'))
                ->getValue($connection);

            $this->assertGreaterThanOrEqual($before, $createdAt);
            $this->assertLessThanOrEqual($after, $createdAt);
            $this->assertGreaterThanOrEqual(
                $createdAt + (60.0 * PoolOptions::MIN_LIFETIME_JITTER_BASIS / PoolOptions::LIFETIME_JITTER_SCALE),
                $lifetimeExpiresAt
            );
            $this->assertLessThanOrEqual($createdAt + 60.0, $lifetimeExpiresAt);
            $this->assertFalse($connection->isLifetimeExpired($lifetimeExpiresAt - 0.001));
            $this->assertTrue($connection->isLifetimeExpired($lifetimeExpiresAt));

            $connection->release();
        });
    }

    public function testFailedHeartbeatCheckDiscardsConnectionBelowMinimum(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ], FailingHeartbeatRedisPool::class);

            $connection = $pool->borrow();
            $connection->release();

            $pool->runHeartbeatForTest();

            $this->assertSame(0, $pool->getManagedCount());
            $this->assertSame(0, $pool->getIdleCount());
        });
    }

    public function testHeartbeatTimeoutWaitsForCleanupBeforeDiscarding(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'heartbeat_timeout' => 0.001,
            ], SlowHeartbeatRedisPool::class);

            $connection = $pool->borrow();
            $this->assertInstanceOf(SlowHeartbeatRedisConnection::class, $connection);
            $connection->release();

            $finished = false;
            $parent = Coroutine::create(static function () use ($pool, &$finished): void {
                $pool->runHeartbeatForTest();
                $finished = true;
            });

            try {
                $this->assertTrue($connection->cleanupStarted->pop(1));
                $this->assertFalse($finished);
                $this->assertSame(1, $pool->getManagedCount());
                $connection->releaseCleanup->push(true);
                FrameworkCoroutine::join([$parent->getId()], 1);
                $this->assertTrue($finished);
                $this->assertSame(0, $pool->getManagedCount());
                $this->assertSame(0, $pool->getIdleCount());
                $this->assertIsInt($connection->coroutineId);
                $this->assertFalse(Coroutine::exists($connection->coroutineId));
            } finally {
                $connection->blocker->close();
                $connection->releaseCleanup->close();
                FrameworkCoroutine::join([$parent->getId()], 1);
            }
        });
    }

    public function testHeartbeatThrowingCancellationStopsTheChildAndEscapes(): void
    {
        run(function (): void {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ], CancellableHeartbeatRedisPool::class);
            $connection = $pool->borrow();
            $this->assertInstanceOf(CancellableHeartbeatRedisConnection::class, $connection);
            $captured = null;

            $parent = Coroutine::create(function () use ($connection, &$captured): void {
                try {
                    $connection->heartbeatCheck(10.0);
                } catch (Throwable $exception) {
                    $captured = $exception;
                }
            });

            $this->assertTrue($connection->pingStarted->pop());
            $this->assertTrue(Coroutine::cancelById($parent->getId(), throwException: true));
            $this->assertInstanceOf(CanceledException::class, $captured);
            $this->assertInstanceOf(CanceledException::class, $connection->cancellation);
            $this->assertIsInt($connection->coroutineId);
            $this->assertFalse(Coroutine::exists($connection->coroutineId));

            $connection->release();
        });
    }

    public function testHeartbeatCancellationDuringStartupReportingStopsThePublishedChild(): void
    {
        run(function (): void {
            $handler = Double::for(ExceptionHandlerContract::class)->strict();
            Container::getInstance()->instance(ExceptionHandlerContract::class, $handler);
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ]);
            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);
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
                    $childCoroutineId = Coroutine::id();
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

            $canceller = Coroutine::create(static function () use ($reportStarted, &$parentCoroutineId): void {
                $reportStarted->pop();

                if (is_int($parentCoroutineId)) {
                    Coroutine::cancelById($parentCoroutineId, throwException: true);
                }
            });

            $parent = Coroutine::create(function () use ($connection, &$parentCoroutineId, &$parentCancellation): void {
                $parentCoroutineId = Coroutine::id();

                try {
                    $connection->heartbeatCheck(10.0);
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
                $this->assertSame(0, $connection->heartbeatChecks);
                $this->assertIsInt($childCoroutineId);
                $this->assertFalse(Coroutine::exists($childCoroutineId));
            } finally {
                $releaseCleanup->close();
                $releaseReport->push(true, 0.001);

                if (is_int($childCoroutineId) && Coroutine::exists($childCoroutineId)) {
                    Coroutine::cancelById($childCoroutineId, throwException: true);
                    FrameworkCoroutine::join([$childCoroutineId], 1);
                }

                $connection->release();
            }

            $this->assertFalse(Coroutine::exists($parent->getId()));
            $this->assertFalse(Coroutine::exists($canceller->getId()));
        });
    }

    public function testHeartbeatNonThrowingCancellationStopsTheChildAndEscapes(): void
    {
        run(function (): void {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ], CancellableHeartbeatRedisPool::class);
            $connection = $pool->borrow();
            $this->assertInstanceOf(CancellableHeartbeatRedisConnection::class, $connection);
            $captured = null;

            $parent = Coroutine::create(function () use ($connection, &$captured): void {
                try {
                    $connection->heartbeatCheck(10.0);
                } catch (Throwable $exception) {
                    $captured = $exception;
                }
            });

            $this->assertTrue($connection->pingStarted->pop());
            $this->assertTrue(Coroutine::cancelById($parent->getId()));
            $this->assertInstanceOf(CanceledException::class, $captured);
            $this->assertSame('Waiting for child coroutines was canceled.', $captured->getMessage());
            $this->assertInstanceOf(CanceledException::class, $connection->cancellation);
            $this->assertIsInt($connection->coroutineId);
            $this->assertFalse(Coroutine::exists($connection->coroutineId));

            $connection->release();
        });
    }

    public function testSuccessfulHeartbeatCheckAfterCloseDiscardsConnection(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ], ClosingHeartbeatRedisPool::class);

            $connection = $pool->borrow();
            $connection->release();

            $pool->runHeartbeatForTest();

            $this->assertSame(0, $pool->getManagedCount());
            $this->assertSame(0, $pool->getIdleCount());
        });
    }

    #[DataProvider('heartbeatCancellationPaths')]
    public function testHeartbeatCancellationDisposesOnceAndLeavesLaterIdleConnections(string $path): void
    {
        run(function () use ($path): void {
            $cancellation = new CanceledException('heartbeat canceled');
            $secondary = $path === 'evaluation with failed close'
                ? new RuntimeException('close failed')
                : new CanceledException('secondary close cancellation');
            $pool = $this->createPool([], CancellableDisposalRedisPool::class);
            $logger = Double::for(StdoutLoggerInterface::class)->strict();

            if ($path === 'evaluation with failed close') {
                $logger->expects('error')->with((string) $secondary);
            } else {
                $logger->expects('error')->never();
            }

            (new ClassInvoker($pool))->container->instance(StdoutLoggerInterface::class, $logger);
            $first = $pool->borrow();
            $later = $pool->borrow();
            $this->assertInstanceOf(CancellableDisposalRedisConnection::class, $first);
            $this->assertInstanceOf(CancellableDisposalRedisConnection::class, $later);

            if ($path === 'disposal') {
                $first->heartbeatResult = false;
                $first->closeFailure = $cancellation;
            } else {
                $first->heartbeatFailure = $cancellation;
                $first->closeFailure = $path === 'evaluation' ? null : $secondary;
            }

            $first->release();
            $later->release();
            $caught = null;

            try {
                $pool->runHeartbeatForTest();
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            $this->assertSame($cancellation, $caught);
            $this->assertSame(1, $first->closeCount);
            $this->assertSame(0, $later->closeCount);
            $this->assertSame(0, $later->heartbeatChecks);
            $this->assertSame(1, $pool->getManagedCount());
            $this->assertSame(1, $pool->getIdleCount());
        });
    }

    public static function heartbeatCancellationPaths(): array
    {
        return [
            ['evaluation'],
            ['evaluation with canceled close'],
            ['evaluation with failed close'],
            ['disposal'],
        ];
    }

    #[DataProvider('nativeCancellationModes')]
    public function testCanceledHeartbeatSweepStopsItsChildAndPreservesRemainingIdleConnections(bool $throwException): void
    {
        $observed = [];

        run(function () use ($throwException, &$observed): void {
            $pool = $this->createPool([], CancellableHeartbeatRedisPool::class);
            $first = $pool->borrow();
            $later = $pool->borrow();
            $first->release();
            $later->release();
            $caught = null;
            $parent = Coroutine::create(static function () use ($pool, &$caught): void {
                try {
                    $pool->runHeartbeatForTest();
                } catch (Throwable $exception) {
                    $caught = $exception;
                }
            });

            try {
                $observed['started'] = $first->pingStarted->pop(1.0);
                $observed['canceled'] = Coroutine::cancelById($parent->getId(), throwException: $throwException);
                $observed['exception'] = $caught;
                $observed['child_exception'] = $first->cancellation;
                $observed['child_running'] = Coroutine::exists($first->coroutineId);
                $observed['parent_running'] = Coroutine::exists($parent->getId());
                $observed['managed'] = $pool->getManagedCount();
                $observed['idle'] = $pool->getIdleCount();
                $observed['later_started'] = $later->coroutineId;
            } finally {
                if (Coroutine::exists($parent->getId())) {
                    Coroutine::cancelById($parent->getId(), throwException: true);
                    FrameworkCoroutine::join([$parent->getId()], 1.0);
                }

                $pool->close();
            }
        });

        $this->assertTrue($observed['started']);
        $this->assertTrue($observed['canceled']);
        $this->assertInstanceOf(CanceledException::class, $observed['exception']);
        $this->assertInstanceOf(CanceledException::class, $observed['child_exception']);
        $this->assertFalse($observed['child_running']);
        $this->assertFalse($observed['parent_running']);
        $this->assertSame(1, $observed['managed']);
        $this->assertSame(1, $observed['idle']);
        $this->assertNull($observed['later_started']);
    }

    public static function nativeCancellationModes(): array
    {
        return [[false], [true]];
    }

    public function testReleaseResetFailureReturnsInvalidConnectionToPool(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);

            $redis = Double::for(Redis::class)->strict();
            $redis->allows('getMode')->returns(Redis::ATOMIC);
            $redis->allows('close')->returns(true);
            $redis->expects('select')->with(2)->returns(true);
            $redis->expects('isConnected')->returns(true);
            $redis->expects('getDBNum')->returns(2);
            $redis->allows('getLastError')->returns(null);
            $redis->expects('select')->with(0)->throws(new RuntimeException('select failed'));
            $connection->setNativeClientForTest($redis);
            $connection->__call('select', [2]);

            $connection->release();

            $this->assertNull((new ReflectionProperty(RedisConnection::class, 'database'))->getValue($connection));
            $this->assertSame(1, $pool->getManagedCount());
            $this->assertSame(1, $pool->getIdleCount());

            $nextConnection = $pool->borrow();
            $nextConnection->getConnection();

            $this->assertSame($connection, $nextConnection);
            $this->assertSame(2, $connection->reconnectCount);

            $nextConnection->release();
        });
    }

    public function testWithConnectionReconnectsExpiredGenerationBeforeCallback(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_lifetime' => 1.0,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);
            $client = $connection->nativeClientForTest();
            $connection->release();
            $this->ageConnectionGeneration($connection);

            $redis = $this->createProxy($pool);

            $redis->withConnection(function (RedisConnection $heldConnection) use ($connection, $client) {
                $this->assertSame($connection, $heldConnection);
                $this->assertNotSame($client, $connection->nativeClientForTest());
                $this->assertSame(2, $connection->reconnectCount);
            });
        });
    }

    public function testPinnedConnectionDoesNotRecycleExpiredGenerationMidBorrow(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'max_lifetime' => 1.0,
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(HeartbeatRedisConnection::class, $connection);
            $connection->release();
            $this->ageConnectionGeneration($connection);

            $redis = $this->createProxy($pool);

            $redis->withPinnedConnection(function () use ($redis, $connection) {
                $contextConnection = CoroutineContext::get((fn (): string => $this->getContextKey())->call($redis));

                $this->assertSame($connection, $contextConnection);
                $this->assertSame(2, $connection->reconnectCount);

                $client = $connection->nativeClientForTest();
                $client->allows('getLastError')->returns(null);
                $client->expects('get')->with('first')->returns(false);
                $client->expects('get')->with('second')->returns(false);
                $this->ageConnectionGeneration($connection);

                $redis->get('first');
                $redis->get('second');

                $this->assertSame(2, $connection->reconnectCount);
                $this->assertSame($client, $connection->nativeClientForTest());
            });
        });
    }

    public function testClusterHeartbeatChecksAllMasters(): void
    {
        run(function () {
            $pool = $this->createPool([
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'heartbeat_interval' => null,
            ], ClusterHeartbeatRedisPool::class, [
                'cluster' => [
                    'enabled' => true,
                    'seeds' => ['tcp://127.0.0.1:6379'],
                ],
            ]);

            $connection = $pool->borrow();
            $this->assertInstanceOf(ClusterHeartbeatRedisConnection::class, $connection);
            $connection->release();

            $pool->runHeartbeatForTest();

            $this->assertSame([
                ['127.0.0.1', 6379],
                ['127.0.0.2', 6379],
            ], $connection->clusterClient->pingedMasters);
            $this->assertSame(1, $pool->getManagedCount());
            $this->assertSame(1, $pool->getIdleCount());
        });
    }

    /**
     * Create and track a test pool.
     *
     * @param array<string, mixed> $poolOptions
     * @param array<string, mixed> $config
     */
    protected function createPool(array $poolOptions = [], string $poolClass = InspectableRedisPool::class, array $config = []): InspectableRedisPool
    {
        $connectionConfig = array_replace([
            'host' => '127.0.0.1',
            'port' => 6379,
            'database' => 0,
            'timeout' => null,
            'cluster' => ['enabled' => false],
            'pool' => [
                'min_retained_connections' => 1,
                'max_connections' => 2,
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat_interval' => null,
                'heartbeat_timeout' => 1.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => null,
                ...$poolOptions,
            ],
        ], $config);

        $container = new Container;
        $redisConfig = Double::for(RedisConfig::class)->strict();
        $redisConfig->expects('connectionConfig')->with('heartbeat_test')->returns($connectionConfig);
        $container->instance(RedisConfig::class, $redisConfig);

        $pool = new $poolClass($container, 'heartbeat_test');
        $this->pools[] = $pool;

        return $pool;
    }

    /**
     * Create a proxy backed by the test pool.
     */
    protected function createProxy(RedisPool $pool): RedisProxy
    {
        $poolManager = Double::for(new PoolManager(new Container))->passthru();
        $poolManager->allows('pool')->with('heartbeat_test')->returns($pool);

        return new RedisProxy(
            $poolManager,
            'heartbeat_test',
            Double::for(RedisSentinelFactory::class)->strict(),
        );
    }

    /**
     * Age the release and last-use timestamps.
     */
    protected function ageReleasedConnection(RedisConnection $connection): void
    {
        (new ReflectionProperty(BaseConnection::class, 'lastReleaseTime'))->setValue($connection, hrtime(true) / 1e9 - 5.0);
        (new ReflectionProperty(BaseConnection::class, 'lastUseTime'))->setValue($connection, hrtime(true) / 1e9 - 5.0);
    }

    /**
     * Expire the current connection generation.
     */
    protected function ageConnectionGeneration(RedisConnection $connection): void
    {
        (new ReflectionProperty(RedisConnection::class, 'createdAt'))->setValue($connection, hrtime(true) / 1e9 - 5.0);

        $lifetimeExpiresAt = new ReflectionProperty(RedisConnection::class, 'lifetimeExpiresAt');

        if ($lifetimeExpiresAt->getValue($connection) !== null) {
            $lifetimeExpiresAt->setValue($connection, hrtime(true) / 1e9 - 1.0);
        }
    }

    /**
     * Age the release timestamp while preserving recent activity.
     */
    protected function ageReleaseTimeButKeepLastUseFresh(RedisConnection $connection): void
    {
        (new ReflectionProperty(BaseConnection::class, 'lastReleaseTime'))->setValue($connection, hrtime(true) / 1e9 - 5.0);
        (new ReflectionProperty(BaseConnection::class, 'lastUseTime'))->setValue($connection, hrtime(true) / 1e9);
    }
}

class InspectableRedisPool extends RedisPool
{
    /**
     * Run the pool heartbeat.
     */
    public function runHeartbeatForTest(): void
    {
        $this->heartbeat();
    }

    /**
     * Get the number of heartbeat timer coroutines.
     */
    public function heartbeatTimerCount(): int
    {
        $timer = (new ReflectionProperty(RedisPool::class, 'heartbeatTimer'))->getValue($this);

        return $timer === null ? 0 : count((new ClassInvoker($timer))->coroutines);
    }

    /**
     * Create a connection for the heartbeat test.
     */
    protected function createConnection(): Connection
    {
        return new HeartbeatRedisConnection($this->container, $this, $this->config);
    }
}

class HeartbeatRedisConnection extends RedisConnection
{
    public int $reconnectCount = 0;

    public int $heartbeatChecks = 0;

    public bool $heartbeatResult = true;

    public bool $useNativeHeartbeat = false;

    /**
     * Create a heartbeat test connection.
     */
    public function __construct(Container $container, ConnectionPool $pool, array $config)
    {
        parent::__construct($container, $pool, $config);

        $this->reconnect();
    }

    /**
     * Create a fresh native client and mark the connection reconnected.
     */
    public function reconnect(): bool
    {
        $redis = Double::for(Redis::class)->strict();
        $redis->allows('isConnected')->returns(true);
        $redis->allows('getDBNum')->returns($this->config['database']);
        $redis->allows('getLastError')->returns(null);
        $redis->allows('getMode')->returns(Redis::ATOMIC);
        $redis->allows('close')->returns(true);
        $this->connection = $redis;
        ++$this->reconnectCount;
        $this->markReconnected();

        return true;
    }

    /**
     * Replace the native client.
     */
    public function setNativeClientForTest(Redis $redis): void
    {
        $this->connection = $redis;
    }

    /**
     * Get the active native client.
     */
    public function nativeClientForTest(): Redis
    {
        $this->getConnection();

        $this->assertNativeClientForTest();

        return $this->connection;
    }

    /**
     * Perform the configured heartbeat check.
     */
    protected function pingForHeartbeat(): bool
    {
        if ($this->useNativeHeartbeat) {
            return parent::pingForHeartbeat();
        }

        ++$this->heartbeatChecks;

        return $this->heartbeatResult;
    }

    /**
     * Ensure the active client is a Redis instance.
     */
    private function assertNativeClientForTest(): void
    {
        if (! $this->connection instanceof Redis) {
            throw new RuntimeException('Expected native Redis client.');
        }
    }
}

class CancellableDisposalRedisPool extends InspectableRedisPool
{
    /**
     * Create a connection for the heartbeat test.
     */
    protected function createConnection(): Connection
    {
        return new CancellableDisposalRedisConnection($this->container, $this, $this->config);
    }
}

class CancellableDisposalRedisConnection extends HeartbeatRedisConnection
{
    public ?Throwable $heartbeatFailure = null;

    public ?Throwable $closeFailure = null;

    public int $closeCount = 0;

    /**
     * Record the heartbeat and return or throw its configured result.
     */
    public function heartbeatCheck(float $timeout): bool
    {
        ++$this->heartbeatChecks;

        if ($this->heartbeatFailure !== null) {
            throw $this->heartbeatFailure;
        }

        return $this->heartbeatResult;
    }

    /**
     * Close the test connection.
     */
    public function close(): bool
    {
        ++$this->closeCount;
        parent::close();

        if ($this->closeFailure !== null) {
            throw $this->closeFailure;
        }

        return true;
    }
}

class FailingHeartbeatRedisPool extends InspectableRedisPool
{
    /**
     * Create a connection for the heartbeat test.
     */
    protected function createConnection(): Connection
    {
        $connection = new HeartbeatRedisConnection($this->container, $this, $this->config);
        $connection->heartbeatResult = false;

        return $connection;
    }
}

class SlowHeartbeatRedisPool extends InspectableRedisPool
{
    /**
     * Create a connection for the heartbeat test.
     */
    protected function createConnection(): Connection
    {
        return new SlowHeartbeatRedisConnection($this->container, $this, $this->config);
    }
}

class CancellableHeartbeatRedisPool extends InspectableRedisPool
{
    /**
     * Create a connection for the heartbeat test.
     */
    protected function createConnection(): Connection
    {
        return new CancellableHeartbeatRedisConnection($this->container, $this, $this->config);
    }
}

class CancellableHeartbeatRedisConnection extends HeartbeatRedisConnection
{
    public Channel $pingStarted;

    public Channel $blocker;

    public ?CanceledException $cancellation = null;

    public ?int $coroutineId = null;

    /**
     * Create a heartbeat test connection.
     */
    public function __construct(Container $container, ConnectionPool $pool, array $config)
    {
        parent::__construct($container, $pool, $config);

        $this->pingStarted = new Channel(1);
        $this->blocker = new Channel(1);
    }

    /**
     * Perform the configured heartbeat check.
     */
    protected function pingForHeartbeat(): bool
    {
        $this->coroutineId = Coroutine::id();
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

class SlowHeartbeatRedisConnection extends HeartbeatRedisConnection
{
    public ?int $coroutineId = null;

    public Channel $blocker;

    public Channel $cleanupStarted;

    public Channel $releaseCleanup;

    /**
     * Create a heartbeat test connection.
     */
    public function __construct(Container $container, ConnectionPool $pool, array $config)
    {
        parent::__construct($container, $pool, $config);

        $this->blocker = new Channel(1);
        $this->cleanupStarted = new Channel(1);
        $this->releaseCleanup = new Channel(1);
    }

    /**
     * Perform the configured heartbeat check.
     */
    protected function pingForHeartbeat(): bool
    {
        $this->coroutineId = Coroutine::id();

        try {
            $this->blocker->pop();
        } finally {
            $this->cleanupStarted->push(true);
            $this->releaseCleanup->pop();
        }

        return true;
    }
}

class ClosingHeartbeatRedisPool extends InspectableRedisPool
{
    /**
     * Create a connection for the heartbeat test.
     */
    protected function createConnection(): Connection
    {
        return new ClosingHeartbeatRedisConnection($this->container, $this, $this->config);
    }
}

class ClosingHeartbeatRedisConnection extends HeartbeatRedisConnection
{
    /**
     * Perform the configured heartbeat check.
     */
    protected function pingForHeartbeat(): bool
    {
        $this->pool->close();

        return true;
    }
}

class ClusterHeartbeatRedisPool extends InspectableRedisPool
{
    /**
     * Create a connection for the heartbeat test.
     */
    protected function createConnection(): Connection
    {
        return new ClusterHeartbeatRedisConnection($this->container, $this, $this->config);
    }
}

class ClusterHeartbeatRedisConnection extends HeartbeatRedisConnection
{
    public TestHeartbeatRedisClusterClient $clusterClient;

    /**
     * Create a fresh native client and mark the connection reconnected.
     */
    public function reconnect(): bool
    {
        $redis = new TestHeartbeatRedisClusterClient([
            ['127.0.0.1', 6379],
            ['127.0.0.2', 6379],
        ]);
        $this->clusterClient = $redis;
        $this->connection = $redis;
        $this->useNativeHeartbeat = true;
        ++$this->reconnectCount;
        $this->markReconnected();

        return true;
    }
}

class TestHeartbeatRedisClusterClient extends RedisCluster
{
    /**
     * @var array<int, array{0: string, 1: int}>
     */
    public array $pingedMasters = [];

    /**
     * Create a cluster client with the configured masters.
     *
     * @param array<int, array{0: string, 1: int}> $masters
     */
    public function __construct(private array $masters)
    {
    }

    /**
     * Get the configured cluster masters.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    public function _masters(): array
    {
        return $this->masters;
    }

    /**
     * Record the master being pinged.
     */
    public function ping(array|string $key_or_address, ?string $message = null): mixed
    {
        if (is_array($key_or_address)) {
            $this->pingedMasters[] = $key_or_address;
        }

        return true;
    }

    /**
     * Close the test connection.
     */
    public function close(): bool
    {
        return true;
    }
}
