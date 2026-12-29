<?php

declare(strict_types=1);

namespace Hypervel\Redis\Limiters;

use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Limiters\LimiterTimeoutException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\InteractsWithTime;
use Throwable;

class ConcurrencyLimiterBuilder
{
    use InteractsWithTime;

    /**
     * The maximum number of entities that can hold the lock at the same time.
     */
    public int $maxLocks;

    /**
     * The number of seconds to maintain the lock until it is automatically released.
     */
    public int $releaseAfter = 60;

    /**
     * The amount of time to block until a lock is available.
     */
    public int $timeout = 3;

    /**
     * The number of milliseconds to wait between attempts to acquire the lock.
     */
    public int $sleep = 250;

    /**
     * Create a new builder instance.
     *
     * @param RedisProxy $connection the Redis connection instance
     * @param string $name the name of the lock
     */
    public function __construct(
        public RedisProxy $connection,
        public string $name
    ) {
    }

    /**
     * Set the maximum number of locks that can be obtained per time window.
     *
     * @return $this
     */
    public function limit(int $maxLocks): static
    {
        $this->maxLocks = $maxLocks;

        return $this;
    }

    /**
     * Set the number of seconds until the lock will be released.
     *
     * @return $this
     */
    public function releaseAfter(DateTimeInterface|DateInterval|int $releaseAfter): static
    {
        $this->releaseAfter = $this->expirySeconds($releaseAfter);

        return $this;
    }

    /**
     * Set the amount of time to block until a lock is available.
     *
     * @return $this
     */
    public function block(int $timeout): static
    {
        $this->timeout = $timeout;

        return $this;
    }

    /**
     * Set the number of milliseconds to wait between lock acquisition attempts.
     *
     * @return $this
     */
    public function sleep(int $sleep): static
    {
        $this->sleep = $sleep;

        return $this;
    }

    /**
     * Acquire a lease on one of the limiter's slots, waiting up to the configured timeout.
     *
     * @throws LimiterTimeoutException
     */
    public function acquire(): ConcurrencyLease
    {
        return $this->createLimiter()->acquire($this->timeout, $this->sleep);
    }

    /**
     * Execute the given callback if a lock is obtained, otherwise call the failure callback.
     *
     * @throws LimiterTimeoutException
     */
    public function then(callable $callback, ?callable $failure = null): mixed
    {
        try {
            $lease = $this->acquire();
        } catch (LimiterTimeoutException $e) {
            if ($failure) {
                return $failure($e);
            }

            throw $e;
        }

        $callbackException = null;

        try {
            $result = $callback();
        } catch (Throwable $exception) {
            $callbackException = $exception;
        }

        try {
            $lease->release();
        } catch (Throwable $exception) {
            throw Coroutine::preferCancellation($callbackException, $exception);
        }

        if ($callbackException !== null) {
            throw $callbackException;
        }

        return $result;
    }

    /**
     * Create the concurrency limiter instance.
     */
    protected function createLimiter(): ConcurrencyLimiter
    {
        return new ConcurrencyLimiter($this->connection, $this->name, $this->maxLocks, $this->releaseAfter);
    }
}
