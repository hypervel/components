<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Database\Schema\Builder;

/**
 * @method static void blueprintResolver((\Closure(\Hypervel\Database\Connection, string, null|\Closure): \Hypervel\Database\Schema\Blueprint) $resolver)
 * @method static void create(string $table, \Closure $callback)
 * @method static bool createDatabase(string $name)
 * @method static void createMigrationRepositoryTable(string $table)
 * @method static void createRangePartition(string $table, string $partition, array<int, \Hypervel\Contracts\Database\Query\Expression|float|int|string> $from, array<int, \Hypervel\Contracts\Database\Query\Expression|float|int|string> $to)
 * @method static void defaultMorphKeyType(string $type)
 * @method static void defaultStringLength(int $length)
 * @method static void defaultTimePrecision(int|null $precision)
 * @method static bool disableForeignKeyConstraints()
 * @method static void drop(string $table)
 * @method static void dropAllTables()
 * @method static void dropAllTypes()
 * @method static void dropAllViews()
 * @method static void dropColumns(string $table, array<string>|string $columns)
 * @method static bool dropDatabaseIfExists(string $name)
 * @method static void dropIfExists(string $table)
 * @method static bool enableForeignKeyConstraints()
 * @method static void ensureExtensionExists(string $name, string|null $schema = null)
 * @method static void ensureVectorExtensionExists(string|null $schema = null)
 * @method static void executeBlueprint(\Hypervel\Database\Schema\Blueprint $blueprint)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static array getColumn(string $table, string $column)
 * @method static array<int, string> getColumnListing(string $table)
 * @method static array<int, array> getColumns(string $table)
 * @method static string getColumnType(string $table, string $column, bool $fullDefinition = false)
 * @method static \Hypervel\Database\Connection getConnection()
 * @method static null|string[] getCurrentSchemaListing()
 * @method static string|null getCurrentSchemaName()
 * @method static array<int, array> getForeignKeys(string $table)
 * @method static array<int, array> getIndexes(string $table)
 * @method static array<int, string> getIndexListing(string $table)
 * @method static array<int, array> getPartitions(string $table)
 * @method static array<int, array> getSchemas()
 * @method static array<int, string> getTableListing(array|string|null $schema = null, bool $schemaQualified = true)
 * @method static array<int, array> getTables(null|string|string[] $schema = null)
 * @method static array<int, array> getTypes(array|string|null $schema = null)
 * @method static array<int, array> getViews(array|string|null $schema = null)
 * @method static bool hasColumn(string $table, string $column)
 * @method static bool hasColumns(string $table, array<string> $columns)
 * @method static bool hasForeignKey(string $table, array|string $foreignKey)
 * @method static bool hasIndex(string $table, array|string $index, string|null $type = null)
 * @method static bool hasMacro(string $name)
 * @method static bool hasTable(string $table)
 * @method static bool hasView(string $view)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static void morphUsingUlids()
 * @method static void morphUsingUuids()
 * @method static array parseSchemaAndTable(string $reference, string|bool|null $withDefaultSchema = null)
 * @method static string qualifyIndexName(string $name)
 * @method static void rename(string $from, string $to)
 * @method static void table(string $table, \Closure $callback)
 * @method static void truncateTables(array<int, string> $tables)
 * @method static void whenTableDoesntHaveColumn(string $table, string $column, \Closure $callback)
 * @method static void whenTableDoesntHaveIndex(string $table, array|string $index, \Closure $callback, string|null $type = null)
 * @method static void whenTableHasColumn(string $table, string $column, \Closure $callback)
 * @method static void whenTableHasIndex(string $table, array|string $index, \Closure $callback, string|null $type = null)
 * @method static list<TTable> withoutCoveredPartitions<TTable of array{schema_qualified_name: string, partition_of: null|string}>(list<TTable> $tables, list<string> $except = [])
 * @method static TReturn withoutForeignKeyConstraints<TReturn>((\Closure(): TReturn) $callback)
 *
 * @see \Hypervel\Database\Schema\Builder
 */
class Schema extends Facade
{
    /**
     * Indicates if the resolved facade should be cached.
     */
    protected static bool $cached = false;

    /**
     * Get a schema builder instance for a connection.
     */
    public static function connection(?string $name = null): Builder
    {
        return static::getFacadeRoot()->connection($name);
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'db.schema';
    }
}
