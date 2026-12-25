<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Factory as FactoryContract;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Session\Session;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\RebindsCallbacksToSelf;
use Hypervel\Support\Str;
use InvalidArgumentException;
use LogicException;
use Mockery;
use Mockery\LegacyMockInterface;
use ReflectionException;
use RuntimeException;
use UnitEnum;

use function array_pop;
use function array_push;
use function array_reverse;
use function array_search;
use function array_slice;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function method_exists;
use function strtolower;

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

        $name ??= $this->getDefaultDriver();

        return $this->stores[$name] ??= $this->resolve($name);
    }

    /**
     * Get a cache driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): CacheRepository
    {
        return $this->store($driver);
    }

    /**
     * Get a memoized cache driver instance.
     *
     * The memoized repository is isolated to the current coroutine and resets
     * when the coroutine ends.
     */
    public function memo(UnitEnum|string|null $driver = null): CacheRepository
    {
        if ($driver instanceof UnitEnum) {
            $driver = (string) enum_value($driver);
        }

        $driver = $driver ?? $this->getDefaultDriver();

        // Laravel uses a scoped container binding here. Hypervel stores this
        // directly in coroutine context because coroutine teardown is the
        // request reset boundary.
        $key = $this->memoizedContextKey($driver);

        return CoroutineContext::get($key) ?? CoroutineContext::set($key, $this->createMemoizedRepository($driver));
    }

    /**
     * Get this manager's coroutine context key for the given memoized driver.
     */
    protected function memoizedContextKey(string $driver): string
    {
        return ($this->memoizedContextKeyPrefix ??= self::MEMOIZED_CONTEXT_KEY_PREFIX . ++self::$memoizedContextKeySequence . '.') . $driver;
    }

    /**
     * Create a memoized repository for the given driver.
     */
    protected function createMemoizedRepository(string $driver): CacheRepository
    {
        $isSpy = $this->app->bound('cache')
            && $this->app->make('cache') instanceof LegacyMockInterface;

        /** @var Repository $store */
        $store = $this->store($driver);

        $repository = $this->repository(
            new MemoizedStore($driver, $store),
            ['store' => $store->getName(), 'events' => false]
        );

        // @phpstan-ignore return.type (the spy extends the repository)
        return $isSpy ? Mockery::spy($repository) : $repository;
    }

    /**
     * Resolve the given store.
     *
     * @throws InvalidArgumentException
     */
    public function resolve(string $name): CacheRepository
    {
        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Cache store [{$name}] is not defined.");
        }

        $config = Arr::add($config, 'store', $name);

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
        $config = Arr::add($config, 'store', $config['name'] ?? 'ondemand');

        if (isset($this->customCreators[$config['driver']])) {
            return $this->callCustomCreator($config);
        }

        $driverMethod = 'create' . Str::studly($config['driver']) . 'Driver';

        if (method_exists($this, $driverMethod)) {
            return $this->{$driverMethod}($config);
        }

        throw new InvalidArgumentException("Driver [{$config['driver']}] is not supported.");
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

    // REMOVED: createApcDriver(); Swoole tables provide local shared-memory caching.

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
        $connectionResolver = $this->app->make('db');

        $store = new DatabaseStore(
            $connectionResolver,
            $config['connection'] ?? null,
            $config['table'],
            $this->getPrefix($config),
            $config['lock_table'] ?? DatabaseStore::DEFAULT_LOCK_TABLE,
            $config['lock_lottery'] ?? [2, 100],
            $config['lock_timeout'] ?? 86400,
            serializableClassPolicy: $this->serializableClassPolicy,
        );

        if ($lockConnection = $config['lock_connection'] ?? null) {
            $store->setLockConnection($lockConnection);
        }

        return $this->repository($store, $config);
    }

    // REMOVED: createDynamodbDriver(); DynamoDB cache storage is unsupported.

    /**
     * Create an instance of the failover cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createFailoverDriver(array $config): Repository
    {
        $this->ensureStoresAreAcyclic($config);

        return $this->repository(new FailoverStore(
            $this,
            $this->app->make(DispatcherContract::class),
            $config['stores'],
            $config['store'],
        ), ['events' => false, ...$config]);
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
     * Create an instance of the storage cache driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createStorageDriver(array $config): Repository
    {
        return $this->repository(new StorageStore(
            $this->app->make('filesystem')->disk($config['disk'] ?? null),
            $config['path'] ?? '',
            $this->getPrefix($config),
            serializableClassPolicy: $this->serializableClassPolicy,
        ), $config);
    }

    // REMOVED: createMemcachedDriver(); Memcached cache storage is unsupported.

    /**
     * Create an instance of the Null cache driver.
     */
    protected function createNullDriver(): Repository
    {
        return $this->repository(new NullStore, []);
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
        );
        $store->setTagMode($config['tag_mode'] ?? TagMode::All);

        return $this->repository(
            $store->setLockConnection($config['lock_connection'] ?? $connection),
            $config
        );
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
        $policy = $this->serializableClassPolicy;

        // Console commands may inspect the store without ever using the table.
        // Keep initialization free of yielding I/O so another coroutine cannot enter it.
        $store = lazy(SwooleStore::class, static fn (): array => [
            $tables->get($table),
            $config['memory_limit_buffer'] ?? 0.05,
            $config['eviction_policy'] ?? SwooleStore::EVICTION_POLICY_LRU,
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
        $this->ensureStoresAreAcyclic($config);

        $stores = collect($config['stores'])->map(function ($config, $name) {
            if (! is_array($config)) {
                $name = $config;
                $config = [];
            }

            $store = $this->store($name)->getStore();

            return new StackStoreProxy($store, $config['ttl'] ?? null);
        })->all();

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

            if (($child = $this->getConfig($name)) !== null) {
                $this->ensureStoresAreAcyclic($child, [...$path, $name]);
            }
        }
    }

    /**
     * Resolve the normalized built-in driver name when no exact custom creator shadows it.
     */
    protected function builtInDriverName(mixed $driver): ?string
    {
        if (! is_string($driver) || isset($this->customCreators[$driver])) {
            return null;
        }

        $normalized = strtolower(Str::studly($driver));

        return method_exists($this, 'create' . $normalized . 'Driver') ? $normalized : null;
    }

    /**
     * Get the names of the stores backing a built-in stack or failover store.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    protected function childStoreNames(array $config): array
    {
        $driver = $this->builtInDriverName($config['driver'] ?? null);

        if (! in_array($driver, ['stack', 'failover'], true)
            || ! is_array($config['stores'] ?? null)) {
            return [];
        }

        $names = [];

        foreach ($config['stores'] as $name => $options) {
            $name = $driver === 'stack' && is_array($options) ? $name : $options;
            $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;
            $name ??= $this->getDefaultDriver();

            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Find stores of the given built-in driver backing the default cache without opening connections.
     *
     * @internal
     * @return list<string>
     */
    public function getDefaultStoreNamesForDriver(string $driver): array
    {
        return $this->collectStoreNamesForDriver($driver, null, matchBuiltIn: true);
    }

    /**
     * Find stores of the given exact driver backing a named cache store without opening connections.
     *
     * @internal
     * @return list<string>
     */
    public function getStoreNamesForDriver(string $driver, ?string $store = null): array
    {
        return $this->collectStoreNamesForDriver($driver, $store, matchBuiltIn: false);
    }

    /**
     * Traverse a named or default cache store and collect stores matching a built-in or exact driver.
     *
     * @return list<string>
     */
    private function collectStoreNamesForDriver(string $driver, ?string $store, bool $matchBuiltIn): array
    {
        $target = $matchBuiltIn ? strtolower(Str::studly($driver)) : $driver;

        if ($matchBuiltIn && ! method_exists($this, 'create' . $target . 'Driver')) {
            return [];
        }

        $pending = [$store ?? $this->getDefaultDriver()];
        $visited = [];
        $stores = [];

        while ($pending !== []) {
            $name = array_pop($pending);

            if (isset($visited[$name])) {
                continue;
            }

            $visited[$name] = true;
            $config = $this->getConfig($name) ?? [];
            $configuredDriver = $config['driver'] ?? null;

            $matches = $matchBuiltIn
                ? $this->builtInDriverName($configuredDriver) === $target
                : $configuredDriver === $target;

            if ($matches) {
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

    // REMOVED: getSerializableClasses(); stores share a worker-lifetime
    // SerializableClassPolicy instead of copying its current class list.

    /**
     * Get the cache connection configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        if ($name !== 'null') {
            return $this->app->make('config')->nullableArray("cache.stores.{$name}", null);
        }

        return ['driver' => 'null'];
    }

    /**
     * Get the default cache driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->app->make('config')->string('cache.default');
    }

    /**
     * Set the default cache driver name.
     *
     * Mutates process-global config; per-request use races across coroutines.
     */
    #[BootOnly]
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $this->app->make('config')->set('cache.default', $name);
    }

    /**
     * Unset the given driver instances.
     *
     * Mutates the singleton's store cache; concurrent coroutines may already
     * hold a reference to the store and next resolution will rebuild with
     * fresh connections.
     *
     * @param null|array<int, int|string|UnitEnum>|string|UnitEnum $name
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetDriver(array|UnitEnum|string|null $name = null): static
    {
        $name ??= $this->getDefaultDriver();

        foreach (is_array($name) ? $name : [$name] as $cacheName) {
            // Numeric store names reach here as integers when taken from the
            // configured store keys.
            $cacheName = $cacheName instanceof UnitEnum ? (string) enum_value($cacheName) : (string) $cacheName;

            if (isset($this->stores[$cacheName])) {
                unset($this->stores[$cacheName]);
            }

            CoroutineContext::forget($this->memoizedContextKey($cacheName));
        }

        return $this;
    }

    /**
     * Disconnect the given driver and remove from local cache.
     *
     * Mutates the singleton's store cache; concurrent coroutines may already
     * hold a reference to the store and next resolution will rebuild with
     * fresh connections.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function purge(UnitEnum|string|null $name = null): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name ??= $this->getDefaultDriver();

        unset($this->stores[$name]);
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
