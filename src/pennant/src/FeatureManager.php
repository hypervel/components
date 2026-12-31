<?php

declare(strict_types=1);

namespace Hypervel\Pennant;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Pennant\Contracts\Driver;
use Hypervel\Pennant\Contracts\FeatureScopeSerializeable;
use Hypervel\Pennant\Drivers\ArrayDriver;
use Hypervel\Pennant\Drivers\DatabaseDriver;
use Hypervel\Pennant\Drivers\Decorator;
use Hypervel\Pennant\Drivers\StoredValueCache;
use Hypervel\Pennant\Exceptions\FeaturePartitionNotResolved;
use Hypervel\Pennant\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\RebindsCallbacksToSelf;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;
use ReflectionException;
use RuntimeException;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function is_array;
use function is_bool;
use function is_int;
use function is_null;
use function is_numeric;
use function is_string;
use function method_exists;
use function preg_match;
use function strtolower;
use function ucfirst;

/**
 * @mixin Decorator
 */
class FeatureManager
{
    use RebindsCallbacksToSelf;

    /**
     * The container instance.
     */
    protected Container $container;

    /**
     * The array of resolved Pennant stores.
     *
     * @var array<string, Decorator>
     */
    protected array $stores = [];

    /**
     * The registered custom driver creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The default scope resolver.
     *
     * @var null|(Closure(string): mixed)
     */
    protected ?Closure $defaultScopeResolver = null;

    /**
     * Indicates if the Eloquent "morph map" should be used when serializing.
     */
    protected bool $useMorphMap = false;

    /**
     * The column that partitions stored feature values.
     *
     * @var null|non-empty-string
     */
    protected ?string $partitionColumn = null;

    /**
     * The resolver of the current partition value.
     *
     * @var null|(Closure(string): (null|int|string))
     */
    protected ?Closure $partitionResolver = null;

    /**
     * The callback that guards database writes.
     *
     * @var null|(Closure(string, ?FeaturePartition): void)
     */
    protected ?Closure $writeGuard = null;

    /**
     * The internal tenancy integration adapter.
     */
    protected ?TenancyIntegration $tenancy = null;

    /**
     * Create a new Pennant manager instance.
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * Get a Pennant store instance.
     *
     * @throws InvalidArgumentException
     */
    public function store(?string $store = null): Decorator
    {
        return $this->driver($store);
    }

    /**
     * Get a Pennant store instance by name.
     *
     * @throws InvalidArgumentException
     */
    public function driver(?string $name = null): Decorator
    {
        $name = $name ?: $this->getDefaultDriver();

        return $this->stores[$name] = $this->get($name);
    }

    /**
     * Attempt to get the store from the local cache.
     */
    protected function get(string $name): Decorator
    {
        return $this->stores[$name] ?? $this->resolve($name);
    }

    /**
     * Resolve the given store.
     *
     * @throws InvalidArgumentException
     */
    protected function resolve(string $name): Decorator
    {
        if ($this->stores === []
            && $this->tenancy === null
            && $this->partitionResolver === null
            && $this->container instanceof Application
            && $this->container->bound(TenancyManager::class)
            && $this->container->getProviders(PennantServiceProvider::class) !== []) {
            $this->container->make(TenancyIntegration::class)->register($this);
        }

        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Pennant store [{$name}] is not defined.");
        }

        if (isset($this->customCreators[$config['driver']])) {
            $this->tenancy?->ensureExplicitCustomStorePartitioning($name, $config);

            $driver = $this->callCustomCreator($config);
        } else {
            $driverMethod = 'create' . ucfirst($config['driver']) . 'Driver';

            if (method_exists($this, $driverMethod)) {
                $driver = $this->{$driverMethod}($config, $name);
            } else {
                throw new InvalidArgumentException("Driver [{$config['driver']}] is not supported.");
            }
        }

        return new Decorator(
            $name,
            $driver,
            $this->defaultScopeResolver($name),
            $this->partitionResolver($name, $config),
            $this->container,
        );
    }

    /**
     * Call a custom driver creator.
     *
     * @param array<string, mixed> $config
     */
    protected function callCustomCreator(array $config): Driver
    {
        return $this->customCreators[$config['driver']]($this->container, $config);
    }

    /**
     * Create an instance of the array driver.
     *
     * @param array<string, mixed> $config
     */
    public function createArrayDriver(array $config, string $name): ArrayDriver
    {
        return new ArrayDriver($name, $this->partitionResolver($name, $config), []);
    }

    /**
     * Create an instance of the database driver.
     *
     * @param array<string, mixed> $config
     */
    public function createDatabaseDriver(array $config, string $name): DatabaseDriver
    {
        $partitionResolver = $this->partitionResolver($name, $config);
        $table = $this->databaseTable($config);
        $connection = $this->databaseConnection($config);
        $this->tenancy?->validateDatabaseStore($name, $connection, $table, $partitionResolver !== null);
        $tenantGuard = $partitionResolver !== null ? $this->tenancy : null;
        $writeGuard = $this->writeGuard;

        $composedGuard = ($tenantGuard !== null || $writeGuard !== null)
            ? static function (?FeaturePartition $partition) use ($tenantGuard, $writeGuard, $name, $table): void {
                $tenantGuard?->ensureWriteAllowed($table, $partition);
                $writeGuard?->__invoke($name, $partition);
            }
        : null;

        return new DatabaseDriver(
            $this->container->make('db'),
            $connection,
            $table,
            $partitionResolver,
            $this->storedValueCache($config, $name),
            [],
            $composedGuard,
            tenancy: $this->tenancy,
        );
    }

    /**
     * Create the shared cache of a database store's stored values.
     *
     * Writes through any database store must invalidate the values cached by every other store
     * reading the same rows, so each cache configured on an overlapping store is a target. A
     * null connection overlaps every connection because the runtime default can select any,
     * except tenant-partitioned stores, which stay on the tenant connection and exclude
     * unpartitioned global profiles.
     *
     * @param array<string, mixed> $config
     */
    protected function storedValueCache(array $config, string $name): ?StoredValueCache
    {
        $table = $this->databaseTable($config);
        $connection = $this->databaseConnection($config);
        $isPartitionedTenantStore = $this->tenancy !== null && $this->isPartitionedStore($name, $config);
        $own = isset($config['cache']) ? $this->cacheProfile($name, $config['cache']) : null;
        $profiles = [];

        if ($own !== null) {
            $profiles["{$own[0]}:{$own[1]}"] = $own;
        }

        foreach ($this->configuredDatabaseStores() as $storeName => $store) {
            if ($store['cache'] === null || ! $this->sharesRows($store, $table, $connection, $isPartitionedTenantStore)) {
                continue;
            }

            $profile = $this->cacheProfile((string) $storeName, $store['cache']);

            $profiles["{$profile[0]}:{$profile[1]}"] = $profile;
        }

        if ($profiles === []) {
            return null;
        }

        $cache = $this->container->make('cache');

        $targets = array_map(fn (array $profile) => [$cache->store($profile[0]), $profile[1]], array_values($profiles));

        return $own === null
            ? new StoredValueCache($table, $targets)
            : new StoredValueCache($table, $targets, $cache->store($own[0]), $own[1]);
    }

    /**
     * @param array{table: string, connection: ?string, partitioned: bool, ...} $store
     */
    private function sharesRows(array $store, string $table, ?string $connection, bool $tenantPartitioned): bool
    {
        return $store['table'] === $table
            && ($this->tenancy !== null && $store['partitioned']) === $tenantPartitioned
            && ($connection === null || $store['connection'] === null
                || ConnectionName::withoutWriteType($connection) === ConnectionName::withoutWriteType($store['connection']));
    }

    /**
     * @internal
     * @return list<string> cache stores used by the default store or tenant invalidation
     */
    public function activeCacheStores(): array
    {
        $defaultName = $this->getDefaultDriver();
        if ($this->tenancy === null) {
            $driver = $this->getConfig($defaultName)['driver'] ?? null;
            if (! is_string($driver) || ! $this->isBuiltInDriver($driver, 'database')) {
                return [];
            }
        }

        $stores = $this->configuredDatabaseStores();
        $default = $stores[$defaultName] ?? null;
        $targets = [];

        foreach ($stores as $name => $store) {
            if ($store['cache'] === null) {
                continue;
            }

            // Tenant imports and purges rotate every partitioned profile, even on other tables.
            $tenantTarget = $this->tenancy !== null && $store['partitioned'];
            $defaultTarget = $default !== null && $this->sharesRows(
                $store,
                $default['table'],
                $default['connection'],
                $this->tenancy !== null && $default['partitioned'],
            );

            if ($tenantTarget || $defaultTarget) {
                $targets[] = $this->resolveCacheProfile((string) $name, $store['cache'])[0];
            }
        }

        return $targets;
    }

    /**
     * Get all configured Pennant store records through the manager's own getConfig() hook.
     *
     * @internal
     *
     * @return array<int|string, array<string, mixed>>
     */
    public function configuredStoreConfigs(): array
    {
        $configs = [];

        foreach (array_keys($this->container->make('config')->array('pennant.stores', [])) as $storeName) {
            $storeName = (string) $storeName;
            $storeConfig = $this->getConfig($storeName);

            if ($storeConfig !== null) {
                $configs[$storeName] = $storeConfig;
            }
        }

        return $configs;
    }

    /**
     * Describe all configured built-in database stores through the manager's own hooks.
     *
     * @internal
     *
     * @return array<int|string, array{table: string, connection: ?string, partitioned: bool, cache: ?array<string, mixed>}>
     */
    public function configuredDatabaseStores(): array
    {
        $stores = [];

        foreach ($this->configuredStoreConfigs() as $storeName => $storeConfig) {
            $storeName = (string) $storeName;
            $driver = $storeConfig['driver'] ?? null;

            if (! is_string($driver) || ! $this->isBuiltInDriver($driver, 'database')) {
                continue;
            }

            $stores[$storeName] = [
                'table' => $this->databaseTable($storeConfig),
                'connection' => $this->databaseConnection($storeConfig),
                'partitioned' => $this->isPartitionedStore($storeName, $storeConfig),
                'cache' => isset($storeConfig['cache']) && is_array($storeConfig['cache'])
                    ? $storeConfig['cache']
                    : null,
            ];
        }

        return $stores;
    }

    /**
     * Resolve and validate a database store's cache store name and TTL through the manager's cacheProfile() hook.
     *
     * @internal
     *
     * @param array<string, mixed> $cache
     * @return array{string, int}
     */
    public function resolveCacheProfile(string $name, array $cache): array
    {
        return $this->cacheProfile($name, $cache);
    }

    /**
     * Get the cache store name and TTL of a database store's shared cache.
     *
     * @param array<string, mixed> $cache
     * @return array{string, int}
     *
     * @throws InvalidArgumentException for an invalid store name or TTL
     */
    protected function cacheProfile(string $name, array $cache): array
    {
        $store = $cache['store'] ?? null;
        if (! is_string($store) || $store === '') {
            throw new InvalidArgumentException("The cache of Pennant store [{$name}] requires a non-empty string [store].");
        }

        $ttl = $cache['ttl'] ?? StoredValueCache::DEFAULT_TTL;

        // The cache treats a non-positive TTL as a delete, and values must not be cached forever.
        if (! is_int($ttl) || $ttl < 1) {
            throw new InvalidArgumentException("The cache TTL of Pennant store [{$name}] must be a positive integer.");
        }

        return [$store, $ttl];
    }

    /**
     * Get a database store's connection name, or null for the default connection.
     *
     * @param array<string, mixed> $config
     */
    protected function databaseConnection(array $config): ?string
    {
        $connection = $config['connection'] ?? null;

        return $connection === '' ? null : $connection;
    }

    /**
     * Get a database store's table.
     *
     * @param array<string, mixed> $config
     */
    protected function databaseTable(array $config): string
    {
        return $config['table'] ?? 'features';
    }

    /**
     * Determine whether a store is partitioned, requiring a boolean when explicitly set.
     *
     * @param array<string, mixed> $config
     */
    protected function isPartitionedStore(string $name, array $config): bool
    {
        if (! array_key_exists('partitioned', $config)) {
            return true;
        }

        if (! is_bool($config['partitioned'])) {
            throw new InvalidArgumentException("The partitioned option of Pennant store [{$name}] must be a boolean.");
        }

        return $config['partitioned'];
    }

    /**
     * Serialize the given scope for storage.
     *
     * @throws RuntimeException when the scope can't be serialized
     */
    public function serializeScope(mixed $scope): string
    {
        return match (true) {
            $scope instanceof FeatureScopeSerializeable => $scope->featureScopeSerialize(),
            $scope === null => '__hypervel_null',
            is_string($scope) => $scope,
            is_numeric($scope) => (string) $scope,
            // Every unsaved model would otherwise share one stored value.
            $scope instanceof Model && $scope->getKey() === null => throw new RuntimeException('Unable to serialize a model without a key as the feature scope. Save the model or pass a scope that identifies it.'),
            $scope instanceof Model && $this->useMorphMap => $scope->getMorphClass() . '|' . $scope->getKey(),
            $scope instanceof Model && ! $this->useMorphMap => $scope::class . '|' . $scope->getKey(),
            default => throw new RuntimeException('Unable to serialize the feature scope to a string. You should implement the FeatureScopeSerializeable contract.')
        };
    }

    /**
     * Specify that the Eloquent morph map should be used when serializing.
     *
     * On the shared manager, the setting persists for the worker lifetime and
     * changes how every subsequent request serializes model scopes.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useMorphMap(bool $value = true): static
    {
        $this->useMorphMap = $value;

        return $this;
    }

    /**
     * Flush the driver caches.
     *
     * Only the current coroutine's values are flushed.
     */
    public function flushCache(): void
    {
        foreach ($this->stores as $driver) {
            $driver->flushCache();
        }
    }

    /**
     * The default scope resolver.
     *
     * @return Closure(): mixed
     */
    protected function defaultScopeResolver(string $driver): Closure
    {
        return function () use ($driver) {
            if ($this->defaultScopeResolver !== null) {
                return ($this->defaultScopeResolver)($driver);
            }

            return $this->container->make('auth')->guard()->user();
        };
    }

    /**
     * Set the default scope resolver.
     *
     * On the shared manager, the resolver persists for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param callable(string): mixed $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveScopeUsing(callable $resolver): void
    {
        $this->defaultScopeResolver = $resolver(...);
    }

    /**
     * Partition stored feature values by the given column.
     *
     * The resolver receives the store name and returns the current partition value. Stores
     * configured with "partitioned" set to false are not partitioned.
     *
     * Register before any store is resolved. On the shared manager, the resolver persists
     * for the worker lifetime and applies to every subsequent request.
     *
     * @param Closure(string): (null|int|string) $resolver
     *
     * @throws InvalidArgumentException when the column is not a simple SQL identifier
     * @throws RuntimeException when a store has already been resolved or partitioning is already configured
     */
    #[BootOnly(whenShared: true)]
    public function resolvePartitionUsing(string $column, Closure $resolver): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) !== 1) {
            throw new InvalidArgumentException("Pennant partition column [{$column}] must be a simple SQL identifier.");
        }

        // A store resolved earlier would keep reading and writing across every partition.
        if ($this->stores !== []) {
            throw new RuntimeException('Register the Pennant partition resolver before resolving any Pennant store.');
        }

        if ($this->partitionResolver !== null) {
            throw new RuntimeException('The Pennant partition resolver has already been registered.');
        }

        $this->partitionColumn = $column;
        $this->partitionResolver = $resolver;
    }

    /**
     * Guard database writes, including the first resolution of a stored value.
     *
     * Register once, before any store is resolved. On the shared manager, the callback
     * persists on database stores for the worker lifetime and affects every subsequent write.
     *
     * @param Closure(string, ?FeaturePartition): void $guard
     *
     * @throws RuntimeException when a store has already been resolved or a guard is already registered
     */
    #[BootOnly(whenShared: true)]
    public function guardWritesUsing(Closure $guard): void
    {
        if ($this->stores !== []) {
            throw new RuntimeException('Register the Pennant write guard before resolving any Pennant store.');
        }

        if ($this->writeGuard !== null) {
            throw new RuntimeException('The Pennant write guard has already been registered.');
        }

        $this->writeGuard = $guard;
    }

    /**
     * Set the internal tenancy integration adapter.
     *
     * On the shared manager, the adapter persists for the worker lifetime and
     * enforces tenant write guards, layout, and connection checks.
     *
     * @internal
     */
    #[BootOnly(whenShared: true)]
    public function useTenancyIntegration(?TenancyIntegration $tenancy): void
    {
        $this->tenancy = $tenancy;
    }

    /**
     * Determine whether the given tenancy integration adapter is already attached.
     *
     * @internal
     */
    public function hasTenancyIntegration(TenancyIntegration $tenancy): bool
    {
        return $this->tenancy === $tenancy;
    }

    /**
     * Determine whether a configured driver name dispatches to the given built-in driver.
     *
     * Custom creators match by exact driver name first, while built-in methods dispatch case-insensitively.
     *
     * @internal
     */
    public function isBuiltInDriver(string $driver, string $builtIn): bool
    {
        return ! isset($this->customCreators[$driver]) && strtolower($driver) === $builtIn;
    }

    /**
     * The resolver of a store's current partition.
     *
     * @param array<string, mixed> $config
     * @return null|(Closure(): FeaturePartition)
     */
    protected function partitionResolver(string $name, array $config): ?Closure
    {
        $partitioned = $this->isPartitionedStore($name, $config);

        if ($this->partitionResolver === null || ! $partitioned) {
            return null;
        }

        /** @var non-empty-string $column The column is set together with its resolver. */
        $column = $this->partitionColumn;
        $resolver = $this->partitionResolver;

        return static function () use ($name, $column, $resolver): FeaturePartition {
            $value = $resolver($name);

            if ($value === null || $value === '') {
                throw FeaturePartitionNotResolved::forStore($name, $column);
            }

            return new FeaturePartition($column, $value);
        };
    }

    /**
     * Get the Pennant store configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        return $this->container->make('config')->nullableArray("pennant.stores.{$name}", null);
    }

    /**
     * Get the default store name.
     */
    public function getDefaultDriver(): string
    {
        return $this->container->make('config')->string('pennant.default');
    }

    /**
     * Set the default store name.
     *
     * The default store is process-global config shared by every request in the worker.
     */
    #[BootOnly]
    public function setDefaultDriver(string $name): void
    {
        $this->container->make('config')->set('pennant.default', $name);
    }

    /**
     * Unset the given store instances.
     *
     * The shared manager's stores serve every request in the worker, and the
     * current coroutine's values for a forgotten store are flushed.
     *
     * @param null|array<string>|string $name
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetDriver(array|string|null $name = null): static
    {
        $name ??= $this->getDefaultDriver();

        foreach ((array) $name as $storeName) {
            if (isset($this->stores[$storeName])) {
                $this->stores[$storeName]->flushCache();

                unset($this->stores[$storeName]);
            }
        }

        return $this;
    }

    /**
     * Forget all of the resolved store instances.
     *
     * The shared manager's stores serve every request in the worker, and the
     * current coroutine's values for the forgotten stores are flushed.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetDrivers(): static
    {
        foreach ($this->stores as $store) {
            $store->flushCache();
        }

        $this->stores = [];

        return $this;
    }

    /**
     * Register a custom driver creator Closure.
     *
     * On the shared manager, the creator persists for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $callback): static
    {
        try {
            $callback = $this->bindCallbackToSelf($callback)
                ?? throw new RuntimeException('Unable to bind custom driver callback');
        } catch (ReflectionException $exception) {
            throw new RuntimeException('Unable to bind custom driver callback', previous: $exception);
        }

        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Set the container instance used by the manager.
     *
     * On the shared manager, the container persists on it and its stores for
     * the worker lifetime.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        foreach ($this->stores as $store) {
            $store->setContainer($container);
        }

        return $this;
    }

    /**
     * Dynamically call the default store instance.
     *
     * @param array<mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->store()->{$method}(...$parameters);
    }
}
