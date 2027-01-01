<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;
use Hypervel\Cache\Redis\ReplicaConnection;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\CoordinationStore;
use Hypervel\Contracts\Cache\Factory as FactoryContract;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Session\Session;
use Hypervel\Redis\RedisConfig;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\RebindsCallbacksToSelf;
use InvalidArgumentException;
use LogicException;
use ReflectionException;
use RuntimeException;
use UnitEnum;

use function array_all;
use function array_is_list;
use function array_pop;
use function array_push;
use function array_reverse;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function gettype;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function sprintf;
use function trim;

/**
 * @mixin Repository
 */
class CacheManager implements FactoryContract
{
    use RebindsCallbacksToSelf;

    /**
     * The context key prefix for memoized cache repositories.
     */
    protected const string MEMOIZED_CONTEXT_KEY_PREFIX = '__cache.memoized.';

    /**
     * The sequence used to build unique per-manager memo context keys.
     */
    // Do not reset this; live context entries may still use earlier prefixes.
    private static int $memoizedContextKeySequence = 0;

    /**
     * The prefix of this manager's memoized repository context keys.
     *
     * Memoized repositories wrap this manager's stores, so each manager keys
     * them with its own prefix.
     */
    private ?string $memoizedContextKeyPrefix = null;

    /**
     * The array of resolved cache stores.
     *
     * @var array<array-key, CacheRepository>
     */
    protected array $stores = [];

    /** @var array<array-key, ReplicaCacheReader> */
    private array $replicaReaders = [];

    private ?CacheRepository $coordinationStore = null;

    /**
     * The registered custom driver creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The serializable class policy shared by built-in cache stores.
     */
    protected SerializableClassPolicy $serializableClassPolicy;

    /**
     * Create a new Cache manager instance.
     */
    public function __construct(
        protected Container $app
    ) {
        $this->serializableClassPolicy = new SerializableClassPolicy(
            // @phpstan-ignore hypervel.untypedConfigRead (The serialization policy accepts a boolean or a class allowlist.)
            fn () => $this->app->make('config')->get('cache.serializable_classes'),
        );
    }

    /**
     * Get a cache store instance by name, wrapped in a repository.
     */
    public function store(UnitEnum|string|null $name = null): CacheRepository
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name ??= $this->defaultStoreName();

        return $this->stores[$name] ??= $this->resolveStore($name);
    }

    /**
     * Read a named store when stale values and false misses are acceptable.
     */
    public function replicaReader(UnitEnum|string $store): ReplicaCacheReader
    {
        $name = $store instanceof UnitEnum ? (string) enum_value($store) : $store;

        if (isset($this->replicaReaders[$name])) {
            return $this->replicaReaders[$name];
        }

        $repository = $this->store($name);
        if (! $repository instanceof Repository || ! ($backend = $repository->getStore()) instanceof ProvidesReplicaReads) {
            throw new InvalidArgumentException("Cache store [{$name}] does not support replica reads. Use a database or Redis store.");
        }

        return $this->replicaReaders[$name] = new ReplicaCacheReader($repository, $backend->replicaStore());
    }

    public function coordinationStore(): CacheRepository
    {
        return $this->coordinationStore ??= $this->resolveCoordinationStore();
    }

    private function resolveCoordinationStore(): CacheRepository
    {
        $name = $this->app->make('config')->string('cache.coordination_store');
        $driver = $name === '' ? null : ($this->getStoreConfig($name)['driver'] ?? null);

        // Reject these before resolving a session, checking a server table or building stack members.
        if ($name !== '' && (! in_array($driver, ['session', 'swoole', 'stack'], true) || $this->hasCustomCreator($driver))) {
            $repository = $this->store($name);
            $store = $repository->getStore();

            if (($store instanceof CoordinationStore || $store instanceof WorkerArrayStore)
                && $repository->supportsLocks()) {
                return $repository;
            }
        }

        throw new InvalidArgumentException(
            "Set cache.coordination_store to a shared store supporting locks and atomic adds. Store [{$name}] cannot coordinate processes. For single-process tests set CACHE_COORDINATION_STORE=worker-array."
        );
    }

    /**
     * Get a memoized cache store.
     *
     * The memoized repository is isolated to the current coroutine and resets
     * when the coroutine ends.
     */
    public function memo(UnitEnum|string|null $store = null): CacheRepository
    {
        if ($store instanceof UnitEnum) {
            $store = (string) enum_value($store);
        }

        $store ??= $this->defaultStoreName();

        // Coroutine teardown clears the memoized values for this request.
        $key = $this->memoizedContextKey($store);

        return CoroutineContext::get($key) ?? CoroutineContext::set($key, $this->createMemoizedRepository($store));
    }

    private function memoizedContextKey(string $store): string
    {
        return ($this->memoizedContextKeyPrefix ??= self::MEMOIZED_CONTEXT_KEY_PREFIX . ++self::$memoizedContextKeySequence . '.') . $store;
    }

    private function createMemoizedRepository(string $name): CacheRepository
    {
        /** @var Repository $store */
        $store = $this->store($name);

        return $this->repository(
            new MemoizedStore($name, $store),
            ['store' => $store->getName(), 'events' => false]
        );
    }

    /**
     * Resolve the given store.
     *
     * @throws InvalidArgumentException
     */
    private function resolveStore(string $name): CacheRepository
    {
        $config = $this->getStoreConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Cache store [{$name}] is not defined.");
        }

        $config['store'] ??= $name;

        $repository = $this->build($config);

        // Custom creators may wrap a store without passing its configuration.
        if ($repository instanceof Repository && $repository->getName() === null) {
            $repository->setName($name);
        }

        return $repository;
    }

    /**
     * Build a cache repository with the given configuration.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    public function build(array $config): CacheRepository
    {
        $config['store'] ??= $config['name'] ?? 'ondemand';

        $driver = $config['driver'] ?? null;
        if (! is_string($driver) || $driver === '') {
            throw new InvalidArgumentException('Set driver to a non-empty cache driver name.');
        }

        if ($this->hasCustomCreator($driver)) {
            return $this->callCustomCreator($config);
        }

        return match ($driver) {
            'array' => $this->createArrayDriver($config),
            'worker-array' => $this->createWorkerArrayDriver($config),
            'database' => $this->createDatabaseDriver($config),
            'file' => $this->createFileDriver($config),
            'null' => $this->createNullDriver($config),
            'redis' => $this->createRedisDriver($config),
            'session' => $this->createSessionDriver($config),
            'swoole' => $this->createSwooleDriver($config),
            'stack' => $this->createStackDriver($config),
            'storage' => throw new InvalidArgumentException('Cache driver [storage] is not supported. Use the file driver for local caching or the filesystem API for disk storage.'),
            'failover' => throw new InvalidArgumentException('Cache driver [failover] is not supported. Use a single store and configure failover on its backend.'),
            default => throw new InvalidArgumentException("Driver [{$driver}] is not supported. Use an exact cache driver name or register it with CacheManager::extend()."),
        };
    }

    /**
     * Call a custom driver creator.
     *
     * @param array<string, mixed> $config
     */
    protected function callCustomCreator(array $config): CacheRepository
    {
        return $this->customCreators[$config['driver']]($this->app, $config);
    }

    /**
     * Create an instance of the array cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createArrayDriver(array $config): Repository
    {
        return $this->repository(new ArrayStore(
            $config['serialize'] ?? false,
            serializableClassPolicy: $this->serializableClassPolicy,
        ), $config);
    }

    /**
     * Create an instance of the worker-lifetime array cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createWorkerArrayDriver(array $config): Repository
    {
        return $this->repository(new WorkerArrayStore(
            $config['serialize'] ?? false,
            serializableClassPolicy: $this->serializableClassPolicy,
        ), $config);
    }

    /**
     * Create an instance of the database cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createDatabaseDriver(array $config): Repository
    {
        $connection = $config['connection'] ?? null;
        if ($connection === null) {
            $connection = $this->app->make('config')->string('database.default');
            if (trim($connection) === '') {
                throw new InvalidArgumentException('Set database.default or specify a connection for the database cache store.');
            }
        }

        $store = new DatabaseStore(
            $this->app->make('db'),
            $connection,
            $config['table'],
            $this->getPrefix($config),
            $config['lock_table'] ?? DatabaseStore::DEFAULT_LOCK_TABLE,
            $config['lock_lottery'] ?? DatabaseLock::DEFAULT_LOTTERY,
            $config['lock_timeout'] ?? DatabaseLock::DEFAULT_TIMEOUT_SECONDS,
            serializableClassPolicy: $this->serializableClassPolicy,
            lockConnectionName: $config['lock_connection'] ?? null,
        );

        return $this->repository($store, $config);
    }

    /**
     * Create an instance of the file cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createFileDriver(array $config): Repository
    {
        return $this->repository(
            (new FileStore(
                $this->app->make('files'),
                $config['path'],
                $config['permission'] ?? null,
                serializableClassPolicy: $this->serializableClassPolicy,
            ))
                ->setLockDirectory($config['lock_path'] ?? null),
            $config
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function createNullDriver(array $config): Repository
    {
        return $this->repository(new NullStore, $config);
    }

    /**
     * Create an instance of the Redis cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createRedisDriver(array $config): Repository
    {
        /** @var RedisFactory $redis */
        $redis = $this->app->make('redis');

        $connection = $config['connection'] ?? 'default';

        $store = new RedisStore(
            $redis,
            $this->getPrefix($config),
            $connection,
            serializableClassPolicy: $this->serializableClassPolicy,
            lockConnection: $config['lock_connection'] ?? null,
            tags: RedisStore::indexesTags($config),
            replica: isset($config['replica_connection'])
                ? new ReplicaConnection($this->app->make(RedisConfig::class), $config['replica_connection'])
                : null,
        );

        return $this->repository($store, $config);
    }

    /**
     * Create an instance of the session cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSessionDriver(array $config): Repository
    {
        return $this->repository(
            new SessionStore(
                $this->getSession(),
                $config['key'] ?? '_cache',
            ),
            $config
        );
    }

    /**
     * Get the session store implementation.
     *
     * @throws InvalidArgumentException
     */
    protected function getSession(): Session
    {
        if (! $this->app->has('session.store')) {
            throw new InvalidArgumentException('Session store requires session manager to be available in container.');
        }

        return $this->app->make('session.store');
    }

    /**
     * Create an instance of the Swoole cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSwooleDriver(array $config): Repository
    {
        $tables = $this->app->make(SwooleTableManager::class);
        $table = $config['table'];
        $tables->ensureAvailable($table);
        $evictionPolicy = $config['eviction_policy'] ?? SwooleStore::EVICTION_POLICY_LRU;
        SwooleStore::ensureValidEvictionPolicy($evictionPolicy);
        $policy = $this->serializableClassPolicy;

        // Console commands may inspect the store without ever using the table.
        // Keep initialization free of yielding I/O so another coroutine cannot enter it.
        $store = lazy(SwooleStore::class, static fn (): array => [
            $tables->get($table),
            $config['memory_limit_buffer'] ?? 0.05,
            $evictionPolicy,
            $config['eviction_proportion'] ?? 0.05,
            $policy,
        ]);

        return $this->repository($store, $config);
    }

    /**
     * Create an instance of the Stack cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createStackDriver(array $config): Repository
    {
        $layers = $config['stores'] ?? null;
        if (! is_array($layers)) {
            throw new InvalidArgumentException('Set stores to an array of cache stack layers.');
        }

        $this->ensureStoresAreAcyclic($config);

        $stores = [];
        foreach ($layers as $name => $options) {
            if (is_array($options)) {
                $name = (string) $name;
            } else {
                $name = $options;
                $options = [];
            }

            $stores[] = new StackStoreProxy($this->store($name)->getStore(), $options['ttl'] ?? null);
        }

        return $this->repository(new StackStore($stores), $config);
    }

    /**
     * Reject circular built-in store definitions before resolving their layers.
     *
     * @param array<string, mixed> $config
     * @param list<string> $path
     */
    protected function ensureStoresAreAcyclic(array $config, array $path = []): void
    {
        foreach ($this->childStoreNames($config) as $name) {
            if (($cycleStart = array_search($name, $path, true)) !== false) {
                $cycle = [...array_slice($path, $cycleStart), $name];

                throw new InvalidArgumentException(
                    'Circular cache store definition detected: ' . implode(' -> ', $cycle) . '.'
                );
            }

            $child = $this->getStoreConfig($name) ?? throw new InvalidArgumentException("Cache store [{$name}] is not defined.");
            $this->ensureStoresAreAcyclic($child, [...$path, $name]);
        }
    }

    /** @internal */
    public function hasCustomCreator(string $driver): bool
    {
        return isset($this->customCreators[$driver]);
    }

    /**
     * Get the names of the stores backing a built-in stack.
     *
     * @internal
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function childStoreNames(array $config): array
    {
        if (($config['driver'] ?? null) !== 'stack' || $this->hasCustomCreator('stack') || ! is_array($config['stores'] ?? null)) {
            return [];
        }

        $names = [];

        foreach ($config['stores'] as $name => $options) {
            $name = is_array($options) ? (string) $name : $options;
            $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;
            $name ??= $this->defaultStoreName();

            if (! is_string($name) || $name === '') {
                throw new InvalidArgumentException('A cache stack requires non-empty store names.');
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function indexedRedisStoreNames(): array
    {
        if ($this->hasCustomCreator('redis')) {
            return [];
        }

        $names = [];
        foreach ($this->app->make('config')->array('cache.stores') as $name => $config) {
            if (is_array($config) && ($config['driver'] ?? null) === 'redis' && ($config['tags'] ?? false) === true) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * Resolve the matching layers without opening unrelated stores in the stack.
     *
     * @internal
     * @param 'database'|'redis' $driver
     * @return array<array-key, Store>
     */
    public function pruningStores(string $name, string $driver): array
    {
        $config = $this->getStoreConfig($name) ?? throw new InvalidArgumentException("Cache store [{$name}] is not defined.");
        $configured = $config['driver'];
        if ($this->hasCustomCreator($configured) || $configured === $driver) {
            return [$name => $this->store($name)->getStore()];
        }

        if ($configured !== 'stack' || $this->hasCustomCreator($driver)) {
            return [];
        }

        $this->ensureStoresAreAcyclic($config, [$name]);
        $stores = [];
        foreach ($this->getStoreNamesForDriver($driver, $name) as $child) {
            $stores[$child] = $this->store($child)->getStore();
        }

        return $stores;
    }

    /**
     * @internal
     * @param 'database'|'stale_tags' $task
     * @return list<string>
     */
    public function pruningStoreNames(string $task): array
    {
        $key = "cache.pruning.{$task}.stores";
        $stores = $this->app->make('config')->nullableArray($key);
        if ($stores !== null) {
            if (! array_is_list($stores) || ! array_all($stores, static fn (mixed $name): bool => is_string($name) && trim($name) !== '')) {
                throw new InvalidArgumentException("Set [{$key}] to a list of non-empty store names or null for automatic selection.");
            }

            return array_values(array_unique($stores));
        }

        if ($task === 'stale_tags') {
            return $this->indexedRedisStoreNames();
        }

        if ($this->hasCustomCreator('database')) {
            return [];
        }

        $stores = $this->getStoreNamesForDriver('database');
        $coordination = $this->app->make('config')->string('cache.coordination_store');
        if ($coordination !== '' && ! in_array($coordination, $stores, true)
            && ($this->getStoreConfig($coordination)['driver'] ?? null) === 'database') {
            $stores[] = $coordination;
        }

        return $stores;
    }

    /**
     * Find stores of the given exact driver backing a named cache store without opening connections.
     *
     * @internal
     * @return list<string>
     */
    public function getStoreNamesForDriver(string $driver, ?string $store = null): array
    {
        $pending = [$store ?? $this->defaultStoreName()];
        $visited = [];
        $stores = [];

        while ($pending !== []) {
            $name = array_pop($pending);

            if (isset($visited[$name])) {
                continue;
            }

            $visited[$name] = true;
            $config = $this->getStoreConfig($name) ?? [];

            if (($config['driver'] ?? null) === $driver) {
                $stores[] = $name;
            } else {
                array_push($pending, ...array_reverse($this->childStoreNames($config)));
            }
        }

        return $stores;
    }

    /**
     * Create a new cache repository with the given implementation.
     *
     * @param array<string, mixed> $config
     */
    public function repository(Store $store, array $config = []): Repository
    {
        return tap(new Repository($store, Arr::only($config, ['store'])), function ($repository) use ($config) {
            if ($config['events'] ?? true) {
                $this->setEventDispatcher($repository);
            }
        });
    }

    /**
     * Set the event dispatcher on the given repository instance.
     */
    protected function setEventDispatcher(Repository $repository): void
    {
        if (! $this->app->bound(DispatcherContract::class)) {
            return;
        }

        $repository->setEventDispatcher(
            $this->app->make(DispatcherContract::class)
        );
    }

    /**
     * Re-set the event dispatcher on resolved event-emitting cache repositories.
     *
     * Replaces the dispatcher on cached concrete repositories that already emit
     * events, preserving disabled stores and custom repository implementations.
     * Per-request use races across coroutines. Reached by Event::fake() /
     * Event::fakeFor() to install and restore fake dispatchers.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function refreshEventDispatcher(): void
    {
        foreach ($this->stores as $repository) {
            // The current dispatcher records whether this repository emits events.
            if ($repository instanceof Repository && $repository->getEventDispatcher() !== null) {
                $this->setEventDispatcher($repository);
            }
        }
    }

    /**
     * Get the cache prefix.
     *
     * @param array<string, mixed> $config
     */
    protected function getPrefix(array $config): string
    {
        return $config['prefix'] ?? $this->app->make('config')->string('cache.prefix');
    }

    /**
     * Get the cache connection configuration.
     *
     * @internal
     * @return null|array<string, mixed>
     */
    public function getStoreConfig(string $name): ?array
    {
        if ($name === '') {
            throw new InvalidArgumentException('Cache store names cannot be empty. Omit the name to use the default store.');
        }

        $store = $this->app->make('config')->array('cache.stores', [])[$name] ?? null;

        if ($store !== null && ! is_array($store)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [cache.stores.%s] must be an array or null, %s given.', $name, gettype($store))
            );
        }

        return $store;
    }

    private function defaultStoreName(): string
    {
        $name = $this->app->make('config')->string('cache.default');
        if ($name === '') {
            throw new InvalidArgumentException('cache.default cannot be empty. Set it to a configured cache store name.');
        }

        return $name;
    }

    /**
     * Register a custom driver creator Closure.
     *
     * Anonymous closures run in this manager's class scope; non-static closures
     * also receive the manager as $this.
     *
     * The callback persists in the singleton's customCreators array for the
     * worker lifetime and applies to every subsequent store resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $callback): static
    {
        try {
            $callback = $this->bindCallbackToSelf($callback)
                ?? throw new RuntimeException('Unable to bind custom driver callback');
        } catch (ReflectionException $e) {
            throw new RuntimeException('Unable to bind custom driver callback', previous: $e);
        }

        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's container reference; per-request use races
     * across coroutines and breaks every concurrent request resolving stores
     * through this manager.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Container $app): static
    {
        $this->app = $app;

        return $this;
    }

    /**
     * Register classes that cache stores may unserialize.
     *
     * The resolver is evaluated after the providers boot. Earlier cache reads
     * evaluate the current contributions without memoizing them.
     *
     * @param Closure(): array<array-key, class-string> $resolver
     * @return $this
     *
     * @throws LogicException
     */
    #[BootOnly(whenShared: true)]
    public function allowSerializableClassesUsing(Closure $resolver): static
    {
        $this->serializableClassPolicy->allowUsing($resolver);

        return $this;
    }

    /**
     * Finalize the worker-lifetime serializable class policy.
     *
     * The policy is frozen for the worker lifetime; later contributions throw
     * and every subsequent unserialize uses the frozen list.
     *
     * @internal
     */
    #[BootOnly(whenShared: true)]
    public function finalizeSerializableClasses(): void
    {
        $this->serializableClassPolicy->finalize();
    }

    /**
     * Register a callback to be invoked when an unserializable class is encountered.
     *
     * The callback persists for the worker lifetime and affects every
     * subsequent cache read.
     */
    #[BootOrTestsOnly]
    public function handleUnserializableClassUsing(?callable $callback): void
    {
        Repository::handleUnserializableClassUsing($callback);
    }

    /**
     * Dynamically call the default driver instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->store()->{$method}(...$parameters);
    }
}
