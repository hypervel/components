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
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\TenantConnectionCompatibility;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyManager;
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
     * Cached same-database checks keyed by configured base connection name.
     *
     * @var array<string, bool>
     */
    protected array $sharedDatabaseConnections = [];

    /**
     * Tables owned by partitioned Pennant database stores on or potentially aliasing the tenant database.
     *
     * Keyed by the tenant driver's comparison identity and holding the configured spelling.
     * Null until configured store layouts have been analyzed.
     *
     * @var null|array<string, string>
     */
    protected ?array $partitionedTables = null;

    /**
     * Tables explicitly declared unpartitioned on the tenant database.
     *
     * Keyed by the tenant driver's comparison identity and holding the configured spelling.
     *
     * @var array<string, string>
     */
    protected array $unpartitionedTables = [];

    /**
     * Whether the configured tenant database driver may fold table-name case.
     */
    protected bool $foldTableCase = true;

    /**
     * Configured direct migration connection for the tenant database during runtime layout checks.
     */
    protected ?string $tenantMigrationConnection = null;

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
     *
     * Registers shared policies and caches worker-lifetime store layout state.
     */
    #[BootOnly]
    public function initialize(): void
    {
        $manager = $this->app->make(FeatureManager::class);
        $cache = $this->app->make(CacheManager::class);
        $tablePolicies = $this->app->make(TenantTablePolicyRegistrar::class);
        $tenantConnection = $this->tenantConnectionName();

        $this->forgetConfiguredLayouts();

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

        [
            'sameConnectionTables' => $sameConnectionTables,
            'deferredAliasStores' => $deferredAliasStores,
            'foldTableCase' => $foldTableCase,
        ] = $this->loadConfiguredLayouts($configuredStores, $tablePolicies, $tenantConnection);

        foreach ($sameConnectionTables as ['table' => $table, 'partitioned' => $partitioned]) {
            if ($partitioned) {
                $tablePolicies->register(self::class, new TenantTablePolicy(
                    table: $table,
                    optional: true,
                ));
            } else {
                $tablePolicies->registerGlobal(self::class, $table);
            }
        }

        if ($deferredAliasStores !== []) {
            $tablePolicies->registerLivePolicyResolver(
                self::class,
                function () use ($deferredAliasStores, $sameConnectionTables, $tablePolicies, $tenantConnection, $foldTableCase): array {
                    $resolved = $sameConnectionTables;
                    $policies = [];
                    $globalTables = [];

                    foreach ($deferredAliasStores as $alias) {
                        if (! $this->sharesTenantDatabase($alias['base'])) {
                            if ($alias['partitioned']) {
                                $this->throwPartitionedConnectionMismatch($alias['store'], $alias['connection'], $tenantConnection);
                            }

                            continue;
                        }

                        $tableKey = $this->tableIdentityKey($alias['table'], $foldTableCase);
                        $alreadyDeclared = isset($resolved[$tableKey]);
                        $this->recordTableLayout($resolved, $alias['table'], $alias['partitioned'], $tablePolicies, $foldTableCase);

                        if ($alreadyDeclared) {
                            continue;
                        }

                        if ($alias['partitioned']) {
                            $policies[] = new TenantTablePolicy(
                                table: $alias['table'],
                                optional: true,
                            );
                        } else {
                            $globalTables[] = $alias['table'];
                        }
                    }

                    return [
                        'policies' => $policies,
                        'globalTables' => $globalTables,
                    ];
                },
            );
        }
    }

    /**
     * Reset cached layout and alias state after configured stores are forgotten.
     *
     * Clears worker-lifetime layout and alias maps shared across requests.
     *
     * @internal
     */
    #[BootOrTestsOnly]
    public function forgetConfiguredLayouts(): void
    {
        $this->sharedDatabaseConnections = [];
        $this->partitionedTables = null;
        $this->unpartitionedTables = [];
        $this->foldTableCase = true;
        $this->tenantMigrationConnection = null;
    }

    /**
     * Determine whether a Pennant migration targeting the given table and connection uses the tenant layout.
     *
     * @internal
     */
    public function usesTenantTableLayout(string $table, ?string $targetConnection = null): bool
    {
        return $this->resolveTableLayout($table, $targetConnection, allowLiveProbes: true);
    }

    /**
     * Statically determine whether a Pennant migration targeting the given table and connection uses the tenant layout.
     *
     * Returns null when a non-SQLite alias requires a live database identity check or when the table layout is contradictory.
     *
     * @internal
     */
    public function resolveStaticTableLayout(string $table, ?string $targetConnection = null): ?bool
    {
        return $this->resolveTableLayout($table, $targetConnection, allowLiveProbes: false);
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
     * Validate a database store's live connection and return the connection name used to key shared cache entries.
     */
    public function resolveDatabaseConnection(string $connection, string $table, bool $partitioned): string
    {
        $tenantConnection = $this->tenantConnectionName();

        if ($this->partitionedTables === null) {
            $this->loadConfiguredLayouts(
                $this->app->make(FeatureManager::class)->configuredDatabaseStores(),
                $this->app->make(TenantTablePolicyRegistrar::class),
                $tenantConnection,
            );
        }

        $tableKey = $this->tableIdentityKey($table, $this->foldTableCase);

        if (! $partitioned) {
            $hasPartitionedConflict = isset($this->partitionedTables[$tableKey]);
            $hasCaseConflict = isset($this->unpartitionedTables[$tableKey])
                && $this->unpartitionedTables[$tableKey] !== $table;

            if (! $hasPartitionedConflict && ! $hasCaseConflict) {
                return $connection;
            }

            if ($this->sharesTenantDatabaseForRoute($connection, $tenantConnection, $this->tenantMigrationConnection)) {
                if ($hasPartitionedConflict) {
                    throw MisconfigurationException::because(
                        "Pennant table [{$table}] is configured as both partitioned and unpartitioned across stores. Use a separate table for unpartitioned global feature flags.",
                    );
                }

                throw MisconfigurationException::because(
                    "Pennant stores cannot configure table names [{$this->unpartitionedTables[$tableKey]}] and [{$table}] that differ only by case on the tenant database. Use one consistent spelling or distinct table names.",
                );
            }

            return $connection;
        }

        if ($connection !== $tenantConnection && ! $this->sharesTenantDatabaseForRoute($connection, $tenantConnection)) {
            throw MisconfigurationException::because(
                "Partitioned Pennant database store cannot run on connection [{$connection}] because it does not share the tenant database [{$tenantConnection}].",
            );
        }

        if (isset($this->unpartitionedTables[$tableKey])) {
            throw MisconfigurationException::because(
                "Pennant table [{$table}] is configured as both partitioned and unpartitioned across stores. Use a separate table for unpartitioned global feature flags.",
            );
        }

        if (isset($this->partitionedTables[$tableKey]) && $this->partitionedTables[$tableKey] !== $table) {
            throw MisconfigurationException::because(
                "Pennant stores cannot configure table names [{$this->partitionedTables[$tableKey]}] and [{$table}] that differ only by case on the tenant database. Use one consistent spelling or distinct table names.",
            );
        }

        return $tenantConnection;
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
        /** @var array<string, array<string, array{string, int}>> $tableCacheProfiles */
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

            (new StoredValueCache($table, $targets))->rotatePartition($tenantConnection, $partition);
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
     * Analyze configured database store layouts and cache partitioned/unpartitioned tables without probing the database.
     *
     * @param array<int|string, array{table: string, connection: ?string, partitioned: bool, cache: ?array<string, mixed>}> $configuredStores
     * @return array{
     *     sameConnectionTables: array<string, array{table: string, partitioned: bool}>,
     *     deferredAliasStores: list<array{store: string, connection: string, base: string, table: string, partitioned: bool}>,
     *     foldTableCase: bool,
     * }
     */
    protected function loadConfiguredLayouts(
        array $configuredStores,
        TenantTablePolicyRegistrar $tablePolicies,
        string $tenantConnection,
    ): array {
        $compatibility = $this->app->make(TenantConnectionCompatibility::class);
        $tenantMigrationConnection = Migrator::resolveMigrationConnectionName($tenantConnection);
        $foldTableCase = $this->tenantDriverMayFoldTableCase($tenantConnection);
        /** @var array<string, array{table: string, partitioned: bool}> $sameConnectionTables */
        $sameConnectionTables = [];
        /** @var list<array{store: string, connection: string, base: string, table: string, partitioned: bool}> $deferredAliasStores */
        $deferredAliasStores = [];
        /** @var array<string, string> $partitionedTables */
        $partitionedTables = [];
        /** @var array<string, string> $unpartitionedTables */
        $unpartitionedTables = [];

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

            if ($baseConnection === $tenantConnection || (! $partitioned && $baseConnection === $tenantMigrationConnection)) {
                $this->recordTableLayout($sameConnectionTables, $table, $partitioned, $tablePolicies, $foldTableCase);

                continue;
            }

            if ($compatibility->sharesDatabaseStatically($baseConnection) === false) {
                if ($partitioned) {
                    $this->throwPartitionedConnectionMismatch($storeName, $connection, $tenantConnection);
                }

                continue;
            }

            if ($partitioned) {
                $this->ensureNotDeclaredGlobal($table, $tablePolicies, $foldTableCase);
                $tableKey = $this->tableIdentityKey($table, $foldTableCase);
                $partitionedTables[$tableKey] ??= $table;
            }

            $deferredAliasStores[] = [
                'store' => $storeName,
                'connection' => $connection,
                'base' => $baseConnection,
                'table' => $table,
                'partitioned' => $partitioned,
            ];
        }

        foreach ($sameConnectionTables as $tableKey => ['table' => $table, 'partitioned' => $partitioned]) {
            if ($partitioned) {
                $partitionedTables[$tableKey] = $table;
            } else {
                $unpartitionedTables[$tableKey] = $table;
            }
        }

        $this->partitionedTables = $partitionedTables;
        $this->unpartitionedTables = $unpartitionedTables;
        $this->foldTableCase = $foldTableCase;
        $this->tenantMigrationConnection = $tenantMigrationConnection;

        return [
            'sameConnectionTables' => $sameConnectionTables,
            'deferredAliasStores' => $deferredAliasStores,
            'foldTableCase' => $foldTableCase,
        ];
    }

    /**
     * Record a table's partitioning mode and reject conflicting partitioned/unpartitioned, case-variant, or global declarations.
     *
     * @param array<string, array{table: string, partitioned: bool}> $tables
     */
    protected function recordTableLayout(
        array &$tables,
        string $table,
        bool $partitioned,
        TenantTablePolicyRegistrar $tablePolicies,
        bool $foldTableCase,
    ): void {
        $tableKey = $this->tableIdentityKey($table, $foldTableCase);

        if (isset($tables[$tableKey])) {
            if ($tables[$tableKey]['partitioned'] !== $partitioned) {
                throw MisconfigurationException::because(
                    "Pennant table [{$table}] is configured as both partitioned and unpartitioned across stores. Use a separate table for unpartitioned global feature flags.",
                );
            }

            if ($tables[$tableKey]['table'] !== $table) {
                throw MisconfigurationException::because(
                    "Pennant stores cannot configure table names [{$tables[$tableKey]['table']}] and [{$table}] that differ only by case on the tenant database. Use one consistent spelling or distinct table names.",
                );
            }

            return;
        }

        if ($partitioned) {
            $this->ensureNotDeclaredGlobal($table, $tablePolicies, $foldTableCase);
        }

        $tables[$tableKey] = [
            'table' => $table,
            'partitioned' => $partitioned,
        ];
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
     * Determine whether a configured Pennant table name is an unqualified table name without SQL aliases.
     */
    protected function isValidTableName(string $table): bool
    {
        return $table !== ''
            && ! str_contains($table, "\0")
            && ! str_contains($table, '.')
            && stripos($table, ' as ') === false;
    }

    /**
     * Reject schema-qualified, aliased, empty, or NUL-containing Pennant table names when tenancy is enabled.
     *
     * @internal
     */
    public function ensureValidTableName(string $table): void
    {
        if ($this->isValidTableName($table)) {
            return;
        }

        throw MisconfigurationException::because(
            "Pennant database table [{$table}] must be an unqualified table name without SQL aliases when tenancy is enabled. Configure the database or schema on the database connection instead.",
        );
    }

    /**
     * Determine whether the tenant connection's effective database driver may fold table-name case.
     */
    protected function tenantDriverMayFoldTableCase(string $tenantConnection): bool
    {
        return $this->app->make(TenantConnectionCompatibility::class)->configuredDriver($tenantConnection) !== 'pgsql';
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

    /**
     * Reject a partitioned store configured on a database outside the tenant database.
     */
    protected function throwPartitionedConnectionMismatch(string $storeName, string $connection, string $tenantConnection): never
    {
        throw MisconfigurationException::because(
            "Partitioned Pennant store [{$storeName}] uses database connection [{$connection}], which does not share the tenant database [{$tenantConnection}]. Configure it on the tenant database connection or set [partitioned => false] for an external global store.",
        );
    }

    /**
     * Resolve whether a Pennant table on the migration target connection should use the tenant layout.
     *
     * @return ($allowLiveProbes is true ? bool : ?bool)
     */
    protected function resolveTableLayout(string $table, ?string $targetConnection, bool $allowLiveProbes): ?bool
    {
        if (! $this->isValidTableName($table)) {
            if (! $allowLiveProbes) {
                return null;
            }

            $this->ensureValidTableName($table);
        }

        $tenantConnection = $this->tenantConnectionName();
        $effectiveTarget = ($targetConnection === null || $targetConnection === '')
            ? $tenantConnection
            : $targetConnection;
        $targetBase = ConnectionName::parse($effectiveTarget)->base;
        $tenantMigrationConnection = Migrator::resolveMigrationConnectionName($tenantConnection);

        $targetSharesTenant = $targetBase === $tenantConnection || $targetBase === $tenantMigrationConnection
            ? true
            : $this->connectionSharesTenantDatabase($targetBase, $tenantConnection, $allowLiveProbes);

        if ($targetSharesTenant !== true) {
            return $targetSharesTenant;
        }

        $foldTableCase = $this->tenantDriverMayFoldTableCase($tenantConnection);
        $targetKey = $this->tableIdentityKey($table, $foldTableCase);
        $tablePolicies = $this->app->make(TenantTablePolicyRegistrar::class);
        $declaredGlobal = $tablePolicies->declaresGlobal($table);

        if ($foldTableCase) {
            $conflictingGlobalDeclaration = $this->conflictingCaseGlobalDeclaration($table, $tablePolicies);

            if ($conflictingGlobalDeclaration !== null) {
                if (! $allowLiveProbes) {
                    return null;
                }

                throw MisconfigurationException::because(
                    "Pennant table [{$conflictingGlobalDeclaration}] conflicts with migration table [{$table}] differing only by case. Use one consistent spelling or a separate table for global feature flags.",
                );
            }
        }

        $hasPartitioned = false;
        $hasGlobal = false;
        $hasUnknownAlias = false;

        foreach ($this->app->make(FeatureManager::class)->configuredDatabaseStores() as $store) {
            if (! $this->isValidTableName($store['table'])) {
                if (! $allowLiveProbes) {
                    return null;
                }

                $this->ensureValidTableName($store['table']);
            }

            if ($this->tableIdentityKey($store['table'], $foldTableCase) !== $targetKey) {
                continue;
            }

            $storeBase = ConnectionName::parse($store['connection'] ?? $tenantConnection)->base;
            $storeSharesTenant = $storeBase === $tenantConnection || (! $store['partitioned'] && $storeBase === $tenantMigrationConnection)
                ? true
                : $this->connectionSharesTenantDatabase($storeBase, $tenantConnection, $allowLiveProbes);

            if ($storeSharesTenant === false) {
                continue;
            }

            if ($store['table'] !== $table) {
                if ($storeSharesTenant === null) {
                    $hasUnknownAlias = true;

                    continue;
                }

                if (! $allowLiveProbes) {
                    return null;
                }

                throw MisconfigurationException::because(
                    "Pennant table [{$store['table']}] conflicts with migration table [{$table}] differing only by case. Use one consistent spelling or a separate table for global feature flags.",
                );
            }

            if ($storeSharesTenant === null) {
                if ($store['partitioned']) {
                    $hasPartitioned = true;
                } else {
                    $hasUnknownAlias = true;
                }

                continue;
            }

            if ($store['partitioned']) {
                $hasPartitioned = true;
            } else {
                $hasGlobal = true;
            }
        }

        if ($hasPartitioned && ($hasGlobal || $declaredGlobal)) {
            if (! $allowLiveProbes) {
                return null;
            }

            throw MisconfigurationException::because(
                $hasGlobal
                    ? "Pennant table [{$table}] is configured as both partitioned and unpartitioned across stores. Use a separate table for unpartitioned global feature flags."
                    : "Partitioned Pennant table [{$table}] cannot also be declared in tenancy.schema.global_tables. Set [partitioned => false] on a dedicated global Pennant store instead.",
            );
        }

        if ($hasGlobal || $declaredGlobal) {
            return false;
        }

        if (! $allowLiveProbes && $hasUnknownAlias) {
            return null;
        }

        return true;
    }

    /**
     * Determine whether a parsed non-tenant base connection shares the tenant database, optionally skipping live probes.
     *
     * @return ($allowLiveProbes is true ? bool : ?bool)
     */
    protected function connectionSharesTenantDatabase(
        string $baseConnection,
        string $tenantConnection,
        bool $allowLiveProbes,
    ): ?bool {
        if ($allowLiveProbes) {
            return $this->sharesTenantDatabase($baseConnection);
        }

        if (! $this->config->has("database.connections.{$baseConnection}")
            || ! $this->config->has("database.connections.{$tenantConnection}")) {
            return null;
        }

        return $this->app->make(TenantConnectionCompatibility::class)->sharesDatabaseStatically($baseConnection);
    }

    /**
     * Determine whether a live connection route shares the tenant database, fast-pathing cached base names.
     */
    protected function sharesTenantDatabaseForRoute(
        string $connection,
        string $tenantConnection,
        ?string $directMigrationConnection = null,
    ): bool {
        if ($connection === $tenantConnection
            || ($directMigrationConnection !== null && $connection === $directMigrationConnection)) {
            return true;
        }

        if (array_key_exists($connection, $this->sharedDatabaseConnections)) {
            return $this->sharedDatabaseConnections[$connection];
        }

        $base = ConnectionName::parse($connection)->base;

        if ($base === $tenantConnection
            || ($directMigrationConnection !== null && $base === $directMigrationConnection)) {
            return true;
        }

        return $this->sharesTenantDatabase($base);
    }

    /**
     * Determine whether a base connection shares the tenant database, caching results for configured connections.
     */
    protected function sharesTenantDatabase(string $baseConnection): bool
    {
        if (array_key_exists($baseConnection, $this->sharedDatabaseConnections)) {
            return $this->sharedDatabaseConnections[$baseConnection];
        }

        $shares = $this->app->make(TenantConnectionCompatibility::class)->sharesDatabase($baseConnection);

        if (array_key_exists($baseConnection, $this->config->array('database.connections', []))) {
            $this->sharedDatabaseConnections[$baseConnection] = $shares;
        }

        return $shares;
    }
}
