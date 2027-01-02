<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Cache;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\ProvidesReplicaReads;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\ReplicaStore;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\TaggableStore;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;

use function array_map;
use function array_values;

class TenantCacheStore implements CanFlushLocks, LockProvider, ProvidesReplicaReads, TaggableStore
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
        return $this->readMany($this->store, $keys);
    }

    /** @internal */
    public function replicaStore(): ReplicaStore
    {
        if (! $this->store instanceof RedisStore) {
            throw new InvalidArgumentException('Tenant replica reads require a Redis backing store.');
        }

        $reader = $this->store->replicaStore();

        return new ReplicaStore(
            fn (string $key): mixed => $reader->get($this->qualify($key)),
            fn (array $keys): array => $this->readMany($reader, $keys),
        );
    }

    /**
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    private function readMany(ArrayStore|RedisStore|ReplicaStore $store, array $keys): array
    {
        $prefix = $this->tenantPrefix();
        $qualified = [];

        foreach ($keys as $key) {
            $key = (string) $key;
            $qualified[$key] = $prefix . $key;
        }

        $values = $store->many(array_values($qualified));
        $results = [];

        foreach ($qualified as $key => $qualifiedKey) {
            $results[$key] = $values[$qualifiedKey] ?? null;
        }

        return $results;
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        $prefix = $this->tenantPrefix();

        return $this->store->put($prefix . $key, $value, $seconds, $tags === null ? null : $this->qualifyTags($prefix, $tags));
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool
    {
        $prefix = $this->tenantPrefix();
        $qualified = [];

        foreach ($values as $key => $value) {
            $qualified[$prefix . (string) $key] = $value;
        }

        return $this->store->putMany($qualified, $seconds, $tags === null ? null : $this->qualifyTags($prefix, $tags));
    }

    /**
     * Store an item in the cache if it does not exist.
     */
    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        $prefix = $this->tenantPrefix();

        return $this->store->add($prefix . $key, $value, $seconds, $tags === null ? null : $this->qualifyTags($prefix, $tags));
    }

    public function increment(string $key, int $value = 1, ?array $tags = null): int|false
    {
        $prefix = $this->tenantPrefix();

        return $this->store->increment($prefix . $key, $value, $tags === null ? null : $this->qualifyTags($prefix, $tags));
    }

    public function supportsTags(): bool
    {
        return $this->store->supportsTags();
    }

    public function invalidateTags(array $tags): bool
    {
        return $this->store->invalidateTags($this->qualifyTags($this->tenantPrefix(), $tags));
    }

    /**
     * @param non-empty-list<non-empty-string> $tags
     * @return non-empty-list<non-empty-string>
     */
    private function qualifyTags(string $prefix, array $tags): array
    {
        return array_map(static fn (string $tag): string => $prefix . $tag, $tags);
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
        return $this->store->flushForPrefix($this->tenantPrefix());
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
