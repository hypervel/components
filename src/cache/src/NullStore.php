<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\TaggableStore;

class NullStore implements CanFlushLocks, LockProvider, TaggableStore
{
    use RetrievesMultipleKeys;

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        return null;
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        return $seconds !== null && $seconds <= 0;
    }

    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool
    {
        return $values === [] || ($seconds !== null && $seconds <= 0);
    }

    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): false
    {
        return false;
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1, ?array $tags = null): false
    {
        return false;
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return false;
    }

    public function supportsTags(): bool
    {
        return true;
    }

    public function invalidateTags(array $tags): bool
    {
        return true;
    }

    public function supportsLocks(): bool
    {
        return true;
    }

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): NoLock
    {
        return new NoLock($name, $seconds, $owner);
    }

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): NoLock
    {
        return $this->lock($name, 0, $owner);
    }

    /**
     * Determine if the store can currently flush locks.
     */
    public function supportsFlushingLocks(): bool
    {
        return true;
    }

    /**
     * Flush all locks managed by the store.
     */
    public function flushLocks(): bool
    {
        return true;
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        return $seconds <= 0;
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        return true;
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        return true;
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return '';
    }
}
