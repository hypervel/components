<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Redis\LuaScripts;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use InvalidArgumentException;
use RedisException;

use function is_int;

class RedisLock extends Lock implements RefreshableLock
{
    /**
     * The Redis connection proxy.
     */
    protected RedisProxy $redis;

    /**
     * Create a new lock instance.
     */
    public function __construct(RedisProxy $redis, string $name, int $seconds, ?string $owner = null)
    {
        parent::__construct($name, $seconds, $owner);

        $this->redis = $redis->ensurePrimaryReads('Cache locking');
    }

    /**
     * Attempt to acquire the lock.
     */
    public function acquire(): bool
    {
        if ($this->seconds > 0) {
            return $this->connection()->set($this->name, $this->owner, 'EX', $this->seconds, 'NX') === true;
        }

        return $this->connection()->setnx($this->name, $this->owner) === 1;
    }

    /**
     * Release the lock.
     */
    public function release(): bool
    {
        return $this->connection()->withConnection(function (RedisConnection $connection) {
            return (bool) $connection->eval(
                LuaScripts::releaseLock(),
                1,
                $this->name,
                ...$connection->pack([$this->owner])
            );
        });
    }

    /**
     * Releases this lock in disregard of ownership.
     */
    public function forceRelease(): void
    {
        $this->connection()->del($this->name);
    }

    /**
     * Returns the owner value written into the driver for this lock.
     */
    protected function getCurrentOwner(): ?string
    {
        return $this->connection()->get($this->name);
    }

    /**
     * Refresh the lock's TTL if still owned by this process.
     *
     * @throws InvalidArgumentException If an explicit non-positive TTL is provided
     */
    public function refresh(?int $seconds = null): bool
    {
        if ($seconds === null && $this->seconds <= 0) {
            return $this->isOwnedByCurrentProcess();
        }

        $seconds ??= $this->seconds;

        if ($seconds <= 0) {
            throw new InvalidArgumentException('Refresh requires a positive TTL.');
        }

        return $this->connection()->withConnection(function (RedisConnection $connection) use ($seconds) {
            $packedOwner = $connection->pack([$this->owner])[0];

            // The owner is packed because RedisLock writes through set(), but
            // seconds stays raw so Lua tonumber(ARGV[2]) works with serializers.
            return (bool) $connection->eval(
                LuaScripts::refreshLock(),
                1,
                $this->name,
                $packedOwner,
                $seconds,
            );
        });
    }

    /**
     * Get the number of seconds until the lock expires.
     */
    public function getRemainingLifetime(): ?float
    {
        $ttl = $this->connection()->ttl($this->name);

        if (! is_int($ttl)) {
            throw new RedisException('Redis TTL failed.');
        }

        // -2 = key doesn't exist, -1 = key has no expiry
        if ($ttl < 0) {
            return null;
        }

        return (float) $ttl;
    }

    /**
     * Get the Redis connection for a lock command.
     */
    private function connection(): RedisProxy
    {
        StoreContext::ensureNotQueuing($this->redis);

        return $this->redis;
    }

    /**
     * Get the name of the Redis connection being used to manage the lock.
     */
    public function getConnectionName(): string
    {
        return $this->redis->getName();
    }
}
