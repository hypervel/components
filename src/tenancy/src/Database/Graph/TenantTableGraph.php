<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Builder;
use Hypervel\Tenancy\Contracts\ArchivesTenantFiles;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\UnclassifiedTablesException;
use Hypervel\Tenancy\Models\Tenant;
use LogicException;

use function array_all;
use function array_any;
use function array_column;
use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_find;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_pop;
use function array_search;
use function array_shift;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_a;
use function is_array;
use function is_string;
use function ksort;
use function sort;
use function str_starts_with;
use function strlen;
use function strncasecmp;
use function strtolower;
use function substr;
use function trim;
use function usort;

class TenantTableGraph
{
    /**
     * The foreign key actions that keep an anchoring key pointing at its row.
     *
     * @var list<string>
     */
    protected const array ANCHORING_ACTIONS = ['restrict', 'no action', 'cascade'];

    /**
     * Create the tenant table graph.
     */
    public function __construct(
        protected DatabaseManager $database,
        protected Repository $config,
        protected TenantTablePolicyRegistrar $policies,
        protected Container $container,
        protected FrameworkGlobalTables $frameworkGlobalTables,
    ) {
    }

    /**
     * Return tenant-owned tables in parent-first order for ownership operations.
     *
     * @return list<TenantTableNode>
     */
    public function tables(): array
    {
        return $this->build(forArchive: false);
    }

    /**
     * Return tenant-owned tables in parent-first order with archive portability validated.
     *
     * @return list<TenantTableNode>
     */
    public function archiveTables(): array
    {
        return $this->build(forArchive: true);
    }

    /**
     * Build and validate the tenant table graph in one schema inspection.
     *
     * @return list<TenantTableNode>
     */
    protected function build(bool $forArchive): array
    {
        $tenant = $this->tenantModel();
        $connection = $this->database->connection(
            $tenant->getConnectionName(),
        );
        $inspection = $this->inspect($tenant, $connection, $forArchive);

        if ($inspection['unclassified'] !== []) {
            throw UnclassifiedTablesException::forTables(
                $inspection['unclassified'],
            );
        }

        $this->validatePolicies(
            $inspection['nodes'],
            $inspection['schemas'],
            $connection,
            $inspection['schema'],
            $forArchive,
        );
        $this->validateReferences(
            $inspection['nodes'],
            $inspection['schemas'],
            $inspection['global'],
            $tenant->getTable(),
            $tenant->getKeyName(),
            $forArchive,
        );

        return $this->sortNodes(
            $inspection['nodes'],
            $inspection['schemas'],
        );
    }

    /**
     * Return tables with no tenant ownership or global declaration.
     *
     * Returns an empty list when the configured tenant root table does not
     * exist in the current schema yet.
     *
     * @return list<string>
     */
    public function unclassifiedTables(): array
    {
        $tenant = $this->tenantModel();
        $connection = $this->database->connection(
            $tenant->getConnectionName(),
        );
        $schema = $connection->getSchemaBuilder();
        $currentSchema = $schema->getCurrentSchemaName();

        if ($currentSchema === null || $currentSchema === '') {
            throw MisconfigurationException::because(
                'the current database schema could not be resolved.',
            );
        }

        $driver = $connection->getDriverName();
        $prefix = $connection->getTablePrefix();
        $root = $tenant->getTable();

        $hasRoot = false;
        $rawCandidates = [];

        foreach ($schema->getTables($currentSchema) as $physicalTable) {
            if ($physicalTable['partition_of'] !== null) {
                continue;
            }

            $physicalName = $this->normalizePhysicalTablePrefix($physicalTable['name'], $prefix, $driver);

            if ($prefix !== '' && ! str_starts_with($physicalName, $prefix)) {
                continue;
            }

            $table = $this->logicalTable($physicalName, $prefix);

            if ($table === $root) {
                $hasRoot = true;

                continue;
            }

            $rawCandidates[$physicalName] = $table;
        }

        if (! $hasRoot || $rawCandidates === []) {
            return [];
        }

        $explicitGlobal = $this->globalTables();
        $weakGlobal = $this->frameworkGlobalTables->tables();
        $candidates = [];

        foreach ($rawCandidates as $physicalTable => $logicalTable) {
            if (isset($explicitGlobal[$logicalTable]) || isset($weakGlobal[$logicalTable])) {
                continue;
            }

            $candidates[$physicalTable] = $logicalTable;
        }

        if ($candidates === []) {
            return [];
        }

        $ownedCandidates = $this->tablesWithTenantColumn(
            $connection,
            $schema,
            $currentSchema,
            $candidates,
        );

        $unclassified = [];

        foreach ($candidates as $physicalTable => $logicalTable) {
            if (! isset($ownedCandidates[$physicalTable])) {
                $unclassified[] = $logicalTable;
            }
        }

        $unclassified = array_values(array_unique($unclassified));
        sort($unclassified);

        return $unclassified;
    }

    /**
     * Return physical candidate table names that contain a tenant_id column.
     *
     * @param array<string, string> $candidates physical table name => logical table name
     * @return array<string, true>
     */
    protected function tablesWithTenantColumn(
        ConnectionInterface $connection,
        Builder $schema,
        string $currentSchema,
        array $candidates,
    ): array {
        $owned = [];
        $query = match ($connection->getDriverName()) {
            // Query pg_catalog directly rather than information_schema.columns so
            // tables owned by a separate RLS owner role remain visible.
            'pgsql' => [
                "select c.relname as table_name from pg_catalog.pg_attribute a join pg_catalog.pg_class c on c.oid = a.attrelid join pg_catalog.pg_namespace n on n.oid = c.relnamespace where n.nspname = ? and a.attname = 'tenant_id' and a.attnum > 0 and not a.attisdropped",
                [$currentSchema],
            ],
            'mysql', 'mariadb' => [
                'select table_name as `table_name` from information_schema.columns where table_schema = ? and column_name = ?',
                [$currentSchema, 'tenant_id'],
            ],
            default => null,
        };

        if ($query !== null) {
            foreach ($connection->selectFromWriteConnection($query[0], $query[1]) as $row) {
                if (isset($candidates[$row->table_name])) {
                    $owned[$row->table_name] = true;
                }
            }

            return $owned;
        }

        foreach ($candidates as $physicalTable => $logicalTable) {
            if (in_array('tenant_id', $schema->getColumnListing($logicalTable), true)) {
                $owned[$physicalTable] = true;
            }
        }

        return $owned;
    }

    /**
     * Return PostgreSQL GENERATED ALWAYS AS IDENTITY columns keyed by physical table name.
     *
     * @return array<string, array<string, true>>
     */
    protected function postgresAlwaysIdentityColumns(
        ConnectionInterface $connection,
        string $currentSchema,
    ): array {
        $columns = [];

        // Query pg_catalog directly rather than information_schema.columns so
        // tables owned by a separate RLS owner role remain visible.
        $rows = $connection->selectFromWriteConnection(
            "select c.relname as table_name, a.attname as column_name from pg_catalog.pg_attribute a join pg_catalog.pg_class c on c.oid = a.attrelid join pg_catalog.pg_namespace n on n.oid = c.relnamespace where n.nspname = ? and a.attidentity = 'a' and a.attnum > 0 and not a.attisdropped",
            [$currentSchema],
        );

        foreach ($rows as $row) {
            $columns[(string) $row->table_name][(string) $row->column_name] = true;
        }

        return $columns;
    }

    /**
     * Return non-local PostgreSQL foreign-key constraint names keyed by physical table name.
     *
     * PostgreSQL creates child pg_constraint rows with conislocal = false for foreign
     * keys that target a partitioned parent table. Filtering them keeps Schema::getForeignKeys()
     * intact while preventing a valid parent FK from failing on its referenced partition copies.
     *
     * @return array<string, array<string, true>>
     */
    protected function postgresNonLocalForeignKeys(
        ConnectionInterface $connection,
        string $currentSchema,
    ): array {
        $constraints = [];

        $rows = $connection->selectFromWriteConnection(
            <<<'SQL'
            select tc.relname as table_name, c.conname as constraint_name
            from pg_catalog.pg_constraint c
            join pg_catalog.pg_class tc on tc.oid = c.conrelid
            join pg_catalog.pg_namespace tn on tn.oid = tc.relnamespace
            where c.contype = 'f' and not c.conislocal and tn.nspname = ?
            SQL,
            [$currentSchema],
        );

        foreach ($rows as $row) {
            $constraints[(string) $row->table_name][(string) $row->constraint_name] = true;
        }

        return $constraints;
    }

    /**
     * Return the configured tenant root table.
     */
    public function rootTable(): string
    {
        return $this->tenantModel()->getTable();
    }

    /**
     * Inspect the current schema.
     *
     * @return array{
     *     nodes: array<string, TenantTableNode>,
     *     schemas: array<string, array{
     *         columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *         indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *         foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     *     }>,
     *     global: array<string, true>,
     *     unclassified: list<string>,
     *     schema: string
     * }
     */
    protected function inspect(
        Tenant $tenant,
        ConnectionInterface $connection,
        bool $forArchive = false,
    ): array {
        $schema = $connection->getSchemaBuilder();
        $driver = $connection->getDriverName();
        $prefix = $connection->getTablePrefix();
        $root = $tenant->getTable();
        $rootKey = $tenant->getKeyName();
        $currentSchema = $schema->getCurrentSchemaName();
        $explicitGlobal = $this->globalTables();
        $weakGlobal = $this->frameworkGlobalTables->tables();
        $global = $explicitGlobal;
        $policies = $this->policies->policies();
        $schemas = [];
        $ownedTables = [];
        $unclassified = [];
        $inPrefixTables = [];
        $outOfPrefixTables = [];
        $declaredPhysicalTables = [];

        if ($currentSchema === null || $currentSchema === '') {
            throw MisconfigurationException::because(
                'the current database schema could not be resolved.',
            );
        }

        foreach ($schema->getTables($currentSchema) as $physicalTable) {
            $physicalName = $this->normalizePhysicalTablePrefix($physicalTable['name'], $prefix, $driver);

            if ($driver === 'sqlite') {
                // Build the ASCII case-folding map before inspecting any FKs so earlier tables
                // referencing alphabetically later tables resolve to their declared physical names.
                $declaredPhysicalTables[strtolower($physicalTable['name'])] = $physicalName;
            }

            // A partition's rows are reached, purged and exported through its parent's node.
            if ($physicalTable['partition_of'] !== null) {
                continue;
            }

            if ($prefix !== '' && ! str_starts_with($physicalName, $prefix)) {
                if ($driver === 'sqlite') {
                    $outOfPrefixTables[$physicalTable['name']] = true;
                }

                continue;
            }

            $inPrefixTables[$physicalName] = $physicalName;
        }

        $nonLocalForeignKeys = $driver === 'pgsql'
            ? $this->postgresNonLocalForeignKeys($connection, $currentSchema)
            : [];

        foreach ($inPrefixTables as $physicalName) {
            $table = $this->logicalTable($physicalName, $prefix);
            $columns = $this->columns($schema, $table);
            $hasTenantColumn = isset($columns['tenant_id']);
            $isOwned = $table === $root || $hasTenantColumn;

            if ($isOwned && isset($explicitGlobal[$table])) {
                throw MisconfigurationException::because(
                    "table [{$table}] has tenant ownership but is also declared as a global table. Remove the global declaration.",
                );
            }

            $foreignKeys = $this->foreignKeys(
                $schema,
                $table,
                $prefix,
                $currentSchema,
                $driver,
                $isOwned,
                $declaredPhysicalTables,
                $nonLocalForeignKeys[$physicalName] ?? [],
            );
            $schemas[$table] = [
                'columns' => $columns,
                'indexes' => $schema->getIndexes($table),
                'foreign_keys' => $foreignKeys,
            ];

            if ($isOwned) {
                $ownedTables[$table] = $table;

                continue;
            }

            if (isset($explicitGlobal[$table]) || isset($weakGlobal[$table])) {
                $global[$table] = true;

                continue;
            }

            $unclassified[] = $table;
        }

        if (! isset($schemas[$root])) {
            throw MisconfigurationException::because(
                "tenant root table [{$root}] does not exist. Run the tenancy migrations before checking the schema.",
            );
        }

        $this->validateRoot(
            $root,
            $rootKey,
            $schemas[$root],
            $connection,
        );

        foreach ($policies as $policy) {
            $table = $policy->table;

            if (! isset($schemas[$table])) {
                if ($policy->optional) {
                    continue;
                }

                throw MisconfigurationException::because(
                    "tenant table policy [{$table}] names a table that does not exist in the current schema. Run the migration that creates the table, or remove the policy registration if the table is not installed.",
                );
            }

            if (! isset($ownedTables[$table])) {
                throw MisconfigurationException::because(
                    "tenant table policy [{$table}] names a table without direct tenant ownership. Add a non-null tenant_id foreign key to [{$root}.{$rootKey}], publish the package's tenant-bound replacement migration when available, or remove the policy registration.",
                );
            }
        }

        $this->validateOwnership(
            $ownedTables,
            $schemas,
            $policies,
            $root,
            $rootKey,
        );
        $this->validateExternalAndPartitionReferences(
            $connection,
            $currentSchema,
            $prefix,
            $ownedTables,
            $inPrefixTables,
            $outOfPrefixTables,
            $declaredPhysicalTables,
        );

        $globalReferences = $forArchive
            ? $this->globalReferences(
                $schemas,
                $ownedTables,
                $global,
                $connection,
            )
            : [];
        $globalMorphs = $forArchive
            ? $this->globalMorphs(
                $schemas,
                $ownedTables,
                $global,
                $connection,
            )
            : [];
        $nodes = [];

        foreach ($ownedTables as $table) {
            $policy = $policies[$table] ?? new TenantTablePolicy($table);
            $deferredReferences = [];
            [$transformerVersion, $archivesFiles] = $forArchive && $policy->transformer !== null
                ? $this->transformerMetadata($table, $policy->transformer)
                : [null, false];

            foreach ($schemas[$table]['foreign_keys'] as $foreignKey) {
                if ($foreignKey['foreign_table'] === $table) {
                    $deferredReferences[] = $this->nullableReferenceColumns(
                        $foreignKey,
                        $schemas[$table]['columns'],
                    );
                }
            }

            $portableKey = $policy->portableKey;
            if ($forArchive && $portableKey === null && ! $policy->exportExcluded && ! isset($schemas[$table]['columns']['id'])) {
                $primary = array_find($schemas[$table]['indexes'], static fn (array $index): bool => $index['primary']);
                $portableKey = $primary['columns'] ?? throw MisconfigurationException::because(
                    "tenant-owned table [{$table}] has no id column or primary key. Register a portable key for this table.",
                );
            }

            $nodes[$table] = new TenantTableNode(
                driver: $driver,
                table: $table,
                // Generated columns are derived by the destination, so archives leave them out.
                columns: array_map(
                    static fn (array $column): array => [
                        'name' => $column['name'],
                        'type' => $column['type'],
                        'type_name' => $column['type_name'],
                        'nullable' => $column['nullable'],
                    ],
                    array_filter(
                        $schemas[$table]['columns'],
                        static fn (array $column): bool => ! $column['generated'],
                    ),
                ),
                rlsExempt: $policy->rlsExempt,
                exportExcluded: $policy->exportExcluded,
                portableKey: $portableKey,
                transformer: $policy->transformer,
                archiveName: $policy->archiveName,
                transformerVersion: $transformerVersion,
                archivesFiles: $archivesFiles,
                purge: $policy->purge,
                purgeModel: $policy->purgeModel,
                foreignKeys: $schemas[$table]['foreign_keys'],
                deferredReferences: $this->canonicalReferences(
                    $deferredReferences,
                ),
                globalReferences: array_values(array_filter(
                    $globalReferences,
                    static fn (TenantGlobalReference $reference): bool => $reference->table
                        === $table,
                )),
                globalMorphs: array_values(array_filter(
                    $globalMorphs,
                    static fn (TenantGlobalMorph $morph): bool => $morph->table
                        === $table,
                )),
            );
        }

        sort($unclassified);

        return [
            'nodes' => $nodes,
            'schemas' => $schemas,
            'global' => $global,
            'unclassified' => $unclassified,
            'schema' => $currentSchema,
        ];
    }

    /**
     * Validate the tenant root identity.
     *
     * @param array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * } $schema
     */
    protected function validateRoot(
        string $table,
        string $key,
        array $schema,
        ConnectionInterface $connection,
    ): void {
        $column = $schema['columns'][$key] ?? null;

        if (
            $column === null
            || $column['nullable']
            || $column['generated']
            || ! $this->isUuidColumn($column, $connection)
            || ! $this->hasPrimaryIndex($schema['indexes'], [$key])
        ) {
            throw MisconfigurationException::because(
                "tenant root [{$table}.{$key}] must be a non-null, non-generated UUID primary key.",
            );
        }
    }

    /**
     * Validate how each tenant-owned table is tied to its tenant.
     *
     * Every table needs a non-partial index starting with tenant_id. A table is
     * anchored by a tenant_id foreign key to the root, or by a non-null
     * same-tenant foreign key to an anchored table, whose parent already
     * guarantees the tenant exists; a table whose policy exempts it from the
     * tenant foreign key need not be anchored.
     *
     * @param array<int|string, string> $ownedTables
     * @param array<string, array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * }> $schemas
     * @param array<string, TenantTablePolicy> $policies
     */
    protected function validateOwnership(
        array $ownedTables,
        array $schemas,
        array $policies,
        string $root,
        string $rootKey,
    ): void {
        $tables = array_values(array_diff($ownedTables, [$root]));

        foreach ($tables as $table) {
            $column = $schemas[$table]['columns']['tenant_id'];

            if ($column['nullable']) {
                throw MisconfigurationException::because(
                    "tenant ownership column [{$table}.tenant_id] must be non-null.",
                );
            }

            if ($column['generated']) {
                throw MisconfigurationException::because(
                    "tenant ownership column [{$table}.tenant_id] must not be generated, because tenant archives restore it.",
                );
            }

            // Purges, exports and scoped queries filter by tenant alone, so a partial index cannot find every row.
            if (! array_any(
                $schemas[$table]['indexes'],
                static fn (array $index): bool => ! $index['partial']
                    && ($index['key_columns'][0] ?? null) === 'tenant_id',
            )) {
                throw MisconfigurationException::because(
                    "tenant-owned table [{$table}] has no non-partial index starting with tenant_id. Add one, or lead an existing composite or unique index with tenant_id, so purges, exports and tenant-scoped queries can find the tenant's rows.",
                );
            }
        }

        // Repeat until nothing changes, so a cycle of tables never anchors itself.
        $anchored = [];

        do {
            $changed = false;

            foreach ($tables as $table) {
                if (isset($anchored[$table])) {
                    continue;
                }

                foreach ($schemas[$table]['foreign_keys'] as $foreignKey) {
                    if ($this->anchors(
                        $foreignKey,
                        $schemas[$table]['columns'],
                        $anchored,
                        $root,
                        $rootKey,
                    )) {
                        $anchored[$table] = true;
                        $changed = true;

                        break;
                    }
                }
            }
        } while ($changed);

        foreach ($tables as $table) {
            if (
                ! isset($anchored[$table])
                && ! ($policies[$table]->tenantForeignKeyExempt ?? false)
            ) {
                throw MisconfigurationException::because(
                    "tenant-owned table [{$table}] is not tied to [{$root}.{$rootKey}]. Add a tenant_id foreign key with tenantUuid(), or a non-null sameTenantForeign() key to a table that is tied, with restrict, no action, or cascade actions. An append-heavy table whose writes are protected from tenant archive and purge another way may set tenantForeignKeyExempt in its table policy instead.",
                );
            }
        }
    }

    /**
     * Determine whether a foreign key ties a table to its tenant.
     *
     * Set null and set default actions could detach or redirect the key, so
     * they never anchor.
     *
     * @param array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string} $foreignKey
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}> $columns
     * @param array<string, true> $anchored
     */
    protected function anchors(
        array $foreignKey,
        array $columns,
        array $anchored,
        string $root,
        string $rootKey,
    ): bool {
        if (
            ! in_array($foreignKey['on_delete'], self::ANCHORING_ACTIONS, true)
            || ! in_array($foreignKey['on_update'], self::ANCHORING_ACTIONS, true)
        ) {
            return false;
        }

        if ($foreignKey['foreign_table'] === $root) {
            return $foreignKey['columns'] === ['tenant_id']
                && $foreignKey['foreign_columns'] === [$rootKey];
        }

        $tenantPosition = array_search(
            'tenant_id',
            $foreignKey['columns'],
            true,
        );

        return isset($anchored[$foreignKey['foreign_table']])
            && $tenantPosition !== false
            && ($foreignKey['foreign_columns'][$tenantPosition] ?? null) === 'tenant_id'
            && array_all(
                $foreignKey['columns'],
                static fn (string $column): bool => ! $columns[$column]['nullable'],
            );
    }

    /**
     * Read the projection version and file support from the same binding.
     *
     * @param class-string<TenantTableTransformer> $transformer
     * @return array{string, bool}
     */
    protected function transformerMetadata(string $table, string $transformer): array
    {
        if (! is_a($transformer, TenantTableTransformer::class, true)) {
            throw MisconfigurationException::because(
                "table transformer [{$transformer}] for [{$table}] must implement ["
                . TenantTableTransformer::class
                . '].',
            );
        }

        $instance = $this->container->make($transformer);
        $version = $instance->version();

        if (trim($version) === '') {
            throw MisconfigurationException::because(
                "table transformer [{$transformer}] for [{$table}] must return a non-empty archive projection version.",
            );
        }

        return [$version, $instance instanceof ArchivesTenantFiles];
    }

    /**
     * Validate registered policy metadata against the schema.
     *
     * @param array<string, TenantTableNode> $nodes
     * @param array<string, array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * }> $schemas
     */
    protected function validatePolicies(
        array $nodes,
        array $schemas,
        ConnectionInterface $connection,
        string $currentSchema,
        bool $forArchive,
    ): void {
        $defaultConnection = $this->config->string('database.default');
        $graphConnection = $connection->getName()
            ?? $defaultConnection;
        $prefix = $connection->getTablePrefix();
        $alwaysIdentityColumns = null;

        foreach ($nodes as $node) {
            if (
                $node->purge === PurgeStrategy::ViaModel
                && $node->purgeModel === null
            ) {
                throw MisconfigurationException::because(
                    "tenant table [{$node->table}] uses the via-model purge strategy but has no purge model.",
                );
            }

            if (
                $node->purge === PurgeStrategy::Raw
                && $node->purgeModel !== null
            ) {
                throw MisconfigurationException::because(
                    "tenant table [{$node->table}] declares a purge model for the raw purge strategy. Remove the model or use the via-model strategy.",
                );
            }

            if ($node->purgeModel !== null) {
                $model = new $node->purgeModel;

                if ($model->getTable() !== $node->table) {
                    throw MisconfigurationException::because(
                        "purge model [{$node->purgeModel}] uses table [{$model->getTable()}], not registered table [{$node->table}].",
                    );
                }

                $modelConnection = $model->getConnectionName()
                    ?? $defaultConnection;

                if ($modelConnection !== $graphConnection) {
                    throw MisconfigurationException::because(
                        "purge model [{$node->purgeModel}] effective connection [{$modelConnection}] does not match inspected graph connection [{$graphConnection}]. Use the graph connection for every via-model purge policy.",
                    );
                }
            }

            if (! $forArchive || $node->exportExcluded) {
                continue;
            }

            foreach ($schemas[$node->table]['columns'] as $columnName => $definition) {
                if (! $definition['auto_increment']) {
                    continue;
                }

                // Check key_columns (not columns) so mixed expression+column unique indexes
                // are caught, and keep partial unique indexes since they still collide on import.
                if (array_any(
                    $schemas[$node->table]['indexes'],
                    static fn (array $index): bool => ($index['primary'] || $index['unique'])
                        && in_array($columnName, $index['key_columns'], true),
                )) {
                    throw MisconfigurationException::because(
                        "exported tenant-owned table [{$node->table}] has auto-increment column [{$node->table}.{$columnName}] in a primary or unique index. Replace it with a non-incrementing portable identity and update its references, or exclude [{$node->table}] from export and address its dependencies.",
                    );
                }

                if ($connection->getDriverName() === 'pgsql') {
                    $alwaysIdentityColumns ??= $this->postgresAlwaysIdentityColumns(
                        $connection,
                        $currentSchema,
                    );

                    if (isset($alwaysIdentityColumns[$prefix . $node->table][$columnName])) {
                        throw MisconfigurationException::because(
                            "exported tenant-owned table [{$node->table}] has generated-always identity column [{$node->table}.{$columnName}], which tenant import cannot insert directly. Use GENERATED BY DEFAULT AS IDENTITY or a non-identity column, or exclude [{$node->table}] from export and address its dependencies.",
                        );
                    }
                }
            }

            $portableKey = $node->effectivePortableKey();

            if (
                $portableKey === []
                || count(array_unique($portableKey)) !== count($portableKey)
            ) {
                throw MisconfigurationException::because(
                    "portable key for [{$node->table}] must be a non-empty list of unique columns.",
                );
            }

            foreach ($portableKey as $column) {
                $definition = $schemas[$node->table]['columns'][$column]
                    ?? null;

                if ($definition === null) {
                    throw MisconfigurationException::because(
                        "portable key column [{$node->table}.{$column}] does not exist.",
                    );
                }

                if ($definition['generated']) {
                    throw MisconfigurationException::because(
                        "portable key column [{$node->table}.{$column}] must not be generated, because tenant archives leave generated columns out.",
                    );
                }

                if (
                    $definition['nullable']
                    || (
                        $node->portableKey === null
                            ? ! $this->isUuidColumn(
                                $definition,
                                $connection,
                            )
                            : ! $this->isStableIdentityColumn(
                                $definition,
                                $connection,
                            )
                    )
                ) {
                    $expected = $node->portableKey === null
                        ? 'a non-null UUID column'
                        : 'a non-null, non-incrementing UUID, string, or integer column';

                    throw MisconfigurationException::because(
                        "portable key column [{$node->table}.{$column}] must be {$expected}.",
                    );
                }
            }

            if (! $this->hasUniqueIndex(
                $schemas[$node->table]['indexes'],
                $portableKey,
            )) {
                throw MisconfigurationException::because(
                    'portable key [' . implode(', ', $portableKey)
                    . "] on [{$node->table}] must have a non-partial unique or primary index over exactly the same column set.",
                );
            }
        }
    }

    /**
     * Validate ownership boundaries and same-tenant foreign keys.
     *
     * @param array<string, TenantTableNode> $nodes
     * @param array<string, array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * }> $schemas
     * @param array<string, true> $global
     */
    protected function validateReferences(
        array $nodes,
        array $schemas,
        array $global,
        string $root,
        string $rootKey,
        bool $forArchive,
    ): void {
        foreach ($schemas as $table => $schema) {
            foreach ($schema['foreign_keys'] as $foreignKey) {
                $target = $foreignKey['foreign_table'];

                if (! isset($nodes[$table])) {
                    if (isset($nodes[$target])) {
                        throw MisconfigurationException::because(
                            "global table [{$table}] references tenant-owned table [{$target}]. Add direct tenant_id ownership to [{$table}] or remove the cross-boundary reference.",
                        );
                    }

                    continue;
                }

                if (! isset($nodes[$target])) {
                    if (! $forArchive) {
                        if (isset($global[$target])) {
                            continue;
                        }

                        throw MisconfigurationException::because(
                            "tenant-owned table [{$table}] references unknown table [{$target}]. Declare [{$target}] as a global table or add direct tenant ownership.",
                        );
                    }

                    if (
                        isset($global[$target])
                        && $this->hasGlobalReference(
                            $nodes[$table]->globalReferences,
                            $foreignKey,
                        )
                    ) {
                        continue;
                    }

                    throw MisconfigurationException::because(
                        "tenant-owned table [{$table}] references global table [{$target}] without a matching schema.global_references declaration.",
                    );
                }

                if (
                    $forArchive
                    && ! $nodes[$table]->exportExcluded
                    && $nodes[$target]->exportExcluded
                ) {
                    throw MisconfigurationException::because(
                        "exported tenant-owned table [{$table}] references export-excluded tenant-owned table [{$target}]. Export [{$target}], exclude [{$table}], remove the non-portable foreign key while retaining an unconstrained audit column, or redesign the dependency.",
                    );
                }

                if (
                    $target === $root
                    && $foreignKey['columns'] === ['tenant_id']
                    && $foreignKey['foreign_columns'] === [$rootKey]
                ) {
                    continue;
                }

                $tenantPosition = array_search(
                    'tenant_id',
                    $foreignKey['columns'],
                    true,
                );

                if (
                    $tenantPosition === false
                    || ($foreignKey['foreign_columns'][$tenantPosition] ?? null)
                        !== 'tenant_id'
                ) {
                    throw MisconfigurationException::because(
                        "foreign key from tenant-owned [{$table}] to [{$target}] must include tenant_id on both sides. Use sameTenantForeign().",
                    );
                }

                if (! $this->hasUniqueIndex(
                    $schemas[$target]['indexes'],
                    $foreignKey['foreign_columns'],
                )) {
                    throw MisconfigurationException::because(
                        "foreign key from [{$table}] targets [{$target}] columns ["
                        . implode(', ', $foreignKey['foreign_columns'])
                        . '] without a non-partial unique or primary index over exactly the same column set.',
                    );
                }

                if (
                    $target === $nodes[$table]->table
                    && $this->nullableReferenceColumns(
                        $foreignKey,
                        $schema['columns'],
                    ) === []
                ) {
                    throw MisconfigurationException::because(
                        "self-reference on tenant-owned table [{$table}] must be nullable, without generated columns, so purge and import can break stored cycles safely.",
                    );
                }
            }
        }
    }

    /**
     * Reject external inbound foreign keys and PostgreSQL partition-local foreign keys involving tenant-owned tables.
     *
     * @param array<int|string, string> $ownedTables
     * @param array<string, string> $inPrefixTables
     * @param array<string, true> $outOfPrefixTables
     * @param array<string, string> $declaredPhysicalTables
     */
    protected function validateExternalAndPartitionReferences(
        ConnectionInterface $connection,
        string $currentSchema,
        string $prefix,
        array $ownedTables,
        array $inPrefixTables,
        array $outOfPrefixTables,
        array $declaredPhysicalTables,
    ): void {
        $ownedPhysicalTables = [];

        foreach ($ownedTables as $table) {
            $ownedPhysicalTables[$prefix . $table] = $table;
        }

        $driver = $connection->getDriverName();
        $rows = match ($driver) {
            'pgsql' => $connection->selectFromWriteConnection(
                <<<'SQL'
                with recursive managed_relations (oid, root_table, is_leaf) as (
                    select c.oid, c.relname, false
                    from pg_catalog.pg_class c
                    join pg_catalog.pg_namespace n on n.oid = c.relnamespace
                    where n.nspname = ? and c.relkind in ('r', 'p') and not c.relispartition
                    union all
                    select child.oid, mr.root_table, true
                    from pg_catalog.pg_inherits i
                    join managed_relations mr on mr.oid = i.inhparent
                    join pg_catalog.pg_class child on child.oid = i.inhrelid
                    where child.relispartition
                )
                select distinct
                    tn.nspname as source_schema,
                    tc.relname as source_table,
                    sr.root_table as source_root_table,
                    tr.root_table as foreign_table,
                    case when tr.is_leaf then 1 else 0 end as targets_partition
                from pg_catalog.pg_constraint c
                left join managed_relations sr on sr.oid = c.conrelid and sr.is_leaf
                left join managed_relations tr on tr.oid = c.confrelid
                join pg_catalog.pg_class tc on tc.oid = c.conrelid
                join pg_catalog.pg_namespace tn on tn.oid = tc.relnamespace
                where c.contype = 'f' and c.conislocal and (sr.oid is not null or tr.oid is not null)
                SQL,
                [$currentSchema],
            ),
            'mysql', 'mariadb' => $connection->selectFromWriteConnection(
                <<<'SQL'
                select distinct
                    table_schema as `source_schema`,
                    table_name as `source_table`,
                    null as `source_root_table`,
                    referenced_table_name as `foreign_table`,
                    0 as `targets_partition`
                from information_schema.key_column_usage
                where referenced_table_schema = ? and referenced_table_name is not null
                SQL,
                [$currentSchema],
            ),
            'sqlite' => $outOfPrefixTables === []
                ? []
                : $connection->selectFromWriteConnection(
                    'select \'main\' as source_schema, m.name as source_table, null as source_root_table, f."table" as foreign_table, 0 as targets_partition from main.sqlite_master m join pragma_foreign_key_list(m.name, \'main\') f where m.type = \'table\'',
                ),
            default => [],
        };

        foreach ($rows as $row) {
            $sourceSchema = (string) $row->source_schema;
            $sourceTable = (string) $row->source_table;
            $sourceRoot = $row->source_root_table !== null ? (string) $row->source_root_table : null;
            $foreignTable = $row->foreign_table !== null ? (string) $row->foreign_table : null;
            $targetsPartition = (int) $row->targets_partition === 1;
            $sourceLabel = $sourceSchema === $currentSchema ? $sourceTable : "{$sourceSchema}.{$sourceTable}";

            if ($sourceRoot !== null && isset($ownedPhysicalTables[$sourceRoot])) {
                $sourceLogical = $ownedPhysicalTables[$sourceRoot];

                throw MisconfigurationException::because(
                    "partition [{$sourceLabel}] of tenant-owned table [{$sourceLogical}] declares a local foreign key. Declare foreign keys on parent table [{$sourceLogical}] instead.",
                );
            }

            if ($foreignTable === null) {
                continue;
            }

            if ($driver === 'sqlite') {
                if (! isset($outOfPrefixTables[$sourceTable])) {
                    continue;
                }

                $foreignTable = $this->resolvePhysicalForeignTable($foreignTable, $prefix, 'sqlite', $declaredPhysicalTables);
            }

            if (! isset($ownedPhysicalTables[$foreignTable])) {
                continue;
            }

            $targetLogical = $ownedPhysicalTables[$foreignTable];

            if ($targetsPartition) {
                if ($sourceSchema === $currentSchema && isset($inPrefixTables[$sourceTable])) {
                    $logicalSource = $this->logicalTable($sourceTable, $prefix);

                    throw MisconfigurationException::because(
                        "table [{$logicalSource}] references a partition of tenant-owned table [{$targetLogical}]. Reference [{$targetLogical}] instead of its partition or remove the cross-boundary foreign key.",
                    );
                }

                throw MisconfigurationException::because(
                    "external table [{$sourceLabel}] references a partition of tenant-owned table [{$targetLogical}]. Remove the cross-boundary foreign key or manage [{$sourceLabel}] within the tenancy schema.",
                );
            }

            if ($sourceSchema === $currentSchema && isset($inPrefixTables[$sourceTable])) {
                continue;
            }

            throw MisconfigurationException::because(
                "external table [{$sourceLabel}] references tenant-owned table [{$targetLogical}]. Remove the cross-boundary foreign key or manage [{$sourceLabel}] within the tenancy schema.",
            );
        }
    }

    /**
     * Return nodes in parent-first topological order.
     *
     * @param array<string, TenantTableNode> $nodes
     * @param array<string, array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * }> $schemas
     * @return list<TenantTableNode>
     */
    protected function sortNodes(array $nodes, array $schemas): array
    {
        ksort($nodes);

        $dependencies = $this->dependencies($nodes, $schemas);
        $deferredReferences = [];

        foreach ($nodes as $table => $node) {
            $deferredReferences[$table] = $node->deferredReferences;
        }

        $tableNames = array_column($nodes, 'table');

        while (true) {
            $orderedTables = $this->topologicalOrder(
                $tableNames,
                $dependencies,
            );

            if (count($orderedTables) === count($nodes)) {
                break;
            }

            $cycle = $this->dependencyCycle(
                $tableNames,
                $dependencies,
            );
            $candidates = [];

            foreach ($cycle as $edge) {
                $references = $dependencies[$edge['parent']][$edge['child']];

                if (array_all(
                    $references,
                    static fn (array $columns): bool => $columns !== [],
                )) {
                    $candidates[] = $edge;
                }
            }

            usort(
                $candidates,
                static fn (array $left, array $right): int => [
                    $left['parent'],
                    $left['child'],
                ] <=> [
                    $right['parent'],
                    $right['child'],
                ],
            );

            if ($candidates === []) {
                $cycleTables = [];

                foreach ($cycle as $edge) {
                    $cycleTables[] = $edge['parent'];
                    $cycleTables[] = $edge['child'];
                }

                $cycleTables = array_values(array_unique($cycleTables));
                sort($cycleTables);

                throw MisconfigurationException::because(
                    'tenant-owned tables contain a non-breakable foreign-key cycle: '
                    . implode(', ', $cycleTables)
                    . '. Make every foreign key in one cycle direction nullable and free of generated columns, or redesign the schema.',
                );
            }

            $candidate = $candidates[0];
            $references = $dependencies[$candidate['parent']][$candidate['child']];

            foreach ($references as $columns) {
                $deferredReferences[$candidate['child']][] = $columns;
            }

            unset(
                $dependencies[$candidate['parent']][$candidate['child']],
            );
        }

        return array_map(
            fn (string $table): TenantTableNode => $nodes[$table]
                ->withDeferredReferences($this->canonicalReferences(
                    $deferredReferences[$table],
                )),
            $orderedTables,
        );
    }

    /**
     * Return grouped parent-to-child dependencies.
     *
     * Each grouped value contains the nullable source columns for one foreign
     * key. An empty list marks a foreign key that cannot be deferred.
     *
     * @param array<string, TenantTableNode> $nodes
     * @param array<string, array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * }> $schemas
     * @return array<string, array<string, list<list<string>>>>
     */
    protected function dependencies(array $nodes, array $schemas): array
    {
        $dependencies = [];

        foreach ($nodes as $node) {
            $child = $node->table;
            $foreignKeys = $schemas[$child]['foreign_keys'];
            usort(
                $foreignKeys,
                fn (array $left, array $right): int => $this->foreignKeyIdentity(
                    $left,
                ) <=> $this->foreignKeyIdentity($right),
            );

            foreach ($foreignKeys as $foreignKey) {
                $parent = $foreignKey['foreign_table'];

                if (! isset($nodes[$parent]) || $parent === $child) {
                    continue;
                }

                $dependencies[$parent][$child][] = $this
                    ->nullableReferenceColumns(
                        $foreignKey,
                        $schemas[$child]['columns'],
                    );
            }
        }

        ksort($dependencies);

        foreach ($dependencies as &$children) {
            ksort($children);

            foreach ($children as &$references) {
                $references = $this->canonicalReferences(
                    $references,
                    keepEmpty: true,
                );
            }
        }

        unset($children, $references);

        return $dependencies;
    }

    /**
     * Return a parent-first order for the active dependencies.
     *
     * @param list<string> $tables
     * @param array<string, array<string, list<list<string>>>> $dependencies
     * @return list<string>
     */
    protected function topologicalOrder(
        array $tables,
        array $dependencies,
    ): array {
        sort($tables);
        $parentsRemaining = array_fill_keys($tables, 0);

        foreach ($dependencies as $children) {
            foreach (array_keys($children) as $child) {
                ++$parentsRemaining[$child];
            }
        }

        $ready = array_values(array_filter(
            $tables,
            static fn (string $table): bool => $parentsRemaining[$table] === 0,
        ));
        $ordered = [];

        while ($ready !== []) {
            $table = array_shift($ready);
            $ordered[] = $table;

            foreach (array_keys($dependencies[$table] ?? []) as $child) {
                $child = (string) $child;
                --$parentsRemaining[$child];

                if ($parentsRemaining[$child] === 0) {
                    $ready[] = $child;
                    sort($ready);
                }
            }
        }

        return $ordered;
    }

    /**
     * Return one deterministic dependency cycle.
     *
     * @param list<string> $tables
     * @param array<string, array<string, list<list<string>>>> $dependencies
     * @return list<array{parent: string, child: string}>
     */
    protected function dependencyCycle(
        array $tables,
        array $dependencies,
    ): array {
        sort($tables);
        $states = [];
        $path = [];
        $positions = [];

        foreach ($tables as $table) {
            if (($states[$table] ?? 0) !== 0) {
                continue;
            }

            $cycle = $this->findDependencyCycle(
                $table,
                $dependencies,
                $states,
                $path,
                $positions,
            );

            if ($cycle !== []) {
                return $cycle;
            }
        }

        throw new LogicException(
            'Unable to locate the foreign-key cycle reported by topological sorting.',
        );
    }

    /**
     * Search one dependency branch for a cycle.
     *
     * @param array<string, array<string, list<list<string>>>> $dependencies
     * @param array<string, int> $states
     * @param list<string> $path
     * @param array<string, int> $positions
     * @return list<array{parent: string, child: string}>
     */
    protected function findDependencyCycle(
        string $table,
        array $dependencies,
        array &$states,
        array &$path,
        array &$positions,
    ): array {
        $states[$table] = 1;
        $positions[$table] = count($path);
        $path[] = $table;
        $children = array_keys($dependencies[$table] ?? []);
        sort($children);

        foreach ($children as $child) {
            $child = (string) $child;
            if (($states[$child] ?? 0) === 0) {
                $cycle = $this->findDependencyCycle(
                    $child,
                    $dependencies,
                    $states,
                    $path,
                    $positions,
                );

                if ($cycle !== []) {
                    return $cycle;
                }

                continue;
            }

            if ($states[$child] !== 1) {
                continue;
            }

            $cycle = [];
            $start = $positions[$child];

            for ($index = $start; $index < count($path) - 1; ++$index) {
                $cycle[] = [
                    'parent' => $path[$index],
                    'child' => $path[$index + 1],
                ];
            }

            $cycle[] = [
                'parent' => $table,
                'child' => $child,
            ];

            return $cycle;
        }

        array_pop($path);
        unset($positions[$table]);
        $states[$table] = 2;

        return [];
    }

    /**
     * Return normalized column metadata keyed by column name.
     *
     * @return array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>
     */
    protected function columns(Builder $schema, string $table): array
    {
        $columns = [];

        foreach ($schema->getColumns($table) as $column) {
            $columns[$column['name']] = [
                'name' => $column['name'],
                'type' => $column['type'],
                'type_name' => $column['type_name'],
                'nullable' => $column['nullable'],
                'auto_increment' => $column['auto_increment'],
                'generated' => $column['generation'] !== null,
            ];
        }

        ksort($columns);

        return $columns;
    }

    /**
     * Return normalized foreign-key metadata.
     *
     * @param array<string, string> $declaredPhysicalTables
     * @param array<string, true> $nonLocalForeignKeys
     * @return list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     */
    protected function foreignKeys(
        Builder $schema,
        string $table,
        string $prefix,
        string $currentSchema,
        string $driver,
        bool $isOwned,
        array $declaredPhysicalTables,
        array $nonLocalForeignKeys,
    ): array {
        $foreignKeys = [];

        foreach ($schema->getForeignKeys($table) as $foreignKey) {
            if ($driver === 'pgsql' && $foreignKey['name'] !== null && isset($nonLocalForeignKeys[$foreignKey['name']])) {
                continue;
            }

            $foreignSchema = $foreignKey['foreign_schema'];
            $isExternalSchema = $foreignSchema !== null
                && $foreignSchema !== ''
                && $foreignSchema !== $currentSchema;
            $foreignTable = $isExternalSchema
                ? $foreignKey['foreign_table']
                : $this->resolvePhysicalForeignTable(
                    $foreignKey['foreign_table'],
                    $prefix,
                    $driver,
                    $declaredPhysicalTables,
                );
            $isOutOfPrefix = $prefix !== '' && ! str_starts_with($foreignTable, $prefix);

            if ($isExternalSchema || $isOutOfPrefix) {
                if ($isOwned) {
                    if ($isExternalSchema) {
                        throw MisconfigurationException::because(
                            "tenant-owned table [{$table}] has a foreign key to external-schema table [{$foreignSchema}.{$foreignTable}] outside schema [{$currentSchema}].",
                        );
                    }

                    throw MisconfigurationException::because(
                        "tenant-owned table [{$table}] has a foreign key to out-of-prefix table [{$foreignTable}] outside connection prefix [{$prefix}].",
                    );
                }

                continue;
            }

            $foreignKeys[] = [
                'columns' => $foreignKey['columns'],
                'foreign_table' => $this->logicalTable(
                    $foreignTable,
                    $prefix,
                ),
                'foreign_columns' => $foreignKey['foreign_columns'],
                'on_update' => $foreignKey['on_update'],
                'on_delete' => $foreignKey['on_delete'],
            ];
        }

        return $foreignKeys;
    }

    /**
     * Resolve a foreign-key target to its declared physical table name on SQLite.
     *
     * @param array<string, string> $declaredPhysicalTables
     */
    protected function resolvePhysicalForeignTable(
        string $foreignTable,
        string $prefix,
        string $driver,
        array $declaredPhysicalTables,
    ): string {
        if ($driver !== 'sqlite') {
            return $foreignTable;
        }

        return $declaredPhysicalTables[strtolower($foreignTable)]
            ?? $this->normalizePhysicalTablePrefix($foreignTable, $prefix, $driver);
    }

    /**
     * Return nullable columns that can break a foreign-key reference.
     *
     * A reference through a generated column cannot be broken: import cannot
     * write it, and restoring the reference reads every column from the archive.
     *
     * @param array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string} $foreignKey
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}> $definitions
     * @return list<string>
     */
    protected function nullableReferenceColumns(
        array $foreignKey,
        array $definitions,
    ): array {
        foreach ($foreignKey['columns'] as $column) {
            if ($definitions[$column]['generated'] ?? false) {
                return [];
            }
        }

        $columns = array_values(array_filter(
            $foreignKey['columns'],
            static fn (string $column): bool => $column !== 'tenant_id'
                && ($definitions[$column]['nullable'] ?? false),
        ));

        sort($columns);

        return $columns;
    }

    /**
     * Return a canonical foreign-key identity.
     *
     * @param array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string} $foreignKey
     */
    protected function foreignKeyIdentity(array $foreignKey): string
    {
        return $foreignKey['foreign_table']
            . "\0"
            . implode("\0", $foreignKey['columns'])
            . "\0"
            . implode("\0", $foreignKey['foreign_columns']);
    }

    /**
     * Return canonical unique deferred-reference column lists.
     *
     * @param list<list<string>> $references
     * @return list<list<string>>
     */
    protected function canonicalReferences(
        array $references,
        bool $keepEmpty = false,
    ): array {
        $canonical = [];

        foreach ($references as $columns) {
            sort($columns);

            if ($columns === [] && ! $keepEmpty) {
                continue;
            }

            $canonical[implode("\0", $columns)] = $columns;
        }

        ksort($canonical);

        return array_values($canonical);
    }

    /**
     * Determine whether a column has the framework's UUID schema shape.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool} $column
     */
    protected function isUuidColumn(
        array $column,
        ConnectionInterface $connection,
    ): bool {
        $typeName = strtolower($column['type_name']);
        $type = strtolower($column['type']);

        if ($typeName === 'uuid') {
            return true;
        }

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $type === 'char(36)';
        }

        // SQLite compiles uuid() to varchar and exposes no distinguishing metadata.
        return $connection->getDriverName() === 'sqlite'
            && $typeName === 'varchar';
    }

    /**
     * Determine whether a column can retain its identity across databases.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool} $column
     */
    protected function isStableIdentityColumn(
        array $column,
        ConnectionInterface $connection,
    ): bool {
        if ($this->isUuidColumn($column, $connection)) {
            return true;
        }

        if ($this->isStringColumn($column)) {
            return true;
        }

        return in_array(strtolower($column['type_name']), [
            'bigint',
            'int',
            'int2',
            'int4',
            'int8',
            'integer',
            'mediumint',
            'smallint',
            'tinyint',
        ], true);
    }

    /**
     * Determine whether a unique or primary key covers exactly these columns.
     *
     * A partial unique index leaves the rows outside its condition free to
     * repeat the key, so it never counts.
     *
     * @param list<array{name: string, columns: list<string>, type: mixed, unique: bool, primary: bool, partial: bool}> $indexes
     * @param list<string> $columns
     */
    protected function hasUniqueIndex(array $indexes, array $columns): bool
    {
        sort($columns);

        foreach ($indexes as $index) {
            if ((! $index['unique'] && ! $index['primary']) || $index['partial']) {
                continue;
            }

            $indexColumns = $index['columns'];
            sort($indexColumns);

            if ($indexColumns === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the exact primary key exists.
     *
     * The tenant root is single-column; composite root semantics need separate derivation.
     *
     * @param list<array{name: string, columns: list<string>, type: mixed, unique: bool, primary: bool, partial: bool}> $indexes
     * @param list<string> $columns
     */
    protected function hasPrimaryIndex(array $indexes, array $columns): bool
    {
        foreach ($indexes as $index) {
            if ($index['primary'] && $index['columns'] === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether an exact foreign key exists.
     *
     * @param list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}> $foreignKeys
     * @param list<string> $columns
     * @param list<string> $foreignColumns
     */
    protected function hasForeignKey(
        array $foreignKeys,
        array $columns,
        string $foreignTable,
        array $foreignColumns,
    ): bool {
        foreach ($foreignKeys as $foreignKey) {
            if (
                $foreignKey['columns'] === $columns
                && $foreignKey['foreign_table'] === $foreignTable
                && $foreignKey['foreign_columns'] === $foreignColumns
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a global foreign key is declared exactly.
     *
     * @param list<TenantGlobalReference> $references
     * @param array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string} $foreignKey
     */
    protected function hasGlobalReference(
        array $references,
        array $foreignKey,
    ): bool {
        foreach ($references as $reference) {
            if (
                $reference->columns === $foreignKey['columns']
                && $reference->foreignTable
                    === $foreignKey['foreign_table']
                && $reference->foreignColumns
                    === $foreignKey['foreign_columns']
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return validated configured and registered global table declarations.
     *
     * @return array<string, true>
     */
    protected function globalTables(): array
    {
        $tables = [];

        foreach ($this->config->array('tenancy.schema.global_tables') as $table) {
            if (! is_string($table) || $table === '') {
                throw MisconfigurationException::because(
                    'schema.global_tables must contain non-empty table names.',
                );
            }

            $tables[$table] = true;
        }

        foreach ($this->policies->globalTables() as $table) {
            $tables[$table] = true;
        }

        return $tables;
    }

    /**
     * Return validated global-reference declarations.
     *
     * @param array<string, array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * }> $schemas
     * @param array<int|string, string> $ownedTables
     * @param array<string, true> $globalTables
     * @return list<TenantGlobalReference>
     */
    protected function globalReferences(
        array $schemas,
        array $ownedTables,
        array $globalTables,
        ConnectionInterface $connection,
    ): array {
        $references = [];
        $referenceOwners = [];
        $entries = [];

        foreach ($this->config->array('tenancy.schema.global_references') as $reference) {
            $entries[] = [
                'owner' => 'config',
                'reference' => $reference,
                'optional' => false,
            ];
        }

        foreach ($this->policies->globalReferences() as $registered) {
            $entries[] = [
                'owner' => $registered['owner'],
                'reference' => $registered['reference'],
                'optional' => $registered['optional'],
            ];
        }

        foreach ($entries as $entry) {
            $owner = $entry['owner'];
            $reference = $entry['reference'];
            $optional = $entry['optional'];
            $compatibilityColumns = is_array($reference)
                ? ($reference['compatibility_columns'] ?? [])
                : null;

            if (
                ! is_array($reference)
                || ! $this->validColumnList($reference['columns'] ?? null)
                || ! $this->validColumnList(
                    $reference['foreign_columns'] ?? null,
                )
                || count($reference['columns']) !== count($reference['foreign_columns'])
                || ! is_string($reference['table'] ?? null)
                || $reference['table'] === ''
                || ! is_string($reference['foreign_table'] ?? null)
                || $reference['foreign_table'] === ''
                || ! $this->validOptionalColumnList(
                    $compatibilityColumns,
                )
            ) {
                throw MisconfigurationException::because(
                    'each schema.global_references entry must declare table, columns, foreign_table, foreign_columns of equal length, and an optional compatibility_columns list.',
                );
            }

            sort($compatibilityColumns);
            $table = $reference['table'];
            $columns = $reference['columns'];
            $foreignTable = $reference['foreign_table'];
            $foreignColumns = $reference['foreign_columns'];

            if ($optional && ! isset($schemas[$table])) {
                continue;
            }

            if (! isset($ownedTables[$table])) {
                throw MisconfigurationException::because(
                    "global reference source [{$table}] must be a tenant-owned table.",
                );
            }

            if (
                ! isset($globalTables[$foreignTable])
                || ! isset($schemas[$foreignTable])
            ) {
                throw MisconfigurationException::because(
                    "global reference target [{$foreignTable}] must be an existing table declared as a global table.",
                );
            }

            if (! $this->hasForeignKey(
                $schemas[$table]['foreign_keys'],
                $columns,
                $foreignTable,
                $foreignColumns,
            )) {
                throw MisconfigurationException::because(
                    "global reference from [{$table}] to [{$foreignTable}] does not match a real foreign key.",
                );
            }

            foreach ($foreignColumns as $column) {
                $definition = $schemas[$foreignTable]['columns'][$column]
                    ?? null;

                if (
                    $definition === null
                    || $definition['nullable']
                    || $definition['auto_increment']
                    || ! $this->isStableIdentityColumn(
                        $definition,
                        $connection,
                    )
                ) {
                    throw MisconfigurationException::because(
                        "global reference identity [{$foreignTable}.{$column}] must be a non-null, non-incrementing UUID, string, or integer column.",
                    );
                }
            }

            if (! $this->hasUniqueIndex(
                $schemas[$foreignTable]['indexes'],
                $foreignColumns,
            )) {
                throw MisconfigurationException::because(
                    "global reference target [{$foreignTable}] columns ["
                    . implode(', ', $foreignColumns)
                    . '] must have a non-partial unique or primary index over exactly the same column set.',
                );
            }

            $this->validateCompatibilityColumns(
                $foreignTable,
                $compatibilityColumns,
                $schemas[$foreignTable]['columns'],
            );

            $declaration = new TenantGlobalReference(
                table: $table,
                columns: $columns,
                foreignTable: $foreignTable,
                foreignColumns: $foreignColumns,
                compatibilityColumns: $compatibilityColumns,
                targetIdentityColumns: $this->archiveColumnMetadata(
                    $schemas[$foreignTable]['columns'],
                    $foreignColumns,
                ),
                targetCompatibilityColumns: $this->archiveColumnMetadata(
                    $schemas[$foreignTable]['columns'],
                    $compatibilityColumns,
                ),
            );

            foreach ($references as $index => $registered) {
                if (
                    $registered->table === $declaration->table
                    && $registered->columns === $declaration->columns
                    && $registered->foreignTable === $declaration->foreignTable
                    && $registered->foreignColumns === $declaration->foreignColumns
                ) {
                    throw MisconfigurationException::because(
                        "global reference from [{$declaration->table}] columns ["
                        . implode(', ', $declaration->columns)
                        . "] is declared more than once (by [{$referenceOwners[$index]}] and [{$owner}]).",
                    );
                }
            }

            $references[] = $declaration;
            $referenceOwners[] = $owner;
        }

        return $references;
    }

    /**
     * Return validated global-morph declarations.
     *
     * @param array<string, array{
     *     columns: array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}>,
     *     indexes: list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: mixed, unique: bool, primary: bool, partial: bool}>,
     *     foreign_keys: list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     * }> $schemas
     * @param array<int|string, string> $ownedTables
     * @param array<string, true> $globalTables
     * @return list<TenantGlobalMorph>
     */
    protected function globalMorphs(
        array $schemas,
        array $ownedTables,
        array $globalTables,
        ConnectionInterface $connection,
    ): array {
        $morphs = [];
        $morphOwners = [];

        /** @var array<string, array{target_table: string, target_key: string, compatibility_columns: list<string>}> $aliasTargets */
        $aliasTargets = [];
        /** @var array<string, string> $aliasOwners */
        $aliasOwners = [];
        $entries = [];

        foreach ($this->config->array('tenancy.schema.global_morphs') as $morph) {
            $entries[] = [
                'owner' => 'config',
                'morph' => $morph,
                'optional' => false,
            ];
        }

        foreach ($this->policies->globalMorphs() as $registered) {
            $entries[] = [
                'owner' => $registered['owner'],
                'morph' => $registered['morph'],
                'optional' => $registered['optional'],
            ];
        }

        foreach ($entries as $entry) {
            $owner = $entry['owner'];
            $morph = $entry['morph'];
            $optional = $entry['optional'];
            $compatibilityColumns = is_array($morph)
                ? ($morph['compatibility_columns'] ?? [])
                : null;

            if (
                ! is_array($morph)
                || ! is_string($morph['table'] ?? null)
                || $morph['table'] === ''
                || ! is_string($morph['morph'] ?? null)
                || $morph['morph'] === ''
                || ! is_string($morph['alias'] ?? null)
                || $morph['alias'] === ''
                || ! is_string($morph['target_table'] ?? null)
                || $morph['target_table'] === ''
                || ! is_string($morph['target_key'] ?? null)
                || $morph['target_key'] === ''
                || ! $this->validOptionalColumnList(
                    $compatibilityColumns,
                )
            ) {
                throw MisconfigurationException::because(
                    'each schema.global_morphs entry must declare table, morph, alias, target_table, target_key, and an optional compatibility_columns list.',
                );
            }

            sort($compatibilityColumns);
            $table = $morph['table'];
            $morphName = $morph['morph'];
            $alias = $morph['alias'];
            $targetTable = $morph['target_table'];
            $targetKey = $morph['target_key'];
            $typeColumn = "{$morphName}_type";
            $idColumn = "{$morphName}_id";

            if ($optional && ! isset($schemas[$table])) {
                continue;
            }

            if (! isset($ownedTables[$table])) {
                throw MisconfigurationException::because(
                    "global morph source [{$table}] must be a tenant-owned table.",
                );
            }

            if (
                ! isset($globalTables[$targetTable])
                || ! isset($schemas[$targetTable])
            ) {
                throw MisconfigurationException::because(
                    "global morph target [{$targetTable}] must be an existing table declared as a global table.",
                );
            }

            $type = $schemas[$table]['columns'][$typeColumn]
                ?? null;
            $id = $schemas[$table]['columns'][$idColumn]
                ?? null;

            if (
                $type === null
                || ! $this->isStringColumn($type)
                || $id === null
                || ! $this->isUuidColumn($id, $connection)
            ) {
                throw MisconfigurationException::because(
                    "global morph [{$table}.{$morphName}] must use uuidMorphs() or nullableUuidMorphs().",
                );
            }

            if ($type['nullable'] !== $id['nullable']) {
                throw MisconfigurationException::because(
                    "global morph columns [{$typeColumn}] and [{$idColumn}] on [{$table}] must both be nullable or both be non-null.",
                );
            }

            $target = $schemas[$targetTable]['columns'][$targetKey]
                ?? null;

            if (
                $target === null
                || $target['nullable']
                || $target['auto_increment']
                || ! $this->isUuidColumn($target, $connection)
                || ! $this->hasUniqueIndex(
                    $schemas[$targetTable]['indexes'],
                    [$targetKey],
                )
            ) {
                throw MisconfigurationException::because(
                    "global morph target [{$targetTable}.{$targetKey}] must be a non-null UUID with a non-partial unique or primary index.",
                );
            }

            $this->validateCompatibilityColumns(
                $targetTable,
                $compatibilityColumns,
                $schemas[$targetTable]['columns'],
            );

            $declaration = new TenantGlobalMorph(
                table: $table,
                morph: $morphName,
                alias: $alias,
                targetTable: $targetTable,
                targetKey: $targetKey,
                compatibilityColumns: $compatibilityColumns,
                targetKeyMetadata: $this->archiveColumnMetadata(
                    $schemas[$targetTable]['columns'],
                    [$targetKey],
                )[$targetKey],
                targetCompatibilityColumns: $this->archiveColumnMetadata(
                    $schemas[$targetTable]['columns'],
                    $compatibilityColumns,
                ),
            );

            foreach ($morphs as $index => $registered) {
                if (
                    $registered->table === $declaration->table
                    && $registered->morph === $declaration->morph
                    && $registered->alias === $declaration->alias
                ) {
                    throw MisconfigurationException::because(
                        "global morph [{$declaration->table}.{$declaration->morph}] alias [{$declaration->alias}] is declared more than once (by [{$morphOwners[$index]}] and [{$owner}]).",
                    );
                }
            }

            $targetIdentity = [
                'target_table' => $declaration->targetTable,
                'target_key' => $declaration->targetKey,
                'compatibility_columns' => $declaration->compatibilityColumns,
            ];

            if (
                isset($aliasTargets[$declaration->alias])
                && $aliasTargets[$declaration->alias] !== $targetIdentity
            ) {
                throw MisconfigurationException::because(
                    "global morph alias [{$declaration->alias}] maps to conflicting targets (declared by [{$aliasOwners[$declaration->alias]}] and [{$owner}]). Each alias must have one target table, key, and compatibility column list.",
                );
            }

            $aliasTargets[$declaration->alias] = $targetIdentity;
            $aliasOwners[$declaration->alias] = $owner;
            $morphs[] = $declaration;
            $morphOwners[] = $owner;
        }

        return $morphs;
    }

    /**
     * Validate compatibility columns against their target table.
     *
     * @param list<string> $columns
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}> $definitions
     */
    protected function validateCompatibilityColumns(
        string $table,
        array $columns,
        array $definitions,
    ): void {
        foreach ($columns as $column) {
            if (! isset($definitions[$column])) {
                throw MisconfigurationException::because(
                    "compatibility column [{$table}.{$column}] does not exist.",
                );
            }
        }
    }

    /**
     * Return canonical archive metadata for selected columns.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool}> $definitions
     * @param list<string> $columns
     * @return array<string, array{name: string, type: string, type_name: string, nullable: bool}>
     */
    protected function archiveColumnMetadata(
        array $definitions,
        array $columns,
    ): array {
        $metadata = [];

        foreach ($columns as $column) {
            $definition = $definitions[$column];
            $metadata[$column] = [
                'name' => $definition['name'],
                'type' => $definition['type'],
                'type_name' => $definition['type_name'],
                'nullable' => $definition['nullable'],
            ];
        }

        ksort($metadata);

        return $metadata;
    }

    /**
     * Determine whether a column stores a string identity or morph alias.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool, auto_increment: bool, generated: bool} $column
     */
    protected function isStringColumn(array $column): bool
    {
        return in_array(strtolower($column['type_name']), [
            'bpchar',
            'char',
            'text',
            'varchar',
        ], true);
    }

    /**
     * Determine whether a value is a non-empty unique column-name list.
     */
    protected function validColumnList(mixed $value): bool
    {
        return is_array($value)
            && array_is_list($value)
            && $value !== []
            && array_all(
                $value,
                static fn (mixed $column): bool => is_string($column)
                    && $column !== '',
            )
            && count(array_unique($value)) === count($value);
    }

    /**
     * Determine whether a value is a unique column-name list.
     */
    protected function validOptionalColumnList(mixed $value): bool
    {
        return $value === [] || $this->validColumnList($value);
    }

    /**
     * Create the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        /** @var class-string<Tenant> $class */
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }

    /**
     * Normalize a SQLite physical table name's matching ASCII prefix to the configured spelling.
     */
    protected function normalizePhysicalTablePrefix(string $table, string $prefix, string $driver): string
    {
        if ($driver === 'sqlite' && $prefix !== '' && strncasecmp($table, $prefix, strlen($prefix)) === 0) {
            return $prefix . substr($table, strlen($prefix));
        }

        return $table;
    }

    /**
     * Return an unprefixed logical table name.
     */
    protected function logicalTable(string $table, string $prefix): string
    {
        return $prefix !== '' && str_starts_with($table, $prefix)
            ? substr($table, strlen($prefix))
            : $table;
    }
}
