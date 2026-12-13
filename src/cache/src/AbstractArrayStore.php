<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\InteractsWithTime;
use RuntimeException;

use function Hypervel\Support\now;
use function serialize;
use function unserialize;

abstract class AbstractArrayStore extends TaggableStore implements CanFlushLocks, LockProvider
{
    use InteractsWithTime;
    use RetrievesMultipleKeys;

    /**
     * Indicates if values are serialized within the store.
     */
    protected bool $serializesValues;

    /**
     * The classes that should be allowed during unserialization.
     *
     * @var null|array<array-key, class-string>|bool
     */
    protected array|bool|null $serializableClasses;

    /**
     * The shared serializable class policy.
     */
    protected ?SerializableClassPolicy $serializableClassPolicy;

    /**
     * Create a new array-family store.
     *
     * @param null|array<array-key, class-string>|bool $serializableClasses
     */
    public function __construct(
        bool $serializesValues = false,
        array|bool|null $serializableClasses = null,
        ?SerializableClassPolicy $serializableClassPolicy = null,
    ) {
        $this->serializesValues = $serializesValues;
        $this->serializableClasses = $serializableClasses;
        $this->serializableClassPolicy = $serializableClassPolicy;
    }

    /**
     * Get all of the cached values and their expiration times.
     *
     * @return array<string, array{value: mixed, expiresAt: float}>
     */
    public function all(bool $unserialize = true): array
    {
        $storage = $this->getCacheItems();

        if ($unserialize === false || $this->serializesValues === false) {
            return $storage;
        }

        foreach ($storage as $key => $data) {
            $storage[$key] = [
                'value' => $this->unserialize($data['value']),
                'expiresAt' => $data['expiresAt'],
            ];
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
    public function put(string $key, mixed $value, int $seconds): bool
    {
        $expiresAt = $this->calculateExpiration($seconds);

        $this->reclaimExpiredRecords();
        $this->putCacheItem($key, [
            'value' => $this->serializesValues ? serialize($value) : $value,
            'expiresAt' => $expiresAt,
        ]);

        return true;
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1): int
    {
        // When backed by WorkerArrayStore, this read/modify/write path is shared across coroutines; keep it non-yielding.
        $item = $this->getCacheItem($key);
        $existing = null;
        $currentTimestamp = null;

        if ($item !== null) {
            $currentTimestamp = $item['expiresAt'] === 0.0 ? null : $this->currentPreciseTimestamp();
            $existing = $this->valueFromItem($key, $item, $currentTimestamp);
        }

        if ($existing !== null) {
            $incremented = ((int) $existing) + $value;

            $item['value'] = $this->serializesValues ? serialize($incremented) : $incremented;
            $this->reclaimExpiredRecords($currentTimestamp);
            $this->putCacheItem($key, $item);

            return $incremented;
        }

        $this->forever($key, $value);

        return $value;
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(string $key, int $value = 1): int
    {
        return $this->increment($key, $value * -1);
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, 0);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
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
        $this->reclaimExpiredRecords($currentTimestamp);
        $this->putCacheItem($key, $item);

        return true;
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        return $this->forgetCacheItem($key);
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        $this->clearCacheItems();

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
     *
     * @throws RuntimeException
     */
    public function flushLocks(): bool
    {
        if (! $this->hasSeparateLockStore()) {
            throw new RuntimeException('Flushing locks is only supported when the lock store is separate from the cache store.');
        }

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

    /**
     * Determine if the store can currently create locks.
     */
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
     * Determine if the lock store is separate from the cache store.
     */
    public function hasSeparateLockStore(): bool
    {
        return true;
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
     * @return array<string, array{owner: ?string, expiresAt: ?CarbonImmutable}>
     */
    abstract protected function getLockRecords(): array;

    /**
     * Get the cached item for the given key.
     *
     * @return null|array{value: mixed, expiresAt: float}
     */
    abstract protected function getCacheItem(string $key): ?array;

    /**
     * Store the cached item for the given key.
     *
     * @param array{value: mixed, expiresAt: float} $item
     */
    abstract protected function putCacheItem(string $key, array $item): void;

    /**
     * Remove the cached item for the given key.
     */
    abstract protected function forgetCacheItem(string $key): bool;

    /**
     * Remove all cached items.
     */
    abstract protected function clearCacheItems(): void;

    /**
     * Get all cached items.
     *
     * @return array<string, array{value: mixed, expiresAt: float}>
     */
    abstract protected function getCacheItems(): array;

    /**
     * Perform maintenance before writing one record.
     */
    protected function reclaimExpiredRecords(?float $currentTimestamp = null): void
    {
    }

    /**
     * Retrieve and decode a cached item after applying its expiration.
     *
     * @param array{value: mixed, expiresAt: float} $item
     */
    protected function valueFromItem(string $key, array $item, ?float $currentTimestamp = null): mixed
    {
        if ($item['expiresAt'] !== 0.0
            && $this->isCacheItemExpired($item, $currentTimestamp ?? $this->currentPreciseTimestamp())) {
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
     * @param array{value: mixed, expiresAt: float} $item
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
        return $seconds > 0 ? $this->currentPreciseTimestamp() + $seconds : 0;
    }

    /**
     * Get the current UNIX timestamp with millisecond precision.
     */
    protected function currentPreciseTimestamp(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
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
