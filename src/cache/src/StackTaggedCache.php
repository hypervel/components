<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Cache\Store;
use UnitEnum;

use function Hypervel\Support\enum_value;
use function is_null;

/**
 * Any-mode tagged cache for the stack store.
 *
 * Writes push stack records through every layer: tagged writes on taggable
 * layers so indexes are recorded, plain writes above. Reads are not tag
 * operations; use the plain stack repository for L1 hits and L2 backfill.
 */
class StackTaggedCache extends AnyModeTaggedCache
{
    /**
     * The cache store implementation.
     *
     * @var StackStore
     */
    protected Store $store;

    /**
     * The tag set instance.
     *
     * @var StackTagSet
     */
    protected TagSet $tags;

    /**
     * Create a new tagged cache instance.
     */
    public function __construct(StackStore $store, StackTagSet $tags)
    {
        parent::__construct($store, $tags);
    }

    protected function write(string $key, mixed $value, ?int $seconds): bool
    {
        $record = ['value' => $value];

        if ($seconds !== null) {
            $record['ttl'] = $seconds;
        }

        return $this->store->putRecordTagged($this->tags->getNames(), $key, $record);
    }

    /**
     * Store an item in the cache if the key does not exist.
     */
    public function add(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if (! is_null($this->getPlainRaw($key))) {
            return false;
        }

        return $this->tryPut($key, $value, $ttl);
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->incrementTagged($this->tags->getNames(), $key, $value);
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(UnitEnum|string $key, int $value = 1): bool|int
    {
        return $value === PHP_INT_MIN ? false : $this->increment($key, -$value);
    }

    /**
     * Get the tag set instance (covariant return type).
     */
    public function getTags(): StackTagSet
    {
        return $this->tags;
    }
}
