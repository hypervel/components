<?php

declare(strict_types=1);

namespace Hypervel\Pennant\Integrations\Tenancy;

use Hypervel\Cache\CacheManager;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Pennant\Drivers\StoredValueCache;
use Hypervel\Pennant\FeatureManager;
use Hypervel\Pennant\FeaturePartition;
use Hypervel\Pennant\PennantState;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\TenantConnectionCompatibility;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;
use RuntimeException;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function is_bool;
use function is_string;
use function str_contains;
use function str_ends_with;
use function stripos;
use function strtolower;

class TenancyIntegration implements TenantCacheInvalidator
{
    /**
     * Create the Pennant tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Attach tenancy partitioning and write guards to the Pennant manager.
     */
    #[BootOnly]
    public function register(FeatureManager $manager): void
    {
        if ($manager->hasTenancyIntegration($this)) {
            return;
        }

        try {
            $manager->resolvePartitionUsing(
                'tenant_id',
                fn (string $store): ?string => $this->tenancy->tenantKey(),
            );
        } catch (RuntimeException $exception) {
            throw MisconfigurationException::because(
                'Pennant partitioning must be registered by tenancy before any Pennant store is resolved. Remove competing Feature::resolvePartitionUsing() calls and register TenancyServiceProvider before code that resolves Pennant stores.',
                $exception,
            );
        }

        $manager->useTenancyIntegration($this);
    }

    /**
     * Register booted validation for the Pennant tenancy integration.
     */
    public function boot(): void
    {
        $this->app->booted(fn () => $this->initialize());
    }

    /**
     * Validate configured Pennant stores and register tenant/global table policies.
     */
    #[BootOnly]
    public function initialize(): void
    {
        $manager = $this->app->make(FeatureManager::class);
        $cache = $this->app->make(CacheManager::class);
        $tablePolicies = $this->app->make(TenantTablePolicyRegistrar::class);
        $tenantConnection = $this->tenantConnectionName();

        foreach ($manager->configuredStoreConfigs() as $storeName => $storeConfig) {
            $storeName = (string) $storeName;
            $driver = $storeConfig['driver'] ?? null;

            if (! is_string($driver)) {
                continue;
            }

            if (! $manager->isBuiltInDriver($driver, 'array') && ! $manager->isBuiltInDriver($driver, 'database')) {
                $this->ensureExplicitCustomStorePartitioning($storeName, $storeConfig);
            }
        }

        $configuredStores = $manager->configuredDatabaseStores();

        foreach ($configuredStores as $storeName => $store) {
            $storeName = (string) $storeName;

            if ($store['cache'] === null) {
                continue;
            }

            [$configuredCacheStore] = $manager->resolveCacheProfile($storeName, $store['cache']);
            $tenantCacheStores = $cache->getStoreNamesForDriver('tenant', $configuredCacheStore);

            if ($tenantCacheStores !== []) {
                $storeList = implode(', ', $tenantCacheStores);

                throw MisconfigurationException::because(
                    "Pennant store [{$storeName}] cache store [{$configuredCacheStore}] uses the [tenant] cache driver ({$storeList}). Pennant already scopes its shared value cache by partition and requires a shared cache store for cross-partition invalidation and tenant data operations.",
                );
            }
        }

        $layout = $this->analyzeTenantTableLayouts($configuredStores, $tablePolicies, $tenantConnection);

        foreach ($layout['partitioned'] as $table) {
            $tablePolicies->register(self::class, new TenantTablePolicy(
                table: $table,
                optional: true,
            ));
        }

        foreach ($layout['global'] as $table) {
            $tablePolicies->registerGlobal(self::class, $table);
        }
    }

    /**
     * Determine whether a Pennant migration targeting the given table and connection uses the tenant layout.
     *
     * @internal
     */
    public function usesTenantTableLayout(string $table, ?string $targetConnection = null): bool
    {
        $this->ensureValidTableName($table);

        $tenantConnection = $this->tenantConnectionName();
        $tenantMigrationConnection = Migrator::resolveMigrationConnectionName($tenantConnection);
        $effectiveTarget = ($targetConnection === null || $targetConnection === '')
            ? $tenantConnection
            : $targetConnection;
        $targetBase = ConnectionName::parse($effectiveTarget)->base;

        $targetLocality = $this->classifyConnection(
            $targetBase,
            $tenantConnection,
            $tenantMigrationConnection,
        );

        if ($targetLocality === false) {
            return false;
        }

        if ($targetLocality === null) {
            throw MisconfigurationException::because(
                "Pennant migration target connection [{$effectiveTarget}] matches the tenant database endpoint without matching [{$tenantConnection}] or its configured migrations_connection [{$tenantMigrationConnection}]. Configure database.connections.{$tenantConnection}.migrations_connection or target an external database connection.",
            );
        }

        $tablePolicies = $this->app->make(TenantTablePolicyRegistrar::class);
        $layout = $this->analyzeTenantTableLayouts(
            $this->app->make(FeatureManager::class)->configuredDatabaseStores(),
            $tablePolicies,
            $tenantConnection,
        );
        $foldTableCase = $layout['foldTableCase'];
        $targetKey = $this->tableIdentityKey($table, $foldTableCase);

        $configuredSpelling = $layout['partitioned'][$targetKey]
            ?? $layout['global'][$targetKey]
            ?? $layout['ambiguousGlobal'][$targetKey]
            ?? ($foldTableCase ? $this->conflictingCaseGlobalDeclaration($table, $tablePolicies) : null);

        if ($configuredSpelling !== null && $configuredSpelling !== $table) {
            throw MisconfigurationException::because(
                "Pennant table [{$configuredSpelling}] conflicts with migration table [{$table}] differing only by case. Use one consistent spelling or a separate table for global feature flags.",
            );
        }

        if (isset($layout['partitioned'][$targetKey])) {
            return true;
        }

        if (isset($layout['global'][$targetKey])) {
            return false;
        }

        $declaredGlobal = $tablePolicies->declaresGlobal($table);

        if (isset($layout['ambiguousGlobal'][$targetKey])) {
            if (! $declaredGlobal) {
                throw MisconfigurationException::because(
                    "Unpartitioned Pennant store targeting [{$table}] matches the tenant database endpoint without matching [{$tenantConnection}]. Configure the store on [{$tenantConnection}], declare [{$table}] in tenancy.schema.global_tables, or use a separate database connection.",
                );
            }

            return false;
        }

        return ! $declaredGlobal;
    }

    /**
     * Statically determine whether a Pennant migration targeting the given table and connection uses the tenant layout.
     *
     * Returns null when the configured layout is invalid or ambiguous.
     *
     * @internal
     */
    public function resolveStaticTableLayout(string $table, ?string $targetConnection = null): ?bool
    {
        try {
            return $this->usesTenantTableLayout($table, $targetConnection);
        } catch (InvalidArgumentException|MisconfigurationException) {
            return null;
        }
    }

    /**
     * Validate a database store's configured connection and table layout when its driver is constructed.
     *
     * @internal
     */
    public function validateDatabaseStore(
        string $storeName,
        ?string $connection,
        string $table,
        bool $partitioned,
    ): void {
        $configuredStores = $this->app->make(FeatureManager::class)->configuredDatabaseStores();
        $configuredStores[$storeName] = [
            'table' => $table,
            'connection' => $connection,
            'partitioned' => $partitioned,
            'cache' => $configuredStores[$storeName]['cache'] ?? null,
        ];

        $this->analyzeTenantTableLayouts(
            $configuredStores,
            $this->app->make(TenantTablePolicyRegistrar::class),
            $this->tenantConnectionName(),
        );
    }

    /**
     * Ensure a partitioned database store's active connection targets the tenant connection.
     *
     * @internal
     */
    public function ensureTenantConnection(string $connection): void
    {
        $tenantConnection = $this->tenantConnectionName();

        if ($connection === $tenantConnection || ConnectionName::withoutWriteType($connection) === $tenantConnection) {
            return;
        }

        throw MisconfigurationException::because(
            "Partitioned Pennant database store must use the default tenant database connection [{$tenantConnection}] (or its write connection), not [{$connection}].",
        );
    }

    /**
     * Require an explicit boolean partitioning choice on custom Pennant drivers.
     *
     * @param array<string, mixed> $config
     */
    public function ensureExplicitCustomStorePartitioning(string $storeName, array $config): void
    {
        if (array_key_exists('partitioned', $config) && is_bool($config['partitioned'])) {
            return;
        }

        $driver = is_string($config['driver'] ?? null) ? $config['driver'] : 'unknown';

        throw MisconfigurationException::because(
            "Pennant custom store [{$storeName}] using driver [{$driver}] must explicitly set [partitioned] to true or false when tenancy is enabled. Partitioned custom drivers must scope reads, writes, listing, and purges to the active tenant.",
        );
    }

    /**
     * Ensure writes to a tenant-partitioned Pennant table are allowed for the active tenant.
     */
    public function ensureWriteAllowed(string $table, ?FeaturePartition $partition): void
    {
        if ($partition === null) {
            return;
        }

        $this->tenancy->ensureTenantWriteAllowed($table);
    }

    /**
     * Invalidate memoized and shared Pennant caches for one tenant after committed bulk data changes.
     */
    public function invalidateTenantCache(string $tenantKey): void
    {
        $manager = $this->app->make(FeatureManager::class);
        $partition = new FeaturePartition('tenant_id', $tenantKey);
        $partitionKey = $partition->key();

        $partitionedStores = [];
        /** @var array<int|string, array<string, array{string, int}>> $tableCacheProfiles */
        $tableCacheProfiles = [];

        foreach ($manager->configuredDatabaseStores() as $storeName => $store) {
            $storeName = (string) $storeName;

            if (! $store['partitioned']) {
                continue;
            }

            $partitionedStores[$storeName] = true;

            if ($store['cache'] === null) {
                continue;
            }

            $profile = $manager->resolveCacheProfile($storeName, $store['cache']);
            $tableCacheProfiles[$store['table']]["{$profile[0]}:{$profile[1]}"] = $profile;
        }

        $state = CoroutineContext::get(PennantState::CONTEXT_KEY);

        if ($state instanceof PennantState && $partitionedStores !== []) {
            foreach (array_keys($state->values) as $connection) {
                foreach ($partitionedStores as $storeName => $_) {
                    unset($state->values[$connection][$storeName][$partitionKey]);
                }
            }
        }

        if ($tableCacheProfiles === []) {
            return;
        }

        $cache = $this->app->make('cache');
        $tenantConnection = $this->tenantConnectionName();

        foreach ($tableCacheProfiles as $table => $profiles) {
            $targets = array_map(
                static fn (array $profile): array => [$cache->store($profile[0]), $profile[1]],
                array_values($profiles),
            );

            (new StoredValueCache((string) $table, $targets))->rotatePartition($tenantConnection, $partition);
        }
    }

    /**
     * Resolve the configured tenant database connection name.
     */
    public function tenantConnectionName(): string
    {
        return $this->config->string('database.default');
    }

    /**
     * Reject schema-qualified, aliased, empty, or NUL-containing Pennant table names when tenancy is enabled.
     *
     * @internal
     */
    public function ensureValidTableName(string $table): void
    {
        if ($table !== ''
            && ! str_contains($table, "\0")
            && ! str_contains($table, '.')
            && stripos($table, ' as ') === false) {
            return;
        }

        throw MisconfigurationException::because(
            "Pennant database table [{$table}] must be an unqualified table name without SQL aliases when tenancy is enabled. Configure the database or schema on the database connection instead.",
        );
    }

    /**
     * Analyze configured database store layouts on the tenant database using configuration alone.
     *
     * @param array<int|string, array{table: string, connection: ?string, partitioned: bool, cache: ?array<string, mixed>}> $configuredStores
     * @return array{
     *     partitioned: array<int|string, string>,
     *     global: array<int|string, string>,
     *     ambiguousGlobal: array<int|string, string>,
     *     foldTableCase: bool,
     * }
     */
    protected function analyzeTenantTableLayouts(
        array $configuredStores,
        TenantTablePolicyRegistrar $tablePolicies,
        string $tenantConnection,
    ): array {
        $tenantMigrationConnection = Migrator::resolveMigrationConnectionName($tenantConnection);
        $foldTableCase = $this->app->make(TenantConnectionCompatibility::class)->configuredDriver($tenantConnection) !== 'pgsql';
        /** @var array<int|string, string> $partitionedTables */
        $partitionedTables = [];
        /** @var array<int|string, string> $globalTables */
        $globalTables = [];
        /** @var array<int|string, string> $ambiguousGlobalTables */
        $ambiguousGlobalTables = [];

        foreach ($configuredStores as $storeName => $store) {
            $storeName = (string) $storeName;
            $partitioned = $store['partitioned'];
            $table = $store['table'];
            $connection = $store['connection'];

            $this->ensureValidTableName($table);

            if ($connection !== null && str_ends_with($connection, '::' . ConnectionName::READ)) {
                throw MisconfigurationException::because(
                    "Pennant store [{$storeName}] cannot use read connection [{$connection}]. Use its base or write connection instead.",
                );
            }

            $baseConnection = $connection === null
                ? $tenantConnection
                : ConnectionName::parse($connection)->base;
            $tableKey = $this->tableIdentityKey($table, $foldTableCase);

            if ($partitioned) {
                if ($baseConnection !== $tenantConnection) {
                    throw MisconfigurationException::because(
                        "Partitioned Pennant store [{$storeName}] uses database connection [{$connection}], which does not match the default tenant database connection [{$tenantConnection}]. Configure partitioned stores on the default tenant connection (or null / ::write), or set [partitioned => false] for an external global store.",
                    );
                }

                $this->ensureNotDeclaredGlobal($table, $tablePolicies, $foldTableCase);

                if (isset($globalTables[$tableKey]) || isset($ambiguousGlobalTables[$tableKey])) {
                    throw MisconfigurationException::because(
                        "Pennant table [{$table}] is configured as both partitioned and unpartitioned across stores. Use a separate table for unpartitioned global feature flags.",
                    );
                }

                if (isset($partitionedTables[$tableKey]) && $partitionedTables[$tableKey] !== $table) {
                    throw MisconfigurationException::because(
                        "Pennant stores cannot configure table names [{$partitionedTables[$tableKey]}] and [{$table}] that differ only by case on the tenant database. Use one consistent spelling or distinct table names.",
                    );
                }

                $partitionedTables[$tableKey] = $table;

                continue;
            }

            $locality = $this->classifyConnection(
                $baseConnection,
                $tenantConnection,
                $tenantMigrationConnection,
            );

            if ($locality === false) {
                continue;
            }

            if (isset($partitionedTables[$tableKey])) {
                throw MisconfigurationException::because(
                    "Pennant table [{$table}] is configured as both partitioned and unpartitioned across stores. Use a separate table for unpartitioned global feature flags.",
                );
            }

            $existingGlobal = $globalTables[$tableKey] ?? $ambiguousGlobalTables[$tableKey] ?? null;

            if ($existingGlobal !== null && $existingGlobal !== $table) {
                throw MisconfigurationException::because(
                    "Pennant stores cannot configure table names [{$existingGlobal}] and [{$table}] that differ only by case on the tenant database. Use one consistent spelling or distinct table names.",
                );
            }

            if ($foldTableCase) {
                $conflictingGlobal = $this->conflictingCaseGlobalDeclaration($table, $tablePolicies);

                if ($conflictingGlobal !== null) {
                    throw MisconfigurationException::because(
                        "Pennant stores cannot configure table names [{$conflictingGlobal}] and [{$table}] that differ only by case on the tenant database. Use one consistent spelling or distinct table names.",
                    );
                }
            }

            if ($locality === true) {
                $globalTables[$tableKey] = $table;
            } else {
                $ambiguousGlobalTables[$tableKey] = $table;
            }
        }

        return [
            'partitioned' => $partitionedTables,
            'global' => $globalTables,
            'ambiguousGlobal' => $ambiguousGlobalTables,
            'foldTableCase' => $foldTableCase,
        ];
    }

    /**
     * Classify a base connection against the tenant connection and its direct migration target using configuration alone.
     */
    protected function classifyConnection(
        string $baseConnection,
        string $tenantConnection,
        string $tenantMigrationConnection,
    ): ?bool {
        if ($baseConnection === $tenantConnection || $baseConnection === $tenantMigrationConnection) {
            return true;
        }

        $compatibility = $this->app->make(TenantConnectionCompatibility::class);
        $sharesTenant = $compatibility->sharesDatabaseStatically($baseConnection);

        if ($sharesTenant === true || $tenantMigrationConnection === $tenantConnection) {
            return $sharesTenant;
        }

        $sharesMigration = $compatibility->sharesDatabaseStatically($baseConnection, $tenantMigrationConnection);

        return match (true) {
            $sharesMigration === true => true,
            $sharesTenant === null || $sharesMigration === null => null,
            default => false,
        };
    }

    /**
     * Reject a partitioned Pennant table that is also declared global.
     */
    protected function ensureNotDeclaredGlobal(
        string $table,
        TenantTablePolicyRegistrar $tablePolicies,
        bool $foldTableCase,
    ): void {
        if ($tablePolicies->declaresGlobal($table)) {
            throw MisconfigurationException::because(
                "Partitioned Pennant table [{$table}] cannot also be declared in tenancy.schema.global_tables. Set [partitioned => false] on a dedicated global Pennant store instead.",
            );
        }

        if (! $foldTableCase) {
            return;
        }

        $conflictingGlobal = $this->conflictingCaseGlobalDeclaration($table, $tablePolicies);

        if ($conflictingGlobal === null) {
            return;
        }

        throw MisconfigurationException::because(
            "Partitioned Pennant table [{$table}] conflicts with global table [{$conflictingGlobal}] differing only by case. Use a separate table for unpartitioned global feature flags.",
        );
    }

    /**
     * Return the comparison key for a table name under the tenant driver's case-folding rule.
     */
    protected function tableIdentityKey(string $table, bool $foldTableCase): string
    {
        return $foldTableCase ? strtolower($table) : $table;
    }

    /**
     * Return an explicit global table declaration that differs from the given table only by ASCII case.
     */
    protected function conflictingCaseGlobalDeclaration(
        string $table,
        TenantTablePolicyRegistrar $tablePolicies,
    ): ?string {
        $folded = strtolower($table);

        foreach ($tablePolicies->globalTables() as $globalTable) {
            if ($globalTable !== $table && strtolower($globalTable) === $folded) {
                return $globalTable;
            }
        }

        foreach ($this->config->array('tenancy.schema.global_tables', []) as $globalTable) {
            if (is_string($globalTable) && $globalTable !== $table && strtolower($globalTable) === $folded) {
                return $globalTable;
            }
        }

        return null;
    }
}
