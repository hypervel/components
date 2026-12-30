<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Cache\Store;
use UnitEnum;

use function Hypervel\Support\enum_value;
use function method_exists;

abstract class TaggedCache extends Repository
{
    protected const bool BATCH_TAGGED_WRITES = false;

    /**
     * The tag set instance.
     */
    protected TagSet $tags;

    /**
     * Create a new tagged cache instance.
     */
    public function __construct(Store $store, TagSet $tags)
    {
        parent::__construct($store);

        $this->tags = $tags;
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function tryPutMany(array $values, DateInterval|DateTimeInterface|int|null $ttl): bool
    {
        if (static::BATCH_TAGGED_WRITES || $ttl === null) {
            return parent::tryPutMany($values, $ttl);
        }

        $result = true;

        foreach ($values as $key => $value) {
            $result = $this->tryPut((string) $key, $value, $ttl) && $result;
        }

        return $result;
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->increment($this->itemKey($key), $value);
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->decrement($this->itemKey($key), $value);
    }

    protected function flushStore(): bool
    {
        return $this->store instanceof NullStore || $this->tags->reset();
    }

    /**
     * Get the tag set instance.
     */
    public function getTags(): TagSet
    {
        return $this->tags;
    }

    /**
     * Fire an event for this cache instance.
     */
    protected function event(object $event): void
    {
        if (method_exists($event, 'setTags')) {
            $event->setTags($this->tags->getNames());
        }

        parent::event($event);
    }

    /**
     * Give the cloned tagged cache a tag set on its cloned store.
     */
    public function __clone(): void
    {
        parent::__clone();

        $this->tags = $this->tags->withStore($this->store);
    }
}
