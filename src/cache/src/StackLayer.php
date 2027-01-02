<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Cache\TaggableStore;
use InvalidArgumentException;

final class StackLayer
{
    private TaggableStore|false|null $index = null;

    /** @var null|positive-int */
    public readonly ?int $ttl;

    /**
     * Create a stack layer with an optional positive lifetime cap.
     */
    public function __construct(public readonly Store $store, ?int $ttl = null)
    {
        if ($ttl !== null && $ttl <= 0) {
            throw new InvalidArgumentException('A cache stack layer TTL must be greater than zero.');
        }

        $this->ttl = $ttl;
    }

    /** @internal */
    public function taggableStore(): ?TaggableStore
    {
        $this->index ??= $this->store instanceof TaggableStore && $this->store->supportsTags()
            ? $this->store
            : false;

        return $this->index ?: null;
    }

    /**
     * @internal
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        $ttl = $this->effectiveTtl($seconds);
        if ($tags !== null && ($indexed = $this->taggableStore()) !== null) {
            return $indexed->put($key, $value, $ttl, $tags);
        }

        return $ttl === null ? $this->store->forever($key, $value) : $this->store->put($key, $value, $ttl);
    }

    /**
     * @internal
     * @param array<array-key, mixed> $values
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool
    {
        $ttl = $this->effectiveTtl($seconds);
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
     * @internal
     * @param null|positive-int $seconds
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        $ttl = $this->effectiveTtl($seconds);
        if ($tags !== null && ($indexed = $this->taggableStore()) !== null) {
            return $indexed->add($key, $value, $ttl, $tags);
        }

        return $this->store->add($key, $value, $ttl);
    }

    /**
     * @return ($seconds is null|positive-int ? null|positive-int : int)
     */
    private function effectiveTtl(?int $seconds): ?int
    {
        return $seconds === null || ($this->ttl !== null && $seconds > $this->ttl) ? $this->ttl : $seconds;
    }
}
