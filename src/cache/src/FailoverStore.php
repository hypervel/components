<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use BadMethodCallException;
use Closure;
use Hypervel\Cache\Events\CacheFailedOver;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\AuthoritativeRawReadable;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Lock as LockContract;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\RawReadable;
use Hypervel\Contracts\Cache\Repository as RepositoryContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use RuntimeException;
use Throwable;
use UnitEnum;
use WeakReference;

use function array_intersect;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function method_exists;
use function spl_object_id;
use function sprintf;

class FailoverStore extends TaggableStore implements AuthoritativeRawReadable, CanFlushLocks, LockProvider, RawReadable
{
    /**
     * Context key prefix for the caches which failed on the last action.
     *
     * Entries pair a weak owner with its failure list. A dead or different owner
     * means no history, since released object IDs may be reused within a coroutine.
     *
     * Stored in coroutine Context instead of an instance property because this
     * store is a worker-lifetime singleton (cached in CacheManager::$stores).
     * Instance state would leak across concurrent requests.
     */
    protected const string FAILING_CACHES_CONTEXT_PREFIX = '__cache.failover.failing_caches.';

    /**
     * The cache stores in failover order.
     *
     * @var list<string>
     */
    protected array $stores;

    /**
     * Create a new failover store.
     *
     * @param array<int, string> $stores
     */
    public function __construct(
        protected CacheManager $cache,
        protected Dispatcher $events,
        array $stores,
        protected ?string $failoverStoreName = null,
    ) {
        $this->stores = array_values($stores);
    }

    /**
     * Retrieve an item from the cache by key.
     *
     * Store contract method — unwraps sentinels to null, matching the
     * pre-refactor behavior (inner Repository's get() also unwrapped).
     */
    public function get(string $key): mixed
    {
        return NullSentinel::unwrap($this->getRaw($key));
    }

    /**
     * Retrieve an item from the cache without unwrapping sentinels.
     */
    public function getRaw(UnitEnum|string $key): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->attemptOnAllStores(
            static fn (RepositoryContract $repository): mixed => $repository instanceof RawReadable
                ? $repository->getRaw($key)
                : $repository->get($key)
        );
    }

    /**
     * Retrieve an item without serving it from a non-authoritative read layer.
     */
    public function getAuthoritativeRaw(UnitEnum|string $key): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->attemptOnAllStores(
            static fn (RepositoryContract $repository): mixed => match (true) {
                $repository instanceof AuthoritativeRawReadable => $repository->getAuthoritativeRaw($key),
                $repository instanceof RawReadable => $repository->getRaw($key),
                default => $repository->get($key),
            }
        );
    }

    /**
     * Retrieve multiple items from the cache by key.
     *
     * Items not found in the cache will have a null value.
     */
    public function many(array $keys): array
    {
        return array_map(
            NullSentinel::unwrap(...),
            $this->manyRaw(array_map(fn ($k) => (string) $k, $keys))
        );
    }

    /**
     * Retrieve multiple items from the cache without unwrapping sentinels.
     */
    public function manyRaw(array $keys): array
    {
        return $this->attemptOnAllStores(
            static fn (RepositoryContract $repository): array => $repository instanceof RawReadable
                ? $repository->manyRaw($keys)
                : $repository->get($keys)
        );
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, int $seconds): bool
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Store multiple items on every backing store, throwing if any store fails.
     *
     * @internal
     *
     * @param array<array-key, mixed> $values
     */
    public function putManyAcrossBackends(array $values, int $seconds): bool
    {
        if ($this->stores === []) {
            throw new RuntimeException('All failover cache stores failed.');
        }

        if ($values === []) {
            return true;
        }

        [$results, $exception] = $this->attemptOnEveryStoreWith(
            static fn (RepositoryContract $repository): bool => $repository instanceof Repository
                ? $repository->putManyAcrossBackends($values, $seconds)
                : $repository->put($values, $seconds),
        );

        if ($exception !== null) {
            throw $exception;
        }

        return ! in_array(false, $results, true);
    }

    /**
     * Store an item in the cache if the key doesn't exist.
     */
    public function add(string $key, mixed $value, int $seconds): bool
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1): bool|int
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(string $key, int $value = 1): bool|int
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Determine if the store can currently create locks.
     */
    public function supportsLocks(): bool
    {
        foreach ($this->stores as $store) {
            if ($this->store($store)->supportsLocks()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get a lock instance.
     *
     * @throws BadMethodCallException
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): LockContract
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args(), requireLocks: true);
    }

    /**
     * Restore a lock instance using the owner identifier.
     *
     * @throws BadMethodCallException
     */
    public function restoreLock(string $name, string $owner): LockContract
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args(), requireLocks: true);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        // First-success invalidation lets stale values reappear from lower-priority stores.
        [$results, $exception] = $this->attemptOnEveryStore(__FUNCTION__, func_get_args());

        if ($results === []) {
            throw $exception ?? new RuntimeException('All failover cache stores failed.');
        }

        return $exception === null;
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        // First-success invalidation lets stale values reappear from lower-priority stores.
        [$results, $exception] = $this->attemptOnEveryStore(__FUNCTION__, func_get_args());

        if ($results === []) {
            throw $exception ?? new RuntimeException('All failover cache stores failed.');
        }

        return $exception === null
            && ! in_array(false, $results, true);
    }

    /**
     * Begin executing a new tags operation.
     */
    public function tags(mixed $names): TaggedCache
    {
        return new NamespacedTaggedCache($this, new FailoverTagSet($this, is_array($names) ? $names : func_get_args()));
    }

    /**
     * Remove all expired tag set entries.
     *
     * @return null|array<string, int>
     */
    public function flushStaleTags(): ?array
    {
        foreach ($this->stores as $store) {
            $storeInstance = $this->store($store)->getStore();

            if (method_exists($storeInstance, 'flushStaleTags')) {
                return $storeInstance->flushStaleTags();
            }
        }

        return null;
    }

    /**
     * Determine if the store can currently flush locks.
     */
    public function supportsFlushingLocks(): bool
    {
        $stores = $this->lockStores();

        if ($stores === []) {
            return false;
        }

        foreach ($stores as $store) {
            if (! $store instanceof CanFlushLocks || ! $store->supportsFlushingLocks()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Flush all locks managed by the store.
     *
     * @throws BadMethodCallException
     * @throws Throwable
     */
    public function flushLocks(): bool
    {
        $stores = $this->lockStores();

        if ($stores === []) {
            throw new BadMethodCallException('This failover cache store has no lock-providing stores to flush.');
        }

        foreach ($stores as $store) {
            if (! $store instanceof CanFlushLocks || ! $store->supportsFlushingLocks()) {
                throw new BadMethodCallException(sprintf(
                    'The failover cache store [%s] does not support flushing locks.',
                    $store::class
                ));
            }
        }

        $result = true;
        $exception = null;

        foreach ($stores as $store) {
            try {
                if (! $store->flushLocks()) {
                    $result = false;
                }
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $exception ??= $throwable;
            }
        }

        if ($exception !== null) {
            throw $exception;
        }

        return $result;
    }

    /**
     * Determine if the lock store is separate from the cache store.
     */
    public function hasSeparateLockStore(): bool
    {
        $stores = $this->lockStores();

        if ($stores === []) {
            return false;
        }

        foreach ($stores as $store) {
            if (! $store instanceof CanFlushLocks || ! $store->hasSeparateLockStore()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return $this->attemptOnAllStores(__FUNCTION__, func_get_args());
    }

    /**
     * Attempt the given operation until a store call does not throw.
     *
     * @param (Closure(RepositoryContract): mixed)|string $method
     * @param array<int, mixed> $arguments arguments passed only to a named repository method
     *
     * @throws Throwable
     */
    protected function attemptOnAllStores(Closure|string $method, array $arguments = [], bool $requireLocks = false): mixed
    {
        $contextKey = self::FAILING_CACHES_CONTEXT_PREFIX . spl_object_id($this);
        $failingCaches = $this->failingCaches($contextKey);

        [$lastException, $failedCaches] = [null, []];

        try {
            foreach ($this->stores as $position => $store) {
                try {
                    $repository = $this->store($store);

                    if ($requireLocks && ! $repository->supportsLocks()) {
                        if (in_array($store, $failingCaches, true)) {
                            $failedCaches[] = $store;
                        }

                        continue;
                    }

                    return $method instanceof Closure
                        ? $method($repository)
                        : $repository->{$method}(...$arguments);
                } catch (Throwable $exception) {
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    $lastException = $exception;

                    $failedCaches[] = $store;

                    try {
                        $this->recordStoreFailure($store, $exception, $failingCaches);
                    } catch (Throwable $listenerException) {
                        $failedCaches = $this->failureHistoryAfterInterruption(
                            $failingCaches,
                            $failedCaches,
                            $position + 1,
                        );

                        throw $listenerException;
                    }
                }
            }
        } finally {
            $this->rememberFailingCaches($contextKey, $failedCaches);
        }

        throw $lastException ?? ($requireLocks
            ? new BadMethodCallException('This failover cache store does not support locks.')
            : new RuntimeException('All failover cache stores failed.'));
    }

    /**
     * Attempt the given method on every store.
     *
     * @param array<int, mixed> $arguments
     * @return array{0: list<mixed>, 1: ?Throwable}
     */
    protected function attemptOnEveryStore(string $method, array $arguments): array
    {
        return $this->attemptOnEveryStoreWith(
            static fn (RepositoryContract $repository): mixed => $repository->{$method}(...$arguments),
        );
    }

    /**
     * Attempt the given callback on every store, recording failures and preserving cancellation.
     *
     * @param Closure(RepositoryContract): mixed $callback
     * @return array{0: list<mixed>, 1: ?Throwable}
     */
    private function attemptOnEveryStoreWith(Closure $callback): array
    {
        $contextKey = self::FAILING_CACHES_CONTEXT_PREFIX . spl_object_id($this);
        $failingCaches = $this->failingCaches($contextKey);
        $results = [];
        $lastException = null;
        $failedCaches = [];

        try {
            foreach ($this->stores as $position => $store) {
                try {
                    $results[] = $callback($this->store($store));
                } catch (Throwable $exception) {
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    $lastException = $exception;
                    $failedCaches[] = $store;

                    try {
                        $this->recordStoreFailure($store, $exception, $failingCaches);
                    } catch (Throwable $listenerException) {
                        $failedCaches = $this->failureHistoryAfterInterruption(
                            $failingCaches,
                            $failedCaches,
                            $position + 1,
                        );

                        throw $listenerException;
                    }
                }
            }
        } finally {
            $this->rememberFailingCaches($contextKey, $failedCaches);
        }

        return [$results, $lastException];
    }

    /**
     * Get failure history belonging to this store instance.
     *
     * @return list<string>
     */
    private function failingCaches(string $contextKey): array
    {
        $state = CoroutineContext::get($contextKey);

        return $state !== null && $state[0]->get() === $this ? $state[1] : [];
    }

    /**
     * Remember the stores that failed during the current operation.
     *
     * @param list<string> $failedCaches
     */
    private function rememberFailingCaches(string $contextKey, array $failedCaches): void
    {
        CoroutineContext::set($contextKey, [WeakReference::create($this), $failedCaches]);
    }

    /**
     * Build failure history after an interrupted failover attempt.
     *
     * @param list<string> $previousFailures
     * @param list<string> $observedFailures
     *
     * @return list<string>
     */
    protected function failureHistoryAfterInterruption(
        array $previousFailures,
        array $observedFailures,
        int $unattemptedFromPosition,
    ): array {
        // An interrupted attempt cannot establish recovery for stores it never reached.
        return array_values(array_unique([
            ...$observedFailures,
            ...array_intersect($previousFailures, array_slice($this->stores, $unattemptedFromPosition)),
        ]));
    }

    /**
     * Dispatch a newly observed store failure.
     *
     * @param list<string> $failingCaches
     */
    protected function recordStoreFailure(
        string $store,
        Throwable $exception,
        array $failingCaches,
    ): void {
        if (! in_array($store, $failingCaches, true)
            && $this->events->hasListeners(CacheFailedOver::class)) {
            $this->events->dispatch(new CacheFailedOver($store, $exception, $this->failoverStoreName));
        }
    }

    /**
     * Get the cache store for the given store name.
     */
    protected function store(string $store): RepositoryContract
    {
        return $this->cache->store($store);
    }

    /**
     * Get every lock-capable backing store.
     *
     * @return list<LockProvider>
     */
    protected function lockStores(): array
    {
        $stores = [];

        foreach ($this->stores as $store) {
            $underlyingStore = $this->store($store)->getStore();

            if ($underlyingStore instanceof LockProvider && $underlyingStore->supportsLocks()) {
                $stores[] = $underlyingStore;
            }
        }

        return $stores;
    }
}
