<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

interface Store
{
    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed;

    /**
     * Retrieve multiple items from the cache by key.
     * Items not found in the cache will have a null value.
     *
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    public function many(array $keys): array;

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool;

    /**
     * Store multiple items in the cache for a given number of seconds.
     *
     * @param array<array-key, mixed> $values
     */
    public function putMany(array $values, int $seconds): bool;

    /**
     * Store only if the key is absent, including when the proposed lifetime is permanent.
     *
     * @param null|positive-int $seconds
     */
    public function add(string $key, mixed $value, ?int $seconds): bool;

    /**
     * Add a signed amount. Reject invalid values and overflow without writing.
     */
    public function increment(string $key, int $value = 1): int|false;

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool;

    /**
     * Set the expiration of a cached item.
     */
    public function touch(string $key, int $seconds): bool;

    /**
     * Remove the key. An absent key succeeds. Return false only on failure.
     */
    public function forget(string $key): bool;

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool;

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string;
}
