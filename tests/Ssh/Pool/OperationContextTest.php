<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Pool;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Events\ConnectionReleased;
use Hypervel\Ssh\Events\SessionConnected;
use Hypervel\Ssh\Events\SessionDisconnected;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Pool\PooledConnection;
use Hypervel\Ssh\Pool\PoolManager;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Support\TargetIdentity;
use Hypervel\Ssh\Testing\SshFake;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Ssh\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_column;
use function array_map;
use function usleep;

#[WithConfig('ssh.max_pooled_sessions', 10)]
#[WithConfig('ssh.governance.per_target_concurrency', 0)]
#[WithConfig('ssh.governance.per_group_concurrency', 0)]
class OperationContextTest extends TestCase
{
    /**
     * Assert operation contexts reject invalid effective values.
     */
    #[DataProvider('invalidContextValues')]
    public function testOperationContextRejectsInvalidValues(
        string $operationId,
        int $commandTimeout,
        int $readTimeout,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new OperationContext($operationId, null, $commandTimeout, $readTimeout);
    }

    /**
     * Provide invalid operation context values.
     *
     * @return array<string, array{string, int, int, string}>
     */
    public static function invalidContextValues(): array
    {
        return [
            'empty operation ID' => ['', 60, 30, 'The SSH operation ID must not be empty.'],
            'non-positive command timeout' => ['operation-id', 0, 30, 'The SSH command timeout must be positive.'],
            'non-positive read timeout' => ['operation-id', 60, 0, 'The SSH read timeout must be positive.'],
        ];
    }

    public function testNestedTimeoutOverridesInheritTheRemainingScopeAndRestoreTheOuterSession(): void
    {
        $driver = $this->fakeDriver();
        $outer = $this->manager()->to('node.internal')->correlationId('deploy')->timeout(10)->readTimeout(6)->connectTimeout(1.5)->authTimeout(2.5);
        $inner = $this->manager()->to('node.internal')->timeout(2);

        $outer->session(function (Session $first) use ($inner): void {
            $inner->session(fn (Session $session) => $session->run('inner'));
            $this->manager()->to('node.internal')->session(fn (Session $session) => $this->assertSame($first, $session));
            $first->run('outer');
        });

        $this->assertCount(2, $driver->connections);
        $context = $driver->connections[1]->commandContexts[0];
        $this->assertSame(2, $context->commandTimeout);
        $this->assertSame(6, $context->readTimeout);
        $this->assertSame('deploy', $context->correlationId);
        $outerContext = $driver->connections[0]->commandContexts[0];
        $this->assertSame(10, $outerContext->commandTimeout);
        $this->assertNotSame($outerContext->operationId, $context->operationId);
        $this->assertNull($inner->getCorrelationId());
        $this->assertSame(1.5, $driver->recipes[1]->getConnectTimeout());
        $this->assertSame(2.5, $driver->recipes[1]->getAuthTimeout());
    }

    public function testAnExplicitOverrideOnAMatchingScopeOnlyAppliesInsideItsCallback(): void
    {
        $driver = $this->fakeDriver();
        $outer = $this->manager()->to('node.internal');
        $id = $outer->getOperationId();
        $inner = $this->manager()->to('node.internal')->timeout(2);

        $outer->session(function (Session $session) use ($inner, $id): void {
            $this->manager()->to('node.internal')->operationId($id)->limits(perGroup: 1, rate: 1)
                ->session(function (Session $middle) use ($session, $inner): void {
                    $this->assertSame($session, $middle);
                    $inner->session(fn (Session $checkout) => $checkout->run('adopted'));
                });
            $inner->session(fn (Session $checkout) => $checkout->run('independent'));
        });

        $this->assertCount(3, $driver->connections);
        $this->assertSame($id, $driver->connectionContexts[1]->operationId);
        $this->assertNotSame($id, $driver->connectionContexts[2]->operationId);
    }

    /**
     * Assert warm checkouts use current operation metadata for commands and lifecycle events.
     */
    public function testWarmCheckoutsUseCurrentOperationContext(): void
    {
        $driver = $this->fakeDriver();
        $connected = [];
        $disconnected = [];
        $released = [];
        $events = $this->app->make('events');
        $events->listen(SessionConnected::class, function (SessionConnected $event) use (&$connected): void {
            $connected[] = [$event->operationId, $event->correlationId, $event->reused];
        });
        $events->listen(SessionDisconnected::class, function (SessionDisconnected $event) use (&$disconnected): void {
            $disconnected[] = [$event->operationId, $event->correlationId];
        });
        $events->listen(ConnectionReleased::class, function (ConnectionReleased $event) use (&$released): void {
            $released[] = [$event->operationId, $event->correlationId, $event->pooled];
        });

        $connection = $this->manager()->to('node.internal')->pooled()
            ->operationId('operation-1')
            ->correlationId('correlation-1')
            ->timeout(11)
            ->readTimeout(7);

        $connection->run('first');
        $connection->operationId('operation-2')->correlationId('correlation-2')->timeout(22)->readTimeout(9);
        $connection->run('second');

        $this->assertCount(1, $driver->connections);
        $this->assertSame(['operation-1', 'operation-2'], array_map(
            fn (OperationContext $context): string => $context->operationId,
            $driver->connections[0]->commandContexts,
        ));
        $this->assertSame([11, 22], array_map(
            fn (OperationContext $context): int => $context->commandTimeout,
            $driver->connections[0]->commandContexts,
        ));
        $this->assertSame([], $driver->connections[0]->healthContexts);
        $this->assertSame([], $driver->connections[0]->healthTimeouts);
        $this->assertSame([
            ['operation-1', 'correlation-1', false],
            ['operation-2', 'correlation-2', true],
        ], $connected);
        $this->assertSame([
            ['operation-1', 'correlation-1'],
            ['operation-2', 'correlation-2'],
        ], $disconnected);
        $this->assertSame([
            ['operation-1', 'correlation-1', true],
            ['operation-2', 'correlation-2', true],
        ], $released);

        $this->app->make(PoolManager::class)->purgeAll();

        $this->assertCount(2, $disconnected);
    }

    /**
     * Assert a pooled reconnect uses current metadata and profile establishment timeouts.
     */
    public function testPooledReconnectUsesCurrentContextAndProfileTimeouts(): void
    {
        $this->app->make('config')->set('ssh.pools.hot', [
            'connect_timeout' => 1.5,
            'auth_timeout' => 2.5,
        ]);
        $driver = $this->fakeDriver();
        $connected = [];
        $this->app->make('events')->listen(SessionConnected::class, function (SessionConnected $event) use (&$connected): void {
            $connected[] = [$event->operationId, $event->reused];
        });
        $connection = $this->manager()->to('node.internal')->pooled('hot')
            ->operationId('operation-1')
            ->timeout(11)
            ->readTimeout(7);

        $connection->run('first');
        $this->assertSame(1, $this->app->make(PoolManager::class)->getSessionReservationCount());
        $driver->connections[0]->healthy = false;
        $this->forceHeartbeatDue($connection, $driver);
        $connection->operationId('operation-2')->timeout(22)->readTimeout(9);
        $connection->run('second');

        $this->assertCount(2, $driver->connections);
        $this->assertSame(['operation-1', 'operation-2'], array_map(
            fn (OperationContext $context): string => $context->operationId,
            $driver->connectionContexts,
        ));
        $this->assertSame([1.5, 1.5], $driver->connectTimeouts);
        $this->assertSame([2.5, 2.5], $driver->authTimeouts);
        $this->assertSame(1, $this->app->make(PoolManager::class)->getSessionReservationCount());
        $this->assertSame('operation-2', $driver->connections[0]->healthContexts[0]->operationId);
        $this->assertSame(9, $driver->connections[0]->healthContexts[0]->readTimeout);
        $this->assertSame(22, $driver->connections[1]->commandContexts[0]->commandTimeout);
        $this->assertSame([
            ['operation-1', false],
            ['operation-2', false],
        ], $connected);
    }

    /**
     * Assert a due heartbeat uses its profile timeout and success advances the deadline.
     */
    public function testDueHeartbeatUsesProfileTimeoutAndAdvancesDeadline(): void
    {
        $this->app->make('config')->set('ssh.pools.hot', [
            'heartbeat_interval' => 30.0,
            'heartbeat_timeout' => 2.5,
        ]);
        $driver = $this->fakeDriver();
        $connection = $this->manager()->to('node.internal')->pooled('hot')->operationId('operation-1');

        $connection->run('first');
        $this->forceHeartbeatDue($connection, $driver);
        $connection->operationId('operation-2')->run('second');
        $connection->operationId('operation-3')->run('third');

        $this->assertCount(1, $driver->connections);
        $this->assertSame(['operation-2'], array_map(
            fn (OperationContext $context): string => $context->operationId,
            $driver->connections[0]->healthContexts,
        ));
        $this->assertSame([2.5], $driver->connections[0]->healthTimeouts);
    }

    /**
     * Assert a disabled heartbeat never probes the physical connection.
     */
    public function testHeartbeatCanBeDisabled(): void
    {
        $this->app->make('config')->set('ssh.pools.without-heartbeat', [
            'heartbeat_interval' => null,
        ]);
        $driver = $this->fakeDriver();
        $connection = $this->manager()->to('node.internal')->pooled('without-heartbeat');

        $connection->run('first');
        $driver->connections[0]->healthy = false;
        $pool = $this->app->make(PoolManager::class)->pool($connection, $driver, 'without-heartbeat');
        $pooledConnection = $pool->borrow();
        $this->assertNull((new ReflectionProperty(PooledConnection::class, 'nextHeartbeatAt'))->getValue($pooledConnection));
        $pool->release($pooledConnection);
        $connection->run('second');

        $this->assertCount(1, $driver->connections);
        $this->assertSame([], $driver->connections[0]->healthContexts);
        $this->assertSame([], $driver->connections[0]->healthTimeouts);
    }

    public function testCanceledHeartbeatDoesNotReconnect(): void
    {
        $driver = $this->fakeDriver();
        $connection = $this->manager()->to('node.internal')->pooled();
        $connection->run('first');
        $cancellation = new CanceledException('heartbeat canceled');
        $driver->connections[0]->healthFailure = $cancellation;
        $this->forceHeartbeatDue($connection, $driver);

        try {
            $connection->run('second');
            $this->fail('Heartbeat cancellation must escape instead of reconnecting.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertCount(1, $driver->connections);
        $this->assertCount(1, $driver->connections[0]->commandContexts);
        $this->assertCount(1, $driver->connections[0]->healthContexts);
        $this->assertSame(1, $driver->connections[0]->disconnects);
        $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());
    }

    public function testNullProfileDurationsDisableInheritedChecks(): void
    {
        config(['ssh.pools.without-expiry' => [
            'heartbeat_interval' => null,
            'max_idle_time' => null,
            'max_lifetime' => null,
        ]]);
        $driver = $this->fakeDriver();
        $connection = $this->manager()->to('node.internal')->pooled('without-expiry');
        $connection->run('first');
        $pool = $this->app->make(PoolManager::class)->pool($connection, $driver, 'without-expiry');
        $pooledConnection = $pool->borrow();

        $this->assertInstanceOf(PooledConnection::class, $pooledConnection);
        $this->assertNull($pool->getOptions()->heartbeatInterval);
        $this->assertNull($pool->getOptions()->maxIdleTime);
        $this->assertNull($pool->getOptions()->maxLifetime);
        $this->assertNull((new ReflectionProperty(PooledConnection::class, 'lifetimeDeadline'))->getValue($pooledConnection));
        $this->assertNull((new ReflectionProperty(PooledConnection::class, 'nextHeartbeatAt'))->getValue($pooledConnection));
        $pool->release($pooledConnection);
        (new ReflectionProperty(PooledConnection::class, 'lastUseTime'))->setValue($pooledConnection, 1.0);
        (new ReflectionProperty(PooledConnection::class, 'lastReleaseTime'))->setValue($pooledConnection, 1.0);
        $connection->run('second');

        $this->assertCount(1, $driver->connections);
        $this->assertCount(2, $driver->connections[0]->commandContexts);
        $this->assertSame([], $driver->connections[0]->healthContexts);
        $this->assertSame(0, $driver->connections[0]->disconnects);
    }

    /**
     * Assert SSH activity timestamps share the base pool's monotonic clock.
     */
    public function testBasePoolIdleExpiryReplacesAnExpiredSshConnection(): void
    {
        $this->app->make('config')->set('ssh.pools.short-idle', [
            'heartbeat_interval' => null,
            'max_idle_time' => 0.001,
        ]);
        $driver = $this->fakeDriver();
        $connection = $this->manager()->to('node.internal')->pooled('short-idle');

        $connection->run('first');
        usleep(5000);
        $connection->run('second');

        $this->assertCount(2, $driver->connections);
        $this->assertSame(1, $driver->connections[0]->disconnects);
        $this->assertSame(1, $this->app->make(PoolManager::class)->getSessionReservationCount());
    }

    /**
     * Assert mutating a builder after checkout cannot change the live Session.
     */
    public function testBuilderMutationAfterCheckoutCannotChangeLiveSessionState(): void
    {
        $this->fakeDriver();
        $governor = new OperationContextTestGovernor;
        $this->app->instance(ConnectionGovernor::class, $governor);
        $disconnected = [];
        $released = [];
        $this->app->make('events')->listen(SessionDisconnected::class, function (SessionDisconnected $event) use (&$disconnected): void {
            $disconnected[] = [$event->operationId, $event->correlationId, $event->target->username, $event->target->group];
        });
        $this->app->make('events')->listen(ConnectionReleased::class, function (ConnectionReleased $event) use (&$released): void {
            $released[] = [$event->operationId, $event->correlationId, $event->target->username, $event->target->group];
        });
        $connection = $this->manager()->to('node.internal')
            ->as('deploy')
            ->group('tenant-1')
            ->operationId('operation-1')
            ->correlationId('correlation-1')
            ->pooled();
        $session = $connection->connect();

        $connection->as('changed')->group('tenant-2')->operationId('operation-2')->correlationId('correlation-2')->fresh();
        $session->run('uptime');
        $session->disconnect();

        $this->assertSame(['tenant-1'], $governor->rateGroups);
        $this->assertSame([['operation-1', 'correlation-1', 'deploy', 'tenant-1']], $disconnected);
        $this->assertSame([['operation-1', 'correlation-1', 'deploy', 'tenant-1']], $released);
    }

    /**
     * Assert a new pool owns a deep recipe snapshot rather than the caller's mutable builder.
     */
    public function testPoolStoresADeepPhysicalRecipeSnapshot(): void
    {
        $driver = $this->fakeDriver();
        $manager = $this->manager();
        $connection = $manager->to('node.internal')
            ->as('deploy')
            ->usingPassword('original')
            ->through($manager->to('bastion.internal')->as('jump'))
            ->operationId('operation-id')
            ->correlationId('correlation-id')
            ->timeout(45)
            ->readTimeout(15)
            ->pooled();
        $pool = $this->app->make(PoolManager::class)->pool($connection, $driver);

        $connection->as('changed')->usingPassword('changed');
        $connection->bastions()[0]->as('changed-jump');
        $pooledConnection = $pool->borrow();
        $this->assertInstanceOf(PooledConnection::class, $pooledConnection);
        $pooledConnection->checkout(new OperationContext('operation-id', null, 60, 30));

        $this->assertSame('deploy', $driver->recipes[0]->username());
        $this->assertSame('jump', $driver->recipes[0]->bastions()[0]->username());
        $this->assertNull((new ReflectionProperty(PendingConnection::class, 'operationId'))->getValue($driver->recipes[0]));
        $this->assertNull($driver->recipes[0]->getCorrelationId());
        $this->assertNull($driver->recipes[0]->getCommandTimeout());
        $this->assertNull($driver->recipes[0]->getReadTimeout());
        $this->assertNotSame(
            $connection->credential()?->fingerprintForPooling(),
            $driver->recipes[0]->credential()?->fingerprintForPooling(),
        );

        $pool->release($pooledConnection);
    }

    /**
     * Assert pooled per-builder establishment overrides fail before acquiring resources.
     */
    public function testPooledBuilderEstablishmentOverridesFailBeforeCheckout(): void
    {
        $driver = $this->fakeDriver();

        foreach (['connect', 'auth'] as $override) {
            $connection = $this->manager()->to('node.internal')->pooled();
            $override === 'connect' ? $connection->connectTimeout(1) : $connection->authTimeout(1);

            try {
                $connection->connect();
                $this->fail("Expected the pooled {$override} timeout override to fail.");
            } catch (SshException) {
                $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());
            }
        }

        $this->assertSame([], $driver->connectionContexts);
    }

    /**
     * Assert bastion timeouts partition scoped Session identity only when they differ.
     */
    public function testBastionTimeoutsPartitionScopedSessionIdentity(): void
    {
        $driver = $this->fakeDriver();
        $manager = $this->manager();
        $route = fn (float $connectTimeout): PendingConnection => $manager
            ->to('node.internal')
            ->through($manager->to('bastion.internal')->connectTimeout($connectTimeout)->authTimeout(13))
            ->pooled();
        $first = $route(11.0);
        $same = $route(11.0);
        $different = $route(17.0);

        $first->session(function ($outerSession) use ($same, $different): void {
            $same->session(fn ($sameSession) => $this->assertSame($outerSession, $sameSession));
            $different->session(fn ($differentSession) => $this->assertNotSame($outerSession, $differentSession));
        });

        $this->assertCount(2, $driver->connections);
        $this->assertSame([11.0, 17.0], array_map(
            fn (PendingConnection $recipe): ?float => $recipe->bastions()[0]->getConnectTimeout(),
            $driver->recipes,
        ));
    }

    /**
     * Assert verifier identity scopes nested reuse while disabling warm pooling at any depth.
     */
    public function testNestedVerifierIdentityScopesSessionsWithoutWarmPooling(): void
    {
        $driver = $this->fakeDriver();
        $manager = $this->manager();
        $verifier = static fn () => true;
        $route = fn (callable $callback): PendingConnection => $manager
            ->to('node.internal')
            ->through($manager->to('bastion.internal')->verifyHostKeyUsing($callback))
            ->pooled();
        $first = $route($verifier);
        $same = $route($verifier);
        $different = $route(static fn () => true);

        $first->session(function ($outerSession) use ($same, $different): void {
            $same->session(fn ($sameSession) => $this->assertSame($outerSession, $sameSession));
            $different->session(fn ($differentSession) => $this->assertNotSame($outerSession, $differentSession));
        });

        $first->run('first');
        $first->run('second');

        $this->assertCount(4, $driver->connections);
        $this->assertSame([1, 1, 1, 1], array_column($driver->connections, 'disconnects'));
        $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());
    }

    /**
     * Assert a listener failure after pool borrow discards the wrapper and restores capacity.
     */
    public function testConnectedListenerFailureAfterBorrowDiscardsTheWrapper(): void
    {
        $driver = $this->fakeDriver();
        $this->app->make('events')->listen(SessionConnected::class, fn () => throw new RuntimeException('listener failed'));
        $connection = $this->manager()->to('node.internal')->pooled();

        try {
            $connection->connect();
            $this->fail('Expected the connected listener to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('listener failed', $exception->getMessage());
            $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());
            $this->assertSame(1, $driver->connections[0]->disconnects);
        }
    }

    /**
     * Assert installing a fake closes pools created by the previous driver.
     */
    public function testInstallingFakePurgesExistingDriverPools(): void
    {
        $driver = $this->fakeDriver();
        $manager = $this->manager();
        $connection = $manager->to('node.internal')->pooled();
        $connection->run('uptime');
        $pool = $this->app->make(PoolManager::class)->pool($connection, $driver);

        $fake = $manager->fake();

        $this->assertInstanceOf(SshFake::class, $fake);
        $this->assertTrue($pool->isClosed());
        $this->assertSame(1, $driver->connections[0]->disconnects);
        $this->assertSame(0, $this->app->make(PoolManager::class)->getSessionReservationCount());
        $this->assertSame($fake, $manager->driver());
    }

    /**
     * Register and return a recording SSH driver.
     */
    protected function fakeDriver(): OperationContextTestDriver
    {
        $driver = new OperationContextTestDriver($this->app->make('events'));
        $this->manager()->extend('swoole', fn () => $driver);

        return $driver;
    }

    /**
     * Get the SSH manager.
     */
    protected function manager(): SshManager
    {
        return $this->app->make(SshManager::class);
    }

    /**
     * Move one idle pooled wrapper's heartbeat deadline into the past.
     */
    protected function forceHeartbeatDue(PendingConnection $connection, Driver $driver): void
    {
        $pool = $this->app->make(PoolManager::class)->pool(
            $connection,
            $driver,
            $connection->getPoolProfile() ?? 'default',
        );
        $pooledConnection = $pool->borrow();
        $this->assertInstanceOf(PooledConnection::class, $pooledConnection);
        (new ReflectionProperty(PooledConnection::class, 'nextHeartbeatAt'))->setValue($pooledConnection, 0.0);
        $pool->release($pooledConnection);
    }
}

class OperationContextTestDriver implements Driver
{
    /** @var array<int, OperationContextTestConnection> */
    public array $connections = [];

    /** @var array<int, OperationContext> */
    public array $connectionContexts = [];

    /** @var array<int, PendingConnection> */
    public array $recipes = [];

    /** @var array<int, null|float> */
    public array $connectTimeouts = [];

    /** @var array<int, null|float> */
    public array $authTimeouts = [];

    public function __construct(
        protected Dispatcher $events,
    ) {
    }

    /**
     * Connect a recording physical SSH connection.
     */
    public function connect(
        PendingConnection $connection,
        OperationContext $context,
        ?float $connectTimeout = null,
        ?float $authTimeout = null,
    ): Connection {
        $this->recipes[] = $connection;
        $this->connectionContexts[] = $context;
        $this->connectTimeouts[] = $connectTimeout;
        $this->authTimeouts[] = $authTimeout;

        return $this->connections[] = new OperationContextTestConnection(
            $connection->targetIdentity(),
            $this->events,
        );
    }
}

class OperationContextTestConnection extends Connection
{
    /** @var array<int, OperationContext> */
    public array $commandContexts = [];

    /** @var array<int, OperationContext> */
    public array $healthContexts = [];

    /** @var array<int, float> */
    public array $healthTimeouts = [];

    public bool $healthy = true;

    public ?Throwable $healthFailure = null;

    public int $disconnects = 0;

    public function __construct(TargetIdentity $target, Dispatcher $events)
    {
        parent::__construct(session: true, target: $target, events: $events);
    }

    /**
     * Record a command and its logical operation context.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        $this->commandContexts[] = $context;

        return CommandResult::success(command: $command);
    }

    /**
     * Record a health check and its logical operation context.
     */
    public function isAlive(OperationContext $context, float $timeout): bool
    {
        $this->healthContexts[] = $context;
        $this->healthTimeouts[] = $timeout;

        if ($this->healthFailure !== null) {
            throw $this->healthFailure;
        }

        return $this->healthy;
    }

    /**
     * Disconnect the recording physical connection.
     */
    public function disconnect(): void
    {
        ++$this->disconnects;
    }
}

class OperationContextTestGovernor extends ConnectionGovernor
{
    /** @var array<int, null|string> */
    public array $rateGroups = [];

    public function __construct()
    {
    }

    /**
     * Acquire an empty test lease.
     */
    public function acquire(PendingConnection $connection, ?GovernanceLimits $limits = null): ConnectionLease
    {
        return ConnectionLease::empty();
    }

    /**
     * Record the captured rate-limit group.
     */
    public function gateRate(?string $group, GovernanceLimits $limits): void
    {
        $this->rateGroups[] = $group;
    }

    /**
     * Resolve empty test limits.
     */
    public function resolveLimits(PendingConnection $connection): GovernanceLimits
    {
        return new GovernanceLimits;
    }
}
