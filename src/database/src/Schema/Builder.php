<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Connection;
use Hypervel\Database\MultipleColumnsSelectedException;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\Schema\Grammars\Grammar;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

use function array_chunk;
use function array_column;
use function array_diff;
use function array_filter;
use function array_first;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function call_user_func;
use function count;
use function explode;
use function in_array;
use function is_null;
use function is_string;
use function method_exists;
use function str_replace;
use function strtolower;
use function ucfirst;

class Builder
{
    use Macroable;

    protected const int DEFAULT_STRING_LENGTH = 255;

    protected const int DEFAULT_TIME_PRECISION = 0;

    protected const string DEFAULT_MORPH_KEY_TYPE = 'int';

    /**
     * The database connection instance.
     */
    protected Connection $connection;

    /**
     * The schema grammar instance.
     */
    protected Grammar $grammar;

    /**
     * The Blueprint resolver callback.
     *
     * @var null|(Closure(Connection, string, null|Closure): Blueprint)
     */
    protected ?Closure $resolver = null;

    /**
     * The default string length for migrations.
     *
     * @var null|non-negative-int
     */
    public static ?int $defaultStringLength = self::DEFAULT_STRING_LENGTH;

    /**
     * The default time precision for migrations.
     */
    public static ?int $defaultTimePrecision = self::DEFAULT_TIME_PRECISION;

    /**
     * The default relationship morph key type.
     *
     * @var 'int'|'ulid'|'uuid'
     */
    public static string $defaultMorphKeyType = self::DEFAULT_MORPH_KEY_TYPE;

    /**
     * Create a new database Schema manager.
     */
    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        // @phpstan-ignore assign.propertyType (the connection's schema builder sets the grammar first)
        $this->grammar = $connection->getSchemaGrammar();
    }

    /**
     * Set the default string length for migrations.
     *
     * The length persists in a static property for the worker lifetime and
     * applies to every Blueprint::string() across all coroutines.
     *
     * @param non-negative-int $length
     */
    #[BootOnly]
    public static function defaultStringLength(int $length): void
    {
        static::$defaultStringLength = $length;
    }

    /**
     * Set the default time precision for migrations.
     *
     * The precision persists in a static property for the worker lifetime and
     * applies to every time/datetime column across all coroutines.
     */
    #[BootOnly]
    public static function defaultTimePrecision(?int $precision): void
    {
        static::$defaultTimePrecision = $precision;
    }

    /**
     * Set the default morph key type for migrations.
     *
     * The type persists in a static property for the worker lifetime and
     * applies to every morph() column across all coroutines.
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly]
    public static function defaultMorphKeyType(string $type): void
    {
        if (! in_array($type, ['int', 'uuid', 'ulid'])) {
            throw new InvalidArgumentException("Morph key type must be 'int', 'uuid', or 'ulid'.");
        }

        static::$defaultMorphKeyType = $type;
    }

    /**
     * Set the default morph key type for migrations to UUIDs.
     *
     * Sets the worker-wide morph type via defaultMorphKeyType().
     */
    #[BootOnly]
    public static function morphUsingUuids(): void
    {
        static::defaultMorphKeyType('uuid');
    }

    /**
     * Set the default morph key type for migrations to ULIDs.
     *
     * Sets the worker-wide morph type via defaultMorphKeyType().
     */
    #[BootOnly]
    public static function morphUsingUlids(): void
    {
        static::defaultMorphKeyType('ulid');
    }

    /**
     * Create a database in the schema.
     */
    public function createDatabase(string $name): bool
    {
        return $this->connection->statement(
            $this->grammar->compileCreateDatabase($name)
        );
    }

    /**
     * Drop a database from the schema if the database exists.
     */
    public function dropDatabaseIfExists(string $name): bool
    {
        return $this->connection->statement(
            $this->grammar->compileDropDatabaseIfExists($name)
        );
    }

    /**
     * Get the schemas that belong to the connection.
     *
     * @return list<array{name: string, path: null|string, default: bool}>
     */
    public function getSchemas(): array
    {
        return $this->connection->getPostProcessor()->processSchemas(
            $this->selectMetadata($this->grammar->compileSchemas())
        );
    }

    /**
     * Determine if the given table exists.
     */
    public function hasTable(string $table): bool
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        if ($sql = $this->grammar->compileTableExists($schema, $table)) {
            return (bool) $this->scalarMetadata($sql);
        }

        foreach ($this->getTables($schema ?? $this->getCurrentSchemaName()) as $value) {
            if (strtolower($table) === strtolower($value['name'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the given view exists.
     */
    public function hasView(string $view): bool
    {
        [$schema, $view] = $this->parseSchemaAndTable($view);

        $view = $this->connection->getTablePrefix() . $view;

        foreach ($this->getViews($schema ?? $this->getCurrentSchemaName()) as $value) {
            if (strtolower($view) === strtolower($value['name'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the tables that belong to the connection.
     *
     * @param null|string|string[] $schema
     * @return list<array{name: string, schema: null|string, schema_qualified_name: string, size: null|int, comment: null|string, collation: null|string, engine: null|string, partition_of: null|string}>
     */
    public function getTables(array|string|null $schema = null): array
    {
        return $this->connection->getPostProcessor()->processTables(
            $this->selectMetadata($this->grammar->compileTables($schema))
        );
    }

    /**
     * Get the names of the tables that belong to the connection.
     *
     * @param null|string|string[] $schema
     * @return list<string>
     */
    public function getTableListing(array|string|null $schema = null, bool $schemaQualified = true): array
    {
        return array_column(
            $this->getTables($schema),
            $schemaQualified ? 'schema_qualified_name' : 'name'
        );
    }

    /**
     * Get the views that belong to the connection.
     *
     * @param null|string|string[] $schema
     * @return list<array{name: string, schema: null|string, schema_qualified_name: string, definition: string}>
     */
    public function getViews(array|string|null $schema = null): array
    {
        return $this->connection->getPostProcessor()->processViews(
            $this->selectMetadata($this->grammar->compileViews($schema))
        );
    }

    /**
     * Get the user-defined types that belong to the connection.
     *
     * @param null|string|string[] $schema
     * @return list<array{name: string, schema: string, schema_qualified_name: string, type: null|string, category: null|string, implicit: bool}>
     */
    public function getTypes(array|string|null $schema = null): array
    {
        return $this->connection->getPostProcessor()->processTypes(
            $this->selectMetadata($this->grammar->compileTypes($schema))
        );
    }

    /**
     * Determine if the given table has a given column.
     */
    public function hasColumn(string $table, string $column): bool
    {
        return in_array(
            Str::lower($column),
            array_map(Str::lower(...), $this->getColumnListing($table)),
            true
        );
    }

    /**
     * Determine if the given table has given columns.
     *
     * @param array<string> $columns
     */
    public function hasColumns(string $table, array $columns): bool
    {
        $tableColumns = array_map(Str::lower(...), $this->getColumnListing($table));

        // Keep this loop to avoid an extra callback per item.
        foreach ($columns as $column) {
            if (! in_array(Str::lower($column), $tableColumns, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Execute a table builder callback if the given table has a given column.
     */
    public function whenTableHasColumn(string $table, string $column, Closure $callback): void
    {
        if ($this->hasColumn($table, $column)) {
            $this->table($table, fn (Blueprint $table) => $callback($table));
        }
    }

    /**
     * Execute a table builder callback if the given table doesn't have a given column.
     */
    public function whenTableDoesntHaveColumn(string $table, string $column, Closure $callback): void
    {
        if (! $this->hasColumn($table, $column)) {
            $this->table($table, fn (Blueprint $table) => $callback($table));
        }
    }

    /**
     * Execute a table builder callback if the given table has a given index.
     *
     * @param array<int, string>|string $index
     */
    public function whenTableHasIndex(string $table, array|string $index, Closure $callback, ?string $type = null): void
    {
        if ($this->hasIndex($table, $index, $type)) {
            $this->table($table, fn (Blueprint $table) => $callback($table));
        }
    }

    /**
     * Execute a table builder callback if the given table doesn't have a given index.
     *
     * @param array<int, string>|string $index
     */
    public function whenTableDoesntHaveIndex(string $table, array|string $index, Closure $callback, ?string $type = null): void
    {
        if (! $this->hasIndex($table, $index, $type)) {
            $this->table($table, fn (Blueprint $table) => $callback($table));
        }
    }

    /**
     * Get the data type for the given column name.
     *
     * @throws InvalidArgumentException
     */
    public function getColumnType(string $table, string $column, bool $fullDefinition = false): string
    {
        $value = $this->getColumn($table, $column);

        if ($value !== []) {
            return $fullDefinition ? $value['type'] : $value['type_name'];
        }

        throw new InvalidArgumentException("There is no column with name '{$column}' on table '{$table}'.");
    }

    /**
     * Get the column listing for a given table.
     *
     * @return list<string>
     */
    public function getColumnListing(string $table): array
    {
        return array_column($this->getColumns($table), 'name');
    }

    /**
     * Get the column for a given table.
     *
     * @return array{name: string, type: string, type_name: string, collation: null|string, nullable: bool, default: null|string, default_literal: null|string, auto_increment: bool, comment: null|string, generation: null|array{type: null|string, expression: null|string}}|array{}
     */
    public function getColumn(string $table, string $column): array
    {
        $lowercaseColumn = Str::lower($column);
        $match = [];

        foreach ($this->getColumns($table) as $value) {
            if ($value['name'] === $column) {
                return $value;
            }

            // Keep the first case-insensitive match unless an exact name appears later.
            if ($match === [] && Str::lower($value['name']) === $lowercaseColumn) {
                $match = $value;
            }
        }

        return $match;
    }

    /**
     * Get the columns for a given table.
     *
     * @return list<array{name: string, type: string, type_name: string, collation: null|string, nullable: bool, default: null|string, default_literal: null|string, auto_increment: bool, comment: null|string, generation: null|array{type: null|string, expression: null|string}}>
     */
    public function getColumns(string $table): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        return $this->connection->getPostProcessor()->processColumns(
            $this->selectMetadata(
                $this->grammar->compileColumns($schema, $table)
            )
        );
    }

    /**
     * Get the indexes for a given table.
     *
     * @return list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: null|string, unique: bool, primary: bool, partial: bool}>
     */
    public function getIndexes(string $table): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        return $this->connection->getPostProcessor()->processIndexes(
            $this->selectMetadata(
                $this->grammar->compileIndexes($schema, $table)
            )
        );
    }

    /**
     * Get the names of the indexes for a given table.
     *
     * @return list<string>
     */
    public function getIndexListing(string $table): array
    {
        return array_column($this->getIndexes($table), 'name');
    }

    /**
     * Qualify an explicit index name.
     *
     * The configured table prefix is applied only when index prefixing is
     * enabled. Names are always lowercased, with dashes and dots normalized to
     * underscores to match generated index names.
     */
    public function qualifyIndexName(string $name): string
    {
        if ($this->connection->getConfig('prefix_indexes')) {
            $name = $this->connection->getTablePrefix() . $name;
        }

        return str_replace(['-', '.'], '_', strtolower($name));
    }

    /**
     * Determine if the given table has a given index.
     *
     * @param array<int, string>|string $index
     */
    public function hasIndex(string $table, array|string $index, ?string $type = null): bool
    {
        $type = is_null($type) ? $type : strtolower($type);

        $index = is_string($index) ? strtolower($index) : $index;

        foreach ($this->getIndexes($table) as $value) {
            $typeMatches = is_null($type)
                || ($type === 'primary' && $value['primary'])
                || ($type === 'unique' && $value['unique'])
                || $type === $value['type'];

            if (($value['name'] === $index || $value['columns'] === $index) && $typeMatches) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the table has a given foreign key.
     *
     * @param array<int, string>|string $foreignKey
     */
    public function hasForeignKey(string $table, array|string $foreignKey): bool
    {
        foreach ($this->getForeignKeys($table) as $value) {
            if ($value['name'] === $foreignKey || $value['columns'] === $foreignKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the foreign keys for a given table.
     *
     * @return list<array{name: null|string, columns: list<string>, foreign_schema: null|string, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     */
    public function getForeignKeys(string $table): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        return $this->connection->getPostProcessor()->processForeignKeys(
            $this->selectMetadata(
                $this->grammar->compileForeignKeys($schema, $table)
            )
        );
    }

    /**
     * Get the partitions of a given table.
     *
     * @return list<array{name: string, schema: string, schema_qualified_name: string, bounds: string}>
     */
    public function getPartitions(string $table): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        return $this->connection->getPostProcessor()->processPartitions(
            $this->selectMetadata(
                $this->grammar->compilePartitions($schema, $table)
            )
        );
    }

    /**
     * Modify a table on the schema.
     */
    public function table(string $table, Closure $callback): void
    {
        $this->build($this->createBlueprint($table, $callback));
    }

    /**
     * Create a new table on the schema.
     */
    public function create(string $table, Closure $callback): void
    {
        $this->build(tap($this->createBlueprint($table), function ($blueprint) use ($callback) {
            $blueprint->create();

            $callback($blueprint);
        }));
    }

    /**
     * Create a partition of a range-partitioned table for the given bounds.
     *
     * Each bound lists one value per partition column, from inclusive and to exclusive.
     *
     * @param list<Expression|float|int|string> $from
     * @param list<Expression|float|int|string> $to
     */
    public function createRangePartition(string $table, string $partition, array $from, array $to): void
    {
        $this->executeStatements([
            $this->grammar->compileCreateRangePartition($table, $partition, $from, $to),
        ]);
    }

    /**
     * Create the migration repository table for this database driver.
     */
    public function createMigrationRepositoryTable(string $table): void
    {
        $this->create($table, function (Blueprint $blueprint): void {
            // The migrations table is responsible for keeping track of which of the
            // migrations have actually run for the application. We'll create the
            // table to hold the migration name as well as the batch ID.
            $blueprint->increments('id');
            $blueprint->string('migration');
            $blueprint->integer('batch');
        });
    }

    /**
     * Drop a table from the schema.
     */
    public function drop(string $table): void
    {
        $this->build(tap($this->createBlueprint($table), function ($blueprint) {
            $blueprint->drop();
        }));
    }

    /**
     * Drop a table from the schema if it exists.
     */
    public function dropIfExists(string $table): void
    {
        $this->build(tap($this->createBlueprint($table), function ($blueprint) {
            $blueprint->dropIfExists();
        }));
    }

    /**
     * Drop columns from a table schema.
     *
     * @param array<string>|string $columns
     */
    public function dropColumns(string $table, array|string $columns): void
    {
        $this->table($table, function (Blueprint $blueprint) use ($columns) {
            $blueprint->dropColumn($columns);
        });
    }

    /**
     * Drop all tables from the database.
     *
     * @throws LogicException
     */
    public function dropAllTables(): void
    {
        throw new LogicException('This database driver does not support dropping all tables.');
    }

    /**
     * Drop all views from the database.
     *
     * @throws LogicException
     */
    public function dropAllViews(): void
    {
        throw new LogicException('This database driver does not support dropping all views.');
    }

    /**
     * Drop all types from the database.
     *
     * @throws LogicException
     */
    public function dropAllTypes(): void
    {
        throw new LogicException('This database driver does not support dropping all types.');
    }

    /**
     * Truncate the given tables if they contain rows.
     *
     * @param list<string> $tables
     *
     * @throws RuntimeException
     */
    public function truncateTables(array $tables): void
    {
        $chunks = array_chunk($tables, 100);

        // Triggers can refill tables checked earlier. One pass per table covers an
        // acyclic trigger chain, even when it runs in reverse table order.
        for ($remainingPasses = count($tables);; --$remainingPasses) {
            $truncated = false;

            foreach ($chunks as $chunk) {
                // A stale read replica must not skip cleanup of rows on the write connection.
                $probe = $this->connection->query()->useWritePdo();

                foreach ($chunk as $index => $table) {
                    $probe->selectSub($this->connection->table($table)->selectRaw('1')->limit(1), (string) $index);
                }

                $hasRows = (array) $probe->first();

                foreach ($chunk as $index => $table) {
                    if ($hasRows[$index] === null) {
                        continue;
                    }

                    if ($remainingPasses === 0) {
                        throw new RuntimeException("Table [{$table}] still contains rows after truncation.");
                    }

                    // A previous truncation may have already emptied this table.
                    $query = $this->connection->table($table)->useWritePdo();

                    if ($query->exists()) {
                        $query->truncate();
                        $truncated = true;
                    }
                }
            }

            if (! $truncated) {
                return;
            }
        }
    }

    /**
     * Remove the partitions whose ancestors are among the given tables or excepted.
     *
     * An operation on a partitioned table covers its partitions, and an excepted one
     * keeps them, so only partitions of other tables remain, as tables of their own.
     *
     * @template TTable of array{schema_qualified_name: string, partition_of: null|string}
     *
     * @param list<TTable> $tables
     * @param list<string> $except
     * @return list<TTable>
     */
    public function withoutCoveredPartitions(array $tables, array $except = []): array
    {
        $given = array_column($tables, 'partition_of', 'schema_qualified_name');
        $parents = $given;

        // Ancestors outside the given tables (such as in other schemas) are fetched in one query.
        if (($missing = array_diff(array_filter($given), array_keys($given))) !== []) {
            $parents += array_column(
                $this->selectMetadata($this->grammar->compilePartitionAncestors(array_values(array_unique($missing)))),
                'partition_of',
                'name'
            );
        }

        return array_values(array_filter($tables, function (array $table) use ($given, $parents, $except): bool {
            for ($ancestor = $table['partition_of']; $ancestor !== null; $ancestor = $parents[$ancestor] ?? null) {
                if (array_key_exists($ancestor, $given) || ! empty(array_intersect([explode('.', $ancestor, 2)[1], $ancestor], $except))) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Rename a table on the schema.
     */
    public function rename(string $from, string $to): void
    {
        $this->build(tap($this->createBlueprint($from), function ($blueprint) use ($to) {
            $blueprint->rename($to);
        }));
    }

    /**
     * Enable foreign key constraints.
     */
    public function enableForeignKeyConstraints(): bool
    {
        return $this->connection->statement(
            $this->grammar->compileEnableForeignKeyConstraints()
        );
    }

    /**
     * Disable foreign key constraints.
     */
    public function disableForeignKeyConstraints(): bool
    {
        return $this->connection->statement(
            $this->grammar->compileDisableForeignKeyConstraints()
        );
    }

    /**
     * Disable foreign key constraints during the execution of a callback.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public function withoutForeignKeyConstraints(Closure $callback): mixed
    {
        $outermost = $this->connection->beginForeignKeyConstraintSuppression();
        $restoreConstraints = false;

        try {
            // Pretend mode cannot inspect physical state, but it must still log both session statements.
            $restoreConstraints = $outermost
                && ($this->connection->pretending() || $this->foreignKeyConstraintsAreEnabled());

            if ($restoreConstraints) {
                $this->setForeignKeyConstraints(false);
            }

            return $callback();
        } finally {
            try {
                if ($restoreConstraints) {
                    $this->setForeignKeyConstraints(true);
                }
            } finally {
                $this->connection->endForeignKeyConstraintSuppression();
            }
        }
    }

    /**
     * Determine whether foreign key constraints are enabled.
     *
     * Drivers that cannot inspect the current mode report enabled so the
     * outer scope applies and restores their normal constraint mode.
     */
    protected function foreignKeyConstraintsAreEnabled(): bool
    {
        return true;
    }

    /**
     * Set the foreign key constraint state for an internal suppression scope.
     */
    protected function setForeignKeyConstraints(bool $enabled): void
    {
        $statement = $enabled
            ? $this->grammar->compileEnableForeignKeyConstraints()
            : $this->grammar->compileDisableForeignKeyConstraints();

        if ($this->connection->pretending()) {
            if ($this->connection->statement($statement) === false) {
                throw new RuntimeException("Failed to execute schema statement [{$statement}].");
            }

            return;
        }

        $this->executeSessionStatement($statement);
    }

    /**
     * Execute internal physical-session maintenance.
     */
    protected function executeSessionStatement(string $statement): void
    {
        $this->connection->executeSessionStatement($statement);
    }

    /**
     * Create the vector extension on the schema if it does not exist.
     */
    public function ensureVectorExtensionExists(?string $schema = null): void
    {
        $this->ensureExtensionExists('vector', $schema);
    }

    /**
     * Create a new extension on the schema if it does not exist.
     *
     * @throws RuntimeException
     */
    public function ensureExtensionExists(string $name, ?string $schema = null): void
    {
        if (! $this->getConnection() instanceof PostgresConnection) {
            throw new RuntimeException('Extensions are only supported by Postgres.');
        }

        $name = $this->grammar->wrap($name);

        $this->getConnection()->statement(match (filled($schema)) {
            true => "create extension if not exists {$name} schema {$this->grammar->wrap($schema)}",
            false => "create extension if not exists {$name}",
        });
    }

    /**
     * Execute the given schema blueprint.
     */
    public function executeBlueprint(Blueprint $blueprint): void
    {
        $this->executeStatements($blueprint->toSql());
    }

    /**
     * Execute the blueprint to build / modify the table.
     */
    protected function build(Blueprint $blueprint): void
    {
        $this->executeBlueprint($blueprint);
    }

    /**
     * Execute the given schema statements in order.
     *
     * @param list<string> $statements
     */
    protected function executeStatements(array $statements): void
    {
        foreach ($statements as $statement) {
            if ($this->connection->statement($statement) === false) {
                throw new RuntimeException("Failed to execute schema statement [{$statement}].");
            }
        }
    }

    /**
     * Read schema metadata from the same write connection that migrations mutate.
     *
     * @return list<mixed>
     */
    protected function selectMetadata(string $query): array
    {
        // @phpstan-ignore return.type (metadata reads fetch a list of raw rows)
        return $this->connection->selectFromWriteConnection($query);
    }

    /**
     * Read a scalar result through the metadata execution hook.
     *
     * @throws MultipleColumnsSelectedException
     */
    protected function scalarMetadata(string $query): mixed
    {
        $record = (array) ($this->selectMetadata($query)[0] ?? []);

        if (count($record) > 1) {
            throw new MultipleColumnsSelectedException;
        }

        return array_first($record);
    }

    /**
     * Determine whether every executable command is declared by the framework grammar.
     *
     * @param class-string<Grammar> $grammar
     */
    protected function commandsAreDeclaredOn(Blueprint $blueprint, string $grammar): bool
    {
        foreach ($blueprint->getCommands() as $command) {
            if ($command->shouldBeSkipped) {
                continue;
            }

            if (! method_exists($grammar, 'compile' . ucfirst($command->name))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Create a new command set with a Closure.
     */
    protected function createBlueprint(string $table, ?Closure $callback = null): Blueprint
    {
        $connection = $this->connection;

        if (isset($this->resolver)) {
            return call_user_func($this->resolver, $connection, $table, $callback);
        }

        return Container::getInstance()->make(Blueprint::class, ['connection' => $connection, 'table' => $table, 'callback' => $callback]);
    }

    /**
     * Get the names of the current schemas for the connection.
     *
     * @return null|string[]
     */
    public function getCurrentSchemaListing(): ?array
    {
        return null;
    }

    /**
     * Get the default schema name for the connection.
     */
    public function getCurrentSchemaName(): ?string
    {
        return $this->getCurrentSchemaListing()[0] ?? null;
    }

    /**
     * Parse the given database object reference and extract the schema and table.
     *
     * @return ($withDefaultSchema is string ? array{string, string} : array{null|string, string})
     *
     * @throws InvalidArgumentException
     */
    public function parseSchemaAndTable(string $reference, bool|string|null $withDefaultSchema = null): array
    {
        $segments = explode('.', $reference);

        if (count($segments) > 2) {
            throw new InvalidArgumentException(
                "Using three-part references is not supported, you may use `Schema::connection('{$segments[0]}')` instead."
            );
        }

        $table = $segments[1] ?? $segments[0];

        $schema = match (true) {
            isset($segments[1]) => $segments[0],
            is_string($withDefaultSchema) => $withDefaultSchema,
            $withDefaultSchema => $this->getCurrentSchemaName(),
            default => null,
        };

        return [$schema, $table];
    }

    /**
     * Get the database connection instance.
     */
    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /**
     * Set the Schema Blueprint resolver callback.
     *
     * @param Closure(Connection, string, null|Closure): Blueprint $resolver
     */
    public function blueprintResolver(Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$defaultStringLength = self::DEFAULT_STRING_LENGTH;
        static::$defaultTimePrecision = self::DEFAULT_TIME_PRECISION;
        static::$defaultMorphKeyType = self::DEFAULT_MORPH_KEY_TYPE;
        static::flushMacros();
    }
}
