<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\TaggableStore;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\DateFactory;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\InteractsWithTime;
use InvalidArgumentException;

use function array_fill_keys;
use function count;
use function microtime;
use function round;
use function serialize;
use function unserialize;

/** @phpstan-type CacheItem array{value: mixed, expiresAt: float, tags?: non-empty-list<non-empty-string>} */
abstract class AbstractArrayStore implements CanFlushLocks, LockProvider, TaggableStore
{
    use InteractsWithTime;
    use RetrievesMultipleKeys;

    /**
     * Create a new array-family store.
     *
     * @param bool $serializesValues indicates if values are serialized within the store
     * @param null|array<array-key, class-string>|bool $serializableClasses the classes that should be allowed during unserialization
     */
    public function __construct(
        protected bool $serializesValues = false,
        protected array|bool|null $serializableClasses = null,
        protected ?SerializableClassPolicy $serializableClassPolicy = null,
    ) {
    }

    /**
     * Get all of the cached values and their expiration times.
     *
     * @return array<array-key, CacheItem>
     */
    public function all(bool $unserialize = true): array
    {
        $storage = $this->getCacheItems();

        if ($unserialize === false || $this->serializesValues === false) {
            return $storage;
        }

        foreach ($storage as $key => $data) {
            $storage[$key]['value'] = $this->unserialize($data['value']);
        }

        return $storage;
    }

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        $item = $this->getCacheItem($key);

        if ($item === null) {
            return null;
        }

        return $this->valueFromItem($key, $item);
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            return $this->forget($key);
        }

        $this->storeItem($key, $this->serializesValues ? serialize($value) : $value, $seconds, $tags);
        $this->reclaimExpiredRecords();

        return true;
    }

    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool
    {
        $result = true;
        foreach ($values as $key => $value) {
            $result = $this->put((string) $key, $value, $seconds, $tags) && $result;
        }

        return $result;
    }

    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Cache add requires positive seconds or null for a permanent entry.');
        }

        if ($this->serializesValues) {
            if ($this->hasLiveItem($key)) {
                return false;
            }

            $value = serialize($value);
        }

        // Serialization and reclamation can run user code that writes the same key.
        $this->reclaimExpiredRecords();
        if ($this->hasLiveItem($key)) {
            return false;
        }

        $this->storeItem($key, $value, $seconds, $tags);

        return true;
    }

    /** @param null|non-empty-list<non-empty-string> $tags */
    private function storeItem(string $key, mixed $value, ?int $seconds, ?array $tags): void
    {
        $item = ['value' => $value, 'expiresAt' => $seconds === null ? 0.0 : $this->calculateExpiration($seconds)];
        if ($tags !== null) {
            $item['tags'] = $tags;
        }

        $this->putCacheItem($key, $item);
    }

    private function hasLiveItem(string $key): bool
    {
        $item = $this->getCacheItem($key);

        return $item !== null && ($item['expiresAt'] === 0.0 || ! $this->isCacheItemExpired($item, $this->currentPreciseTimestamp()));
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1, ?array $tags = null): int|false
    {
        $item = $this->getCacheItem($key);
        $now = $item === null || $item['expiresAt'] === 0.0 ? null : $this->currentPreciseTimestamp();

        if ($item === null || ($now !== null && $this->isCacheItemExpired($item, $now))) {
            $item = ['expiresAt' => 0.0];
        } else {
            $current = $this->serializesValues ? unserialize($item['value'], ['allowed_classes' => false]) : $item['value'];
            $value = Counter::increment($current, $value);
            if ($value === false) {
                return false;
            }
        }

        if ($tags !== null) {
            $item['tags'] = $tags;
        }

        // Reclaiming objects can invoke destructors that change the same counter.
        $item['value'] = $this->serializesValues ? serialize($value) : $value;
        $this->putCacheItem($key, $item);
        $this->reclaimExpiredRecords($now);

        return $value;
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, null);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        if ($seconds <= 0) {
            return $this->forget($key);
        }

        $item = $this->getCacheItem($key);

        if ($item === null) {
            return false;
        }

        $currentTimestamp = null;

        if ($item['expiresAt'] !== 0.0) {
            $currentTimestamp = $this->currentPreciseTimestamp();

            if ($this->isCacheItemExpired($item, $currentTimestamp)) {
                $this->forget($key);

                return false;
            }
        }

        $item['expiresAt'] = $this->calculateExpiration($seconds);
        $this->putCacheItem($key, $item);
        $this->reclaimExpiredRecords($currentTimestamp);

        return true;
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        $this->forgetCacheItem($key);

        return true;
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        $this->replaceCacheItems([]);

        return true;
    }

    public function supportsTags(): bool
    {
        return true;
    }

    public function invalidateTags(array $tags): bool
    {
        $matching = array_fill_keys($tags, true);
        $items = $this->getCacheItems();
        $count = count($items);

        foreach ($items as $key => $item) {
            foreach ($item['tags'] ?? [] as $tag) {
                if (isset($matching[$tag])) {
                    unset($items[$key]);
                    break;
                }
            }
        }

        if (count($items) !== $count) {
            $this->replaceCacheItems($items);
        }

        return true;
    }

    /**
     * Determine if the store can currently flush locks.
     */
    public function supportsFlushingLocks(): bool
    {
        return true;
    }

    /**
     * Remove all locks from the store.
     */
    public function flushLocks(): bool
    {
        $this->clearLockRecords();

        return true;
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return '';
    }

    public function supportsLocks(): bool
    {
        return true;
    }

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): ArrayLock
    {
        return new ArrayLock($this, $name, $seconds, $owner);
    }

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): ArrayLock
    {
        return $this->lock($name, 0, $owner);
    }

    /**
     * Get the lock record for the given name.
     *
     * @return null|array{owner: ?string, expiresAt: ?CarbonImmutable}
     */
    public function getLockRecord(string $name): ?array
    {
        $record = $this->getLockRecords()[$name] ?? null;

        // Permanent locks need no clock read.
        if ($record !== null && $record['expiresAt'] !== null
            && $this->isLockRecordExpired($record['expiresAt'], CarbonImmutable::now())) {
            $this->forgetLockRecord($name);

            return null;
        }

        return $record;
    }

    /**
     * Store the lock record for the given name.
     *
     * @param array{owner: ?string, expiresAt: ?CarbonImmutable} $record
     */
    abstract public function putLockRecord(string $name, array $record): void;

    /**
     * Remove the lock record for the given name.
     */
    abstract public function forgetLockRecord(string $name): void;

    /**
     * Remove all lock records.
     */
    abstract public function clearLockRecords(): void;

    /**
     * Get all lock records.
     *
     * @return array<array-key, array{owner: ?string, expiresAt: ?CarbonImmutable}>
     */
    abstract protected function getLockRecords(): array;

    /**
     * Get the cached item for the given key.
     *
     * @return null|CacheItem
     */
    abstract protected function getCacheItem(string $key): ?array;

    /**
     * Store the cached item for the given key.
     *
     * @param CacheItem $item
     */
    abstract protected function putCacheItem(string $key, array $item): void;

    /**
     * Remove the cached item for the given key.
     */
    abstract protected function forgetCacheItem(string $key): void;

    /** @param array<array-key, CacheItem> $items */
    abstract protected function replaceCacheItems(array $items): void;

    /**
     * Get all cached items.
     *
     * @return array<array-key, CacheItem>
     */
    abstract protected function getCacheItems(): array;

    /**
     * Reclaim expired records within the store's maintenance budget.
     */
    protected function reclaimExpiredRecords(?float $currentTimestamp = null): void
    {
    }

    /**
     * Retrieve and decode a cached item after applying its expiration.
     *
     * @param CacheItem $item
     */
    protected function valueFromItem(string $key, array $item): mixed
    {
        if ($item['expiresAt'] !== 0.0
            && $this->isCacheItemExpired($item, $this->currentPreciseTimestamp())) {
            $this->forget($key);

            return null;
        }

        return $this->serializesValues ? $this->unserialize($item['value']) : $item['value'];
    }

    /**
     * Determine if a cached item has expired.
     *
     * Callers must exclude permanent items whose expiration is 0.0.
     *
     * @param CacheItem $item
     */
    protected function isCacheItemExpired(array $item, float $currentTimestamp): bool
    {
        return $currentTimestamp >= $item['expiresAt'];
    }

    /**
     * Determine if a lock record has expired.
     *
     * The inclusive boundary treats a lock as expired at its expiry instant.
     */
    protected function isLockRecordExpired(CarbonImmutable $expiresAt, CarbonImmutable $currentTime): bool
    {
        return $expiresAt <= $currentTime;
    }

    /**
     * Get the expiration time of the key.
     */
    protected function calculateExpiration(int $seconds): float
    {
        return $this->toTimestamp($seconds);
    }

    /**
     * Get the UNIX timestamp, with milliseconds, for the given number of seconds in the future.
     */
    protected function toTimestamp(int $seconds): float
    {
        return $this->currentPreciseTimestamp() + $seconds;
    }

    /**
     * Get the current UNIX timestamp with millisecond precision.
     */
    protected function currentPreciseTimestamp(): float
    {
        $factory = Date::getFacadeRoot();

        if ($factory::class === DateFactory::class && DateFactory::usesDefault() && ! CarbonImmutable::hasTestNow()) {
            return round(microtime(true), 3);
        }

        return $factory->now()->getPreciseTimestamp(3) / 1000;
    }

    /**
     * Unserialize the given value.
     */
    protected function unserialize(string $value): mixed
    {
        if ($this->serializableClassPolicy !== null) {
            return $this->serializableClassPolicy->unserialize($value);
        }

        if ($this->serializableClasses !== null) {
            return unserialize($value, ['allowed_classes' => $this->serializableClasses]);
        }

        return unserialize($value);
    }
}
