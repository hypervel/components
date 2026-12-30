<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis;

use DateInterval;
use DateTimeInterface;
use Hypervel\Cache\NamespacedTaggedCache;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\TagSet;
use Hypervel\Contracts\Cache\Store;
use UnitEnum;

use function hash;
use function Hypervel\Support\enum_value;
use function is_null;

class AllTaggedCache extends NamespacedTaggedCache
{
    protected const bool BATCH_TAGGED_WRITES = true;

    /**
     * The cache store implementation.
     *
     * @var RedisStore
     */
    protected Store $store;

    /**
     * The tag set instance.
     *
     * @var AllTagSet
     */
    protected TagSet $tags;

    /**
     * The all-mode tagged item key prefix.
     *
     * Safe to cache because AllTagSet identifiers are deterministic for this
     * tag set and flush() does not rotate the namespace in all mode.
     */
    private ?string $cachedTaggedItemKeyPrefix = null;

    /**
     * Store an item in the cache if the key does not exist.
     */
    public function add(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if ($ttl !== null) {
            $seconds = $this->getSeconds($ttl);

            if ($seconds <= 0) {
                return false;
            }

            return $this->store->allTagOps()->add()->execute(
                $this->itemKey($key),
                $value,
                $seconds,
                $this->tags->tagIds()
            );
        }

        if (is_null($this->getRaw($key))) {
            return $this->tryPut($key, $value, null);
        }

        return false;
    }

    protected function write(string $key, mixed $value, ?int $seconds): bool
    {
        $operations = $this->store->allTagOps();
        $key = $this->itemKey($key);
        $tags = $this->tags->tagIds();

        return $seconds === null
            ? $operations->forever()->execute($key, $value, $tags)
            : $operations->put()->execute($key, $value, $seconds, $tags);
    }

    protected function writeMany(array $values, int $seconds): bool
    {
        return $this->store->allTagOps()->putMany()->execute(
            $values,
            $seconds,
            $this->tags->tagIds(),
            $this->taggedItemKeyPrefix()
        );
    }

    /**
     * Set the expiration of a cached item.
     */
    public function touch(UnitEnum|string $key, DateInterval|DateTimeInterface|int $ttl): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        $seconds = $this->getSeconds($ttl);

        if ($seconds <= 0) {
            return $this->tryForget($key);
        }

        return $this->store->allTagOps()->touch()->execute(
            $this->itemKey($key),
            $seconds,
            $this->tags->tagIds()
        );
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->allTagOps()->increment()->execute(
            $this->itemKey($key),
            $value,
            $this->tags->tagIds()
        );
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->allTagOps()->decrement()->execute(
            $this->itemKey($key),
            $value,
            $this->tags->tagIds()
        );
    }

    protected function flushStore(): bool
    {
        $this->store->allTagOps()->flush()->execute($this->tags->tagIds());

        return true;
    }

    /**
     * Remove all stale reference entries from the tag set.
     */
    public function flushStale(): bool
    {
        $this->store->allTagOps()->flushStale()->execute($this->tags->tagIds());

        return true;
    }

    /**
     * Get a fully-qualified key for a tagged item.
     */
    public function taggedItemKey(string $key): string
    {
        return $this->taggedItemKeyPrefix() . $key;
    }

    /**
     * Get the all-mode tagged item key prefix.
     */
    private function taggedItemKeyPrefix(): string
    {
        return $this->cachedTaggedItemKeyPrefix ??= hash('xxh128', $this->tags->getNamespace()) . ':';
    }

    /**
     * Get the tag set instance (covariant return type).
     */
    public function getTags(): AllTagSet
    {
        return $this->tags;
    }
}
