<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Cache\TaggableStore;
use InvalidArgumentException;

use function is_null;

final class StackStoreProxy implements Store
{
    private TaggableStore|false|null $index = null;

    /** @var null|positive-int */
    private readonly ?int $ttl;

    /**
     * Create a stack layer with an optional positive lifetime cap.
     */
    public function __construct(private readonly Store $store, ?int $ttl = null)
    {
        if ($ttl !== null && $ttl <= 0) {
            throw new InvalidArgumentException('A cache stack layer TTL must be greater than zero.');
        }

        $this->ttl = $ttl;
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

    public function taggableStore(): ?TaggableStore
    {
        $this->index ??= $this->store instanceof TaggableStore && $this->store->supportsTags()
            ? $this->store
            : false;

        return $this->index ?: null;
    }

    /** @param null|non-empty-list<non-empty-string> $tags */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        $ttl = $seconds === null ? $this->ttl : $this->effectiveTtl($seconds);
        if ($tags !== null && ($indexed = $this->taggableStore()) !== null) {
            return $indexed->put($key, $value, $ttl, $tags);
        }

        return $ttl === null ? $this->store->forever($key, $value) : $this->store->put($key, $value, $ttl);
    }

    /** @param null|non-empty-list<non-empty-string> $tags */
    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool
    {
        $ttl = $seconds === null ? $this->ttl : $this->effectiveTtl($seconds);
        if ($tags !== null && ($indexed = $this->taggableStore()) !== null) {
            return $indexed->putMany($values, $ttl, $tags);
        }

        if ($ttl !== null) {
            return $this->store->putMany($values, $ttl);
        }

        $result = true;
        foreach ($values as $key => $value) {
            $result = $this->store->forever((string) $key, $value) && $result;
        }

        return $result;
    }

    /**
     * @param null|positive-int $seconds
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        $ttl = $seconds === null ? $this->ttl : $this->effectiveTtl($seconds);
        if ($tags !== null && ($indexed = $this->taggableStore()) !== null) {
            return $indexed->add($key, $value, $ttl, $tags);
        }

        return $this->store->add($key, $value, $ttl);
    }

    public function increment(string $key, int $value = 1): int|false
    {
        return $this->store->increment($key, $value);
    }

    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, null);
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
     *
     * @return ($seconds is positive-int ? positive-int : int)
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
