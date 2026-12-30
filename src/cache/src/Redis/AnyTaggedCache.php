<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis;

use DateInterval;
use DateTimeInterface;
use Generator;
use Hypervel\Cache\AnyModeTaggedCache;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\TagSet;
use Hypervel\Contracts\Cache\Store;
use UnitEnum;

use function Hypervel\Support\enum_value;

/**
 * Any-mode tagged cache for Redis 8.0+ enhanced tagging.
 *
 * Uses Redis hashes with field expiration for tagged writes.
 */
class AnyTaggedCache extends AnyModeTaggedCache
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
     * @var AnyTagSet
     */
    protected TagSet $tags;

    /**
     * Create a new tagged cache instance.
     */
    public function __construct(
        RedisStore $store,
        AnyTagSet $tags,
    ) {
        parent::__construct($store, $tags);
    }

    protected function write(string $key, mixed $value, ?int $seconds): bool
    {
        $operations = $this->store->anyTagOps();
        $tags = $this->tags->getNames();

        return $seconds === null
            ? $operations->forever()->execute($key, $value, $tags)
            : $operations->put()->execute($key, $value, $seconds, $tags);
    }

    protected function writeMany(array $values, int $seconds): bool
    {
        return $this->store->anyTagOps()->putMany()->execute($values, $seconds, $this->tags->getNames());
    }

    /**
     * Store an item in the cache if the key does not exist.
     */
    public function add(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        $seconds = null;

        if ($ttl !== null) {
            $seconds = $this->getSeconds($ttl);

            if ($seconds <= 0) {
                return false;
            }
        }

        return $this->store->anyTagOps()->add()->execute($key, $value, $seconds, $this->tags->getNames());
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->anyTagOps()->increment()->execute($key, $value, $this->tags->getNames());
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->anyTagOps()->decrement()->execute($key, $value, $this->tags->getNames());
    }

    /**
     * Get all items (keys and values) tagged with the current tags.
     *
     * This is useful for debugging or bulk operations on tagged items.
     *
     * @return Generator<string, mixed, void, void>
     */
    public function items(): Generator
    {
        return $this->store->anyTagOps()->getTagItems()->execute($this->tags->getNames());
    }

    /**
     * Get the tag set instance (covariant return type).
     */
    public function getTags(): AnyTagSet
    {
        return $this->tags;
    }
}
