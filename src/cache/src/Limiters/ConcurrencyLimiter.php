<?php

declare(strict_types=1);

namespace Hypervel\Cache\Limiters;

use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Limiters\Lease;
use Hypervel\Contracts\Limiters\LimiterTimeoutException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Redis\Limiters\ConcurrencyLimiter as RedisLimiter;
use Hypervel\Support\Sleep;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Throwable;

use function array_map;
use function Hypervel\Support\now;
use function is_callable;
use function min;
use function range;

class ConcurrencyLimiter
{
    /**
     * Precomputed slot names. Built once in the constructor.
     *
     * @var list<string>
     */
    protected array $slots;

    protected string $keyPrefix;

    /**
     * Create a new concurrency limiter instance.
     *
     * @param LockProvider $store the cache store instance
     * @param string $name the name of the limiter
     * @param int $maxLocks the allowed number of concurrent locks
     * @param int $releaseAfter the number of seconds a slot should be maintained
     */
    public function __construct(
        protected LockProvider $store,
        string $name,
        protected int $maxLocks,
        protected int $releaseAfter,
    ) {
        if ($releaseAfter < 0) {
            throw new InvalidArgumentException('The slot lifetime cannot be negative.');
        }

        $this->keyPrefix = RedisLimiter::slotPrefix($name);
        $this->slots = $maxLocks < 1
            ? []
            : array_map(fn (int $i): string => $this->keyPrefix . $i, range(1, $maxLocks));
    }

    /**
     * Acquire a lease on one of the limiter's slots, waiting up to the given timeout.
     *
     * @throws LimiterTimeoutException
     */
    public function acquire(int $timeout, int $sleep = 250): Lease
    {
        if ($sleep < 1) {
            throw new InvalidArgumentException('The polling interval must be at least one millisecond.');
        }

        if ($this->slots === []) {
            throw new LimiterTimeoutException;
        }

        $id = Str::random(20);

        $deadline = (int) now()->format('Uu') + $timeout * 1_000_000;

        while (! $lock = $this->claimSlot($id)) {
            $remaining = $deadline - (int) now()->format('Uu');

            if ($remaining <= 0) {
                throw new LimiterTimeoutException;
            }

            ConnectionResolver::releaseIdleConnections();
            // Allow a final attempt without sleeping beyond the remaining wait.
            Sleep::usleep(min($sleep * 1000, $remaining));
        }

        return $lock instanceof RefreshableLock
            ? new RefreshableConcurrencyLease($lock)
            : new ConcurrencyLease($lock);
    }

    /**
     * Attempt to acquire the lock for the given number of seconds.
     *
     * When no callback is given, the slot is reserved fire-and-forget: it is
     * held until the releaseAfter TTL reclaims it. Use acquire() to obtain a
     * releasable lease instead.
     *
     * @throws LimiterTimeoutException
     * @throws Throwable
     */
    public function block(int $timeout, ?callable $callback = null, int $sleep = 250): mixed
    {
        $lease = $this->acquire($timeout, $sleep);

        if (is_callable($callback)) {
            try {
                $result = $callback();
            } catch (Throwable $throwable) {
                try {
                    $lease->release();
                } catch (Throwable $cleanupFailure) {
                    throw Coroutine::preferCancellation($throwable, $cleanupFailure);
                }

                throw $throwable;
            }

            $lease->release();

            return $result;
        }

        return true;
    }

    /**
     * Attempt to acquire a slot lock.
     */
    protected function claimSlot(string $id): false|Lock
    {
        foreach ($this->slots as $slotName) {
            $lock = $this->store->lock($slotName, $this->releaseAfter, $id);

            if ($lock->acquire()) {
                return $lock;
            }
        }

        return false;
    }
}
