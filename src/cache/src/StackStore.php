<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;
use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Contracts\Cache\AuthoritativeRawReadable;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\RawReadable;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Cache\TaggableStore;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\FailureReporter;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use UnitEnum;

use function array_combine;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_null;
use function serialize;
use function spl_object_id;
use function sprintf;

/** @phpstan-type StackRecord array{value: mixed, expiration?: int, tags?: non-empty-list<non-empty-string>} */
class StackStore implements AuthoritativeRawReadable, CanFlushLocks, LockProvider, TaggableStore
{
    /**
     * The ordered store layers.
     *
     * @var non-empty-list<StackLayer>
     */
    protected array $layers;

    /**
     * Memoized tag-composition validation error.
     *
     * false means validation has not run, null means the composition is valid,
     * and a string contains the validation error for an invalid composition.
     */
    protected false|string|null $tagCompositionError = false;

    /**
     * @param array<array-key, StackLayer|Store> $stores
     *
     * @throws InvalidArgumentException when the stack is empty or repeats a backing store
     */
    public function __construct(array $stores)
    {
        if ($stores === []) {
            throw new InvalidArgumentException('A cache stack requires at least one store layer.');
        }

        $this->layers = array_map(
            static fn (StackLayer|Store $store): StackLayer => $store instanceof StackLayer ? $store : new StackLayer($store),
            array_values($stores)
        );

        $seen = [];
        $this->ensureDistinctStores($seen);
    }

    /** @param array<int, true> $seen */
    private function ensureDistinctStores(array &$seen): void
    {
        foreach ($this->layers as $layer) {
            $store = $layer->store;
            while ($store instanceof MemoizedStore) {
                $store = $store->getInnerStore();
            }

            if ($store instanceof self) {
                $store->ensureDistinctStores($seen);

                continue;
            }

            $id = spl_object_id($store);
            if (isset($seen[$id])) {
                throw new InvalidArgumentException(sprintf(
                    'Cache stack layers require distinct stores. The same [%s] instance appears more than once.',
                    $store::class
                ));
            }

            $seen[$id] = true;
        }
    }

    public function get(string $key): mixed
    {
        $record = $this->getOrRestoreRecord($key);

        return $record['value'] ?? null;
    }

    /**
     * Retrieve an item from the authoritative bottom layer without backfilling upper layers.
     */
    public function getAuthoritativeRaw(UnitEnum|string $key): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        $store = $this->bottomStore();

        $record = match (true) {
            $store instanceof AuthoritativeRawReadable => $store->getAuthoritativeRaw($key),
            $store instanceof RawReadable => $store->getRaw($key),
            default => $store->get($key),
        };

        return is_array($record) ? ($record['value'] ?? null) : null;
    }

    /**
     * Retrieve multiple items from the cache by key.
     */
    public function many(array $keys): array
    {
        $records = [];
        $layers = [];
        $requested = array_combine($keys, $keys);
        $missing = array_values($requested);

        foreach ($this->layers as $index => $layer) {
            if ($missing === []) {
                break;
            }

            $results = $layer->store->many($missing);
            $remaining = [];

            foreach ($missing as $key) {
                if (is_null($record = $results[$key] ?? null)) {
                    $remaining[] = $key;

                    continue;
                }

                if (is_array($record) && array_key_exists('value', $record)) {
                    /** @var StackRecord $record The layer stores the envelope produced by record(). */
                    $records[$key] = $record;
                    $layers[$key] = $index;
                }
            }

            $missing = $remaining;
        }

        $this->restoreRecords($records, $layers);

        return array_map(static fn ($key) => $records[$key]['value'] ?? null, $requested);
    }

    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        if ($tags !== null) {
            $this->ensureTagCompositionIsValid();
        }
        if ($seconds !== null && $seconds <= 0) {
            return $this->forget($key);
        }

        return $this->callStores(
            fn (StackLayer $layer) => $layer->put($key, $this->record($value, $seconds, $tags), $seconds, $tags),
            static fn (StackLayer $layer) => $layer->store->forget($key),
        );
    }

    /**
     * @param null|non-empty-list<non-empty-string> $tags
     * @return StackRecord
     */
    private function record(mixed $value, ?int $seconds, ?array $tags): array
    {
        $record = ['value' => $value];
        if ($seconds !== null) {
            $record['expiration'] = CarbonImmutable::now()->getTimestamp() + $seconds;
        }
        if ($tags !== null) {
            $record['tags'] = $tags;
        }

        return $record;
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool
    {
        if ($tags !== null) {
            $this->ensureTagCompositionIsValid();
        }
        if ($values === []) {
            return true;
        }

        if ($seconds !== null && $seconds <= 0) {
            $result = true;
            foreach ($values as $key => $value) {
                $result = $this->forget((string) $key) && $result;
            }

            return $result;
        }

        return $this->callStores(
            // Like put(), each layer's expiration starts when that layer is written, matching its TTL.
            fn (StackLayer $layer): bool => $layer->putMany($this->wrapManyValues($values, $seconds, $tags), $seconds, $tags),
            static function (StackLayer $layer) use ($values): void {
                $cancellation = null;

                foreach (array_keys($values) as $key) {
                    try {
                        $layer->store->forget((string) $key);
                    } catch (Throwable $exception) {
                        if (Coroutine::causedByCancellation($exception)) {
                            // Finish this layer's cleanup, as callStores() does across layers.
                            $cancellation = Coroutine::preferCancellation($cancellation, $exception);
                        } else {
                            // An ordinary failure usually means the layer is unreachable, so stop
                            // instead of paying a timeout per key. callStores() discards these.
                            break;
                        }
                    }
                }

                if ($cancellation !== null) {
                    throw $cancellation;
                }
            },
            // A layer can store some keys before its batch write reports failure.
            rollbackFailedStore: true,
        );
    }

    /**
     * @param array<array-key, mixed> $values
     * @param null|non-empty-list<non-empty-string> $tags
     * @return array<array-key, array<array-key, mixed>>
     */
    private function wrapManyValues(array $values, ?int $seconds, ?array $tags): array
    {
        $record = $this->record(null, $seconds, $tags);

        return array_map(static fn (mixed $value): array => ['value' => $value] + $record, $values);
    }

    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        if ($tags !== null) {
            $this->ensureTagCompositionIsValid();
        }
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Cache add requires positive seconds or null for a permanent entry.');
        }

        $bottom = array_key_last($this->layers);
        $record = $this->record($value, $seconds, $tags);

        if (! $this->layers[$bottom]->add($key, $record, $seconds, $tags)) {
            return false;
        }

        // Publishing our value here could overwrite a newer write made while the insert was in flight.
        $failure = null;
        for ($index = $bottom - 1; $index >= 0; --$index) {
            try {
                if (! $this->layers[$index]->store->forget($key)) {
                    throw new RuntimeException("Cache stack layer [{$index}] failed to clear the stale value.");
                }
            } catch (Throwable $exception) {
                $failure = FailureReporter::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            FailureReporter::reportUnlessCanceled($failure);
        }

        return true;
    }

    #[Unsupported('Use a single atomic cache store for counters.')]
    public function increment(string $key, int $value = 1, ?array $tags = null): never
    {
        throw new NotSupportedException('Use a single atomic cache store for counters.');
    }

    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, null);
    }

    public function touch(string $key, int $seconds): bool
    {
        if ($seconds <= 0) {
            return $this->forget($key);
        }

        throw new NotSupportedException('Use a single cache store to change the lifetime of an entry with touch().');
    }

    public function forget(string $key): bool
    {
        return $this->callAllStores(static fn (StackLayer $layer) => $layer->store->forget($key));
    }

    public function flush(): bool
    {
        return $this->callAllStores(static fn (StackLayer $layer) => $layer->store->flush());
    }

    public function supportsLocks(): bool
    {
        $store = $this->bottomStore();

        return $store instanceof LockProvider && $store->supportsLocks();
    }

    /**
     * Get a lock instance.
     *
     * Locks are delegated to the bottom layer and never touch the cache tiers.
     *
     * @throws NotSupportedException when the bottom layer is not a lock provider
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): Lock
    {
        return $this->bottomLockProvider()->lock($name, $seconds, $owner);
    }

    /**
     * Determine whether a caller accepting short-lived local copies can coordinate fills at the bottom layer.
     *
     * @internal
     */
    public function supportsCoordinatedFills(): bool
    {
        foreach (array_slice($this->layers, 0, -1) as $layer) {
            $store = $layer->store;
            if ($layer->ttl === null || $store instanceof MemoizedStore
                || ($store instanceof self && $store->containsMemoizedStore())) {
                return false;
            }
        }

        $bottom = $this->bottomStore();

        return $bottom instanceof self
            ? $bottom->supportsCoordinatedFills()
            : ! $bottom instanceof MemoizedStore && $bottom instanceof LockProvider && $bottom->supportsLocks();
    }

    /**
     * Determine whether a nested stack can retain reads past its TTL.
     */
    protected function containsMemoizedStore(): bool
    {
        foreach ($this->layers as $layer) {
            $store = $layer->store;
            if ($store instanceof MemoizedStore || ($store instanceof self && $store->containsMemoizedStore())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Restore a lock instance using the owner identifier.
     *
     * @throws NotSupportedException when the bottom layer is not a lock provider
     */
    public function restoreLock(string $name, string $owner): Lock
    {
        return $this->bottomLockProvider()->restoreLock($name, $owner);
    }

    /**
     * Determine if the store can currently flush locks.
     */
    public function supportsFlushingLocks(): bool
    {
        $store = $this->bottomStore();

        return $store instanceof CanFlushLocks && $store->supportsFlushingLocks();
    }

    /**
     * Flush all locks managed by the store.
     *
     * @throws NotSupportedException when the bottom layer cannot flush locks
     */
    public function flushLocks(): bool
    {
        $store = $this->bottomStore();

        if (! $store instanceof CanFlushLocks || ! $store->supportsFlushingLocks()) {
            throw new NotSupportedException(sprintf(
                'The stack\'s bottom layer [%s] does not support flushing locks.',
                $store::class
            ));
        }

        return $store->flushLocks();
    }

    public function supportsTags(): bool
    {
        return $this->tagCompositionError() === null;
    }

    public function invalidateTags(array $tags): bool
    {
        $this->ensureTagCompositionIsValid();

        return $this->callAllStores(static fn (StackLayer $layer): bool => $layer->taggableStore()?->invalidateTags($tags) ?? true);
    }

    public function getPrefix(): string
    {
        return $this->bottomStore()->getPrefix();
    }

    /**
     * Retrieve a record from the first layer that holds it, backfilling upper layers.
     *
     * @return null|StackRecord
     */
    protected function getOrRestoreRecord(string $key): ?array
    {
        foreach ($this->layers as $index => $layer) {
            $record = $layer->store->get($key);
            if ($record === null) {
                continue;
            }
            if (! is_array($record) || ! array_key_exists('value', $record)) {
                return null;
            }

            /** @var StackRecord $record The layer stores the envelope produced by record(). */
            if ($index > 0 && (! isset($record['tags']) || $this->supportsTags())) {
                while ($index > 0) {
                    $ttl = isset($record['expiration']) ? $record['expiration'] - CarbonImmutable::now()->getTimestamp() : null;
                    if ($ttl !== null && $ttl <= 0) {
                        break;
                    }

                    $this->layers[--$index]->put($key, $record, $ttl, $record['tags'] ?? null);
                }
            }

            return $record;
        }

        return null;
    }

    /**
     * Restore records found in lower layers into the layers above them.
     *
     * Mirrors getOrRestoreRecord(), filling the deepest layer first, but writes
     * each layer's records with one putMany() per remaining TTL.
     *
     * @param array<array-key, StackRecord> $records
     * @param array<array-key, int> $layers the index of the layer each record was found in
     */
    protected function restoreRecords(array $records, array $layers): void
    {
        $groups = [];
        foreach ($layers as $key => $layer) {
            $record = $records[$key];
            if ($layer === 0 || (isset($record['tags']) && ! $this->supportsTags())) {
                continue;
            }

            $group = $record['expiration'] ?? '';
            if (isset($record['tags'])) {
                $group .= serialize($record['tags']);
            }
            $groups[$layer][$group][$key] = $record;
        }

        $pending = [];
        for ($index = count($this->layers) - 2; $index >= 0; --$index) {
            foreach ($groups[$index + 1] ?? [] as $group => $hits) {
                $pending[$group] = isset($pending[$group]) ? $hits + $pending[$group] : $hits;
            }

            foreach ($pending as $group => $hits) {
                $first = $hits[array_key_first($hits)];
                $ttl = isset($first['expiration']) ? $first['expiration'] - CarbonImmutable::now()->getTimestamp() : null;
                if ($ttl !== null && $ttl <= 0) {
                    unset($pending[$group]);

                    continue;
                }

                $this->layers[$index]->putMany($hits, $ttl, $first['tags'] ?? null);
            }
        }
    }

    /**
     * Ensure the layer composition can support stack tags.
     *
     * @throws NotSupportedException when the layer composition cannot support tags
     */
    protected function ensureTagCompositionIsValid(): void
    {
        if (! is_null($error = $this->tagCompositionError())) {
            throw new NotSupportedException($error);
        }
    }

    protected function tagCompositionError(): ?string
    {
        if ($this->tagCompositionError === false) {
            $this->tagCompositionError = $this->validateTagComposition();
        }

        return $this->tagCompositionError;
    }

    private function validateTagComposition(): ?string
    {
        $indexed = false;
        $bottom = array_key_last($this->layers);

        foreach ($this->layers as $index => $layer) {
            $store = $layer->taggableStore();
            if ($store === null && $indexed) {
                return "Stack layer [{$index}] must support tags because an earlier layer indexes tags.";
            }

            $indexed = $store !== null;
            if ($index !== $bottom && $layer->ttl === null && ($store === null || $store instanceof WorkerArrayStore
                || ($store instanceof self && $store->needsUpperLifetime()))) {
                return "Set a finite TTL on stack layer [{$index}]. Invalidation cannot reach every copy.";
            }
        }

        return $indexed ? null : 'Enable tags on the bottom cache store.';
    }

    private function needsUpperLifetime(): bool
    {
        foreach ($this->layers as $layer) {
            if ($layer->ttl !== null) {
                continue;
            }

            $store = $layer->taggableStore();
            if ($store === null || $store instanceof WorkerArrayStore || ($store instanceof self && $store->needsUpperLifetime())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the bottom layer's underlying store.
     */
    protected function bottomStore(): Store
    {
        return $this->layers[array_key_last($this->layers)]->store;
    }

    /**
     * Get the bottom layer's store as a lock provider.
     *
     * @throws NotSupportedException when the bottom layer is not a lock provider
     */
    protected function bottomLockProvider(): LockProvider
    {
        $store = $this->bottomStore();

        if (! $store instanceof LockProvider || ! $store->supportsLocks()) {
            throw new NotSupportedException(sprintf(
                'The stack\'s bottom layer [%s] does not support locks. Use a lock-capable store as the bottom layer.',
                $store::class
            ));
        }

        return $store;
    }

    /**
     * Call the handler for each store in order, rolling back the completed stores when one fails.
     */
    protected function callStores(Closure $handler, ?Closure $rollback = null, bool $rollbackFailedStore = false): bool
    {
        $completed = [];
        $result = true;
        $exception = null;

        foreach ($this->layers as $layer) {
            try {
                if (! $handler($layer)) {
                    $result = false;

                    if ($rollbackFailedStore) {
                        $completed[] = $layer;
                    }

                    break;
                }

                $completed[] = $layer;
            } catch (Throwable $throwable) {
                $completed[] = $layer;
                $exception = $throwable;

                break;
            }
        }

        if ($result && $exception === null) {
            return true;
        }

        $cancellation = $exception !== null && Coroutine::causedByCancellation($exception) ? $exception : null;

        if ($rollback !== null) {
            // Clear deepest-first so a concurrent read cannot back-fill a cleared upper layer.
            foreach (array_reverse($completed) as $layer) {
                try {
                    $rollback($layer);
                } catch (Throwable $cleanupException) {
                    // Preserve the write failure unless cleanup was canceled.
                    if (Coroutine::causedByCancellation($cleanupException)) {
                        $cancellation = Coroutine::preferCancellation($cancellation, $cleanupException);
                    }
                }
            }
        }

        if ($cancellation !== null) {
            throw $cancellation;
        }

        if ($exception !== null) {
            throw $exception;
        }

        return false;
    }

    protected function callAllStores(Closure $handler): bool
    {
        $result = true;
        $exception = null;

        // A read can refill a cleared upper layer while a lower layer still holds the entry.
        for ($index = array_key_last($this->layers); $index >= 0; --$index) {
            try {
                if (! $handler($this->layers[$index])) {
                    $result = false;
                }
            } catch (Throwable $throwable) {
                FailureReporter::captureOrThrowCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }

        return $result;
    }
}
