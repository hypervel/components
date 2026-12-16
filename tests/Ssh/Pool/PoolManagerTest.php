<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Pool;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Coordinator\Timer;
use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Algorithms\Cipher;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Exceptions\AuthenticationException;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Pool\PooledConnection;
use Hypervel\Ssh\Pool\PoolManager;
use Hypervel\Ssh\Pool\SshPool;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Ssh\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Server;
use Throwable;

use function array_column;
use function array_sum;
use function Hypervel\Coroutine\parallel;
use function sort;
use function usleep;

#[WithConfig('ssh.max_pooled_sessions', 1)]
#[WithConfig('ssh.governance.per_target_concurrency', 0)]
#[WithConfig('ssh.governance.per_group_concurrency', 0)]
class PoolManagerTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert pool keys isolate every security and negotiation dimension.
     */
    public function testPoolKeyIsolatesSecurityAndNegotiationDimensions(): void
    {
        $poolManager = $this->app->make(PoolManager::class);
        $manager = $this->app->make(SshManager::class);

        $route = fn (PendingConnection $bastion): PendingConnection => $manager
            ->to('node.internal')
            ->as('deploy')
            ->usingPassword('secret')
            ->group('tenant:1')
            ->through($bastion);
        $bastion = fn (): PendingConnection => $manager
            ->to('bastion.internal')
            ->as('jump')
            ->usingPassword('bastion-secret')
            ->group('tenant:1');
        $base = $route($bastion());
        $same = $route($bastion());
        $variants = [
            'destination host' => $manager->to('other.internal')->as('deploy')->usingPassword('secret')->group('tenant:1')->through($bastion()),
            'destination port' => $route($bastion())->port(2222),
            'destination username' => $manager->to('node.internal')->as('other')->usingPassword('secret')->group('tenant:1')->through($bastion()),
            'destination credential' => $manager->to('node.internal')->as('deploy')->usingPassword('other')->group('tenant:1')->through($bastion()),
            'destination group' => $manager->to('node.internal')->as('deploy')->usingPassword('secret')->group('tenant:2')->through($bastion()),
            'destination policy' => $route($bastion())->withoutHostKeyVerification(),
            'destination fingerprint' => $route($bastion())->verifyFingerprint('destination-fingerprint'),
            'destination algorithms' => $route($bastion())->algorithms(fn ($algorithms) => $algorithms->ciphers(Cipher::Aes256Ctr)),
            'bastion host' => $route($manager->to('other-bastion.internal')->as('jump')->usingPassword('bastion-secret')->group('tenant:1')),
            'bastion port' => $route($bastion()->port(2222)),
            'bastion username' => $route($manager->to('bastion.internal')->as('other')->usingPassword('bastion-secret')->group('tenant:1')),
            'bastion credential' => $route($manager->to('bastion.internal')->as('jump')->usingPassword('other')->group('tenant:1')),
            'bastion group' => $route($manager->to('bastion.internal')->as('jump')->usingPassword('bastion-secret')->group('tenant:2')),
            'bastion policy' => $route($bastion()->withoutHostKeyVerification()),
            'bastion fingerprint' => $route($bastion()->verifyFingerprint('bastion-fingerprint')),
            'bastion algorithms' => $route($bastion()->algorithms(fn ($algorithms) => $algorithms->ciphers(Cipher::Aes256Ctr))),
            'bastion connect timeout' => $route($bastion()->connectTimeout(11)),
            'bastion authentication timeout' => $route($bastion()->authTimeout(12)),
            'nested bastion' => $route($bastion()->through($manager->to('outer-bastion.internal')->as('outer'))),
        ];

        $this->assertSame($poolManager->key($base), $poolManager->key($same));

        foreach ($variants as $dimension => $variant) {
            $this->assertNotSame($poolManager->key($base), $poolManager->key($variant), $dimension);
        }

        $this->assertNotSame($poolManager->key($base, 'default'), $poolManager->key($base, 'hot-nodes'));
    }

    /**
     * Assert pool identity excludes logical-operation and profile-owned establishment state.
     */
    public function testPoolKeyExcludesPerOperationAndRootProfileState(): void
    {
        $poolManager = $this->app->make(PoolManager::class);
        $manager = $this->app->make(SshManager::class);
        $base = $manager->to('node.internal')->as('deploy')->through($manager->to('bastion.internal'));
        $variant = $manager->to('node.internal')
            ->as('deploy')
            ->through($manager->to('bastion.internal'))
            ->operationId('operation-id')
            ->correlationId('correlation-id')
            ->timeout(17)
            ->readTimeout(19)
            ->connectTimeout(21)
            ->authTimeout(23)
            ->limits(new GovernanceLimits(perTarget: 1, perGroup: 2, rate: 3, rateWindow: 4, fanout: 5));

        $this->assertSame($poolManager->key($base), $poolManager->key($variant));

        $this->app->make('config')->set('ssh.defaults.connect_timeout', 31);
        $this->app->make('config')->set('ssh.defaults.auth_timeout', 37);

        $this->assertSame($poolManager->key($base), $poolManager->key($variant));
    }

    /**
     * Assert equal explicit bastion timeouts share one physical identity.
     */
    public function testEqualBastionTimeoutsSharePoolIdentity(): void
    {
        $poolManager = $this->app->make(PoolManager::class);
        $manager = $this->app->make(SshManager::class);
        $first = $manager->to('node.internal')->through(
            $manager->to('bastion.internal')->connectTimeout(11)->authTimeout(13),
        );
        $second = $manager->to('node.internal')->through(
            $manager->to('bastion.internal')->connectTimeout(11)->authTimeout(13),
        );
        $firstWithDefaults = $manager->to('node.internal')->through($manager->to('bastion.internal'));
        $secondWithDefaults = $manager->to('node.internal')->through($manager->to('bastion.internal'));

        $this->assertSame($poolManager->key($first), $poolManager->key($second));
        $this->assertSame($poolManager->key($firstWithDefaults), $poolManager->key($secondWithDefaults));
    }

    /**
     * Assert a custom verifier anywhere in the route disables warm pooling.
     */
    public function testCustomHostKeyVerifierAtAnyDepthDoesNotSupportPooling(): void
    {
        $poolManager = $this->app->make(PoolManager::class);
        $manager = $this->app->make(SshManager::class);

        $this->assertFalse($poolManager->supportsPooling(
            $manager->to('node.internal')->verifyHostKeyUsing(fn () => true),
        ));
        $this->assertFalse($poolManager->supportsPooling(
            $manager->to('node.internal')->through(
                $manager->to('bastion.internal')->verifyHostKeyUsing(fn () => true),
            ),
        ));
        $this->assertTrue($poolManager->supportsPooling(
            $manager->to('node.internal')->through($manager->to('bastion.internal')),
        ));
    }

    /**
     * Assert custom host-key verifiers force fresh connections.
     */
    public function testCustomHostKeyVerifierDoesNotUsePool(): void
    {
        $connection = new PoolManagerTestConnection;
        $this->app->make(SshManager::class)->extend(
            'swoole',
            fn () => new PoolManagerTestDriver($connection),
        );

        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingPassword('secret')
            ->verifyHostKeyUsing(fn () => true)
            ->pooled();

        $result = $pendingConnection->session(fn (Session $session) => $session->run('uptime'));
        $pool = $this->app->make(PoolManager::class)->pool(
            $pendingConnection,
            $this->app->make(SshManager::class)->driver(),
        );

        $this->assertTrue($result->successful());
        $this->assertSame(1, $connection->disconnects);
        $this->assertSame(0, $pool->getIdleCount());
    }

    /**
     * Assert pooled sessions are released back to the pool instead of disconnected.
     */
    public function testPooledSessionReleasesConnectionBackToPool(): void
    {
        $connection = new PoolManagerTestConnection;
        $this->app->make(SshManager::class)->extend(
            'swoole',
            fn () => new PoolManagerTestDriver($connection),
        );

        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingPassword('secret')
            ->pooled();

        $result = $pendingConnection->session(fn (Session $session) => $session->run('uptime'));
        $pool = $this->app->make(PoolManager::class)->pool(
            $pendingConnection,
            $this->app->make(SshManager::class)->driver(),
        );

        $this->assertTrue($result->successful());
        $this->assertSame(['uptime'], $connection->commands);
        $this->assertSame(0, $connection->disconnects);
        $this->assertSame(1, $pool->getIdleCount());
    }

    #[WithConfig('ssh.pools.default.idle_check_interval', 60.0)]
    public function testManagerRejectsIdleMonitoringBeforeAcquiringResources(): void
    {
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);
        $pendingConnection = $manager->to('node.internal')->usingPassword('secret')->pooled();
        $timers = Timer::stats()['num'];

        try {
            $poolManager->pool($pendingConnection, $driver);
            $this->fail('SSH pools must reject generic idle monitoring.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'SSH pool option [idle_check_interval] is unsupported because health checks require an active checkout.',
                $exception->getMessage(),
            );
        }

        $this->assertSame($timers, Timer::stats()['num']);
        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertSame([], $connections);

        config(['ssh.pools.default.idle_check_interval' => null]);
        $pool = $poolManager->pool($pendingConnection, $driver);

        try {
            $borrowed = $this->checkout($pool);
            $borrowed->release();
            $this->assertCount(1, $connections);
        } finally {
            if (isset($borrowed) && $pool->getBorrowedCount() > 0) {
                $pool->discard($borrowed);
            }

            $poolManager->purgeAll();
        }

        $this->assertSame($timers, Timer::stats()['num']);
        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    public function testDirectlyConstructedPoolRejectsIdleMonitoring(): void
    {
        $driver = Double::for(Driver::class)->strict();
        $driver->expects('connect')->never();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSH pool option [idle_check_interval] is unsupported because health checks require an active checkout.');

        new SshPool(
            container: $this->app,
            name: 'unsupported-idle-check',
            poolManager: $this->app->make(PoolManager::class),
            pendingConnection: $this->app->make(SshManager::class)->to('node.internal'),
            driver: $driver,
            config: ['auth_timeout' => 10, 'idle_check_interval' => 60.0],
        );
    }

    #[DataProvider('disabledIdleMonitoringOptions')]
    public function testWarmConnectionsAreReusedWithoutIdleMonitoring(array $options): void
    {
        config(['ssh.pools.reuse' => $options]);
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $poolManager = $this->app->make(PoolManager::class);
        $pendingConnection = $this->app->make(SshManager::class)->to('node.internal');
        $timers = Timer::stats()['num'];
        $pool = $poolManager->pool($pendingConnection, $driver, 'reuse');

        try {
            $this->assertNull($pool->getOptions()->idleCheckInterval);
            $this->assertSame($timers, Timer::stats()['num']);
            $borrowed = $this->checkout($pool);
            $borrowed->release();
            $first = $borrowed;
            $borrowed = $this->checkout($pool);
            $this->assertSame($first, $borrowed);
            $this->assertCount(1, $connections);
            $this->assertSame(0, $connections[0]->disconnects);
            $this->assertSame($timers, Timer::stats()['num']);
            $borrowed->release();
        } finally {
            if (isset($borrowed) && $pool->getBorrowedCount() > 0) {
                $pool->discard($borrowed);
            }

            $poolManager->purgeAll();
        }

        $this->assertSame($timers, Timer::stats()['num']);
        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    /**
     * Provide omitted and explicitly disabled idle monitoring options.
     */
    public static function disabledIdleMonitoringOptions(): array
    {
        return [
            'omitted' => [[]],
            'explicit null' => [['idle_check_interval' => null]],
        ];
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    public function testPooledReleaseQuiescesRefresherBeforeDiscardAndGovernanceRelease(bool $canceled, bool $lost): void
    {
        $commandStarted = new Channel(1);
        $finishCommand = new Channel(1);
        $refreshStarted = new Channel(1);
        $finishRefresh = new Channel(1);
        $operationCompleted = new Channel(1);
        $connection = new PoolManagerRefreshConnection($commandStarted, $finishCommand);
        $lease = new PoolManagerRefreshableLease($refreshStarted, $finishRefresh, $lost);
        $this->app->instance(ConnectionGovernor::class, new PoolManagerRefreshGovernor($lease));
        $this->app->make(SshManager::class)->extend(
            'swoole',
            fn () => new PoolManagerTestDriver($connection),
        );
        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->pooled();
        $pool = $this->app->make(PoolManager::class)->pool(
            $pendingConnection,
            $this->app->make(SshManager::class)->driver(),
        );
        $operationFailure = null;

        $child = Coroutine::create(function () use ($pendingConnection, $operationCompleted, &$operationFailure): void {
            try {
                $pendingConnection->run('uptime');
            } catch (Throwable $exception) {
                $operationFailure = $exception;
            } finally {
                $operationCompleted->push(true);
            }
        });

        try {
            $this->assertTrue($commandStarted->pop(1));
            $this->assertTrue($refreshStarted->pop(2));

            $finishCommand->push(true);
            Coroutine::sleep(0.001);
            if ($canceled) {
                EngineCoroutine::cancelById($child, true);
            }

            $this->assertSame(0, $pool->getIdleCount());
            $this->assertSame(0, $lease->releaseAttempts);
            $this->assertSame(0, $operationCompleted->length());

            $lease->releasedUsing = fn (): array => [
                $pool->getManagedCount(),
                $pool->getIdleCount(),
                $this->app->make(PoolManager::class)->getSessionReservationCount(),
            ];
            $finishRefresh->close();

            $this->assertTrue($operationCompleted->pop(1));
            if ($canceled) {
                $this->assertInstanceOf(CanceledException::class, $operationFailure);
            } else {
                $this->assertNull($operationFailure);
            }
            $count = $lost ? 0 : 1;
            $this->assertSame([$count, $count, $count], $lease->stateAtRelease);
            $this->assertSame(1, $lease->releaseAttempts);
            $this->assertSame($count, $pool->getManagedCount());
            $this->assertSame($count, $pool->getIdleCount());
        } finally {
            $finishCommand->close();
            $finishRefresh->close();
            Coroutine::join([$child]);
            $pool->close();
        }
    }

    /**
     * Assert pooled sessions with open terminals are closed on release.
     */
    public function testPooledSessionWithOpenTerminalClosesOnRelease(): void
    {
        $connection = new PoolManagerLiveChannelConnection;
        $this->app->make(SshManager::class)->extend(
            'swoole',
            fn () => new PoolManagerTestDriver($connection),
        );

        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingPassword('secret')
            ->pooled();

        $terminal = $pendingConnection->session(fn (Session $session): Terminal => $session->terminal());

        $this->assertSame(1, $connection->disconnects);
        $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());

        $terminal->close();
    }

    /**
     * Assert pooled sessions with open tunnels are closed on release.
     */
    public function testPooledSessionWithOpenTunnelClosesOnRelease(): void
    {
        $connection = new PoolManagerLiveChannelConnection;
        $this->app->make(SshManager::class)->extend(
            'swoole',
            fn () => new PoolManagerTestDriver($connection),
        );

        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingPassword('secret')
            ->pooled();

        $tunnel = $pendingConnection->session(
            fn (Session $session): Tunnel => $session->tunnel('127.0.0.1', 5432),
        );

        $this->assertSame(1, $connection->disconnects);
        $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());

        $tunnel->close();
    }

    /**
     * Assert worker reservations are exact at a finite cap and still counted when uncapped.
     */
    public function testWorkerSessionReservationsAreExact(): void
    {
        $poolManager = $this->app->make(PoolManager::class);

        $this->assertTrue($poolManager->tryReserveSession());
        $this->assertFalse($poolManager->tryReserveSession());
        $this->assertSame(1, $poolManager->getSessionReservationCount());

        $poolManager->releaseSessionReservation();

        $this->assertSame(0, $poolManager->getSessionReservationCount());

        $this->app->make('config')->set('ssh.max_pooled_sessions', 0);

        $this->assertTrue($poolManager->tryReserveSession());
        $this->assertTrue($poolManager->tryReserveSession());
        $this->assertSame(2, $poolManager->getSessionReservationCount());

        $poolManager->releaseSessionReservation();
        $poolManager->releaseSessionReservation();

        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    /**
     * Assert concurrent first connections cannot exceed the worker cap.
     */
    public function testConcurrentFirstConnectionsCannotExceedWorkerCap(): void
    {
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections, connectDelay: 10_000);
        $this->app->make(SshManager::class)->extend('swoole', fn () => $driver);
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);

        $results = parallel([
            fn (): string => $this->runAgainstWorkerCap($manager->to('node-a.internal')->pooled()),
            fn (): string => $this->runAgainstWorkerCap($manager->to('node-b.internal')->pooled()),
        ]);

        sort($results);

        $this->assertSame(['connected', 'exhausted'], $results);
        $this->assertCount(1, $connections);
        $this->assertSame(1, $poolManager->getSessionReservationCount());

        $poolManager->purgeAll();

        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    /**
     * Assert a yielding eviction cannot permit a worker-cap overshoot.
     */
    public function testYieldingEvictionCannotExceedWorkerCap(): void
    {
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections, disconnectDelay: 10_000);
        $this->app->make(SshManager::class)->extend('swoole', fn () => $driver);
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);

        $manager->to('node-a.internal')->pooled()->run('first');

        $results = parallel([
            fn (): string => $this->runAgainstWorkerCap($manager->to('node-b.internal')->pooled()),
            fn (): string => $this->runAgainstWorkerCap($manager->to('node-c.internal')->pooled()),
        ]);

        sort($results);

        $this->assertSame(['connected', 'exhausted'], $results);
        $this->assertCount(2, $connections);
        $this->assertSame(1, $poolManager->getSessionReservationCount());

        $poolManager->purgeAll();

        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    /**
     * Assert pooled-wrapper construction failure rolls back its reservation and registry entry.
     */
    public function testConnectionWrapperConstructionFailureRestoresReservation(): void
    {
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $manager = $this->app->make(SshManager::class);
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('has')->with(StdoutLoggerInterface::class)->returns(true);
        $container->expects('make')->with(StdoutLoggerInterface::class)->throws(new RuntimeException('logger unavailable'));
        $poolManager = new PoolManager($container->instance(), $this->app->make('config'));
        $pendingConnection = $manager->to('node.internal')->pooled();
        $pool = $poolManager->pool($pendingConnection, $driver);

        try {
            $pool->borrow();
            $this->fail('Expected pooled-wrapper construction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('logger unavailable', $exception->getMessage());
            $this->assertSame(0, $poolManager->getSessionReservationCount());
        }

        $this->assertNotSame($pool, $poolManager->pool($pendingConnection, $driver));
    }

    public function testAuthenticationFailureIsNotRetriedAndRestoresReservation(): void
    {
        $failure = new AuthenticationException('authentication failed');
        $driver = Double::for(Driver::class)->strict();
        $driver->expects('connect')->throws($failure);
        $manager = $this->app->make(SshManager::class);
        $manager->extend('swoole', fn () => $driver);
        $poolManager = $this->app->make(PoolManager::class);
        $pendingConnection = $manager->to('node.internal')->as('deploy')->usingPassword('secret')->pooled();
        $pool = $poolManager->pool($pendingConnection, $driver);
        $caught = null;

        try {
            try {
                $pendingConnection->run('uptime');
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            $this->assertSame($failure, $caught);
            $this->assertSame(0, $poolManager->getSessionReservationCount());
            $this->assertSame(0, $pool->getManagedCount());
            $this->assertSame(0, $pool->getBorrowedCount());
        } finally {
            $poolManager->purgeAll();
        }
    }

    /**
     * Assert an in-flight pool checkout prevents the pool from being pruned.
     */
    public function testBlockedCheckoutPreventsPoolPruning(): void
    {
        $this->app->make('config')->set('ssh.max_pooled_sessions', 2);
        $this->app->make('config')->set('ssh.pools.default.max_connections', 1);
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);
        $pendingConnection = $manager->to('node.internal')->pooled();
        $pool = $poolManager->pool($pendingConnection, $driver);
        $borrowed = $pool->borrow();
        $completed = new Channel(1);
        $replacement = null;
        $failure = null;

        Coroutine::create(function () use ($pool, $completed, &$replacement, &$failure): void {
            try {
                $replacement = $pool->borrow();
            } catch (RuntimeException $exception) {
                $failure = $exception;
            } finally {
                $completed->push(true);
            }
        });

        $this->assertSame(1, $pool->getWaitingCount());
        $pool->discard($borrowed);
        $this->assertTrue($completed->pop(1));

        $this->assertNull($failure);
        $this->assertInstanceOf(PooledConnection::class, $replacement);
        $this->assertSame($pool, $poolManager->pool($pendingConnection, $driver));

        $pool->release($replacement);
        $pool->close();

        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    /**
     * Assert SSH-specific pool authentication timeouts are finite and positive.
     */
    #[DataProvider('invalidAuthenticationTimeouts')]
    public function testPoolRejectsInvalidAuthenticationTimeout(mixed $authTimeout): void
    {
        $connections = [];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSH pool option [auth_timeout] must be a finite number greater than 0.');

        new SshPool(
            container: $this->app,
            name: 'invalid-auth-timeout',
            poolManager: $this->app->make(PoolManager::class),
            pendingConnection: $this->app->make(SshManager::class)->to('node.internal'),
            driver: new PoolManagerBudgetDriver($connections),
            config: ['auth_timeout' => $authTimeout],
        );
    }

    /**
     * Provide invalid pool authentication timeouts.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidAuthenticationTimeouts(): array
    {
        return [
            'missing' => [null],
            'numeric string' => ['10'],
            'zero' => [0],
            'not finite' => [INF],
        ];
    }

    /**
     * Assert discarding a checked-out session releases pool capacity.
     */
    public function testDiscardedSessionClosesAndRestoresPoolCapacity(): void
    {
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingPassword('secret');
        $pool = new SshPool(
            container: $this->app,
            name: 'discard-test',
            poolManager: $this->app->make(PoolManager::class),
            pendingConnection: $pendingConnection,
            driver: $driver,
            config: ['max_connections' => 1, 'min_retained_connections' => 0, 'auth_timeout' => 10],
        );
        $connection = $this->checkout($pool);

        $this->assertSame(1, $this->app->make(PoolManager::class)->getSessionReservationCount());

        $pool->discard($connection);

        $this->assertSame(1, $connections[0]->disconnects);
        $this->assertSame(0, $pool->getManagedCount());
        $this->assertSame(0, $pool->getIdleCount());
        $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());

        $replacement = $this->checkout($pool);

        $this->assertNotSame($connection, $replacement);
        $this->assertSame(1, $pool->getManagedCount());
        $pool->release($replacement);
    }

    #[DataProvider('failedDisposalModes')]
    public function testFailedDisconnectReleasesOwnedReservations(string $mode, bool $canceled): void
    {
        config(['ssh.max_pooled_sessions' => 2]);
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $poolManager = $this->app->make(PoolManager::class);
        $pending = $this->app->make(SshManager::class)->to('node.internal');
        $pool = $poolManager->pool($pending, $driver);
        $first = $this->checkout($pool);
        $second = $this->checkout($pool);
        $failure = $canceled
            ? new CanceledException('disconnect canceled')
            : new RuntimeException('disconnect failed');
        $connections[0]->disconnectFailure = $failure;
        $logger = Double::for(StdoutLoggerInterface::class)->strict();
        $logger->expects('error')->times($canceled ? 0 : 1);
        $this->app->instance(StdoutLoggerInterface::class, $logger);
        $caught = null;

        try {
            if ($mode !== 'discard') {
                $pool->release($first);
            }

            if ($mode === 'close') {
                $pool->release($second);
            }

            try {
                match ($mode) {
                    'discard' => $pool->discard($first),
                    'idle eviction' => $pool->evictOneIdleConnection(),
                    'close' => $pool->close(),
                };
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            $remaining = $mode === 'close' ? 0 : 1;
            $this->assertSame($canceled ? $failure : null, $caught);
            $this->assertSame($remaining, $poolManager->getSessionReservationCount());
            $this->assertSame($remaining, $pool->getManagedCount());
            $this->assertTrue((new ReflectionProperty(PooledConnection::class, 'invalid'))->getValue($first));
            $this->assertNull((new ReflectionProperty(PooledConnection::class, 'connection'))->getValue($first));
            $this->assertSame(1, $connections[0]->disconnects);
            $this->assertTrue($first->close());
            $this->assertSame(1, $connections[0]->disconnects);

            try {
                $pool->discard($first);
                $this->fail('An already destroyed connection must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('does not manage', $exception->getMessage());
            }

            $this->assertSame($remaining, $poolManager->getSessionReservationCount());
        } finally {
            if (! $pool->isClosed()) {
                $pool->discard($second);
                $pool->close();
            }
        }

        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertSame(1, $connections[1]->disconnects);
        $this->assertNotSame($pool, $poolManager->pool($pending, $driver));
    }

    /**
     * Provide disposal paths and ordinary or cancellation failures.
     */
    public static function failedDisposalModes(): array
    {
        return [
            'discard failure' => ['discard', false],
            'discard cancellation' => ['discard', true],
            'eviction failure' => ['idle eviction', false],
            'eviction cancellation' => ['idle eviction', true],
            'close failure' => ['close', false],
            'close cancellation' => ['close', true],
        ];
    }

    public function testDisconnectCancellationSurvivesReservationCleanupFailure(): void
    {
        $poolManager = new class($this->app, $this->app->make('config')) extends PoolManager {
            /**
             * Release the reservation before raising a cleanup failure.
             */
            public function releaseSessionReservation(): void
            {
                parent::releaseSessionReservation();

                throw new RuntimeException('reservation cleanup failed');
            }
        };
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $pending = $this->app->make(SshManager::class)->to('node.internal');
        $pool = $poolManager->pool($pending, $driver);
        $borrowed = $this->checkout($pool);
        $cancellation = new CanceledException('disconnect canceled');
        $connections[0]->disconnectFailure = $cancellation;
        $logger = Double::for(StdoutLoggerInterface::class)->strict();
        $logger->expects('error');
        $this->app->instance(StdoutLoggerInterface::class, $logger);

        try {
            $pool->discard($borrowed);
            $this->fail('Disconnect cancellation must survive secondary cleanup failure.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertSame(0, $pool->getManagedCount());
        $this->assertSame(1, $connections[0]->disconnects);
        $this->assertNotSame($pool, $poolManager->pool($pending, $driver));
    }

    public function testForeignDiscardPreservesBothPoolsReservations(): void
    {
        config(['ssh.max_pooled_sessions' => 2]);
        $poolManager = $this->app->make(PoolManager::class);
        $ssh = $this->app->make(SshManager::class);
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $firstPool = $poolManager->pool($ssh->to('first.internal'), $driver);
        $secondPool = $poolManager->pool($ssh->to('second.internal'), $driver);
        $first = $this->checkout($firstPool);
        $second = $this->checkout($secondPool);

        try {
            try {
                $firstPool->discard($second);
                $this->fail('A foreign connection must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('does not manage', $exception->getMessage());
            }

            $this->assertSame(2, $poolManager->getSessionReservationCount());
            $this->assertSame(1, $firstPool->getBorrowedCount());
            $this->assertSame(1, $secondPool->getBorrowedCount());
            $this->assertSame([0, 0], array_column($connections, 'disconnects'));
        } finally {
            $firstPool->discard($first);
            $secondPool->discard($second);
        }

        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    /**
     * Assert exact-one eviction ignores the pool minimum and reports an empty pool.
     */
    public function testExactOneIdleEvictionRestoresCapacityBelowPoolMinimum(): void
    {
        $this->app->make('config')->set('ssh.max_pooled_sessions', 2);
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingPassword('secret');
        $pool = new SshPool(
            container: $this->app,
            name: 'eviction-test',
            poolManager: $this->app->make(PoolManager::class),
            pendingConnection: $pendingConnection,
            driver: $driver,
            config: ['max_connections' => 2, 'min_retained_connections' => 2, 'auth_timeout' => 10],
        );

        $this->assertFalse($pool->evictOneIdleConnection());

        $first = $this->checkout($pool);
        $second = $this->checkout($pool);
        $pool->release($first);
        $pool->release($second);

        $this->assertSame(2, $this->app->make(PoolManager::class)->getSessionReservationCount());

        $this->assertTrue($pool->evictOneIdleConnection());
        $this->assertSame(1, $pool->getManagedCount());
        $this->assertSame(1, $pool->getIdleCount());
        $this->assertSame(1, array_sum(array_column($connections, 'disconnects')));
        $this->assertSame(1, $this->app->make(PoolManager::class)->getSessionReservationCount());

        $this->assertTrue($pool->evictOneIdleConnection());
        $this->assertSame(0, $pool->getManagedCount());
        $this->assertSame(0, $pool->getIdleCount());
        $this->assertSame(2, array_sum(array_column($connections, 'disconnects')));
        $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());
        $this->assertFalse($pool->evictOneIdleConnection());
    }

    public function testServerForkClosesIdleSessionsWithoutResolvingAnUnusedPoolManager(): void
    {
        $event = new BeforeServerFork(Double::for(Server::class)->strict());
        $this->app->make('events')->dispatch($event);
        $this->assertFalse($this->app->resolved(PoolManager::class));

        $connections = [];
        $manager = $this->app->make(SshManager::class);
        $pool = $manager->poolManager()->pool($manager->to('node.internal'), new PoolManagerBudgetDriver($connections));
        $this->checkout($pool)->release();

        $this->app->make('events')->dispatch($event);

        $this->assertSame(1, $connections[0]->disconnects);
        $this->assertSame(0, $manager->poolManager()->getSessionReservationCount());
    }

    /**
     * Assert manager cleanup closes old pools and permits fresh resolution.
     */
    public function testPurgeAllClosesPoolsAndCreatesFreshPools(): void
    {
        $connections = [];
        $this->app->make(SshManager::class)->extend(
            'swoole',
            function () use (&$connections) {
                return new PoolManagerBudgetDriver($connections);
            },
        );
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);
        $driver = $manager->driver();
        $pendingConnection = $manager->to('node.internal')->as('deploy')->usingPassword('secret')->pooled();
        $pool = $poolManager->pool($pendingConnection, $driver);
        $borrowed = $this->checkout($pool);

        $poolManager->purgeAll();

        $this->assertTrue($pool->isClosed());
        $this->assertSame(1, $poolManager->getSessionReservationCount());
        $this->assertSame(1, $pool->getManagedCount());
        $this->assertSame(0, $connections[0]->disconnects);

        $pool->release($borrowed);

        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertSame(0, $pool->getManagedCount());
        $this->assertSame(1, $connections[0]->disconnects);

        $freshPool = $poolManager->pool($pendingConnection, $driver);

        $this->assertNotSame($pool, $freshPool);
        $this->assertFalse($freshPool->isClosed());

        $pendingConnection->run('uptime');

        $this->assertSame(1, $poolManager->getSessionReservationCount());
        $this->assertSame(1, $freshPool->getIdleCount());
        $this->assertSame(['uptime'], $connections[1]->commands);

        $poolManager->purgeAll();

        $this->assertTrue($freshPool->isClosed());
        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertSame(1, $connections[1]->disconnects);
    }

    #[DataProvider('purgeFailureModes')]
    public function testPurgeAllFinishesDetachedPoolsAndPreservesAReplacement(bool $canceled): void
    {
        $poolManager = $this->app->make(PoolManager::class);
        $pending = $this->app->make(SshManager::class)->to('node.internal');
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $firstFailure = new RuntimeException('first close failed');
        $secondFailure = $canceled
            ? new CanceledException('second close canceled')
            : new RuntimeException('second close failed');
        $closed = [];
        $replacement = null;
        $first = Double::for(SshPool::class)->strict();
        $first->expects('close')->resolves(function () use (
            $poolManager,
            $pending,
            $driver,
            $firstFailure,
            &$closed,
            &$replacement,
        ): never {
            $closed[] = 'first';
            $replacement = $poolManager->pool($pending, $driver);

            throw $firstFailure;
        });
        $second = Double::for(SshPool::class)->strict();
        $second->expects('close')->resolves(function () use ($secondFailure, &$closed): never {
            $closed[] = 'second';

            throw $secondFailure;
        });
        $third = Double::for(SshPool::class)->strict();
        $third->expects('close')->resolves(function () use (&$closed): void {
            $closed[] = 'third';
        });
        (new ReflectionProperty(PoolManager::class, 'pools'))->setValue($poolManager, [
            $poolManager->key($pending) => $first,
            'second' => $second,
            'third' => $third,
        ]);

        try {
            $poolManager->purgeAll();
            $this->fail('Purge must preserve its first failure or cancellation.');
        } catch (Throwable $exception) {
            $this->assertSame($canceled ? $secondFailure : $firstFailure, $exception);
        }

        $this->assertSame(['first', 'second', 'third'], $closed);
        $this->assertInstanceOf(SshPool::class, $replacement);
        $this->assertSame($replacement, $poolManager->pool($pending, $driver));
        $this->assertFalse($replacement->isClosed());
        $poolManager->purgeAll();
    }

    /**
     * Provide error precedence for a complete pool drain.
     */
    public static function purgeFailureModes(): array
    {
        return [
            'first ordinary failure' => [false],
            'cancellation takes precedence' => [true],
        ];
    }

    /**
     * Assert closing one pool detaches it before borrowed sessions finish draining.
     */
    public function testDirectCloseDetachesPoolBeforeBorrowedSessionsDrain(): void
    {
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);
        $pendingConnection = $manager->to('node.internal')->pooled();
        $oldPool = $poolManager->pool($pendingConnection, $driver);
        $borrowed = $this->checkout($oldPool);

        $oldPool->close();

        $replacementPool = $poolManager->pool($pendingConnection, $driver);

        $this->assertNotSame($oldPool, $replacementPool);
        $this->assertSame(1, $poolManager->getSessionReservationCount());

        $oldPool->close();

        $this->assertSame($replacementPool, $poolManager->pool($pendingConnection, $driver));

        $oldPool->release($borrowed);

        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertSame($replacementPool, $poolManager->pool($pendingConnection, $driver));

        $replacement = $this->checkout($replacementPool);
        $replacementPool->release($replacement);
        $replacementPool->close();

        $this->assertSame(0, $poolManager->getSessionReservationCount());
    }

    /**
     * Assert idle health-check destruction releases the worker reservation.
     */
    public function testUnhealthyIdleConnectionRestoresReservation(): void
    {
        $connections = [];
        $driver = new PoolManagerBudgetDriver($connections);
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);
        $pendingConnection = $manager->to('node.internal')->pooled();
        $pool = $poolManager->pool($pendingConnection, $driver);
        $borrowed = $this->checkout($pool);
        $pool->release($borrowed);

        $pool->checkIdleConnection();

        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertSame(1, $connections[0]->disconnects);
        $this->assertNotSame($pool, $poolManager->pool($pendingConnection, $driver));
    }

    /**
     * Assert the worker pooled-session budget evicts an idle session.
     */
    public function testWorkerSessionBudgetEvictsAnIdleSession(): void
    {
        $connections = [];
        $this->app->make(SshManager::class)->extend(
            'swoole',
            function () use (&$connections) {
                return new PoolManagerBudgetDriver($connections);
            },
        );
        $manager = $this->app->make(SshManager::class);
        $poolManager = $this->app->make(PoolManager::class);
        $driver = $manager->driver();
        $logger = Double::for(StdoutLoggerInterface::class)->strict();
        $this->app->instance(StdoutLoggerInterface::class, $logger);

        $first = $manager->to('node-a.internal')->as('deploy')->usingPassword('secret')->pooled();
        $second = $manager->to('node-b.internal')->as('deploy')->usingPassword('secret')->pooled();

        $first->run('uptime');
        $firstPool = $poolManager->pool($first, $driver);

        $this->assertSame(1, $poolManager->getSessionReservationCount());
        $this->assertSame(1, $firstPool->getIdleCount());

        $second->run('uptime');
        $secondPool = $poolManager->pool($second, $driver);

        $this->assertSame(1, $poolManager->getSessionReservationCount());
        $this->assertSame(0, $firstPool->getManagedCount());
        $this->assertSame(1, $secondPool->getManagedCount());
        $this->assertSame(1, $connections[0]->disconnects);
        $logger->received('info')->never();
    }

    /**
     * Assert an empty pool is removed from the manager registry.
     */
    public function testEmptyPoolIsForgotten(): void
    {
        $connections = [];
        $manager = $this->app->make(SshManager::class);
        $driver = new PoolManagerBudgetDriver($connections);
        $poolManager = $this->app->make(PoolManager::class);
        $pendingConnection = $manager->to('node.internal')->usingPassword('secret')->pooled();
        $pool = $poolManager->pool($pendingConnection, $driver);
        $borrowed = $this->checkout($pool);

        $pool->discard($borrowed);

        $this->assertSame(0, $poolManager->getSessionReservationCount());
        $this->assertNotSame($pool, $poolManager->pool($pendingConnection, $driver));
    }

    /**
     * Check out and establish one pooled test connection.
     */
    protected function checkout(SshPool $pool): PooledConnection
    {
        $connection = $pool->borrow();
        $this->assertInstanceOf(PooledConnection::class, $connection);
        $connection->checkout(new OperationContext('operation-id', null, 60, 30));

        return $connection;
    }

    /**
     * Run one pooled command and report a worker-budget result.
     */
    protected function runAgainstWorkerCap(PendingConnection $connection): string
    {
        try {
            $connection->run('uptime');

            return 'connected';
        } catch (ConcurrencyLimitException) {
            return 'exhausted';
        }
    }
}

class PoolManagerTestDriver implements Driver
{
    public function __construct(
        protected Connection $connection,
    ) {
    }

    /**
     * Connect to the given pending SSH target.
     */
    public function connect(
        PendingConnection $connection,
        OperationContext $context,
        ?float $connectTimeout = null,
        ?float $authTimeout = null,
    ): Connection {
        return $this->connection;
    }
}

class PoolManagerTestConnection extends Connection
{
    /**
     * Commands run on the fake connection.
     *
     * @var array<int, string>
     */
    public array $commands = [];

    /**
     * Number of disconnect calls.
     */
    public int $disconnects = 0;

    public ?Throwable $disconnectFailure = null;

    public function __construct(
        protected int $disconnectDelay = 0,
    ) {
    }

    /**
     * Run a command on the fake connection.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        $this->commands[] = $command;

        return CommandResult::success(command: $command);
    }

    /**
     * Determine if the fake connection is alive.
     */
    public function isAlive(OperationContext $context, float $timeout): bool
    {
        return true;
    }

    /**
     * Disconnect the fake connection.
     */
    public function disconnect(): void
    {
        if ($this->disconnectDelay > 0) {
            usleep($this->disconnectDelay);
        }

        ++$this->disconnects;

        if ($this->disconnectFailure !== null) {
            throw $this->disconnectFailure;
        }
    }
}

class PoolManagerLiveChannelConnection extends PoolManagerTestConnection
{
    public function __construct()
    {
        parent::__construct();

        $this->session = true;
    }

    /**
     * Return an in-memory stream for SSH channel acquisition.
     */
    protected function callSsh2(string $function, mixed ...$parameters): mixed
    {
        return fopen('php://temp', 'r+');
    }
}

class PoolManagerRefreshConnection extends PoolManagerTestConnection
{
    public function __construct(
        protected Channel $commandStarted,
        protected Channel $finishCommand,
    ) {
        parent::__construct();
    }

    /**
     * Hold a command open while its governance refresher enters Redis.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        $this->commandStarted->push(true);
        $this->finishCommand->pop();

        return parent::run($context, $command, $output, $input, $pty, $capture);
    }
}

class PoolManagerRefreshGovernor extends ConnectionGovernor
{
    public function __construct(
        protected PoolManagerRefreshableLease $lease,
    ) {
    }

    /**
     * Acquire the controlled refreshable lease.
     */
    public function acquire(PendingConnection $connection, ?GovernanceLimits $limits = null): ConnectionLease
    {
        return new ConnectionLease([$this->lease]);
    }

    /**
     * Resolve empty test limits.
     */
    public function resolveLimits(PendingConnection $connection): GovernanceLimits
    {
        return new GovernanceLimits;
    }

    /**
     * Skip rate gating in the pool lifecycle regression.
     */
    public function gateRate(?string $group, GovernanceLimits $limits): void
    {
    }

    /**
     * Start the controlled refresh promptly.
     */
    public function leaseRefreshInterval(): int
    {
        return 1;
    }
}

class PoolManagerRefreshableLease implements RefreshableLease
{
    public int $releaseAttempts = 0;

    /** @var null|callable(): array{int, int, int} */
    public mixed $releasedUsing = null;

    /** @var null|array{int, int, int} */
    public ?array $stateAtRelease = null;

    public function __construct(
        protected Channel $refreshStarted,
        protected Channel $finishRefresh,
        protected bool $lost = true,
    ) {
    }

    /**
     * Record pool state when governance is released.
     */
    public function release(): bool
    {
        ++$this->releaseAttempts;
        $this->stateAtRelease = ($this->releasedUsing)();

        return true;
    }

    /**
     * Get the fake lease owner.
     */
    public function owner(): string
    {
        return 'owner';
    }

    /**
     * Hold refresh until the test reports lease loss.
     */
    public function refresh(?int $seconds = null): bool
    {
        $this->refreshStarted->push(true);
        $this->finishRefresh->pop();

        return ! $this->lost;
    }

    /**
     * Get the fake remaining lifetime.
     */
    public function getRemainingLifetime(): ?float
    {
        return 60.0;
    }
}

class PoolManagerBudgetDriver implements Driver
{
    /**
     * @param array<int, PoolManagerTestConnection> $connections
     */
    public function __construct(
        protected array &$connections,
        protected int $connectDelay = 0,
        protected int $disconnectDelay = 0,
    ) {
    }

    /**
     * Connect to the given pending SSH target.
     */
    public function connect(
        PendingConnection $connection,
        OperationContext $context,
        ?float $connectTimeout = null,
        ?float $authTimeout = null,
    ): Connection {
        if ($this->connectDelay > 0) {
            usleep($this->connectDelay);
        }

        $connection = new PoolManagerTestConnection($this->disconnectDelay);
        $this->connections[] = $connection;

        return $connection;
    }
}
