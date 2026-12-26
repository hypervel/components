<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema\Grammars;

use Hypervel\Database\Query\Expression;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\IndexDefinition;
use Hypervel\Database\Schema\SQLiteBuilder;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Collection;
use Hypervel\Support\Fluent;
use Override;
use RuntimeException;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function preg_match;
use function preg_replace;
use function sprintf;
use function strcasecmp;
use function strtolower;
use function ucfirst;
use function version_compare;

class SQLiteGrammar extends Grammar
{
    /**
     * The possible column modifiers.
     *
     * @var string[]
     */
    protected array $modifiers = ['Increment', 'Nullable', 'Default', 'Collate', 'VirtualAs', 'StoredAs'];

    /**
     * The columns available as serials.
     *
     * @var string[]
     */
    protected array $serials = ['bigInteger', 'integer', 'mediumInteger', 'smallInteger', 'tinyInteger'];

    /**
     * Get the commands to be compiled on the alter command.
     *
     * @return list<string>
     */
    public function getAlterCommands(): array
    {
        $alterCommands = ['change', 'primary', 'dropPrimary', 'foreign', 'dropForeign'];

        if (version_compare($this->connection->getServerVersion(), '3.35', '<')) {
            $alterCommands[] = 'dropColumn';
        }

        return $alterCommands;
    }

    /**
     * Compile the query to determine the SQL text that describes the given object.
     */
    public function compileSqlCreateStatement(?string $schema, string $name, string $type = 'table'): string
    {
        // SQLite identifiers ignore ASCII case even though sqlite_master.name uses binary comparison.
        return sprintf(
            'select "sql" from %s.sqlite_master where type = %s and name = %s collate nocase',
            $this->wrapValue($schema ?? 'main'),
            $this->quoteString($type),
            $this->quoteString($name)
        );
    }

    /**
     * Compile the query to determine if the dbstat table is available.
     */
    public function compileDbstatExists(): string
    {
        return "select exists (select 1 from pragma_compile_options where compile_options = 'ENABLE_DBSTAT_VTAB') as enabled";
    }

    /**
     * Compile the query to determine the schemas.
     */
    public function compileSchemas(): string
    {
        return 'select name, file as path, name = \'main\' as "default" from pragma_database_list order by name';
    }

    /**
     * Compile the query to determine if the given table exists.
     */
    public function compileTableExists(?string $schema, string $table): string
    {
        // Match SQLite's case-insensitive identifier lookup, as in compileSqlCreateStatement().
        return sprintf(
            'select exists (select 1 from %s.sqlite_master where name = %s collate nocase and type = \'table\') as "exists"',
            $this->wrapValue($schema ?? 'main'),
            $this->quoteString($table)
        );
    }

    /**
     * Compile the query to determine the tables.
     *
     * @param null|string|string[] $schema
     */
    public function compileTables(string|array|null $schema, bool $withSize = false): string
    {
        return 'select tl.name as name, tl.schema as schema'
            . ($withSize ? ', (select sum(s.pgsize) '
                . 'from (select tl.name as name union select il.name as name from pragma_index_list(tl.name, tl.schema) as il) as es '
                . 'join dbstat(tl.schema) as s on s.name = es.name) as size' : '')
            . ' from pragma_table_list as tl where'
            . (match (true) {
                ! empty($schema) && is_array($schema) => ' tl.schema in (' . $this->quoteString($schema) . ') and',
                is_string($schema) => ' tl.schema = ' . $this->quoteString($schema) . ' and',
                default => '',
            })
            . " tl.type in ('table', 'virtual') and tl.name not like 'sqlite\\_%' escape '\\' "
            . 'order by tl.schema, tl.name';
    }

    /**
     * Compile the query for legacy versions of SQLite to determine the tables.
     */
    public function compileLegacyTables(string $schema, bool $withSize = false): string
    {
        return $withSize
            ? sprintf(
                'select m.tbl_name as name, %s as schema, sum(s.pgsize) as size from %s.sqlite_master as m '
                . 'join dbstat(%s) as s on s.name = m.name '
                . "where m.type in ('table', 'index') and m.tbl_name not like 'sqlite\\_%%' escape '\\' "
                . 'group by m.tbl_name '
                . 'order by m.tbl_name',
                $this->quoteString($schema),
                $this->wrapValue($schema),
                $this->quoteString($schema)
            )
            : sprintf(
                'select name, %s as schema from %s.sqlite_master '
                . "where type = 'table' and name not like 'sqlite\\_%%' escape '\\' order by name",
                $this->quoteString($schema),
                $this->wrapValue($schema)
            );
    }

    /**
     * Compile the query to determine the views.
     *
     * @param null|string|string[] $schema
     */
    public function compileViews(string|array|null $schema): string
    {
        return sprintf(
            "select name, %s as schema, sql as definition from %s.sqlite_master where type = 'view' order by name",
            // @phpstan-ignore argument.type (SQLiteBuilder compiles one schema name at a time)
            $this->quoteString($schema),
            // @phpstan-ignore argument.type (SQLiteBuilder compiles one schema name at a time)
            $this->wrapValue($schema)
        );
    }

    /**
     * Compile the query to determine the columns.
     */
    public function compileColumns(?string $schema, string $table): string
    {
        // Rowid aliases have no separate primary-key index, unlike inline DESC and WITHOUT ROWID keys.
        return sprintf(
            'select name, type, not "notnull" as "nullable", dflt_value as "default", pk as "primary", hidden as "extra", '
            . 'pk > 0 and not exists (select 1 from pragma_index_list(%s, %s) where origin = \'pk\') as auto_increment '
            . 'from pragma_table_xinfo(%s, %s) order by cid asc',
            $this->quoteString($table),
            $this->quoteString($schema ?? 'main'),
            $this->quoteString($table),
            $this->quoteString($schema ?? 'main')
        );
    }

    /**
     * Compile the query to determine the indexes.
     */
    public function compileIndexes(?string $schema, string $table): string
    {
        $schema ??= 'main';
        $quotedTable = $this->quoteString($table);
        $quotedSchema = $this->quoteString($schema);

        // Partial indexes must remain non-reconstructible so rebuilds and renames
        // replay their stored predicate SQL instead of silently creating a full index.
        return sprintf(
            'select \'primary\' as name, group_concat(hex(col)) as columns, group_concat(hex(col)) as key_columns, 1 as "unique", 1 as "primary", null as sql, \'pk\' as origin, 1 as reconstructible, 0 as partial, null as collations, null as "descending" '
            . 'from (select name as col from pragma_table_xinfo(%s, %s) where pk > 0 order by pk, cid) group by name '
            . 'union all select name, case when count(*) = count(col) then group_concat(col) end as columns, group_concat(coalesce(col, \'-\')) as key_columns, "unique", origin = \'pk\' as "primary", sql, origin, not partial and min(simple) as reconstructible, partial, '
            . 'case when count(*) = count(col) then group_concat(collation) end as collations, '
            . 'case when count(*) = count(col) then group_concat("descending") end as "descending" '
            . 'from (select il.*, case when ii.name is not null then hex(ii.name) end as col, hex(ii.coll) as collation, ii."desc" as "descending", '
            . 'ii.name is not null and ii."desc" = 0 and lower(ii.coll) = \'binary\' as simple, '
            . '(select sql from %s.sqlite_master where type = \'index\' and name = il.name) as sql '
            . 'from pragma_index_list(%s, %s) il left join pragma_index_xinfo(il.name, %s) ii on ii.key = 1 order by il.seq, ii.seqno) '
            . 'group by name, "unique", "primary", sql, origin, partial',
            $quotedTable,
            $quotedSchema,
            $this->wrapValue($schema),
            $quotedTable,
            $quotedSchema,
            $quotedSchema
        );
    }

    /**
     * Compile the query to determine the foreign keys.
     */
    public function compileForeignKeys(?string $schema, string $table): string
    {
        return sprintf(
            'select group_concat(hex("from")) as columns, %s as foreign_schema, "table" as foreign_table, '
            . 'case when count(*) = count(target_column) then group_concat(hex(target_column)) end as foreign_columns, '
            . 'max("to" is null) as implicit, on_update, on_delete '
            . 'from (select fk.*, coalesce(fk."to", (select name from pragma_table_info(fk."table", %s) where pk = fk.seq + 1)) as target_column '
            . 'from pragma_foreign_key_list(%s, %s) fk order by id desc, seq) '
            . 'group by id, "table", on_update, on_delete',
            $schema = $this->quoteString($schema ?? 'main'),
            $schema,
            $this->quoteString($table),
            $schema
        );
    }

    /**
     * Compile a create table command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileCreate(Blueprint $blueprint, Fluent $command): string
    {
        if (! is_null($blueprint->rangePartitionColumns)) {
            throw new RuntimeException('This database driver does not support table partitioning.');
        }

        return sprintf(
            '%s table %s (%s%s%s)',
            $blueprint->temporary ? 'create temporary' : 'create',
            $this->wrapTable($blueprint),
            implode(', ', $this->getColumns($blueprint)),
            $this->addForeignKeys($this->getCommandsByName($blueprint, 'foreign')),
            $this->addPrimaryKeys($this->getCommandByName($blueprint, 'primary'))
        );
    }

    /**
     * Get the foreign key syntax for a table creation statement.
     *
     * @param array<int, Fluent<string, *>> $foreignKeys
     */
    protected function addForeignKeys(array $foreignKeys): string
    {
        return (new Collection($foreignKeys))->reduce(function ($sql, $foreign) {
            // Once we have all the foreign key commands for the table creation statement
            // we'll loop through each of them and add them to the create table SQL we
            // are building, since SQLite needs foreign keys on the tables creation.
            return $sql . $this->getForeignKey($foreign);
        }, '');
    }

    /**
     * Get the SQL for the foreign key.
     *
     * @param Fluent<string, *> $foreign
     */
    protected function getForeignKey(Fluent $foreign): string
    {
        // We need to columnize the columns that the foreign key is being defined for
        // so that it is a properly formatted list. Once we have done this, we can
        // return the foreign key SQL declaration to the calling method for use.
        $sql = sprintf(
            ', foreign key(%s) references %s%s',
            $this->columnize($foreign->columns),
            $this->wrapTable($foreign->on),
            (array) $foreign->references === [] ? '' : '(' . $this->columnize((array) $foreign->references) . ')'
        );

        if (! is_null($foreign->onDelete)) {
            $sql .= " on delete {$foreign->onDelete}";
        }

        // If this foreign key specifies the action to be taken on update we will add
        // that to the statement here. We'll append it to this SQL and then return
        // this SQL so we can keep adding any other foreign constraints to this.
        if (! is_null($foreign->onUpdate)) {
            $sql .= " on update {$foreign->onUpdate}";
        }

        return $sql;
    }

    /**
     * Get the primary key syntax for a table creation statement.
     *
     * @param null|Fluent<string, *> $primary
     */
    protected function addPrimaryKeys(?Fluent $primary): ?string
    {
        if (! is_null($primary)) {
            return ", primary key ({$this->columnizeIndexedColumns($primary)})";
        }

        return null;
    }

    /**
     * Convert indexed columns and their SQLite attributes to SQL.
     *
     * @param Fluent<string, *> $index
     */
    protected function columnizeIndexedColumns(Fluent $index): string
    {
        return implode(', ', array_map(function (mixed $column, int|string $offset) use ($index): string {
            $sql = $this->wrap($column);
            $collation = $index->collations[$offset] ?? null;
            $columnCollation = $index->columnCollations[$offset] ?? null;

            if (is_string($collation)
                && (! is_string($columnCollation) || strcasecmp($collation, $columnCollation) !== 0)) {
                $sql .= ' collate ' . $this->wrapValue($collation);
            }

            if (($index->descending[$offset] ?? false) === true) {
                $sql .= ' desc';
            }

            return $sql;
        }, $index->columns, array_keys($index->columns)));
    }

    /**
     * Compile alter table commands for adding columns.
     *
     * @param Fluent<string, *> $command
     */
    public function compileAdd(Blueprint $blueprint, Fluent $command): string
    {
        return sprintf(
            'alter table %s add column %s',
            $this->wrapTable($blueprint),
            $this->getColumn($blueprint, $command->column)
        );
    }

    /**
     * Compile alter table command into a series of SQL statements.
     *
     * @param Fluent<string, *> $command
     * @return list<string>
     */
    public function compileAlter(Blueprint $blueprint, Fluent $command): array
    {
        $tableSql = $blueprint->getState()->getTableSql();

        if ($tableSql === '' && $this->connection->pretending()) {
            return ["-- SQLite cannot preview table rebuild for [{$blueprint->getTable()}] because the table does not exist yet."];
        }

        $scannableTableSql = $this->tableSqlForScanning($tableSql);
        $this->ensureTableCanBeRebuilt($blueprint, $scannableTableSql);
        $tableOptions = $this->compileTableOptions($scannableTableSql);
        $stateColumns = $blueprint->getState()->getColumns();
        $primaryKey = $blueprint->getState()->getPrimaryKey();
        $definedColumnNames = array_map(fn (Fluent $column) => strtolower($column->name), $stateColumns);
        $columnNames = [];
        $autoIncrementColumn = null;
        $inlinePrimaryColumn = null;

        $columns = (new Collection($stateColumns))
            ->map(function ($column) use ($blueprint, $primaryKey, &$columnNames, &$autoIncrementColumn, &$inlinePrimaryColumn) {
                $name = $this->wrap($column);
                $type = $column->full_type_definition ?? $this->getType($column);

                $autoIncrementColumn = $column->autoIncrement ? $column->name : $autoIncrementColumn;
                // Inline INTEGER PRIMARY KEY DESC is not a rowid alias; the table-level form is.
                $inlineDescending = ! $column->autoIncrement && strtolower($type) === 'integer'
                    && $primaryKey?->descending === [true] && $primaryKey->columns === [$column->name];
                if ($column->autoIncrement || $inlineDescending) {
                    $inlinePrimaryColumn = $column->name;
                }

                if (is_null($column->virtualAs) && is_null($column->virtualAsJson)
                    && is_null($column->storedAs) && is_null($column->storedAsJson)) {
                    $columnNames[] = $name;
                }

                return $this->addModifiers(
                    $name . ' ' . $type . ($inlineDescending ? ' primary key desc' : ''),
                    $blueprint,
                    $column
                );
            })->all();

        $inlineUniqueConstraints = [];

        $indexes = (new Collection($blueprint->getState()->getIndexes()))
            ->map(function (Fluent $index) use ($blueprint, $definedColumnNames, &$inlineUniqueConstraints) {
                $referencedColumns = array_filter(
                    $index->columns,
                    static fn (mixed $column): bool => is_string($column),
                );

                if (is_string($index->whereNotNull)) {
                    $referencedColumns[] = $index->whereNotNull;
                }

                if (! empty(array_diff(array_map('strtolower', $referencedColumns), $definedColumnNames))) {
                    throw new RuntimeException(
                        "Cannot rebuild table [{$blueprint->getTable()}] because index [{$index->index}] references a dropped column."
                    );
                }

                if ($index->existing && $index->origin === 'u' && is_null($index->storedSql)) {
                    $inlineUniqueConstraints[] = 'unique (' . $this->columnizeIndexedColumns($index) . ')';

                    return null;
                }

                return $this->compileRebuiltIndex($blueprint, $index);
            })
            ->filter(fn (?string $sql) => ! is_null($sql))
            ->values()
            ->all();

        [$schema, $tableName] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());
        $tempTable = $this->wrapTable($blueprint, '__temp__' . $this->connection->getTablePrefix());
        $table = $this->wrapTable($blueprint);
        $columnNames = implode(', ', $columnNames);
        $sequenceUpdate = null;

        if ($autoIncrementColumn !== null) {
            $sequenceTable = $this->wrapValue($schema ?? 'main') . '.sqlite_sequence';
            $physicalName = $this->connection->getTablePrefix() . $tableName;
            // Copying surviving rows must not discard the IDs already allocated and deleted. SQLite creates the
            // temporary table's sequence row even when the copy inserts no rows, so this update always has a row.
            $sequenceUpdate = sprintf(
                'update %s set seq = max(seq, coalesce((select seq from %s where name = %s collate nocase), 0)) where name = %s',
                $sequenceTable,
                $sequenceTable,
                $this->quoteString($physicalName),
                $this->quoteString('__temp__' . $physicalName),
            );
        }

        // Rebuild guards must inspect foreign-key state on the write PDO they govern.
        $foreignKeyConstraintsEnabled = $this->connection->withoutPretending(
            fn (): mixed => $this->connection->scalar($this->pragma('foreign_keys'), [], false)
        );

        return array_values(array_filter(array_merge([
            $foreignKeyConstraintsEnabled ? $this->compileDisableForeignKeyConstraints() : null,
            sprintf(
                'create table %s (%s%s%s)%s',
                $tempTable,
                implode(', ', array_merge($columns, $inlineUniqueConstraints)),
                $this->addForeignKeys($blueprint->getState()->getForeignKeys()),
                $inlinePrimaryColumn !== null ? '' : $this->addPrimaryKeys($primaryKey),
                $tableOptions,
            ),
            sprintf('insert into %s (%s) select %s from %s', $tempTable, $columnNames, $columnNames, $table),
            $sequenceUpdate,
            sprintf('drop table %s', $table),
            sprintf('alter table %s rename to %s', $tempTable, $this->wrapTable($tableName)),
        ], $indexes, [$foreignKeyConstraintsEnabled ? $this->compileEnableForeignKeyConstraints() : null])));
    }

    /**
     * Determine whether stored table SQL declares AUTOINCREMENT.
     *
     * @internal
     */
    public function declaresAutoIncrement(string $sql): bool
    {
        return preg_match('/\bautoincrement\b/i', $this->tableSqlForScanning($sql)) === 1;
    }

    /**
     * Remove quoted values, identifiers, and comments before scanning stored table SQL.
     */
    protected function tableSqlForScanning(string $sql): string
    {
        /** @var string $scannableSql */
        $scannableSql = preg_replace(
            '~\'(?:\'\'|[^\'])*\'|"(?:""|[^"])*"|`(?:``|[^`])*`|\[(?:\]\]|[^\]])*\]|--[^\r\n]*|/\*.*?(?:\*/|\z)~s',
            ' ',
            $sql,
        );

        return $scannableSql;
    }

    /**
     * Ensure the stored table definition can be reconstructed without semantic loss.
     */
    protected function ensureTableCanBeRebuilt(Blueprint $blueprint, string $sql): void
    {
        $unsupportedClauses = [
            'CHECK constraint' => '/\bcheck\s*\(/i',
            'ON CONFLICT clause' => '/\bon\s+conflict\s+(?:rollback|fail|ignore|replace)\b/i',
        ];

        foreach ($unsupportedClauses as $clause => $pattern) {
            if (preg_match($pattern, $sql) === 1) {
                throw new RuntimeException(
                    "Cannot rebuild table [{$blueprint->getTable()}] because the {$clause} in its stored definition cannot be reconstructed."
                );
            }
        }

        if ($blueprint->getState()->getForeignKeys() !== []
            && preg_match(
                // Exempt the NOT form because it has the same behavior as SQLite's default.
                '/\bnot\s+deferrable\s+initially\s+deferred\b(*SKIP)(*F)|\bdeferrable\s+initially\s+deferred\b/i',
                $sql,
            ) === 1) {
            throw new RuntimeException(
                "Cannot rebuild table [{$blueprint->getTable()}] because the DEFERRABLE INITIALLY DEFERRED clause in its stored definition cannot be reconstructed."
            );
        }
    }

    /**
     * Compile table options retained from the stored definition.
     */
    protected function compileTableOptions(string $sql): string
    {
        if (preg_match(
            '/\)\s*(?<options>(?:without\s+rowid|strict)(?:\s*,\s*(?:without\s+rowid|strict))*)\s*\z/i',
            $sql,
            $matches,
        ) !== 1) {
            return '';
        }

        $options = [];

        if (preg_match('/\bwithout\s+rowid\b/i', $matches['options']) === 1) {
            $options[] = 'without rowid';
        }

        if (preg_match('/\bstrict\b/i', $matches['options']) === 1) {
            $options[] = 'strict';
        }

        return ' ' . implode(', ', $options);
    }

    /**
     * Compile an index retained across a table rebuild.
     *
     * @param Fluent<string, *> $index
     */
    protected function compileRebuiltIndex(Blueprint $blueprint, Fluent $index): string
    {
        if ($index->reconstructible) {
            return $this->{'compile' . ucfirst($index->name)}($blueprint, $index);
        }

        if ($index->columnRenamed) {
            throw new RuntimeException(
                "Cannot safely rebuild index [{$index->index}] across a column rename in the same blueprint. Move the rename after the rebuild-triggering command or use a separate Schema::table() call."
            );
        }

        if ($index->columnDropped
            && version_compare($this->connection->getServerVersion(), '3.35', '<')) {
            throw new RuntimeException(
                "Cannot safely rebuild index [{$index->index}] while dropping a column on this SQLite version. Drop the index first and recreate it after the column change."
            );
        }

        if ($index->existing && ! is_null($index->storedSql)) {
            return $this->compileStoredIndex(
                $blueprint,
                $index->storedSql,
                $index->renamed ? $index->index : null,
            );
        }

        if ($index->existing) {
            throw new RuntimeException(
                "Cannot rebuild index [{$index->index}] without its stored definition."
            );
        }

        return $this->{'compile' . ucfirst($index->name)}($blueprint, $index);
    }

    /**
     * Compile a stored index definition for the target schema and name.
     */
    protected function compileStoredIndex(Blueprint $blueprint, string $sql, ?string $name = null): string
    {
        $identifier = '(?:"(?:[^"]|"")*"|\x60(?:[^\x60]|\x60\x60)*\x60|\[(?:[^\]]|\]\])*\]|\'(?:[^\']|\'\')*\'|[^\s.]+)';
        // sqlite_schema normalizes the header and removes IF NOT EXISTS and schema qualifiers.
        $pattern = '/\A(?<prefix>CREATE (?:UNIQUE )?INDEX )(?<name>' . $identifier . ')(?<suffix>\s+(?i:ON)\s+.+)\z/s';

        if (preg_match($pattern, $sql, $matches) !== 1) {
            throw new RuntimeException('Cannot rebuild an index with an unrecognized stored definition.');
        }

        [$schema] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());

        if (is_null($schema) && is_null($name)) {
            return $sql;
        }

        return $matches['prefix']
            . (is_null($schema) ? '' : $this->wrapValue($schema) . '.')
            . (is_null($name) ? $matches['name'] : $this->wrapValue($name))
            . $matches['suffix'];
    }

    /**
     * Compile a change column command into a series of SQL statements.
     *
     * @param Fluent<string, *> $command
     * @return list<string>|string
     */
    #[Override]
    public function compileChange(Blueprint $blueprint, Fluent $command): array|string
    {
        // Handled on table alteration...
        return [];
    }

    /**
     * Compile a primary key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compilePrimary(Blueprint $blueprint, Fluent $command): null
    {
        // Handled on table creation or alteration...
        return null;
    }

    /**
     * Compile a unique key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileUnique(Blueprint $blueprint, Fluent $command): string
    {
        [$schema, $table] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());

        return sprintf(
            'create unique index %s%s on %s (%s)',
            $schema !== null ? $this->wrapValue($schema) . '.' : '',
            $this->wrap($command->index),
            $this->wrapTable($table),
            $this->columnizeIndexedColumns($command)
        );
    }

    /**
     * Compile a plain index key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileIndex(Blueprint $blueprint, Fluent $command): string
    {
        [$schema, $table] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());

        return sprintf(
            'create index %s%s on %s (%s)%s',
            $schema !== null ? $this->wrapValue($schema) . '.' : '',
            $this->wrap($command->index),
            $this->wrapTable($table),
            $this->columnizeIndexedColumns($command),
            $this->compileWhereNotNull($command),
        );
    }

    /**
     * Compile a spatial index key command.
     *
     * @param Fluent<string, *> $command
     *
     * @throws RuntimeException
     */
    #[Unsupported]
    public function compileSpatialIndex(Blueprint $blueprint, Fluent $command): void
    {
        throw new RuntimeException('The database driver in use does not support spatial indexes.');
    }

    /**
     * Compile a foreign key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileForeign(Blueprint $blueprint, Fluent $command): ?string
    {
        // Handled on table creation or alteration...
        return null;
    }

    /**
     * Compile a drop table command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDrop(Blueprint $blueprint, Fluent $command): string
    {
        return 'drop table ' . $this->wrapTable($blueprint);
    }

    /**
     * Compile a drop table (if exists) command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropIfExists(Blueprint $blueprint, Fluent $command): string
    {
        return 'drop table if exists ' . $this->wrapTable($blueprint);
    }

    /**
     * Compile the SQL needed to drop all tables.
     */
    public function compileDropAllTables(?string $schema = null): string
    {
        return sprintf(
            "delete from %s.sqlite_master where type in ('table', 'index', 'trigger')",
            $this->wrapValue($schema ?? 'main')
        );
    }

    /**
     * Compile the SQL needed to drop all views.
     */
    public function compileDropAllViews(?string $schema = null): string
    {
        return sprintf(
            "delete from %s.sqlite_master where type in ('view')",
            $this->wrapValue($schema ?? 'main')
        );
    }

    /**
     * Compile the SQL needed to rebuild the database.
     */
    public function compileRebuild(?string $schema = null): string
    {
        return sprintf(
            'vacuum %s',
            $this->wrapValue($schema ?? 'main')
        );
    }

    /**
     * Compile a drop column command.
     *
     * @param Fluent<string, *> $command
     * @return null|list<string>
     */
    public function compileDropColumn(Blueprint $blueprint, Fluent $command): ?array
    {
        if (version_compare($this->connection->getServerVersion(), '3.35', '<')) {
            // Handled on table alteration...

            return null;
        }

        $table = $this->wrapTable($blueprint);

        $columns = $this->prefixArray('drop column', $this->wrapArray($command->columns));
        $statements = [];

        foreach ($columns as $column) {
            $statements[] = 'alter table ' . $table . ' ' . $column;
        }

        return $statements;
    }

    /**
     * Compile a drop primary key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropPrimary(Blueprint $blueprint, Fluent $command): null
    {
        // Handled on table alteration...
        return null;
    }

    /**
     * Compile a drop unique key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropUnique(Blueprint $blueprint, Fluent $command): string
    {
        return $this->compileDropIndex($blueprint, $command);
    }

    /**
     * Compile a drop index command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropIndex(Blueprint $blueprint, Fluent $command): string
    {
        [$schema] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());

        return sprintf(
            'drop index %s%s',
            $schema !== null ? $this->wrapValue($schema) . '.' : '',
            $this->wrap($command->index)
        );
    }

    /**
     * Compile a drop spatial index command.
     *
     * @param Fluent<string, *> $command
     *
     * @throws RuntimeException
     */
    #[Unsupported]
    public function compileDropSpatialIndex(Blueprint $blueprint, Fluent $command): void
    {
        throw new RuntimeException('The database driver in use does not support spatial indexes.');
    }

    /**
     * Compile a drop foreign key command.
     *
     * @param Fluent<string, *> $command
     *
     * @throws RuntimeException
     */
    public function compileDropForeign(Blueprint $blueprint, Fluent $command): null
    {
        if (empty($command->columns)) {
            throw new RuntimeException('This database driver does not support dropping foreign keys by name.');
        }

        // Handled on table alteration...
        return null;
    }

    /**
     * Compile a rename table command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileRename(Blueprint $blueprint, Fluent $command): string
    {
        $from = $this->wrapTable($blueprint);

        return "alter table {$from} rename to " . $this->wrapTable($command->to);
    }

    /**
     * Compile a rename index command.
     *
     * @param Fluent<string, *> $command
     * @return list<string>
     * @throws RuntimeException
     */
    public function compileRenameIndex(Blueprint $blueprint, Fluent $command): array
    {
        /** @var SQLiteBuilder $schema */
        $schema = $this->connection->getSchemaBuilder();

        $indexes = $this->connection->withoutPretending(
            static fn (): array => $schema->getIndexesForSchemaState($blueprint->getTable())
        );

        $index = Arr::first(
            $indexes,
            fn ($index) => strcasecmp($index['physical_name'], $command->from) === 0,
        );

        if (! $index) {
            if ($this->connection->pretending()) {
                return ["-- SQLite cannot preview renaming index [{$command->from}] on [{$blueprint->getTable()}] because the index does not exist yet."];
            }

            throw new RuntimeException("Index [{$command->from}] does not exist.");
        }

        if ($index['primary']) {
            throw new RuntimeException('SQLite does not support altering primary keys.');
        }

        if (is_null($index['sql'])) {
            throw new RuntimeException(
                "SQLite cannot rename the index [{$index['physical_name']}] because it backs a unique constraint. Change the table constraint instead."
            );
        }

        if ($index['reconstructible']) {
            $columnCollations = [];

            $columns = $this->connection->withoutPretending(
                static fn (): array => $schema->getColumnsForSchemaState($blueprint->getTable())['columns']
            );

            foreach ($columns as $column) {
                $columnCollations[$column['name']] = $column['collation'] ?? 'BINARY';
            }

            $definition = new IndexDefinition([
                'index' => $command->to,
                'columns' => $index['columns'],
                'collations' => $index['collations'],
                'columnCollations' => array_map(
                    static fn (string $column): ?string => $columnCollations[$column] ?? null,
                    $index['columns'],
                ),
                'descending' => $index['descending'],
            ]);

            return [
                $this->compileDropIndex(
                    $blueprint,
                    new IndexDefinition(['index' => $index['physical_name']]),
                ),
                $index['unique']
                    ? $this->compileUnique($blueprint, $definition)
                    : $this->compileIndex($blueprint, $definition),
            ];
        }

        return [
            $this->compileDropIndex(
                $blueprint,
                new IndexDefinition(['index' => $index['physical_name']]),
            ),
            $this->compileStoredIndex($blueprint, $index['sql'], $command->to),
        ];
    }

    /**
     * Compile the command to enable foreign key constraints.
     */
    #[Override]
    public function compileEnableForeignKeyConstraints(): string
    {
        return $this->pragma('foreign_keys', 1);
    }

    /**
     * Compile the command to disable foreign key constraints.
     */
    #[Override]
    public function compileDisableForeignKeyConstraints(): string
    {
        return $this->pragma('foreign_keys', 0);
    }

    /**
     * Get the SQL to get or set a PRAGMA value.
     */
    public function pragma(string $key, mixed $value = null): string
    {
        return sprintf(
            'pragma %s%s',
            $key,
            is_null($value) ? '' : ' = ' . $value
        );
    }

    /**
     * Create the column definition for a char type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeChar(Fluent $column): string
    {
        return 'varchar';
    }

    /**
     * Create the column definition for a string type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeString(Fluent $column): string
    {
        return 'varchar';
    }

    /**
     * Create the column definition for a tiny text type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTinyText(Fluent $column): string
    {
        return 'text';
    }

    /**
     * Create the column definition for a text type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeText(Fluent $column): string
    {
        return 'text';
    }

    /**
     * Create the column definition for a medium text type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMediumText(Fluent $column): string
    {
        return 'text';
    }

    /**
     * Create the column definition for a long text type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeLongText(Fluent $column): string
    {
        return 'text';
    }

    /**
     * Create the column definition for an integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Create the column definition for a big integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBigInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Create the column definition for a medium integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMediumInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Create the column definition for a tiny integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTinyInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Create the column definition for a small integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeSmallInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Create the column definition for a float type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeFloat(Fluent $column): string
    {
        return 'float';
    }

    /**
     * Create the column definition for a double type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDouble(Fluent $column): string
    {
        return 'double';
    }

    /**
     * Create the column definition for a decimal type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDecimal(Fluent $column): string
    {
        return 'numeric';
    }

    /**
     * Create the column definition for a boolean type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBoolean(Fluent $column): string
    {
        return 'tinyint(1)';
    }

    /**
     * Create the column definition for an enumeration type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeEnum(Fluent $column): string
    {
        return sprintf(
            'varchar check ("%s" in (%s))',
            $column->name,
            $this->quoteString($column->allowed)
        );
    }

    /**
     * Create the column definition for a json type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeJson(Fluent $column): string
    {
        return $this->connection->getConfig('use_native_json') ? 'json' : 'text';
    }

    /**
     * Create the column definition for a jsonb type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeJsonb(Fluent $column): string
    {
        return $this->connection->getConfig('use_native_jsonb') ? 'jsonb' : 'text';
    }

    /**
     * Create the column definition for a date type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDate(Fluent $column): string
    {
        if ($column->useCurrent) {
            $column->default(new Expression('CURRENT_DATE'));
        }

        return 'date';
    }

    /**
     * Create the column definition for a date-time type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDateTime(Fluent $column): string
    {
        return $this->typeTimestamp($column);
    }

    /**
     * Create the column definition for a date-time (with time zone) type.
     *
     * Note: "SQLite does not have a storage class set aside for storing dates and/or times."
     *
     * @link https://www.sqlite.org/datatype3.html
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDateTimeTz(Fluent $column): string
    {
        return $this->typeDateTime($column);
    }

    /**
     * Create the column definition for a time type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTime(Fluent $column): string
    {
        return 'time';
    }

    /**
     * Create the column definition for a time (with time zone) type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTimeTz(Fluent $column): string
    {
        return $this->typeTime($column);
    }

    /**
     * Create the column definition for a timestamp type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTimestamp(Fluent $column): string
    {
        if ($column->useCurrent) {
            $column->default(new Expression('CURRENT_TIMESTAMP'));
        }

        return 'datetime';
    }

    /**
     * Create the column definition for a timestamp (with time zone) type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTimestampTz(Fluent $column): string
    {
        return $this->typeTimestamp($column);
    }

    /**
     * Create the column definition for a year type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeYear(Fluent $column): string
    {
        if ($column->useCurrent) {
            $column->default(new Expression("(CAST(strftime('%Y', 'now') AS INTEGER))"));
        }

        return $this->typeInteger($column);
    }

    /**
     * Create the column definition for a binary type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBinary(Fluent $column): string
    {
        return 'blob';
    }

    /**
     * Create the column definition for a medium binary type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMediumBinary(Fluent $column): string
    {
        return 'blob';
    }

    /**
     * Create the column definition for a long binary type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeLongBinary(Fluent $column): string
    {
        return 'blob';
    }

    /**
     * Create the column definition for a uuid type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeUuid(Fluent $column): string
    {
        return 'varchar';
    }

    /**
     * Create the column definition for an IP address type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeIpAddress(Fluent $column): string
    {
        return 'varchar';
    }

    /**
     * Create the column definition for a MAC address type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMacAddress(Fluent $column): string
    {
        return 'varchar';
    }

    /**
     * Create the column definition for a spatial Geometry type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeGeometry(Fluent $column): string
    {
        return 'geometry';
    }

    /**
     * Create the column definition for a spatial Geography type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeGeography(Fluent $column): string
    {
        return $this->typeGeometry($column);
    }

    // REMOVED: typeComputed(); the SQL Server-only Blueprint::computed() column type was removed.

    /**
     * Get the SQL for a generated virtual column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyVirtualAs(Blueprint $blueprint, Fluent $column): ?string
    {
        if (! is_null($virtualAs = $column->virtualAsJson)) {
            if ($this->isJsonSelector($virtualAs)) {
                $virtualAs = $this->wrapJsonSelector($virtualAs);
            }

            return " as ({$virtualAs})";
        }

        if (! is_null($virtualAs = $column->virtualAs)) {
            return " as ({$this->getValue($virtualAs)})";
        }

        return null;
    }

    /**
     * Get the SQL for a generated stored column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyStoredAs(Blueprint $blueprint, Fluent $column): ?string
    {
        if (! is_null($storedAs = $column->storedAsJson)) {
            if ($this->isJsonSelector($storedAs)) {
                $storedAs = $this->wrapJsonSelector($storedAs);
            }

            return " as ({$storedAs}) stored";
        }

        if (! is_null($storedAs = $column->storedAs)) {
            return " as ({$this->getValue($column->storedAs)}) stored";
        }

        return null;
    }

    /**
     * Get the SQL for a nullable column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyNullable(Blueprint $blueprint, Fluent $column): ?string
    {
        if (is_null($column->virtualAs)
            && is_null($column->virtualAsJson)
            && is_null($column->storedAs)
            && is_null($column->storedAsJson)) {
            return $column->nullable ? '' : ' not null';
        }

        if ($column->nullable === false) {
            return ' not null';
        }

        return null;
    }

    /**
     * Get the SQL for a default column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyDefault(Blueprint $blueprint, Fluent $column): ?string
    {
        if (! is_null($column->default) && is_null($column->virtualAs) && is_null($column->virtualAsJson) && is_null($column->storedAs)) {
            return ' default ' . $this->getDefaultValue($column->default);
        }

        return null;
    }

    /**
     * Get the SQL for an auto-increment column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyIncrement(Blueprint $blueprint, Fluent $column): ?string
    {
        if (in_array($column->type, $this->serials) && $column->autoIncrement) {
            return ' primary key autoincrement';
        }

        return null;
    }

    /**
     * Get the SQL for a collation column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyCollate(Blueprint $blueprint, Fluent $column): ?string
    {
        if (! is_null($column->collation)) {
            return " collate '{$column->collation}'";
        }

        return null;
    }

    /**
     * Wrap the given JSON selector.
     */
    protected function wrapJsonSelector(string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($value);

        return 'json_extract(' . $field . $path . ')';
    }
}
