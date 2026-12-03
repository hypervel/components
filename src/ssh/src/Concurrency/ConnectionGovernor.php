<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Concurrency;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Limiters\Lease;
use Hypervel\Contracts\Limiters\LimiterTimeoutException;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Redis\RedisProxy;
use Hypervel\Ssh\Contracts\ResolvesGovernanceLimits;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Hypervel\Ssh\Exceptions\RateLimitException;
use Hypervel\Ssh\PendingConnection;
use InvalidArgumentException;
use Throwable;

class ConnectionGovernor
{
    public function __construct(
        protected Repository $config,
        protected RedisFactory $redis,
        protected Container $container,
    ) {
    }

    /**
     * Acquire configured target and group limit leases.
     */
    public function acquire(PendingConnection $connection, ?GovernanceLimits $limits = null): ConnectionLease
    {
        $limits ??= $this->resolveLimits($connection);
        $names = $this->limitNames($connection, $limits);
        if ($names === []) {
            return ConnectionLease::empty();
        }

        $leases = [];
        $ttl = $this->leaseTtl();
        $expiresAt = hrtime(true) / 1e9 + $ttl;

        try {
            foreach ($names as $name => $limit) {
                $leases[] = $this->acquireLease($name, $limit);
            }

            $aggregate = new ConnectionLease($leases, $expiresAt, $ttl);
            $aggregate->ensureRemaining(0);

            return $aggregate;
        } catch (Throwable $exception) {
            while (($lease = array_pop($leases)) !== null) {
                try {
                    $lease->release();
                } catch (Throwable $cleanupException) {
                    $exception = Coroutine::preferCancellation($exception, $cleanupException);
                }
            }

            throw $exception;
        }
    }

    /**
     * Gate one SSH operation through the configured group rate limit.
     */
    public function gateRate(?string $group, GovernanceLimits $limits): void
    {
        if ($group === null) {
            return;
        }

        if (($limits->rate ?? 0) <= 0) {
            return;
        }

        if (($limits->rateWindow ?? 0) <= 0) {
            throw new InvalidArgumentException('SSH governance per-group rate windows must be positive when rate limiting is enabled.');
        }

        $name = $this->rateName($group);
        $waitTimeout = $this->rateWaitTimeout();

        try {
            $this->redisConnection()
                ->throttle($name)
                ->allow($limits->rate)
                ->every($limits->rateWindow)
                ->block($waitTimeout)
                ->sleep($this->sleep())
                ->then(fn (): true => true);
        } catch (LimiterTimeoutException $exception) {
            throw new RateLimitException(
                message: "The SSH rate limit [{$name}] was not available within {$waitTimeout} seconds.",
                scope: $name,
                waitTimeout: $waitTimeout,
                previous: $exception,
            );
        }
    }

    /**
     * Resolve the effective governance limits for a checkout.
     */
    public function resolveLimits(PendingConnection $connection): GovernanceLimits
    {
        $config = new GovernanceLimits(
            perTarget: $this->config->integer('ssh.governance.per_target_concurrency'),
            perGroup: $this->config->integer('ssh.governance.per_group_concurrency'),
            rate: $this->config->integer('ssh.governance.per_group_rate'),
            rateWindow: $this->config->integer('ssh.governance.per_group_rate_window'),
            fanout: $this->config->integer('ssh.governance.fanout_concurrency'),
        );

        return ($connection->getGovernanceLimits() ?? new GovernanceLimits)
            ->withFallback($this->resolvePolicyLimits($connection) ?? new GovernanceLimits)
            ->withFallback($config);
    }

    /**
     * Get the lease refresh interval.
     */
    public function leaseRefreshInterval(): int
    {
        $leaseTtl = $this->leaseTtl();
        $interval = $this->config->integer('ssh.governance.lease_refresh_interval');

        if ($interval <= 0 || $interval >= $leaseTtl) {
            throw new InvalidArgumentException('SSH governance lease_refresh_interval must be greater than 0 and less than lease_ttl.');
        }

        return $interval;
    }

    /**
     * Determine if an operation timeout needs lease refreshing.
     */
    public function shouldRefreshForTimeout(?int $timeout): bool
    {
        return $timeout !== null && $timeout >= ($this->leaseTtl() - $this->leaseRefreshInterval());
    }

    /**
     * Acquire one Redis funnel lease.
     */
    protected function acquireLease(string $name, int $limit): Lease
    {
        $waitTimeout = $this->waitTimeout();

        try {
            return $this->redisConnection()
                ->funnel($name)
                ->limit($limit)
                ->releaseAfter($this->leaseTtl())
                ->block($waitTimeout)
                ->sleep($this->sleep())
                ->acquire();
        } catch (LimiterTimeoutException $exception) {
            throw new ConcurrencyLimitException(
                message: "The SSH concurrency limit [{$name}] was not available within {$waitTimeout} seconds.",
                scope: $name,
                waitTimeout: $waitTimeout,
                previous: $exception,
            );
        }
    }

    /**
     * Resolve policy-provided governance limits.
     */
    protected function resolvePolicyLimits(PendingConnection $connection): ?GovernanceLimits
    {
        $resolver = $this->config->nullableString('ssh.governance.policy', null);

        if ($resolver === null || $resolver === '') {
            return null;
        }

        $policy = $this->container->make($resolver);

        if (! $policy instanceof ResolvesGovernanceLimits) {
            throw new InvalidArgumentException("The SSH governance policy [{$resolver}] must implement [" . ResolvesGovernanceLimits::class . '].');
        }

        return $policy->resolveGovernanceLimits($connection, $connection->getGroup());
    }

    /**
     * Get limit names and sizes for a pending connection.
     *
     * @return array<string, int>
     */
    protected function limitNames(PendingConnection $connection, GovernanceLimits $limits): array
    {
        $names = [];

        if (($limits->perTarget ?? 0) > 0) {
            $this->addTargetLimits($connection, $limits->perTarget, $names);
        }

        $group = $connection->getGroup();

        if ($group !== null && ($limits->perGroup ?? 0) > 0) {
            $names[$this->groupName($group)] = $limits->perGroup;
        }

        ksort($names);

        return $names;
    }

    /**
     * Add target limits for a destination and its recursive bastion route.
     *
     * @param array<string, int> $names
     */
    protected function addTargetLimits(PendingConnection $connection, int $limit, array &$names): void
    {
        $names[$this->targetName($connection)] = $limit;

        foreach ($connection->bastions() as $bastion) {
            $this->addTargetLimits($bastion, $limit, $names);
        }
    }

    /**
     * Get the Redis connection used for SSH governance.
     */
    protected function redisConnection(): RedisProxy
    {
        return $this->redis->connection($this->config->string('ssh.governance.redis_connection'));
    }

    /**
     * Get the target limiter name.
     */
    protected function targetName(PendingConnection $connection): string
    {
        return 'ssh:target:' . hash('sha256', $connection->host() . '|' . $connection->getPort());
    }

    /**
     * Get the group concurrency limiter name.
     */
    protected function groupName(string $group): string
    {
        return 'ssh:group:' . hash('sha256', $group);
    }

    /**
     * Get the group rate limiter name.
     */
    protected function rateName(string $group): string
    {
        return 'ssh:rate:' . hash('sha256', $group);
    }

    /**
     * Get the concurrency wait timeout.
     */
    protected function waitTimeout(): int
    {
        $waitTimeout = $this->config->integer('ssh.governance.wait_timeout');

        if ($waitTimeout < 0) {
            throw new InvalidArgumentException('SSH governance wait_timeout must not be negative.');
        }

        return $waitTimeout;
    }

    /**
     * Get the rate wait timeout.
     */
    protected function rateWaitTimeout(): int
    {
        $waitTimeout = $this->config->integer('ssh.governance.rate_wait_timeout');

        if ($waitTimeout < 0) {
            throw new InvalidArgumentException('SSH governance rate_wait_timeout must not be negative.');
        }

        return $waitTimeout;
    }

    /**
     * Get the limiter polling interval.
     */
    protected function sleep(): int
    {
        $sleep = $this->config->integer('ssh.governance.sleep');

        if ($sleep <= 0) {
            throw new InvalidArgumentException('SSH governance sleep must be positive.');
        }

        return $sleep;
    }

    /**
     * Get the crash-reclaim TTL for held leases.
     */
    protected function leaseTtl(): int
    {
        $leaseTtl = $this->config->integer('ssh.governance.lease_ttl');

        if ($leaseTtl <= 0) {
            throw new InvalidArgumentException('SSH governance lease_ttl must be positive.');
        }

        return $leaseTtl;
    }
}
