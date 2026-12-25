<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Mutations\MutationInfo;
use Hypervel\ClickHouse\Mutations\MutationResult;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Schema\Metadata\ColumnInfo;
use Hypervel\ClickHouse\Schema\Metadata\DictionaryInfo;
use Hypervel\ClickHouse\Schema\Metadata\ProjectionInfo;
use Hypervel\ClickHouse\Schema\Metadata\SkipIndexInfo;
use Hypervel\ClickHouse\Schema\Metadata\TableInfo;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Connection as BaseConnection;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Query\Expression as QueryExpression;
use Hypervel\Database\Schema\Blueprint as BaseBlueprint;
use Hypervel\Database\Schema\Builder as BaseBuilder;
use Hypervel\Database\Schema\Grammars\Grammar as BaseGrammar;
use Hypervel\Support\Collection;
use Hypervel\Support\Sleep;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;

use function array_column;
use function array_combine;
use function array_map;
use function array_replace;
use function array_reverse;
use function ceil;
use function compact;
use function hrtime;
use function in_array;
use function min;

class Builder extends BaseBuilder implements Transient
{
    /** @var Connection */
    protected BaseConnection $connection;

    /** @var Grammar */
    protected BaseGrammar $grammar;

    protected ?string $cluster;

    protected ?int $timeout = null;

    /**
     * Capture the schema policy for this caller-owned builder.
     */
    public function __construct(BaseConnection $connection)
    {
        parent::__construct($connection);

        $this->cluster = $connection->getConfig('cluster');
    }

    /**
     * Execute schema commands on the configured or explicitly selected cluster.
     */
    public function onCluster(?string $cluster = null): static
    {
        $this->cluster = $cluster ?? $this->connection->getConfig('cluster')
            ?? throw new InvalidArgumentException('No ClickHouse cluster is configured for this connection.');

        return $this;
    }

    /**
     * Execute schema commands only on the selected server.
     */
    public function withoutCluster(): static
    {
        $this->cluster = null;

        return $this;
    }

    /**
     * Set the execution timeout in seconds, or restore the connection default.
     */
    public function timeout(?int $seconds): static
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Timeout must be greater than zero.');
        }

        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Create a database with the native schema completion policy.
     */
    public function createDatabase(string $name): bool
    {
        $this->executeStatements([$this->grammar->compileCreateDatabase($name, $this->cluster)]);

        return true;
    }

    /**
     * Drop a database and await its schema operations.
     */
    public function dropDatabaseIfExists(string $name): bool
    {
        $this->executeStatements([$this->grammar->compileDropDatabaseIfExists($name, $this->cluster)]);

        return true;
    }

    /**
     * Create an acknowledged migration ledger independently of the application table engine.
     */
    public function createMigrationRepositoryTable(string $table): void
    {
        $engine = $this->grammar->configuredEngine('migrations_engine');

        $this->create($table, static function (Blueprint $blueprint) use ($engine): void {
            $blueprint->string('migration');
            $blueprint->uint64('batch');
            $blueprint->engine($engine);
            $blueprint->orderBy('batch', 'migration');
        });
    }

    /**
     * Drop tables and dictionaries without removing retained views or their owned storage.
     */
    public function dropAllTables(): void
    {
        $this->dropSchemaObjects(false);
    }

    /**
     * Drop ordinary and materialized views in reverse dependency order.
     */
    public function dropAllViews(): void
    {
        $this->dropSchemaObjects(true);
    }

    /**
     * Leave separately declared relational types unchanged because ClickHouse has none.
     */
    public function dropAllTypes(): void
    {
    }

    /**
     * Order the complete snapshot before dropping only the requested object kind.
     */
    protected function dropSchemaObjects(bool $views): void
    {
        $processor = $this->connection->getPostProcessor();
        $objects = $processor->orderSchemaObjects(
            $processor->processSchemaObjects($this->getSchemaObjects()),
            $this->getLocalClusters(),
        );

        foreach (array_reverse($objects) as $object) {
            if (in_array($object['engine'], ['View', 'MaterializedView'], true) === $views) {
                $this->executeStatements([$this->grammar->compileDropSchemaObject(
                    $object['database'],
                    $object['name'],
                    $object['engine'],
                    $this->cluster,
                )]);
            }
        }
    }

    /**
     * Create a materialized view with a bound SELECT definition.
     *
     * @param Closure(MaterializedViewDefinition): mixed $callback
     */
    public function createMaterializedView(string $name, Closure $callback): void
    {
        $this->createView($name, $callback, false);
    }

    /**
     * Replace a materialized view using the server's native replacement semantics.
     *
     * @param Closure(MaterializedViewDefinition): mixed $callback
     */
    public function createOrReplaceMaterializedView(string $name, Closure $callback): void
    {
        $this->createView($name, $callback, true);
    }

    /**
     * Apply caller-owned schema policy before the definition callback runs.
     *
     * @param Closure(MaterializedViewDefinition): mixed $callback
     */
    protected function createView(string $name, Closure $callback, bool $replace): void
    {
        $view = new MaterializedViewDefinition($this->connection, $name);
        $view->cluster = $this->cluster;
        $callback($view);
        $this->executeStatement($this->grammar->compileCreateMaterializedView($view, $replace), $view->bindings, ['alter_sync' => 2]);
    }

    /**
     * Create a dictionary with typed attributes and bound source expressions.
     *
     * @param Closure(DictionaryDefinition): mixed $callback
     */
    public function createDictionary(string $name, Closure $callback): void
    {
        $this->buildDictionary($name, $callback, false);
    }

    /**
     * Replace a dictionary through the server's native replacement command.
     *
     * @param Closure(DictionaryDefinition): mixed $callback
     */
    public function createOrReplaceDictionary(string $name, Closure $callback): void
    {
        $this->buildDictionary($name, $callback, true);
    }

    /**
     * Apply schema policy before compiling and executing a dictionary definition.
     *
     * @param Closure(DictionaryDefinition): mixed $callback
     */
    protected function buildDictionary(string $name, Closure $callback, bool $replace): void
    {
        $dictionary = new DictionaryDefinition($this->connection, $name);
        $dictionary->cluster = $this->cluster;
        $callback($dictionary);
        $this->executeStatement($this->grammar->compileCreateDictionary($dictionary, $replace), $dictionary->getBindings(), ['alter_sync' => 2]);
    }

    /**
     * Drop a dictionary using its native object command.
     */
    public function dropDictionary(string $name): void
    {
        $this->executeStatements([$this->grammar->compileDropDictionary($name, cluster: $this->cluster)]);
    }

    /**
     * Drop a dictionary only when it exists.
     */
    public function dropDictionaryIfExists(string $name): void
    {
        $this->executeStatements([$this->grammar->compileDropDictionary($name, true, $this->cluster)]);
    }

    /**
     * Reattach a table using its retained native definition.
     */
    public function attach(string $table): void
    {
        $this->executeStatements([$this->grammar->compileAttach($table, $this->cluster)]);
    }

    /**
     * Detach a table, optionally preventing automatic reattachment on server restart.
     */
    public function detach(string $table, bool $permanently = false): void
    {
        $this->executeStatements([$this->grammar->compileDetach($table, $permanently, $this->cluster)]);
    }

    /**
     * Exchange two table names atomically on each target server.
     */
    public function exchange(string $first, string $second): void
    {
        $this->executeStatements([$this->grammar->compileExchange($first, $second, $this->cluster)]);
    }

    /**
     * Empty an entire table and await replica completion.
     */
    public function truncate(string $table): void
    {
        $this->executeStatements([$this->grammar->compileTruncate($table, $this->cluster)]);
    }

    /**
     * Reset selected tables' owned data without clearing external stores or fixtures.
     *
     * @param list<string> $tables
     */
    public function truncateTables(array $tables): void
    {
        if ($tables === []) {
            return;
        }

        $rows = $this->selectMetadataWithOptions(
            $this->grammar->compileTruncationTables(),
            $this->metadataOptions(),
            [$tables],
        );
        $selected = [];

        foreach ($rows as $row) {
            $qualified = $row->database . '.' . $row->name;

            if (isset($selected[$qualified])) {
                throw new LogicException("Selected table [{$qualified}] matches more than one database/table identity.");
            }

            $selected[$qualified] = $row;
        }

        foreach ($tables as $table) {
            $row = $selected[$table] ?? null;

            if ($row === null) {
                continue;
            }

            if ($row->engine === 'Buffer') {
                throw new LogicException("ClickHouse cannot truncate Buffer table [{$table}]. Exclude it with exceptTables and reset it through its fixture lifecycle.");
            }

            if ((! $row->has_own_data && ! in_array($row->engine, ['Memory', 'KeeperMap'], true)) || $row->total_rows === '0') {
                continue;
            }

            // Metadata names may contain dots, including materialized-view inner tables.
            $identity = new QueryExpression($this->grammar->wrapIdentifier($row->database) . '.' . $this->grammar->wrapIdentifier($row->name));
            $this->executeStatements([$this->grammar->compileTruncate($identity, $this->cluster)]);
        }
    }

    /**
     * Request a merge, with optional explicit finalization and deduplication.
     *
     * @param array<Expression|string>|bool|Expression $deduplicate
     */
    public function optimize(string $table, mixed $partition = null, bool $final = false, bool|array|Expression $deduplicate = false, bool $cleanup = false): void
    {
        $this->executeStatement(
            $this->grammar->compileOptimize($table, $partition, $final, $deduplicate, $cleanup, $this->cluster),
            $partition === null ? [] : $this->grammar->prepareBindingsForPartition($partition),
            ['alter_sync' => 2],
        );
    }

    /**
     * Create a server-wide named collection from native scalar values.
     *
     * @param array<string, bool|float|int|string> $values
     */
    public function createNamedCollection(string $name, array $values): void
    {
        $this->executeStatements([$this->grammar->compileCreateNamedCollection($name, $values, $this->cluster)]);
    }

    /**
     * Set and remove named collection keys in one statement.
     *
     * @param array<string, bool|float|int|string> $changes
     * @param list<string> $deletes
     */
    public function alterNamedCollection(string $name, array $changes, array $deletes = []): void
    {
        $this->executeStatements([$this->grammar->compileAlterNamedCollection($name, $changes, $deletes, $this->cluster)]);
    }

    /**
     * Drop a server-wide named collection.
     */
    public function dropNamedCollection(string $name): void
    {
        $this->executeStatements([$this->grammar->compileDropNamedCollection($name, $this->cluster)]);
    }

    /**
     * Attach detached data or copy a partition from another table.
     */
    public function attachPartition(string $table, mixed $partition, ?string $from = null): void
    {
        $this->executePartitionStatement($this->grammar->compileAttachPartition($table, $partition, $from, $this->cluster), $partition);
    }

    /**
     * Detach a partition without deleting its files.
     */
    public function detachPartition(string $table, mixed $partition): void
    {
        $this->executePartitionStatement($this->grammar->compileDetachPartition($table, $partition, $this->cluster), $partition);
    }

    /**
     * Remove a partition from a table.
     */
    public function dropPartition(string $table, mixed $partition): void
    {
        $this->executePartitionStatement($this->grammar->compileDropPartition($table, $partition, $this->cluster), $partition);
    }

    /**
     * Replace a partition with the corresponding data from another table.
     */
    public function replacePartition(string $table, mixed $partition, string $from): void
    {
        $this->executePartitionStatement($this->grammar->compileReplacePartition($table, $partition, $from, $this->cluster), $partition);
    }

    /**
     * Move a partition to another table without copying it.
     */
    public function movePartitionToTable(string $table, mixed $partition, string $to): void
    {
        $this->executePartitionStatement($this->grammar->compileMovePartitionToTable($table, $partition, $to, $this->cluster), $partition);
    }

    /**
     * Move a partition to a disk in the table's storage policy.
     */
    public function movePartitionToDisk(string $table, mixed $partition, string $disk): void
    {
        $this->executePartitionStatement($this->grammar->compileMovePartitionToStorage($table, $partition, 'disk', $disk, $this->cluster), $partition);
    }

    /**
     * Move a partition to a volume in the table's storage policy.
     */
    public function movePartitionToVolume(string $table, mixed $partition, string $volume): void
    {
        $this->executePartitionStatement($this->grammar->compileMovePartitionToStorage($table, $partition, 'volume', $volume, $this->cluster), $partition);
    }

    /**
     * Fetch a partition from a replicated table's Keeper path into detached storage.
     */
    public function fetchPartition(string $table, mixed $partition, string $from): void
    {
        $this->executePartitionStatement($this->grammar->compileFetchPartition($table, $partition, $from, $this->cluster), $partition);
    }

    /**
     * Create a native partition backup with an optional caller-supplied name.
     */
    public function freezePartition(string $table, mixed $partition, ?string $name = null): void
    {
        $this->executePartitionStatement($this->grammar->compileFreezePartition($table, $partition, $name, $this->cluster), $partition);
    }

    /**
     * Remove a partition from a named native backup.
     */
    public function unfreezePartition(string $table, mixed $partition, string $name): void
    {
        $this->executePartitionStatement($this->grammar->compileUnfreezePartition($table, $partition, $name, $this->cluster), $partition);
    }

    /**
     * Execute a partition command with its values bound in SQL order.
     */
    protected function executePartitionStatement(string $sql, mixed $partition): void
    {
        $this->executeStatement($sql, $this->grammar->prepareBindingsForPartition($partition), ['alter_sync' => 2]);
    }

    /**
     * Build an existing skip index for all rows or one partition.
     */
    public function materializeSkipIndex(string $table, string $index, mixed $partition = null, MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        return $this->runMaintenance($table, 'materialize index', $index, $partition, $sync, 'mutations_sync');
    }

    /**
     * Remove skip-index data without dropping its definition.
     */
    public function clearSkipIndex(string $table, string $index, mixed $partition = null, MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        return $this->runMaintenance($table, 'clear index', $index, $partition, $sync, 'alter_sync');
    }

    /**
     * Build an existing projection for all rows or one partition.
     */
    public function materializeProjection(string $table, string $projection, mixed $partition = null, MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        return $this->runMaintenance($table, 'materialize projection', $projection, $partition, $sync, 'mutations_sync');
    }

    /**
     * Remove projection data without dropping its definition.
     */
    public function clearProjection(string $table, string $projection, mixed $partition = null, MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        return $this->runMaintenance($table, 'clear projection', $projection, $partition, $sync, 'alter_sync');
    }

    /**
     * Execute maintenance under the synchronization setting owned by its native command.
     *
     * @param 'clear index'|'clear projection'|'materialize index'|'materialize projection' $operation
     * @param 'alter_sync'|'mutations_sync' $setting
     */
    protected function runMaintenance(string $table, string $operation, string $name, mixed $partition, MutationSync $sync, string $setting): MutationResult
    {
        $sql = $this->grammar->compileMaintenance($table, $operation, $name, $partition, $this->cluster);
        $bindings = $partition === null ? [] : $this->grammar->prepareBindingsForPartition($partition);
        $result = $this->executeStatement($sql, $bindings, [$setting => $sync->value]);

        return new MutationResult($result->queryId(), $sync, $sql, ! $this->connection->pretending());
    }

    /**
     * Resolve native Blueprints without bypassing an application resolver.
     */
    protected function createBlueprint(string $table, ?Closure $callback = null): Blueprint
    {
        $cluster = $this->cluster;

        // table() runs its callback during construction; create() runs it afterward.
        if ($callback !== null) {
            $callback = static function (Blueprint $blueprint) use ($callback, $cluster): void {
                $blueprint->cluster = $cluster;
                $callback($blueprint);
            };
        }

        $connection = $this->connection;
        $blueprint = $this->resolver !== null
            ? parent::createBlueprint($table, $callback)
            : Container::getInstance()->make(Blueprint::class, compact('connection', 'table', 'callback'));

        if (! $blueprint instanceof Blueprint) {
            throw new InvalidArgumentException('A ClickHouse Blueprint resolver must return a ClickHouse Blueprint subclass.');
        }

        if ($callback === null) {
            $blueprint->cluster = $cluster;
        }

        return $blueprint;
    }

    /**
     * Execute native DDL with the operation's replica completion settings.
     */
    public function executeBlueprint(BaseBlueprint $blueprint): void
    {
        if (! $blueprint instanceof Blueprint) {
            throw new InvalidArgumentException('ClickHouse schema operations require a ClickHouse Blueprint.');
        }

        $this->executeStatements($blueprint->toSql($this->timeout));
    }

    /**
     * Await schema statements without changing the policy of raw connection statements.
     */
    protected function executeStatements(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->executeStatement($statement, [], ['alter_sync' => 2]);
        }
    }

    /**
     * Execute bound schema SQL with its native completion policy.
     *
     * @param array<array-key, mixed> $bindings
     * @param array<string, bool|float|int|string> $settings
     */
    protected function executeStatement(string $sql, array $bindings, array $settings): Result
    {
        return $this->connection->statementResult(
            $sql,
            $bindings,
            QueryOptions::make()->settings(array_replace($settings, Connection::DDL_COMPLETION_SETTINGS))->timeout($this->timeout),
        );
    }

    /**
     * Return the configured database as the current schema.
     *
     * @return list<string>
     */
    public function getCurrentSchemaListing(): array
    {
        return [$this->connection->getDatabaseName()];
    }

    /**
     * Read persistent native definitions for an operation-local wipe or dump snapshot.
     *
     * @return list<array<string, mixed>>
     */
    public function getSchemaObjects(bool $displaySecrets = false): array
    {
        $rows = $this->selectMetadataWithOptions(
            $this->grammar->compileSchemaObjects($this->connection->getDatabaseName()),
            $this->metadataOptions()->settings([
                'format_display_secrets_in_show_and_select' => (int) $displaySecrets,
                'show_table_uuid_in_table_create_query_if_not_nil' => 0,
            ]),
        );

        return array_map(static fn (stdClass $row): array => (array) $row, $rows);
    }

    /**
     * Read cluster locality on the same writer used for schema metadata.
     *
     * @return list<string>
     */
    public function getLocalClusters(): array
    {
        return array_column($this->selectMetadata($this->grammar->compileLocalClusters()), 'cluster');
    }

    /**
     * Report no separately declared relational types.
     */
    public function getTypes(array|string|null $schema = null): array
    {
        return [];
    }

    /**
     * Report no foreign keys for native tables.
     */
    public function getForeignKeys(string $table): array
    {
        return [];
    }

    /**
     * Leave foreign key enforcement unchanged because ClickHouse has none.
     */
    public function enableForeignKeyConstraints(): bool
    {
        return true;
    }

    /**
     * Leave foreign key enforcement unchanged because ClickHouse has none.
     */
    public function disableForeignKeyConstraints(): bool
    {
        return true;
    }

    /**
     * Report that no foreign key enforcement needs to be suspended.
     */
    protected function foreignKeyConstraintsAreEnabled(): bool
    {
        return false;
    }

    /**
     * Keep the inherited suppression scope transport-free, including during pretend.
     */
    protected function setForeignKeyConstraints(bool $enabled): void
    {
    }

    /**
     * Describe native storage, keys, columns, and projections on the writer.
     */
    public function describeTable(string $table): TableInfo
    {
        [$database, $name] = $this->metadataTable($table);
        $row = $this->selectMetadata($this->grammar->compileDescribeTable($database, $name))[0]
            ?? throw new RuntimeException("Table [{$database}.{$name}] was not found.");
        $processor = $this->connection->getPostProcessor();
        $indexes = array_map(static fn (stdClass $index): SkipIndexInfo => new SkipIndexInfo(
            $index->name,
            $index->type,
            $index->type_full,
            $index->expr,
            $index->creation,
            $index->granularity,
            $index->data_compressed_bytes,
            $index->data_uncompressed_bytes,
            $index->marks_bytes,
        ), $this->selectMetadata($this->grammar->compileSkipIndexes($database, $name)));

        return new TableInfo(
            $row->database,
            $row->name,
            $row->engine,
            $row->engine_full,
            $row->sorting_key,
            $row->primary_key,
            $row->partition_key,
            $row->sampling_key,
            $row->unique_key,
            $row->create_table_query,
            $row->comment,
            $row->storage_policy,
            $row->total_rows,
            $row->total_bytes,
            $row->total_bytes_uncompressed,
            $row->ttl,
            $processor->processTableSettings($row->settings),
            $this->describeColumns($table),
            $indexes,
            $this->projections($table),
        );
    }

    /**
     * List native projection definitions on the writer.
     *
     * @return list<ProjectionInfo>
     */
    public function projections(string $table): array
    {
        [$database, $table] = $this->metadataTable($table);

        return array_map(static fn (stdClass $row): ProjectionInfo => new ProjectionInfo(
            $row->name,
            $row->type,
            $row->sorting_key,
            $row->query,
            $row->settings->toArray(),
        ), $this->selectMetadata($this->grammar->compileProjections($database, $table)));
    }

    /**
     * List dictionary definitions and observed load state without forcing a load.
     *
     * @param null|array<array-key, string>|string $schema
     * @return list<DictionaryInfo>
     */
    public function dictionaries(array|string|null $schema = null): array
    {
        return array_map(static fn (stdClass $row): DictionaryInfo => new DictionaryInfo(
            $row->database,
            $row->name,
            $row->uuid,
            $row->status,
            $row->type,
            array_combine($row->key_names, array_map(Type::parse(...), $row->key_types)),
            array_combine($row->attribute_names, array_map(Type::parse(...), $row->attribute_types)),
            $row->source,
            $row->lifetime_min,
            $row->lifetime_max,
            $row->bytes_allocated,
            $row->hierarchical_index_bytes_allocated,
            $row->query_count,
            $row->hit_rate,
            $row->found_rate,
            $row->element_count,
            $row->load_factor,
            $row->loading_start_time,
            $row->last_successful_update_time,
            $row->error_count,
            $row->loading_duration,
            $row->last_exception,
            $row->comment,
        ), $this->selectMetadata($this->grammar->compileDictionaries($schema)));
    }

    /**
     * Read schema metadata with the caller's timeout and writer routing.
     *
     * @return list<stdClass>
     */
    protected function selectMetadata(string $query): array
    {
        return $this->selectMetadataWithOptions($query, $this->metadataOptions());
    }

    /**
     * Read native metadata on the writer with the query's execution settings.
     *
     * @param array<array-key, mixed> $bindings
     * @return list<stdClass>
     */
    private function selectMetadataWithOptions(string $query, QueryOptions $options, array $bindings = []): array
    {
        // @phpstan-ignore return.type (the connection appends buffered rows in order)
        return $this->connection->selectResult($query, $bindings, false, $options)->rows()->all();
    }

    /**
     * Keep metadata on its selected endpoint and respect both caller and polling bounds.
     */
    protected function metadataOptions(?int $timeout = null): QueryOptions
    {
        $timeout = $timeout === null || $this->timeout === null
            ? $timeout ?? $this->timeout
            : min($timeout, $this->timeout);

        return QueryOptions::make()->retryOnConnectionLoss(false)->timeout($timeout);
    }

    /**
     * Describe declared columns on the writer without expanding subcolumns or virtual columns.
     *
     * @return list<ColumnInfo>
     */
    public function describeColumns(string $table): array
    {
        $rows = $this->selectMetadataWithOptions(
            $this->grammar->compileDescribeColumns($table),
            $this->metadataOptions()->settings([
                'describe_include_subcolumns' => 0,
                'describe_include_virtual_columns' => 0,
                'describe_compact_output' => 0,
                'describe_extend_object_types' => 0,
            ]),
        );

        return array_map(static fn (stdClass $row): ColumnInfo => new ColumnInfo(
            $row->name,
            Type::parse($row->type),
            $row->default_type,
            $row->default_expression,
            $row->comment,
            $row->codec_expression,
            $row->ttl_expression,
        ), $rows);
    }

    /**
     * List retained mutations on the selected writer, including completed records.
     *
     * @return list<MutationInfo>
     */
    public function mutations(string $table): array
    {
        [$database, $table] = $this->metadataTable($table);

        return $this->getMutations($database, $table);
    }

    /**
     * Wait for explicit completion of an exact mutation on the selected writer.
     */
    public function waitForMutation(string $table, MutationInfo|string $mutation, int $timeout): void
    {
        if ($timeout <= 0) {
            throw new InvalidArgumentException('A mutation wait timeout must be greater than zero.');
        }

        [$database, $table] = $this->metadataTable($table);
        $observed = $mutation instanceof MutationInfo;

        if ($mutation instanceof MutationInfo) {
            if ($mutation->database !== $database || $mutation->table !== $table) {
                throw new InvalidArgumentException('The mutation belongs to a different database or table.');
            }

            if ($mutation->isKilled || $mutation->isDone) {
                $this->mutationHasCompleted($mutation);

                return;
            }
        }

        $id = $mutation instanceof MutationInfo ? $mutation->id : $mutation;
        $deadline = hrtime(true) / 1_000_000_000 + $timeout;
        $interval = 100_000;

        while (($remaining = $deadline - hrtime(true) / 1_000_000_000) > 0) {
            $current = $this->getMutations($database, $table, $id, (int) ceil($remaining))[0] ?? null;

            if ($current === null) {
                throw new RuntimeException($observed
                    ? "Mutation [{$id}] is no longer retained; its completion cannot be determined."
                    : "Mutation [{$id}] was not found in [{$database}.{$table}].");
            }

            $observed = true;

            if ($this->mutationHasCompleted($current)) {
                return;
            }

            // Query listeners may have taken sessions that must not wait out the backoff.
            ConnectionResolver::releaseIdleConnections();
            $remaining = (int) (($deadline - hrtime(true) / 1_000_000_000) * 1_000_000);

            if ($remaining > 0) {
                Sleep::usleep(min($interval, $remaining));
                $interval = min($interval * 2, 2_000_000);
            }
        }

        throw new RuntimeException("Timed out waiting for mutation [{$id}]; its completion cannot be determined.");
    }

    /**
     * Cancel an exact retained mutation and return the server's cancellation statuses.
     *
     * @return Collection<int, stdClass>
     */
    public function killMutation(string $table, string $id): Collection
    {
        [$database, $table] = $this->metadataTable($table);

        return $this->connection->statementResult(
            $this->grammar->compileKillMutation(),
            [$database, $table, $id],
            // ClickHouse 26.11 defaults kill_throw_if_noop to true; preserve empty-match results.
            QueryOptions::make()->settings(['kill_throw_if_noop' => 0])->timeout($this->timeout),
        )->rows();
    }

    /**
     * Resolve the target without applying its prefix to the system metadata table.
     *
     * @return array{string, string}
     */
    protected function metadataTable(string $table): array
    {
        [$database, $table] = $this->parseSchemaAndTable($table, $this->connection->getDatabaseName());

        return [$database, $this->connection->getTablePrefix() . $table];
    }

    /**
     * Read only the requested native identity, without read-replica routing or failover.
     *
     * @return list<MutationInfo>
     */
    protected function getMutations(string $database, string $table, ?string $id = null, ?int $timeout = null): array
    {
        $bindings = [$database, $table];

        if ($id !== null) {
            $bindings[] = $id;
        }

        $rows = $this->selectMetadataWithOptions($this->grammar->compileMutations($id !== null), $this->metadataOptions($timeout), $bindings);

        return array_map(static fn (stdClass $row): MutationInfo => new MutationInfo(
            $row->mutation_id,
            $row->database,
            $row->table,
            $row->command,
            $row->create_time,
            $row->finish_time,
            $row->parts_to_do,
            (bool) $row->is_done,
            (bool) $row->is_killed,
            $row->latest_failed_part,
            $row->latest_fail_time,
            $row->latest_fail_reason,
            $row->latest_fail_error_code_name,
        ), $rows);
    }

    /**
     * Distinguish cancellation, completion, current failure, and still-pending work.
     */
    protected function mutationHasCompleted(MutationInfo $mutation): bool
    {
        if ($mutation->isKilled) {
            throw new RuntimeException("Mutation [{$mutation->id}] was canceled; already applied changes are not rolled back.");
        }

        // A retained failure can predate successful completion of the same mutation.
        if ($mutation->isDone) {
            return true;
        }

        if ($mutation->latestFailReason !== '') {
            throw new RuntimeException("Mutation [{$mutation->id}] failed [{$mutation->latestFailErrorCodeName}]: {$mutation->latestFailReason}");
        }

        return false;
    }
}
