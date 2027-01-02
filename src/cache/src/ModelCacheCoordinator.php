<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;
use Hypervel\Cache\Exceptions\UnsupportedModelCacheStoreException;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\AuthoritativeRawReadable;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use Hypervel\Support\FailureReporter;
use Throwable;

use function array_chunk;
use function array_key_exists;
use function array_unique;
use function count;
use function hash;
use function is_array;
use function spl_object_id;
use function sprintf;

/**
 * Coordinate shared model cache fills and exact invalidations.
 */
class ModelCacheCoordinator
{
    private const string FILL_CONTEXT_KEY_PREFIX = '__cache.model_fill.';

    /**
     * The duration of a model cache fill lock.
     */
    private const int FILL_LOCK_SECONDS = 10;

    /**
     * The maximum time an invalidation waits for a fill lock.
     */
    private const int INVALIDATION_WAIT_SECONDS = 11;

    /**
     * The delay between invalidation lock acquisition attempts.
     */
    private const int INVALIDATION_RETRY_MILLISECONDS = 25;

    /**
     * The maximum number of models written and invalidated per batch.
     */
    private const int MUTATION_BATCH_SIZE = 1000;

    /**
     * The envelope marker key.
     */
    private const string ENVELOPE_MARKER_KEY = '__hypervel_model_cache';

    /**
     * The envelope marker value.
     */
    private const string ENVELOPE_MARKER_VALUE = 'present';

    /**
     * The envelope value key.
     */
    private const string ENVELOPE_VALUE_KEY = 'value';

    /**
     * Create a model cache coordinator.
     */
    public function __construct(
        protected Container $container,
        protected bool $allowStackStores = false,
        protected bool $throwOnFailedWrites = false,
    ) {
    }

    /**
     * Determine whether the source has a transaction that prevents shared caching.
     *
     * @param Closure(): Model $source
     */
    public function hasApplicableTransaction(Closure $source): bool
    {
        /** @var DatabaseTransactionsManager $transactions */
        $transactions = $this->container->make('db.transactions');

        // Check the manager first so ordinary cache hits do not construct a source model.
        return $transactions->hasApplicableTransaction() && $source()->hasApplicableTransaction();
    }

    /**
     * Retrieve or fill a shared model cache entry.
     *
     * @param Closure(): Model $source
     * @param Closure(): mixed $read
     * @param null|(Closure(): non-empty-list<non-empty-string>) $resolveTags
     * @param null|(Closure(): list<string>) $prefetchKeys keys to read in the same round trip, for a memoized repository to answer later
     */
    public function fill(
        CacheRepository $cache,
        Closure $source,
        string $key,
        int $ttl,
        Closure $read,
        bool $cacheNull = true,
        ?Closure $resolveTags = null,
        ?int $nullTtl = null,
        ?Closure $prefetchKeys = null,
    ): mixed {
        if ($this->hasApplicableTransaction($source)) {
            return $read();
        }

        $cached = $prefetchKeys !== null && $this->savesRoundTrip($cache->getStore(), $key)
            ? $cache->many([$key, ...$prefetchKeys()])[$key]
            : $cache->get($key);

        if ($this->isEnvelope($cached)) {
            return $cached[self::ENVELOPE_VALUE_KEY];
        }

        $store = $cache->getStore();
        $backend = $this->ensureSupportedStore($store);
        $lock = $this->lock($backend, $key);
        $contextKey = $this->fillContextKey($backend, $key);
        $acquired = false;
        $result = $lock->get(function () use ($cache, $store, $key, $ttl, $read, $cacheNull, $resolveTags, $nullTtl, $lock, $contextKey, &$acquired): mixed {
            $acquired = true;

            // A nested fill can acquire this lock only after the earlier lease expires.
            if ($previous = CoroutineContext::get($contextKey)) {
                $previous->invalidated = true;
            }

            $fill = CoroutineContext::set($contextKey, new ModelCacheFill($lock));

            try {
                // A memoized read would repeat the miss above and hide a fill that
                // finished before this lock was acquired.
                $cached = $cache instanceof AuthoritativeRawReadable
                    ? $cache->getAuthoritativeRaw($key)
                    : $cache->get($key);

                if ($this->isEnvelope($cached)) {
                    if (! $fill->invalidated) {
                        $this->rememberEnvelope($store, $key, $cached);
                    }

                    return $cached[self::ENVELOPE_VALUE_KEY];
                }

                $value = $read();

                if ($value === null && ! $cacheNull) {
                    return null;
                }

                if ($fill->invalidated || ! $lock->refresh()) {
                    return $value;
                }

                $tags = $resolveTags === null ? null : $resolveTags();
                // @phpstan-ignore if.alwaysFalse (The lock refresh or tag resolver can invalidate this fill through coroutine context.)
                if ($fill->invalidated) {
                    return $value;
                }

                $envelope = $this->envelope($value);
                $failure = null;
                $lifetime = $value === null ? ($nullTtl ?? $ttl) : $ttl;

                try {
                    if ($this->throwOnFailedWrites) {
                        $cache->put($key, $envelope, $lifetime, tags: $tags);
                        $published = true;
                    } else {
                        $published = $cache->tryPut($key, $envelope, $lifetime, tags: $tags);
                    }

                    // @phpstan-ignore booleanNot.alwaysTrue (A write listener can invalidate this fill before memoization.)
                    if ($published && ! $fill->invalidated) {
                        $this->rememberEnvelope($store, $key, $envelope);
                    }
                } catch (Throwable $exception) {
                    $failure = $exception;
                }

                // @phpstan-ignore if.alwaysFalse (WritingKey can invalidate before the write, and KeyWritten can throw after it.)
                if ($fill->invalidated) {
                    try {
                        $this->invalidate($cache, $key);
                    } catch (Throwable $cleanupFailure) {
                        $failure = FailureReporter::preferCancellation($failure, $cleanupFailure);
                    }
                }

                if ($failure !== null) {
                    throw $failure;
                }

                return $value;
            } finally {
                if (CoroutineContext::get($contextKey) === $fill) {
                    CoroutineContext::forget($contextKey);
                }
            }
        });

        return $acquired ? $result : $read();
    }

    /**
     * Mutate selected models atomically and invalidate each written batch.
     *
     * @template TModel of Model
     * @param Builder<TModel> $query
     * @param Closure(Builder<TModel>): int $write
     * @param Closure(array<int, int|string>, ConnectionInterface): void $invalidate
     */
    public function mutate(Builder $query, Closure $write, Closure $invalidate): int
    {
        $query = clone $query;
        $base = $query->getQuery()->requireWriter();
        $connection = $base->getConnection();

        // Original OR predicates must not escape the batch's key or pagination constraints.
        $query->setQuery($base->cloneWithout(['wheres'])->cloneWithoutBindings(['where'])->addNestedWhereQuery($base));

        $model = $query->getModel();
        $key = $model->getKeyName();
        $query->getQuery()->identifiedBy($key);
        $qualifiedKey = $query->qualifyColumn($model->getQualifiedKeyName());

        // Batching must preserve the atomicity of the uncached, single-statement write.
        return $connection->transaction(function () use ($connection, $query, $write, $invalidate, $key, $qualifiedKey): int {
            $affected = 0;

            $selection = (clone $query)->select($qualifiedKey)->toBase();
            $writeBatch = static function (array $ids) use ($connection, $query, $write, $invalidate, &$affected): void {
                $affected += $write((clone $query)->whereKey($ids)->reorder()->limit(null)->offset(null));
                $invalidate($ids, $connection);
            };

            if ($selection->getLimit() !== null || $selection->getOffset() > 0) {
                // Writes may change the filter or sort columns, so preserve the selected set first.
                $ids = array_unique($selection->pluck($qualifiedKey)->all());

                foreach (array_chunk($ids, self::MUTATION_BATCH_SIZE) as $batch) {
                    $writeBatch($batch);
                }
            } else {
                $selection->chunkById(
                    self::MUTATION_BATCH_SIZE,
                    static fn (Collection $rows) => $writeBatch($rows->pluck($key)->all()),
                    $qualifiedKey,
                    $key,
                );
            }

            return $affected;
        });
    }

    /**
     * @internal
     * @param array<int, int|string> $ids
     * @param Closure(int|string): string $keyFor
     */
    public function invalidateAfterCommit(ConnectionInterface $connection, CacheRepository $cache, array $ids, Closure $keyFor): void
    {
        $connection->afterCommitOrNow(function () use ($cache, $ids, $keyFor): void {
            $failure = null;

            // After commit one failure must not discard the remaining invalidations.
            foreach ($ids as $id) {
                try {
                    $this->invalidate($cache, $keyFor($id));
                } catch (Throwable $exception) {
                    FailureReporter::captureOrThrowCancellation($failure, $exception);
                }
            }

            if ($failure !== null) {
                throw $failure;
            }
        });
    }

    /**
     * Invalidate an exact shared model cache entry.
     */
    public function invalidate(CacheRepository $cache, string $key): void
    {
        $backend = $this->ensureSupportedStore($cache->getStore());
        $fill = CoroutineContext::get($this->fillContextKey($backend, $key));

        // An observer running inside a fill must not wait for its own lock.
        if ($fill !== null) {
            $fill->invalidated = true;
            if ($fill->lock->refresh()) {
                $cache->forget($key);

                return;
            }
        }

        $this->lock($backend, $key)
            ->betweenBlockedAttemptsSleepFor(self::INVALIDATION_RETRY_MILLISECONDS)
            ->block(
                self::INVALIDATION_WAIT_SECONDS,
                fn () => $cache->forget($key),
            );
    }

    /**
     * Create a cache presence envelope.
     *
     * @return array{__hypervel_model_cache: 'present', value: mixed}
     */
    private function envelope(mixed $value): array
    {
        return [
            self::ENVELOPE_MARKER_KEY => self::ENVELOPE_MARKER_VALUE,
            self::ENVELOPE_VALUE_KEY => $value,
        ];
    }

    /**
     * Remember a shared envelope in the current coroutine.
     *
     * Memoized writes forget their key, and a memoized miss survives a store read
     * that bypasses it, so later fills would otherwise lock and read the store again.
     *
     * @param array{__hypervel_model_cache: 'present', value: mixed} $envelope
     */
    private function rememberEnvelope(Store $store, string $key, array $envelope): void
    {
        if (! $store instanceof MemoizedStore) {
            return;
        }

        $store->forgetMemoized($key);
        $store->memoize($key, fn (): array => $envelope);
    }

    /**
     * Determine whether reading other keys along with the key saves a later round trip.
     *
     * Only a memoized store remembers the other keys. One that already holds the key reads nothing,
     * and the in-process and file stores read each key of a batch on its own.
     */
    private function savesRoundTrip(Store $store, string $key): bool
    {
        if (! $store instanceof MemoizedStore || $store->hasMemoized($key)) {
            return false;
        }

        $inner = $store->getInnerStore();

        return ! $inner instanceof AbstractArrayStore
            && ! $inner instanceof SwooleStore
            && ! $inner instanceof FileStore;
    }

    /**
     * Determine whether the value is a cache presence envelope.
     */
    private function isEnvelope(mixed $value): bool
    {
        return is_array($value)
            && count($value) === 2
            && ($value[self::ENVELOPE_MARKER_KEY] ?? null) === self::ENVELOPE_MARKER_VALUE
            && array_key_exists(self::ENVELOPE_VALUE_KEY, $value);
    }

    /**
     * Validate the store used for coordinated cache fills.
     *
     * @throws UnsupportedModelCacheStoreException
     */
    public function ensureSupportedStore(Store $store): LockProvider
    {
        $validatedStore = $store instanceof MemoizedStore
            ? $store->getInnerStore()
            : $store;

        if ($this->allowStackStores && $validatedStore instanceof StackStore && ! $validatedStore->supportsCoordinatedFills()) {
            throw new UnsupportedModelCacheStoreException(sprintf('Coordinated fills for [%s] require a positive TTL cap on each non-memoized upper layer and a stable lock-capable bottom store.', $validatedStore::class));
        }

        if ($validatedStore instanceof StackStore && ! $this->allowStackStores) {
            throw new UnsupportedModelCacheStoreException(sprintf(
                'Model caching does not support cache store [%s] because stack stores cannot guarantee that cached values and locks use the same backend.',
                $validatedStore::class,
            ));
        }

        if (! $validatedStore instanceof LockProvider || ! $validatedStore->supportsLocks()) {
            throw new UnsupportedModelCacheStoreException(sprintf(
                'Model caching does not support cache store [%s] because it does not provide atomic locks.',
                $validatedStore::class,
            ));
        }

        return $validatedStore;
    }

    /**
     * Get a refreshable model cache lock.
     */
    private function lock(LockProvider $store, string $key): RefreshableLock
    {
        $lock = $store->lock($this->lockKey($key), self::FILL_LOCK_SECONDS);

        if (! $lock instanceof RefreshableLock) {
            throw new UnsupportedModelCacheStoreException(sprintf(
                'Model caching does not support cache store [%s] because it does not provide refreshable atomic locks.',
                $store::class,
            ));
        }

        return $lock;
    }

    /**
     * Identify a fill by its underlying store and cache key.
     */
    private function fillContextKey(LockProvider $store, string $key): string
    {
        return self::FILL_CONTEXT_KEY_PREFIX . spl_object_id($store) . '.' . $key;
    }

    /**
     * Build a bounded lock key that cannot collide with the cached value.
     */
    private function lockKey(string $key): string
    {
        return 'model-cache:lock:' . hash('xxh128', $key);
    }
}
