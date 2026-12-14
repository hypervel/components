<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Concurrency;

use Hypervel\Contracts\Limiters\LimiterTimeoutException;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\Limiters\ConcurrencyLease as RedisConcurrencyLease;
use Hypervel\Redis\Limiters\ConcurrencyLimiterBuilder;
use Hypervel\Redis\Limiters\DurationLimiterBuilder;
use Hypervel\Redis\RedisProxy;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Contracts\ResolvesGovernanceLimits;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Hypervel\Ssh\Exceptions\RateLimitException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Ssh\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use UnitEnum;

use function hash;
use function sort;

#[WithConfig('ssh.governance.redis_connection', 'governance')]
#[WithConfig('ssh.governance.per_target_concurrency', 1)]
#[WithConfig('ssh.governance.per_group_concurrency', 1)]
#[WithConfig('ssh.governance.per_group_rate', 2)]
#[WithConfig('ssh.governance.per_group_rate_window', 60)]
#[WithConfig('ssh.governance.wait_timeout', 0)]
#[WithConfig('ssh.governance.rate_wait_timeout', 0)]
#[WithConfig('ssh.governance.lease_ttl', 120)]
#[WithConfig('ssh.governance.lease_refresh_interval', 30)]
class ConnectionGovernorTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert acquire holds target and group leases without consuming rate tokens.
     */
    public function testAcquireHoldsConcurrencyLeasesOnly(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $factory = new ConnectionGovernorRedisFactory($redis);
        $this->app->instance(RedisFactory::class, $factory);

        $targetLease = new ConnectionGovernorTestLease('target');
        $groupLease = new ConnectionGovernorTestLease('group');
        $connection = $this->connection()->group('tenant:1');

        $redis->expects('funnel')
            ->with($this->targetName($connection))
            ->returns(new ConnectionGovernorConcurrencyBuilder($this->targetName($connection), $targetLease));
        $redis->expects('funnel')
            ->with($this->groupName('tenant:1'))
            ->returns(new ConnectionGovernorConcurrencyBuilder($this->groupName('tenant:1'), $groupLease));
        $redis->expects('throttle')->never();

        $lease = $this->app->make(ConnectionGovernor::class)->acquire($connection);

        $this->assertSame(['governance', 'governance'], $factory->connections);

        $lease->release();

        $this->assertTrue($targetLease->released);
        $this->assertTrue($groupLease->released);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAcquireRollsBackAlreadyHeldLeasesWhenLaterLeaseTimesOut(bool $canceled): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));

        $firstLease = new ConnectionGovernorTestLease('first');
        $cleanup = new RuntimeException('release failed', previous: $canceled ? new CanceledException('Canceled.') : null);
        $secondLease = new ConnectionGovernorTestLease('second', $cleanup);
        $connection = $this->connection()
            ->group('tenant:1')
            ->through($this->app->make(SshManager::class)->to('bastion.internal'));
        $names = [
            $this->targetName($connection),
            $this->targetName($connection->bastions()[0]),
            $this->groupName('tenant:1'),
        ];
        sort($names, SORT_STRING);

        $redis->expects('funnel')
            ->with($names[0])
            ->ordered()
            ->returns(new ConnectionGovernorConcurrencyBuilder($names[0], $firstLease));
        $redis->expects('funnel')
            ->with($names[1])
            ->ordered()
            ->returns(new ConnectionGovernorConcurrencyBuilder($names[1], $secondLease));
        $redis->expects('funnel')
            ->with($names[2])
            ->ordered()
            ->returns(new ConnectionGovernorConcurrencyBuilder($names[2], shouldTimeout: true));

        try {
            $this->app->make(ConnectionGovernor::class)->acquire($connection);
            $this->fail('Expected concurrency limit exception.');
        } catch (RuntimeException $exception) {
            if ($canceled) {
                $this->assertSame($cleanup, $exception);
            } else {
                $this->assertInstanceOf(ConcurrencyLimitException::class, $exception);
                $this->assertInstanceOf(LimiterTimeoutException::class, $exception->getPrevious());
                $this->assertSame($names[2], $exception->scope());
            }
            $this->assertTrue($firstLease->released);
            $this->assertTrue($secondLease->released);
        }
    }

    /**
     * Assert destination, bastion, and group leases are deduplicated and acquired in one total order.
     */
    public function testAcquireGovernsNestedBastionsInDeterministicOrder(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));

        $manager = $this->app->make(SshManager::class);
        $nestedBastion = $manager->to('nested-bastion.internal')->port(2202);
        $bastion = $manager->to('bastion.internal')->port(2201)->through($nestedBastion);
        $connection = $this->connection()
            ->group('tenant:1')
            ->through($bastion)
            ->through($nestedBastion);
        $names = [
            $this->targetName($connection),
            $this->targetName($bastion),
            $this->targetName($nestedBastion),
            $this->groupName('tenant:1'),
        ];
        sort($names, SORT_STRING);
        $leases = [];

        foreach ($names as $name) {
            $leases[] = $lease = new ConnectionGovernorTestLease($name);
            $redis->expects('funnel')
                ->with($name)
                ->ordered()
                ->returns(new ConnectionGovernorConcurrencyBuilder($name, $lease));
        }

        $lease = $this->app->make(ConnectionGovernor::class)->acquire($connection);
        $lease->release();

        foreach ($leases as $acquiredLease) {
            $this->assertTrue($acquiredLease->released);
        }
    }

    /**
     * Assert separate destinations use the same limiter for a shared bastion.
     */
    public function testAcquireUsesSharedBastionLimiterAcrossDestinations(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));

        $manager = $this->app->make(SshManager::class);
        $bastion = $manager->to('shared-bastion.internal');
        $first = $manager->to('first.internal')->through($bastion);
        $second = $manager->to('second.internal')->through($bastion);

        $redis->expects('funnel')
            ->with($this->targetName($first))
            ->returns(new ConnectionGovernorConcurrencyBuilder($this->targetName($first)));
        $redis->expects('funnel')
            ->with($this->targetName($second))
            ->returns(new ConnectionGovernorConcurrencyBuilder($this->targetName($second)));
        $redis->expects('funnel')
            ->times(2)
            ->with($this->targetName($bastion))
            ->returns(
                new ConnectionGovernorConcurrencyBuilder($this->targetName($bastion)),
                new ConnectionGovernorConcurrencyBuilder($this->targetName($bastion)),
            );

        $limits = new GovernanceLimits(perTarget: 1);
        $firstLease = $this->app->make(ConnectionGovernor::class)->acquire($first, $limits);
        $secondLease = $this->app->make(ConnectionGovernor::class)->acquire($second, $limits);

        $firstLease->release();
        $secondLease->release();
    }

    /**
     * Assert rate gating consumes one operation token.
     */
    public function testGateRateConsumesOneRateToken(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));

        $redis->expects('throttle')
            ->with($this->rateName('tenant:1'))
            ->returns(new ConnectionGovernorDurationBuilder($this->rateName('tenant:1')));
        $redis->expects('funnel')->never();

        $governor = $this->app->make(ConnectionGovernor::class);
        $connection = $this->connection()->group('tenant:1');

        $governor->gateRate($connection->getGroup(), $governor->resolveLimits($connection));
    }

    /**
     * Assert bastion hop count does not multiply the logical operation's group rate token.
     */
    public function testGateRateConsumesOneTokenForNestedBastions(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));

        $redis->expects('throttle')
            ->with($this->rateName('tenant:1'))
            ->returns(new ConnectionGovernorDurationBuilder($this->rateName('tenant:1')));

        $manager = $this->app->make(SshManager::class);
        $connection = $this->connection()
            ->group('tenant:1')
            ->through($manager->to('bastion.internal')->through($manager->to('nested-bastion.internal')));
        $governor = $this->app->make(ConnectionGovernor::class);

        $governor->gateRate($connection->getGroup(), $governor->resolveLimits($connection));
    }

    /**
     * Assert no group means no per-group rate limiter.
     */
    public function testGateRateDoesNothingWithoutGroup(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));
        $redis->expects('throttle')->never();

        $governor = $this->app->make(ConnectionGovernor::class);
        $connection = $this->connection();

        $governor->gateRate($connection->getGroup(), $governor->resolveLimits($connection));
    }

    /**
     * Assert rate timeouts use the rate-specific exception.
     */
    public function testGateRateThrowsRateLimitExceptionOnTimeout(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));

        $redis->expects('throttle')
            ->with($this->rateName('tenant:1'))
            ->returns(new ConnectionGovernorDurationBuilder($this->rateName('tenant:1'), shouldTimeout: true));

        try {
            $governor = $this->app->make(ConnectionGovernor::class);
            $connection = $this->connection()->group('tenant:1');
            $governor->gateRate($connection->getGroup(), $governor->resolveLimits($connection));
            $this->fail('Expected rate limit exception.');
        } catch (RateLimitException $exception) {
            $this->assertInstanceOf(LimiterTimeoutException::class, $exception->getPrevious());
            $this->assertSame($this->rateName('tenant:1'), $exception->scope());
        }
    }

    /**
     * Assert resolved limits follow override, resolver, config precedence.
     */
    #[WithConfig('ssh.governance.policy', ConnectionGovernorPolicy::class)]
    public function testResolveLimitsUsesOverrideResolverConfigPrecedence(): void
    {
        $limits = $this->app->make(ConnectionGovernor::class)->resolveLimits(
            $this->connection()->group('tenant:1')->limits(perTarget: 9)
        );

        $this->assertSame(9, $limits->perTarget);
        $this->assertSame(4, $limits->perGroup);
        $this->assertSame(5, $limits->rate);
        $this->assertSame(6, $limits->rateWindow);
        $this->assertSame(7, $limits->fanout);
    }

    /**
     * Assert governance values reserve zero for documented disabled limits.
     */
    public function testGovernanceLimitsRejectInvalidNumericValues(): void
    {
        $operations = [
            fn () => new GovernanceLimits(perTarget: -1),
            fn () => new GovernanceLimits(perGroup: -1),
            fn () => new GovernanceLimits(rate: -1),
            fn () => new GovernanceLimits(rateWindow: 0),
            fn () => new GovernanceLimits(fanout: -1),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected governance numeric validation to fail.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $limits = new GovernanceLimits(perTarget: 0, perGroup: 0, rate: 0, rateWindow: 1, fanout: 0);

        $this->assertSame(0, $limits->perTarget);
        $this->assertSame(0, $limits->perGroup);
        $this->assertSame(0, $limits->rate);
        $this->assertSame(1, $limits->rateWindow);
        $this->assertSame(0, $limits->fanout);
    }

    /**
     * Assert concurrency wait timeouts cannot be negative.
     */
    public function testAcquireRejectsNegativeWaitTimeout(): void
    {
        $this->app->make('config')->set('ssh.governance.wait_timeout', -1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSH governance wait_timeout must not be negative.');

        $this->app->make(ConnectionGovernor::class)->acquire(
            $this->connection(),
            new GovernanceLimits(perTarget: 1),
        );
    }

    /**
     * Assert rate wait timeouts cannot be negative.
     */
    public function testGateRateRejectsNegativeWaitTimeout(): void
    {
        $this->app->make('config')->set('ssh.governance.rate_wait_timeout', -1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSH governance rate_wait_timeout must not be negative.');

        $this->app->make(ConnectionGovernor::class)->gateRate(
            'tenant:1',
            new GovernanceLimits(rate: 1, rateWindow: 1),
        );
    }

    /**
     * Assert limiter polling cannot use a non-positive interval.
     */
    public function testGateRateRejectsNonPositiveSleep(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));
        $this->app->make('config')->set('ssh.governance.sleep', 0);

        $redis->expects('throttle')
            ->with($this->rateName('tenant:1'))
            ->returns(new ConnectionGovernorDurationBuilder($this->rateName('tenant:1')));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SSH governance sleep must be positive.');

        $this->app->make(ConnectionGovernor::class)->gateRate(
            'tenant:1',
            new GovernanceLimits(rate: 1, rateWindow: 1),
        );
    }

    /**
     * Assert disabled governance returns an empty lease without Redis calls.
     */
    #[WithConfig('ssh.governance.per_target_concurrency', 0)]
    #[WithConfig('ssh.governance.per_group_concurrency', 0)]
    public function testDisabledConcurrencyReturnsEmptyLease(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $this->app->instance(RedisFactory::class, new ConnectionGovernorRedisFactory($redis));
        $redis->expects('funnel')->never();

        $lease = $this->app->make(ConnectionGovernor::class)->acquire($this->connection()->group('tenant:1'));

        $lease->release();
        $this->assertFalse($lease->lost());
    }

    /**
     * Create a pending test connection.
     */
    protected function connection(): PendingConnection
    {
        return $this->app->make(SshManager::class)->to('node.internal');
    }

    /**
     * Get the expected target limiter name.
     */
    protected function targetName(PendingConnection $connection): string
    {
        return 'ssh:target:' . hash('sha256', $connection->host() . '|' . $connection->getPort());
    }

    /**
     * Get the expected group limiter name.
     */
    protected function groupName(string $group): string
    {
        return 'ssh:group:' . hash('sha256', $group);
    }

    /**
     * Get the expected rate limiter name.
     */
    protected function rateName(string $group): string
    {
        return 'ssh:rate:' . hash('sha256', $group);
    }
}

class ConnectionGovernorRedisFactory implements RedisFactory
{
    /**
     * @var array<int, null|string>
     */
    public array $connections = [];

    public function __construct(
        protected RedisProxy $redis,
    ) {
    }

    /**
     * Get a Redis connection by name.
     */
    public function connection(UnitEnum|string|null $name = null): RedisProxy
    {
        $this->connections[] = $name instanceof UnitEnum ? $name->value : $name;

        return $this->redis;
    }

    /**
     * Disconnect the given connection and remove it from local cache.
     */
    public function purge(UnitEnum|string|null $name = null): void
    {
    }

    /**
     * Enable Redis command events.
     */
    public function enableEvents(): void
    {
    }

    /**
     * Disable Redis command events.
     */
    public function disableEvents(): void
    {
    }
}

class ConnectionGovernorConcurrencyBuilder extends ConcurrencyLimiterBuilder
{
    public function __construct(
        string $name,
        protected ?ConnectionGovernorTestLease $lease = null,
        protected bool $shouldTimeout = false,
    ) {
        parent::__construct(Double::for(RedisProxy::class)->strict(), $name);
    }

    /**
     * Acquire a fake lease.
     */
    public function acquire(): RedisConcurrencyLease
    {
        if ($this->shouldTimeout) {
            throw new LimiterTimeoutException;
        }

        return $this->lease ?? new ConnectionGovernorTestLease($this->name);
    }
}

class ConnectionGovernorDurationBuilder extends DurationLimiterBuilder
{
    public int $tokens = 0;

    public function __construct(
        string $name,
        protected bool $shouldTimeout = false,
    ) {
        parent::__construct(Double::for(RedisProxy::class)->strict(), $name);
    }

    /**
     * Execute the callback if the fake rate gate is open.
     */
    public function then(callable $callback, ?callable $failure = null): mixed
    {
        if ($this->shouldTimeout) {
            throw new LimiterTimeoutException;
        }

        ++$this->tokens;

        return $callback();
    }
}

class ConnectionGovernorTestLease extends RedisConcurrencyLease
{
    public bool $released = false;

    public bool $refreshed = true;

    public function __construct(
        public string $label,
        protected ?RuntimeException $releaseException = null,
    ) {
    }

    /**
     * Release the fake lease.
     */
    public function release(): bool
    {
        $this->released = true;

        if ($this->releaseException !== null) {
            throw $this->releaseException;
        }

        return true;
    }

    /**
     * Get the fake owner.
     */
    public function owner(): string
    {
        return $this->label;
    }

    /**
     * Refresh the fake lease.
     */
    public function refresh(?int $seconds = null): bool
    {
        return $this->refreshed;
    }

    /**
     * Get the fake remaining lifetime.
     */
    public function getRemainingLifetime(): ?float
    {
        return 60.0;
    }
}

class ConnectionGovernorPolicy implements ResolvesGovernanceLimits
{
    /**
     * Resolve test governance limits.
     */
    public function resolveGovernanceLimits(SshTarget $target, ?string $group): ?GovernanceLimits
    {
        return new GovernanceLimits(
            perGroup: 4,
            rate: 5,
            rateWindow: 6,
            fanout: 7,
        );
    }
}
