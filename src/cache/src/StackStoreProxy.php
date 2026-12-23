<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\Store;
use InvalidArgumentException;

use function is_null;

class StackStoreProxy implements Store
{
    /**
     * Create a stack layer with an optional positive lifetime cap.
     */
    public function __construct(protected Store $store, protected ?int $ttl = null)
    {
        if ($ttl !== null && $ttl <= 0) {
            throw new InvalidArgumentException('A cache stack layer TTL must be greater than zero.');
        }
    }

    /**
     * Get the wrapped store.
     */
    public function getStore(): Store
    {
        return $this->store;
    }

    /**
     * Get the layer TTL override in seconds, if configured.
     */
    public function getTtl(): ?int
    {
        return $this->ttl;
    }

    public function get(string $key): mixed
    {
        return $this->store->get($key);
    }

    public function many(array $keys): array
    {
        return $this->store->many($keys);
    }

    public function put(string $key, mixed $value, int $seconds): bool
    {
        return $this->store->put($key, $value, $this->effectiveTtl($seconds));
    }

    public function putMany(array $values, int $seconds): bool
    {
        return $this->store->putMany($values, $this->effectiveTtl($seconds));
    }

    /**
     * Store multiple items across every backing store of a failover-containing layer.
     *
     * @internal
     *
     * @param array<array-key, mixed> $values
     */
    public function putManyAcrossBackends(array $values, int $seconds): bool
    {
        $effectiveTtl = $this->effectiveTtl($seconds);

        if ($this->store instanceof FailoverStore
            || $this->store instanceof StackStore
            || $this->store instanceof MemoizedStore) {
            return $this->store->putManyAcrossBackends($values, $effectiveTtl);
        }

        return $this->store->putMany($values, $effectiveTtl);
    }

    public function increment(string $key, int $value = 1): bool|int
    {
        return $this->store->increment($key, $value);
    }

    public function decrement(string $key, int $value = 1): bool|int
    {
        return $this->store->decrement($key, $value);
    }

    public function forever(string $key, mixed $value): bool
    {
        if (is_null($this->ttl)) {
            return $this->store->forever($key, $value);
        }

        return $this->store->put($key, $value, $this->ttl);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        return $this->store->touch($key, $this->effectiveTtl($seconds));
    }

    /**
     * Clamp a TTL to this layer's configured maximum lifetime.
     */
    private function effectiveTtl(int $seconds): int
    {
        return is_null($this->ttl) || $seconds < $this->ttl ? $seconds : $this->ttl;
    }

    public function forget(string $key): bool
    {
        return $this->store->forget($key);
    }

    public function flush(): bool
    {
        return $this->store->flush();
    }

    public function getPrefix(): string
    {
        return $this->store->getPrefix();
    }
}
