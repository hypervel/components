<?php

declare(strict_types=1);

namespace Hypervel\Redis\Limiters;

use Hypervel\Contracts\Limiters\LimiterTimeoutException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Redis\LuaScripts;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\Sleep;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Throwable;

use function array_map;
use function Hypervel\Support\now;
use function is_callable;
use function is_string;
use function min;
use function range;

class ConcurrencyLimiter
{
    /** @internal */
    public const string EXPLICIT_HASH_TAG_SLOT_STEM = '_funnel:t:';

    /** @internal */
    public const string GENERATED_HASH_TAG_SLOT_STEM = '_funnel:{f:';

    /**
     * Precomputed slot names. Built once in the constructor.
     *
     * @var list<string>
     */
    protected array $slots;

    /**
     * The slot key prefix.
     */
    protected string $keyPrefix;

    /**
     * Create a new concurrency limiter instance.
     *
     * @param RedisProxy $redis the Redis connection instance
     * @param string $name the name of the limiter
     * @param int $maxLocks the allowed number of concurrent tasks
     * @param int $releaseAfter the number of seconds a slot should be maintained
     */
    public function __construct(
        protected RedisProxy $redis,
        string $name,
        protected int $maxLocks,
        protected int $releaseAfter
    ) {
        if ($releaseAfter < 0) {
            throw new InvalidArgumentException('The slot lifetime cannot be negative.');
        }

        $redis->ensurePrimaryReads('Funnels');
        $this->keyPrefix = self::slotPrefix($name);

        $this->slots = $maxLocks < 1
            ? []
            : array_map(fn (int $i): string => $this->keyPrefix . $i, range(1, $maxLocks));
    }

    /**
     * Keep all slots on one Cluster node, even through stores that hide the connection.
     * Explicit tags and generated tags must never alias each other.
     *
     * @internal
     */
    public static function slotPrefix(string $name): string
    {
        return RedisConnection::hasHashTag($name)
            ? self::EXPLICIT_HASH_TAG_SLOT_STEM . $name . ':'
            : self::GENERATED_HASH_TAG_SLOT_STEM . $name . '}:';
    }

    /**
     * Acquire a lease on one of the limiter's slots, waiting up to the given timeout.
     *
     * @throws LimiterTimeoutException
     */
    public function acquire(int $timeout, int $sleep = 250): ConcurrencyLease
    {
        if ($sleep < 1) {
            throw new InvalidArgumentException('The polling interval must be at least one millisecond.');
        }

        if ($this->slots === []) {
            throw new LimiterTimeoutException;
        }

        $id = Str::random(20);

        $deadline = (int) now()->format('Uu') + $timeout * 1_000_000;

        while (! $slot = $this->claimSlot($id)) {
            $remaining = $deadline - (int) now()->format('Uu');

            if ($remaining <= 0) {
                throw new LimiterTimeoutException;
            }

            ConnectionResolver::releaseIdleConnections();
            // Allow a final attempt without sleeping beyond the remaining wait.
            Sleep::usleep(min($sleep * 1000, $remaining));
        }

        return new ConcurrencyLease($this->redis, $slot, $id, $this->releaseAfter);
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

        return true;
    }

    /**
     * Attempt to claim a free slot.
     *
     * @param string $id a unique identifier for this lease
     */
    protected function claimSlot(string $id): false|string
    {
        $result = $this->redis->ensureNotQueueing()->withConnection(
            fn (RedisConnection $connection): mixed => $connection->evalWithShaCache(
                LuaScripts::acquireConcurrencySlot(),
                $this->slots,
                [$this->keyPrefix, $this->releaseAfter, $id],
            ),
        );

        return is_string($result) ? $result : false;
    }
}
