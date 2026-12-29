<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Cache;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Redis\RedisPattern;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyManager;

use function array_keys;
use function array_values;
use function is_string;
use function str_starts_with;

class TenantCacheStore implements CanFlushLocks, LockProvider, Store
{
    /**
     * Create a tenant-scoped cache store.
     */
    public function __construct(
        protected ArrayStore|RedisStore $store,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        return $this->store->get($this->qualify($key));
    }

    /**
     * Retrieve multiple items from the cache by key.
     */
    public function many(array $keys): array
    {
        $prefix = $this->tenantPrefix();
        $qualified = [];

        foreach ($keys as $key) {
            $key = (string) $key;
            $qualified[$key] = $prefix . $key;
        }

        $values = $this->store->many(array_values($qualified));
        $results = [];

        foreach ($qualified as $key => $qualifiedKey) {
            $results[$key] = $values[$qualifiedKey] ?? null;
        }

        return $results;
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        return $this->store->put(
            $this->qualify($key),
            $value,
            $seconds,
        );
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, int $seconds): bool
    {
        $prefix = $this->tenantPrefix();
        $qualified = [];

        foreach ($values as $key => $value) {
            $qualified[$prefix . (string) $key] = $value;
        }

        return $this->store->putMany($qualified, $seconds);
    }

    /**
     * Store an item in the cache if it does not exist.
     */
    public function add(string $key, mixed $value, int $seconds): bool
    {
        $key = $this->qualify($key);

        if ($this->store instanceof RedisStore) {
            return $this->store->add($key, $value, $seconds);
        }

        // The array store has no add method. Its reads and writes never yield, so this cannot interleave.
        return $this->store->get($key) === null && $this->store->put($key, $value, $seconds);
    }

    /**
     * Increment the value of an item.
     */
    public function increment(string $key, int $value = 1): bool|int
    {
        return $this->store->increment($this->qualify($key), $value);
    }

    /**
     * Decrement the value of an item.
     */
    public function decrement(string $key, int $value = 1): bool|int
    {
        return $this->store->decrement($this->qualify($key), $value);
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->store->forever($this->qualify($key), $value);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        return $this->store->touch($this->qualify($key), $seconds);
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        return $this->store->forget($this->qualify($key));
    }

    /**
     * Remove every cached item owned by the current tenant.
     */
    public function flush(): bool
    {
        if ($this->store instanceof RedisStore) {
            $pattern = RedisPattern::escape($this->getPrefix()) . '*';
            $this->store->connection()->flushByPattern($pattern);

            return true;
        }

        $prefix = $this->tenantPrefix();

        foreach (array_keys($this->store->all(unserialize: false)) as $key) {
            if (is_string($key) && str_starts_with($key, $prefix)) {
                $this->store->forget($key);
            }
        }

        return true;
    }

    /**
     * Get the complete cache key prefix for the current tenant.
     */
    public function getPrefix(): string
    {
        return $this->store->getPrefix() . $this->tenantPrefix();
    }

    public function supportsFlushingLocks(): bool
    {
        return $this->store->supportsFlushingLocks();
    }

    public function flushLocks(): bool
    {
        return $this->store->flushLocksForPrefix($this->tenantPrefix());
    }

    public function supportsLocks(): bool
    {
        return true;
    }

    /**
     * Get a tenant-scoped lock instance.
     */
    public function lock(
        string $name,
        int $seconds = 0,
        ?string $owner = null,
    ): Lock {
        return $this->store->lock(
            $this->qualify($name),
            $seconds,
            $owner,
        );
    }

    /**
     * Restore a tenant-scoped lock using its owner identifier.
     */
    public function restoreLock(string $name, string $owner): Lock
    {
        return $this->store->restoreLock(
            $this->qualify($name),
            $owner,
        );
    }

    /**
     * Qualify a logical cache key for the current tenant.
     */
    protected function qualify(string $key): string
    {
        return $this->tenantPrefix() . $key;
    }

    /**
     * Return the current tenant's cache namespace.
     */
    protected function tenantPrefix(): string
    {
        $tenantKey = $this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forCacheStore();

        return $this->tenancy->tenantScopedKey('', $tenantKey);
    }
}
