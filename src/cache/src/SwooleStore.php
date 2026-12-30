<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\CarbonImmutable;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use RuntimeException;
use Throwable;

use function assert;
use function count;
use function crc32;
use function file_put_contents;
use function hash;
use function is_null;
use function max;
use function microtime;
use function round;
use function serialize;
use function str_starts_with;
use function unserialize;

/**
 * @phpstan-type TableRow array{value: string, expiration: float, last_used_at: float, used_count: int}
 * @phpstan-type EvictionFingerprint array{value_hash: string, expiration: float, last_used_at: float, used_count: int}
 * @phpstan-type IntervalMetadata array{key: string, metadataKey: string, resolver: string, lastRefreshedAt: ?float, refreshingAt: ?float, refreshInterval: int}
 */
class SwooleStore implements CanFlushLocks, LockProvider, Store
{
    use RetrievesMultipleKeys;

    public const string EVICTION_POLICY_LRU = 'lru';

    public const string EVICTION_POLICY_LFU = 'lfu';

    public const string EVICTION_POLICY_TTL = 'ttl';

    public const string EVICTION_POLICY_NOEVICTION = 'noeviction';

    protected const string USER_PREFIX = 'u:';

    protected const string INTERVAL_PREFIX = 'i:';

    protected const string INTERVAL_INDEX_PREFIX = 'x:';

    protected const int INTERVAL_INDEX_SHARDS = 64;

    /*
     * This timeout must stay comfortably above normal resolver runtimes. If a
     * worker crashes after claiming an interval, another process can reclaim it
     * after this window instead of freezing refreshes until restart.
     */
    protected const float INTERVAL_REFRESH_CLAIM_TIMEOUT = 300.0;

    protected const string LOCK_PREFIX = 'l:';

    // Bound PHP memory inside withAllRowLocks so a large table flush cannot OOM and strand the stripes.
    protected const int FLUSH_BATCH_SIZE = 100_000;

    protected SwooleTable $table;

    /** @var array{seed: int} */
    private readonly array $hashOptions;

    /**
     * Locally registered interval cache keys.
     *
     * @var array<string, true>
     */
    protected array $intervals = [];

    /**
     * Create a new Swoole store.
     */
    public function __construct(
        protected SwooleTableState $state,
        protected float $memoryLimitBuffer,
        protected string $evictionPolicy,
        protected float $evictionProportion,
        protected SerializableClassPolicy $serializableClassPolicy = new SerializableClassPolicy,
    ) {
        $this->table = $this->state->table();
        $this->hashOptions = ['seed' => $this->state->hashSeed()];
    }

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        $tableKey = $this->userKey($key);
        $record = $this->rawGet($tableKey);

        if ($record !== false) {
            $now = $this->getCurrentTimestamp();

            if (! $this->recordIsFalseOrExpired($record, $now)) {
                $this->recordHit($tableKey, $now);

                return $this->unserialize($record['value']);
            }
        }

        if ($this->hasLocalInterval($key)) {
            $value = $this->refreshIntervalCache($this->intervalKey($key), force: true, rethrow: true);

            if ($value !== null) {
                return $value;
            }

            // A resolver may have replaced the expired row with a live null.
        }

        if ($record !== false) {
            $this->forgetIfUnchanged($tableKey, ['expiration' => $record['expiration']]);
        }

        return null;
    }

    /**
     * Determine if the key is a local interval.
     */
    protected function hasLocalInterval(string $key): bool
    {
        return isset($this->intervals[$key]);
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        return $this->putSerialized($this->userKey($key), serialize($value), $seconds);
    }

    /**
     * Store an item in the cache if the key doesn't exist.
     */
    public function add(string $key, mixed $value, int $seconds): bool
    {
        $tableKey = $this->userKey($key);
        $serialized = serialize($value);
        $result = $this->state->withRowLock($tableKey, function () use ($key, $tableKey, $serialized, $seconds): bool {
            $existingExpiration = $this->table->get($tableKey, 'expiration');
            $now = $this->getCurrentTimestamp();

            if ($existingExpiration !== false && $existingExpiration > $now) {
                return false;
            }

            $this->putOrFail($key, $tableKey, $this->valueRow($serialized, $now + $seconds, $now, true));

            return true;
        });

        if ($result) {
            $this->evictRecordsIfNeeded();
        }

        return $result;
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1): int|false
    {
        $tableKey = $this->userKey($key);
        $wroteNewRecord = false;

        $result = $this->state->withRowLock($tableKey, function () use ($key, $tableKey, $value, &$wroteNewRecord): int|false {
            $record = $this->rawGet($tableKey);
            $now = $record === false ? null : $this->getCurrentTimestamp();
            if ($this->recordIsFalseOrExpired($record, $now)) {
                $this->putOrFail($key, $tableKey, $this->valueRow(serialize($value), PHP_FLOAT_MAX, $now, true));
                $wroteNewRecord = true;

                return $value;
            }

            // Counters never deserialize classes, regardless of the user-value policy.
            $incremented = Counter::increment(unserialize($record['value'], ['allowed_classes' => false]), $value);
            if ($incremented === false) {
                return false;
            }

            $fields = ['value' => serialize($incremented)];
            if ($this->evictionPolicy === static::EVICTION_POLICY_LRU) {
                $fields['last_used_at'] = $now;
            }

            if (! $this->table->update($tableKey, $fields)) {
                return false;
            }

            if ($this->evictionPolicy === static::EVICTION_POLICY_LFU) {
                $this->table->incr($tableKey, 'used_count', 1);
            }

            return $incremented;
        });

        if ($wroteNewRecord) {
            $this->evictRecordsIfNeeded();
        }

        return $result;
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(string $key, int $value = 1): int|false
    {
        return $value === PHP_INT_MIN ? false : $this->increment($key, -$value);
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->putSerialized($this->userKey($key), serialize($value), null);
    }

    /**
     * Store a serialized user value.
     */
    private function putSerialized(string $tableKey, string $serialized, ?int $seconds): bool
    {
        $result = $this->state->withRowLock($tableKey, function () use ($tableKey, $serialized, $seconds): bool {
            $now = $seconds === null ? null : $this->getCurrentTimestamp();
            $expiration = $now === null ? PHP_FLOAT_MAX : $now + $seconds;

            return $this->table->set($tableKey, $this->valueRow($serialized, $expiration, $now));
        });

        $this->evictRecordsIfNeeded();

        return $result;
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        $tableKey = $this->userKey($key);

        return $this->state->withRowLock($tableKey, function () use ($tableKey, $seconds): bool {
            $expiration = $this->table->get($tableKey, 'expiration');

            if ($expiration === false) {
                return false;
            }

            if ($expiration <= $this->getCurrentTimestamp()) {
                $this->rawForget($tableKey);

                return false;
            }

            return $this->table->update($tableKey, [
                'expiration' => $this->expiration($seconds),
            ]);
        });
    }

    /**
     * Register a cache key that should be refreshed at a given interval in seconds.
     */
    public function interval(string $key, Closure $resolver, int $seconds): void
    {
        $metadataKey = $this->intervalKey($key);
        $metadata = [
            'key' => $key,
            'metadataKey' => $metadataKey,
            'resolver' => serialize(new SerializableClosure($resolver)),
            'lastRefreshedAt' => null,
            'refreshingAt' => null,
            'refreshInterval' => $seconds,
        ];

        $metadataWritten = $this->state->withRowLock(
            $metadataKey,
            function () use ($metadataKey, $metadata): bool {
                $existing = $this->getIntervalMetadataByInternalKey($metadataKey);

                if ($existing !== null) {
                    $metadata['lastRefreshedAt'] = $existing['lastRefreshedAt'];
                    $metadata['refreshingAt'] = $existing['refreshingAt'];
                }

                return $this->putIntervalMetadataByInternalKey($metadataKey, $metadata);
            },
        );

        if (! $metadataWritten) {
            throw new RuntimeException("Unable to register Swoole interval cache [{$key}].");
        }

        try {
            $this->registerIntervalIndex($metadataKey);
        } catch (Throwable $failure) {
            try {
                $this->state->withRowLock($metadataKey, fn (): bool => $this->rawForget($metadataKey));
            } catch (Throwable $cleanupFailure) {
                $failure = Coroutine::preferCancellation($failure, $cleanupFailure);
            }

            throw $failure;
        }

        $this->registerLocalInterval($key);
    }

    /**
     * Refresh all of the applicable interval caches.
     */
    public function refreshIntervalCaches(): void
    {
        foreach ($this->registeredIntervalMetadataKeys() as $metadataKey) {
            $this->refreshIntervalCache($metadataKey);
        }
    }

    /**
     * Determine if the given interval record should be refreshed.
     *
     * @param IntervalMetadata $metadata
     */
    protected function intervalShouldBeRefreshed(array $metadata, float $now): bool
    {
        return is_null($metadata['lastRefreshedAt'])
               || ($now - $metadata['lastRefreshedAt']) >= $metadata['refreshInterval'];
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        $tableKey = $this->userKey($key);

        $this->state->withRowLock($tableKey, fn (): bool => $this->rawForget($tableKey));

        return true;
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        return $this->flushMatchingKeys(fn (string $key): bool => ! $this->isControlKey($key));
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
        return $this->flushMatchingKeys($this->isLockKey(...));
    }

    /**
     * Flush matching keys while holding back concurrent writers.
     */
    protected function flushMatchingKeys(Closure $matches): bool
    {
        return $this->state->withAllRowLocks(function () use ($matches): bool {
            do {
                $keys = [];
                $reachedLimit = false;

                // Walk keys without current() so row payloads stay out of PHP memory,
                // and delete in bounded batches so iteration cannot skip colliding rows or OOM.
                for ($this->table->rewind(); $this->table->valid(); $this->table->next()) {
                    $key = (string) $this->table->key();

                    if (! $matches($key)) {
                        continue;
                    }

                    $keys[] = $key;

                    if (count($keys) >= static::FLUSH_BATCH_SIZE) {
                        $reachedLimit = true;

                        break;
                    }
                }

                foreach ($keys as $key) {
                    $this->rawForget($key);
                }
            } while ($reachedLimit);

            return true;
        });
    }

    public function supportsLocks(): bool
    {
        return true;
    }

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): SwooleLock
    {
        return new SwooleLock($this, $name, $seconds, $owner);
    }

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): SwooleLock
    {
        return $this->lock($name, 0, $owner);
    }

    /**
     * Attempt to acquire a lock.
     */
    public function acquireLock(string $name, string $owner, int $seconds): bool
    {
        $key = $this->lockKey($name);
        $expiresAt = $seconds > 0 ? $this->expiration($seconds) : null;

        return $this->state->withRowLock($key, function () use ($name, $key, $owner, $expiresAt): bool {
            $lock = $this->rawLockRecord($key);

            if ($lock !== null && ! $this->lockIsExpired($lock)) {
                return false;
            }

            $this->putOrFail($name, $key, [
                'value' => serialize(['owner' => $owner, 'expiresAt' => $expiresAt]),
                'expiration' => PHP_FLOAT_MAX,
            ]);

            return true;
        });
    }

    /**
     * Release a lock if it is owned by the given owner.
     */
    public function releaseLock(string $name, string $owner): bool
    {
        $key = $this->lockKey($name);

        return $this->state->withRowLock($key, function () use ($key, $owner): bool {
            $lock = $this->rawLockRecord($key);

            if ($lock === null || $this->lockIsExpired($lock)) {
                if ($lock !== null) {
                    $this->rawForget($key);
                }

                return false;
            }

            if ($lock['owner'] !== $owner) {
                return false;
            }

            return $this->rawForget($key);
        });
    }

    /**
     * Get the current lock owner.
     */
    public function getLockOwner(string $name): ?string
    {
        $lock = $this->rawLockRecord($this->lockKey($name));

        return $lock !== null && ! $this->lockIsExpired($lock)
            ? $lock['owner']
            : null;
    }

    /**
     * Refresh a lock's TTL.
     */
    public function refreshLock(string $name, string $owner, int $seconds): bool
    {
        $key = $this->lockKey($name);

        return $this->state->withRowLock($key, function () use ($key, $owner, $seconds): bool {
            $lock = $this->rawLockRecord($key);

            if ($lock === null || $this->lockIsExpired($lock) || $lock['owner'] !== $owner) {
                return false;
            }

            $lock['expiresAt'] = $this->expiration($seconds);

            return $this->rawPutSerialized($key, serialize($lock), PHP_FLOAT_MAX);
        });
    }

    /**
     * Get the remaining lock lifetime in seconds.
     */
    public function getLockRemainingLifetime(string $name): ?float
    {
        $lock = $this->rawLockRecord($this->lockKey($name));

        if ($lock === null || $lock['expiresAt'] === null || $this->lockIsExpired($lock)) {
            return null;
        }

        return max(0.0, $lock['expiresAt'] - $this->getCurrentTimestamp());
    }

    /**
     * Force a lock to release.
     */
    public function forceReleaseLock(string $name): void
    {
        $key = $this->lockKey($name);

        $this->state->withRowLock($key, fn () => $this->rawForget($key));
    }

    /**
     * Determine if the record is missing or expired.
     *
     * @param false|TableRow $record
     * @phpstan-assert-if-false =TableRow $record
     */
    protected function recordIsFalseOrExpired(array|false $record, ?float $now = null): bool
    {
        return $record === false || $record['expiration'] <= ($now ?? $this->getCurrentTimestamp());
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return '';
    }

    /**
     * Evict records.
     */
    public function evictRecords(): void
    {
        $this->flushStaleRecords();

        if ($this->evictionPolicy === static::EVICTION_POLICY_NOEVICTION) {
            return;
        }

        while ($this->memoryLimitIsReached()) {
            if ($this->removeRecordsByEvictionPolicy() === 0) {
                return;
            }
        }
    }

    /**
     * Evict records if the table is near its memory limit.
     */
    protected function evictRecordsIfNeeded(): void
    {
        if (! $this->memoryLimitIsReached()) {
            return;
        }

        $this->evictRecords();
    }

    /**
     * Get the current UNIX timestamp, with microsecond.
     */
    protected function getCurrentTimestamp(): float
    {
        return CarbonImmutable::hasTestNow()
            ? CarbonImmutable::now()->getPreciseTimestamp(6) / 1000000
            : microtime(true);
    }

    /**
     * Determine if the memory limit is reached.
     */
    protected function memoryLimitIsReached(): bool
    {
        $stats = $this->table->stats();
        assert($stats !== false);

        $conflictRate = 1 - ($stats['available_slice_num'] / $stats['total_slice_num']);
        $memoryUsage = $stats['num'] / $this->table->getSize();
        $allowedMemoryUsage = 1 - $this->memoryLimitBuffer;

        return $conflictRate > $allowedMemoryUsage || $memoryUsage > $allowedMemoryUsage;
    }

    /**
     * Remove records by the configured eviction policy.
     */
    protected function removeRecordsByEvictionPolicy(): int
    {
        if ($this->evictionPolicy === static::EVICTION_POLICY_NOEVICTION) {
            return 0;
        }

        if ($this->evictionPolicy === static::EVICTION_POLICY_LRU) {
            return $this->removeRecordsByLRU();
        }

        if ($this->evictionPolicy === static::EVICTION_POLICY_LFU) {
            return $this->removeRecordsByLFU();
        }

        if ($this->evictionPolicy === static::EVICTION_POLICY_TTL) {
            return $this->removeRecordsByTTL();
        }

        throw new InvalidArgumentException("Eviction policy [{$this->evictionPolicy}] is not supported.");
    }

    /**
     * Remove records by least recently used.
     */
    protected function removeRecordsByLRU(): int
    {
        return $this->handleRecordsEviction('last_used_at');
    }

    /**
     * Remove records by least frequently used.
     */
    protected function removeRecordsByLFU(): int
    {
        return $this->handleRecordsEviction('used_count');
    }

    /**
     * Remove records by TTL.
     */
    protected function removeRecordsByTTL(): int
    {
        return $this->handleRecordsEviction('expiration');
    }

    /**
     * Handle records eviction.
     */
    protected function handleRecordsEviction(string $column): int
    {
        $quantity = (int) round($this->table->getSize() * $this->evictionProportion);

        if ($quantity <= 0) {
            return 0;
        }

        $heap = new /** @extends LimitedMaxHeap<array{key: string, value: mixed, fingerprint: array{value_hash: string, expiration: float, last_used_at: float, used_count: int}}> */ class($quantity) extends LimitedMaxHeap {
            protected function compare($left, $right): int
            {
                return $left['value'] <=> $right['value'];
            }
        };

        foreach ($this->table as $key => $record) {
            if ($this->isControlKey($key)) {
                continue;
            }

            $heap->insert([
                'key' => $key,
                'value' => $record[$column],
                'fingerprint' => $this->evictionFingerprint($record),
            ]);
        }

        $deleted = 0;

        while (! $heap->isEmpty()) {
            $candidate = $heap->extract();

            if ($this->forgetEvictionCandidate($candidate['key'], $candidate['fingerprint'])) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * Get the compact eviction fingerprint for a raw table record.
     *
     * @param TableRow $record
     * @return EvictionFingerprint
     */
    protected function evictionFingerprint(array $record): array
    {
        return [
            'value_hash' => hash('xxh128', $record['value']),
            'expiration' => $record['expiration'],
            'last_used_at' => $record['last_used_at'],
            'used_count' => $record['used_count'],
        ];
    }

    /**
     * Flush stale records.
     */
    protected function flushStaleRecords(): void
    {
        $now = $this->getCurrentTimestamp();
        $expirations = [];
        $expiredLocks = [];

        foreach ($this->table as $key => $row) {
            if ($this->isLockKey($key)) {
                if ($this->rawLockPayloadIsExpired($row)) {
                    $expiredLocks[$key] = $row['value'];
                }

                continue;
            }

            if ($this->isControlKey($key)) {
                continue;
            }

            if ($row['expiration'] <= $now) {
                $expirations[$key] = $row['expiration'];
            }
        }

        foreach ($expirations as $key => $expiration) {
            $this->forgetIfUnchanged((string) $key, ['expiration' => $expiration]);
        }

        foreach ($expiredLocks as $key => $payload) {
            $this->forgetIfUnchanged($key, ['value' => $payload]);
        }
    }

    /**
     * Record a cache hit.
     */
    protected function recordHit(string $key, ?float $now = null): void
    {
        if ($this->evictionPolicy === static::EVICTION_POLICY_LRU) {
            $this->table->update($key, ['last_used_at' => $now ?? $this->getCurrentTimestamp()]);

            return;
        }

        if ($this->evictionPolicy === static::EVICTION_POLICY_LFU) {
            // A concurrent delete can make incr allocate. A full table must not discard the hit.
            @$this->table->incr($key, 'used_count', 1);
        }
    }

    /**
     * Delete a stale row if the observed columns still match.
     *
     * @param array<string, mixed> $expected
     */
    protected function forgetIfUnchanged(string $key, array $expected): void
    {
        $this->state->withRowLock($key, fn (): bool => $this->table->cmpdel($key, $expected));
    }

    /**
     * Forget an eviction candidate by table key.
     *
     * @param EvictionFingerprint $fingerprint
     */
    protected function forgetEvictionCandidate(string $key, array $fingerprint): bool
    {
        return $this->state->withRowLock($key, function () use ($key, $fingerprint): bool {
            $record = $this->rawGet($key);

            if ($record === false || $this->evictionFingerprint($record) !== $fingerprint) {
                return false;
            }

            // Hit accounting can update the row without taking the stripe.
            return $this->table->cmpdel($key, $record);
        });
    }

    /**
     * Get a raw table record.
     *
     * @return false|TableRow
     */
    protected function rawGet(string $key): array|false
    {
        return $this->table->get($key);
    }

    /**
     * Store a serialized raw table record.
     */
    protected function rawPutSerialized(string $key, string $serialized, float $expiration): bool
    {
        return $this->table->set($key, [
            'value' => $serialized,
            'expiration' => $expiration,
        ]);
    }

    /**
     * @return array{value: string, expiration: float, last_used_at?: float, used_count?: int}
     */
    private function valueRow(string $serialized, float $expiration, ?float $now, bool $new = false): array
    {
        $row = ['value' => $serialized, 'expiration' => $expiration];

        if ($this->evictionPolicy === static::EVICTION_POLICY_LRU) {
            $row['last_used_at'] = $now ?? $this->getCurrentTimestamp();
        } elseif ($new && $this->evictionPolicy === static::EVICTION_POLICY_LFU) {
            $row['used_count'] = 0;
        }

        return $row;
    }

    /**
     * @param array{value: string, expiration: float, last_used_at?: float, used_count?: int} $row
     */
    private function putOrFail(string $key, string $tableKey, array $row): void
    {
        // Report the logical key even when Swoole emits an allocation warning.
        if (! @$this->table->set($tableKey, $row)) {
            throw new RuntimeException("The Swoole cache table is full while writing [{$key}]. Check rows and conflict_proportion in cache.swoole_tables.");
        }
    }

    /**
     * Forget a raw table record.
     */
    protected function rawForget(string $key): bool
    {
        return $this->table->del($key);
    }

    /**
     * Register a local interval key.
     */
    protected function registerLocalInterval(string $key): void
    {
        $this->intervals[$key] = true;
    }

    /**
     * Register an interval metadata key in the shared index.
     */
    protected function registerIntervalIndex(string $metadataKey): void
    {
        $indexKey = $this->intervalIndexKey($metadataKey);

        $result = $this->state->withRowLock($indexKey, function () use ($indexKey, $metadataKey): bool {
            $record = $this->rawGet($indexKey);
            $index = $this->recordIsFalseOrExpired($record) ? [] : unserialize($record['value']);

            $index[$metadataKey] = true;

            return $this->rawPutSerialized($indexKey, serialize($index), PHP_FLOAT_MAX);
        });

        if (! $result) {
            throw new RuntimeException("Unable to register Swoole interval index row [{$indexKey}].");
        }
    }

    /**
     * Get registered interval metadata keys.
     *
     * @return list<string>
     */
    protected function registeredIntervalMetadataKeys(): array
    {
        $metadataKeys = [];

        for ($i = 0; $i < static::INTERVAL_INDEX_SHARDS; ++$i) {
            $indexKey = static::INTERVAL_INDEX_PREFIX . $i;
            $record = $this->rawGet($indexKey);

            if ($this->recordIsFalseOrExpired($record)) {
                continue;
            }

            foreach (unserialize($record['value']) as $metadataKey => $_) {
                $metadataKeys[] = $metadataKey;
            }
        }

        return $metadataKeys;
    }

    /**
     * Refresh a single interval cache.
     */
    protected function refreshIntervalCache(string $metadataKey, bool $force = false, bool $rethrow = false): mixed
    {
        $claimedAt = null;

        try {
            $now = $this->getCurrentTimestamp();

            $claim = $this->state->withRowLock($metadataKey, function () use ($metadataKey, $now, $force): ?array {
                $metadata = $this->getIntervalMetadataByInternalKey($metadataKey);

                if ($metadata === null) {
                    return null;
                }

                if (! $force && ! $this->intervalShouldBeRefreshed($metadata, $now)) {
                    return null;
                }

                if ($metadata['refreshingAt'] !== null
                    && ! $this->intervalClaimIsStale($metadata['refreshingAt'], $now, $metadata['refreshInterval'])) {
                    return null;
                }

                $metadata['refreshingAt'] = $now;

                if (! $this->putIntervalMetadataByInternalKey($metadataKey, $metadata)) {
                    throw new RuntimeException("Unable to claim Swoole interval cache [{$metadata['key']}].");
                }

                return [$metadata, $now];
            });

            if ($claim === null) {
                return null;
            }

            [$metadata, $claimedAt] = $claim;

            /** @var SerializableClosure $resolver */
            $resolver = unserialize($metadata['resolver']);
            $value = $resolver();

            $commit = $this->prepareIntervalRefreshCommit($metadataKey, $claimedAt);

            if ($commit === null) {
                // Another refresher owns this interval now; do not write or clear its claim.
                return null;
            }

            [$metadata, $claimedAt] = $commit;

            // Keep the public write outside the metadata lock: it can serialize user values,
            // lock the user row, and trigger eviction, while the claim timeout floor remains much larger.
            if (! $this->forever($metadata['key'], $value)) {
                throw new RuntimeException("Unable to refresh Swoole interval cache [{$metadata['key']}].");
            }

            $this->completeIntervalRefresh($metadataKey, $claimedAt);

            return $value;
        } catch (Throwable $failure) {
            if ($claimedAt !== null) {
                try {
                    $this->clearIntervalClaim($metadataKey, $claimedAt);
                } catch (Throwable $cleanupFailure) {
                    $failure = Coroutine::preferCancellation($failure, $cleanupFailure);
                }
            }

            if (Coroutine::causedByCancellation($failure)) {
                throw $failure;
            }

            if ($rethrow) {
                throw $failure;
            }

            $this->reportIntervalException($failure);

            return null;
        }
    }

    /**
     * Prepare a claimed interval refresh for public value commit.
     *
     * @return null|array{0: IntervalMetadata, 1: float}
     */
    protected function prepareIntervalRefreshCommit(string $metadataKey, float $claimedAt): ?array
    {
        return $this->state->withRowLock($metadataKey, function () use ($metadataKey, $claimedAt): ?array {
            $metadata = $this->getIntervalMetadataByInternalKey($metadataKey);

            if ($metadata === null || $metadata['refreshingAt'] !== $claimedAt) {
                return null;
            }

            $commitClaimedAt = $this->getCurrentTimestamp();
            // Restamp ownership so failed public writes clear only this refresher's current claim.
            $metadata['refreshingAt'] = $commitClaimedAt;

            if (! $this->putIntervalMetadataByInternalKey($metadataKey, $metadata)) {
                throw new RuntimeException("Unable to prepare Swoole interval cache refresh [{$metadata['key']}].");
            }

            return [$metadata, $commitClaimedAt];
        });
    }

    /**
     * Complete an interval refresh.
     */
    protected function completeIntervalRefresh(string $metadataKey, float $claimedAt): void
    {
        $this->state->withRowLock($metadataKey, function () use ($metadataKey, $claimedAt): void {
            $metadata = $this->getIntervalMetadataByInternalKey($metadataKey);

            if ($metadata === null || $metadata['refreshingAt'] !== $claimedAt) {
                return;
            }

            $metadata['lastRefreshedAt'] = $claimedAt;
            $metadata['refreshingAt'] = null;

            if (! $this->putIntervalMetadataByInternalKey($metadataKey, $metadata)) {
                throw new RuntimeException("Unable to complete Swoole interval cache refresh [{$metadata['key']}].");
            }
        });
    }

    /**
     * Clear an interval refresh claim.
     */
    protected function clearIntervalClaim(string $metadataKey, float $claimedAt): void
    {
        $this->state->withRowLock($metadataKey, function () use ($metadataKey, $claimedAt): void {
            $metadata = $this->getIntervalMetadataByInternalKey($metadataKey);

            if ($metadata === null || $metadata['refreshingAt'] !== $claimedAt) {
                return;
            }

            $metadata['refreshingAt'] = null;

            $this->putIntervalMetadataByInternalKey($metadataKey, $metadata);
        });
    }

    /**
     * Determine if an interval refresh claim is stale.
     */
    protected function intervalClaimIsStale(float $refreshingAt, float $now, int $refreshInterval): bool
    {
        $timeout = max(static::INTERVAL_REFRESH_CLAIM_TIMEOUT, $refreshInterval * 2);

        return ($now - $refreshingAt) >= $timeout;
    }

    /**
     * Get interval metadata by internal key.
     *
     * @return null|IntervalMetadata
     */
    protected function getIntervalMetadataByInternalKey(string $metadataKey): ?array
    {
        $record = $this->rawGet($metadataKey);

        return $this->recordIsFalseOrExpired($record)
            ? null
            : unserialize($record['value']);
    }

    /**
     * Store interval metadata by internal key.
     *
     * @param IntervalMetadata $metadata
     */
    protected function putIntervalMetadataByInternalKey(string $metadataKey, array $metadata): bool
    {
        return $this->rawPutSerialized($metadataKey, serialize($metadata), PHP_FLOAT_MAX);
    }

    /**
     * Report an interval refresh exception.
     */
    protected function reportIntervalException(Throwable $e): void
    {
        $container = Container::getInstance();

        if ($container->bound(ExceptionHandler::class)) {
            $container->make(ExceptionHandler::class)->report($e);

            return;
        }

        file_put_contents('php://stderr', (string) $e . PHP_EOL);
    }

    /**
     * Get the expiration timestamp for a TTL.
     */
    protected function expiration(int $seconds): float
    {
        return $this->getCurrentTimestamp() + $seconds;
    }

    /**
     * Unserialize a cached user value.
     */
    protected function unserialize(string $value): mixed
    {
        return $this->serializableClassPolicy->unserialize($value);
    }

    /**
     * Get a raw lock record.
     *
     * @return null|array{owner: string, expiresAt: ?float}
     */
    protected function rawLockRecord(string $key): ?array
    {
        $record = $this->rawGet($key);

        return $record === false ? null : unserialize($record['value']);
    }

    /**
     * Determine if a lock is expired.
     *
     * @param array{expiresAt: ?float} $lock
     */
    protected function lockIsExpired(array $lock): bool
    {
        return $lock['expiresAt'] !== null && $lock['expiresAt'] <= $this->getCurrentTimestamp();
    }

    /**
     * Determine if a raw lock payload is expired.
     *
     * @param TableRow $row
     */
    protected function rawLockPayloadIsExpired(array $row): bool
    {
        $lock = unserialize($row['value']);

        return $this->lockIsExpired($lock);
    }

    /**
     * Get the table key for a user cache key.
     */
    protected function userKey(string $key): string
    {
        return $this->hashedTableKey(static::USER_PREFIX, $key);
    }

    /**
     * Get the table key for an interval cache key.
     */
    protected function intervalKey(string $key): string
    {
        return $this->hashedTableKey(static::INTERVAL_PREFIX, $key);
    }

    /**
     * Get the interval index shard key.
     */
    protected function intervalIndexKey(string $metadataKey): string
    {
        return static::INTERVAL_INDEX_PREFIX . (crc32($metadataKey) % static::INTERVAL_INDEX_SHARDS);
    }

    /**
     * Get the table key for a lock name.
     */
    protected function lockKey(string $name): string
    {
        return $this->hashedTableKey(static::LOCK_PREFIX, $name);
    }

    /**
     * Get a hashed table key.
     */
    protected function hashedTableKey(string $prefix, string $key): string
    {
        return $prefix . hash('xxh128', $key, false, $this->hashOptions);
    }

    /**
     * Determine if the table key is a control key.
     */
    protected function isControlKey(string $key): bool
    {
        return str_starts_with($key, static::INTERVAL_PREFIX)
            || str_starts_with($key, static::INTERVAL_INDEX_PREFIX)
            || $this->isLockKey($key);
    }

    /**
     * Determine if the table key is a lock key.
     */
    protected function isLockKey(string $key): bool
    {
        return str_starts_with($key, static::LOCK_PREFIX);
    }
}
