<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema\Grammars;

use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Fluent;
use Hypervel\Support\Stringable;
use Override;

use function array_key_exists;
use function array_map;
use function array_unshift;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_null;
use function is_string;
use function method_exists;
use function sprintf;
use function str_contains;
use function str_replace;
use function strtolower;
use function version_compare;

class PostgresGrammar extends Grammar
{
    /**
     * If this Grammar supports schema changes wrapped in a transaction.
     */
    protected bool $transactions = true;

    /**
     * The possible column modifiers.
     *
     * @var string[]
     */
    protected array $modifiers = ['Collate', 'Nullable', 'Default', 'VirtualAs', 'StoredAs', 'GeneratedAs', 'Increment'];

    /**
     * The columns available as serials.
     *
     * @var string[]
     */
    protected array $serials = ['bigInteger', 'integer', 'mediumInteger', 'smallInteger', 'tinyInteger'];

    /**
     * The commands to be executed outside of create or alter command.
     *
     * @var string[]
     */
    protected array $fluentCommands = ['AutoIncrementStartingValues', 'Comment'];

    /**
     * Compile a create database command.
     */
    public function compileCreateDatabase(string $name): string
    {
        $sql = parent::compileCreateDatabase($name);

        if ($charset = $this->connection->getConfig('charset')) {
            $sql .= sprintf(' encoding %s', $this->wrapValue($charset));
        }

        return $sql;
    }

    /**
     * Compile the query to determine the schemas.
     */
    public function compileSchemas(): string
    {
        return 'select nspname as name, nspname = current_schema() as "default" from pg_namespace where '
            . $this->compileSchemaWhereClause(null, 'nspname')
            . ' order by nspname';
    }

    /**
     * Compile the query to determine if the given table exists.
     */
    public function compileTableExists(?string $schema, string $table): ?string
    {
        return sprintf(
            'select exists (select 1 from pg_class c, pg_namespace n where '
            . "n.nspname = %s and c.relname = %s and c.relkind in ('r', 'p') and n.oid = c.relnamespace)",
            $schema !== null ? $this->quoteString($schema) : 'current_schema()',
            $this->quoteString($table)
        );
    }

    /**
     * Compile the query to determine the tables.
     *
     * @param null|string|string[] $schema
     */
    public function compileTables(string|array|null $schema): string
    {
        return 'select c.relname as name, n.nspname as schema, pg_total_relation_size(c.oid) as size, '
            . "obj_description(c.oid, 'pg_class') as comment, "
            . "(select pn.nspname || '.' || pc.relname from pg_inherits i join pg_class pc on pc.oid = i.inhparent "
            . 'join pg_namespace pn on pn.oid = pc.relnamespace '
            . 'where c.relispartition and i.inhrelid = c.oid) as partition_of from pg_class c, pg_namespace n '
            . "where c.relkind in ('r', 'p') and n.oid = c.relnamespace and "
            . "not exists (select 1 from pg_depend d where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e') and "
            . $this->compileSchemaWhereClause($schema, 'n.nspname')
            . ' order by n.nspname, c.relname';
    }

    /**
     * Compile the query to determine the views.
     */
    public function compileViews(string|array|null $schema): string
    {
        // Read catalog OIDs directly: resolving view names requires schema USAGE privileges.
        return 'select c.relname as name, n.nspname as schema, pg_get_viewdef(c.oid) as definition '
            . "from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relkind = 'v' and "
            . "not exists (select 1 from pg_depend d where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e') and "
            . $this->compileSchemaWhereClause($schema, 'n.nspname')
            . ' order by n.nspname, c.relname';
    }

    /**
     * Compile the query to determine the user-defined types.
     */
    public function compileTypes(string|array|null $schema): string
    {
        return 'select t.typname as name, n.nspname as schema, t.typtype as type, t.typcategory as category, '
            . "((t.typinput = 'array_in'::regproc and t.typoutput = 'array_out'::regproc) or t.typtype = 'm') as implicit "
            . 'from pg_type t join pg_namespace n on n.oid = t.typnamespace '
            . 'left join pg_class c on c.oid = t.typrelid '
            . 'left join pg_type el on el.oid = t.typelem '
            . 'left join pg_class ce on ce.oid = el.typrelid '
            . "where ((t.typrelid = 0 and (ce.relkind = 'c' or ce.relkind is null)) or c.relkind = 'c') "
            . "and not exists (select 1 from pg_depend d where d.classid = 'pg_type'::regclass and d.objid in (t.oid, t.typelem) and d.deptype = 'e') and "
            . $this->compileSchemaWhereClause($schema, 'n.nspname');
    }

    /**
     * Compile the query to compare the schema.
     *
     * @param null|array<array-key, string>|string $schema
     */
    protected function compileSchemaWhereClause(string|array|null $schema, string $column): string
    {
        return $column . (match (true) {
            ! empty($schema) && is_array($schema) => ' in (' . $this->quoteString($schema) . ')',
            is_string($schema) => ' = ' . $this->quoteString($schema),
            default => " <> 'information_schema' and {$column} not like 'pg\\_%'",
        });
    }

    /**
     * Compile the query to determine the columns.
     */
    public function compileColumns(?string $schema, string $table): string
    {
        $serverVersion = $this->connection->getServerVersion();

        return sprintf(
            'select a.attname as name, t.typname as type_name, format_type(a.atttypid, a.atttypmod) as type, '
            . '(select tc.collcollate from pg_catalog.pg_collation tc where tc.oid = a.attcollation) as collation, '
            . 'not a.attnotnull as nullable, a.attidentity as identity, '
            . '(select pg_get_expr(adbin, adrelid) from pg_attrdef where c.oid = pg_attrdef.adrelid and pg_attrdef.adnum = a.attnum) as default, '
            . (version_compare($serverVersion, '12.0', '<') ? "'' as generated, " : 'a.attgenerated as generated, ')
            . 'col_description(c.oid, a.attnum) as comment '
            . 'from pg_attribute a, pg_class c, pg_type t, pg_namespace n '
            . 'where c.relname = %s and n.nspname = %s and a.attnum > 0 and a.attrelid = c.oid and a.atttypid = t.oid and n.oid = c.relnamespace '
            . 'order by a.attnum',
            $this->quoteString($table),
            $schema !== null ? $this->quoteString($schema) : 'current_schema()'
        );
    }

    /**
     * Compile the query to determine the indexes.
     */
    public function compileIndexes(?string $schema, string $table): string
    {
        // Native rows preserve quoted column names and the positions of expression keys.
        return sprintf(
            'select ic.relname as name, a.attname as column_name, '
            . 'am.amname as "type", i.indisunique as "unique", i.indisprimary as "primary", '
            . 'i.indpred is not null as "partial" '
            . 'from pg_index i '
            . 'join pg_class tc on tc.oid = i.indrelid '
            . 'join pg_namespace tn on tn.oid = tc.relnamespace '
            . 'join pg_class ic on ic.oid = i.indexrelid '
            . 'join pg_am am on am.oid = ic.relam '
            // INCLUDE payloads are not index keys; PostgreSQL 10 has no indnkeyatts column.
            . 'join lateral unnest(i.indkey) with ordinality as indseq(num, ord) on '
            . (version_compare($this->connection->getServerVersion(), '11.0', '<') ? 'true ' : 'indseq.ord <= i.indnkeyatts ')
            . 'left join pg_attribute a on a.attrelid = i.indrelid and a.attnum = indseq.num '
            . 'where tc.relname = %s and tn.nspname = %s '
            . 'order by ic.relname, indseq.ord',
            $this->quoteString($table),
            $schema !== null ? $this->quoteString($schema) : 'current_schema()'
        );
    }

    /**
     * Compile the query to determine the foreign keys.
     */
    public function compileForeignKeys(?string $schema, string $table): string
    {
        return sprintf(
            'select c.conname as name, '
            . 'la.attname as column_name, '
            . 'fn.nspname as foreign_schema, fc.relname as foreign_table, '
            . 'fa.attname as foreign_column_name, '
            . 'c.confupdtype as on_update, c.confdeltype as on_delete '
            . 'from pg_constraint c '
            . 'join pg_class tc on c.conrelid = tc.oid '
            . 'join pg_namespace tn on tn.oid = tc.relnamespace '
            . 'join pg_class fc on c.confrelid = fc.oid '
            . 'join pg_namespace fn on fn.oid = fc.relnamespace '
            . 'join lateral unnest(c.conkey) with ordinality as conseq(num, ord) on true '
            . 'join pg_attribute la on la.attrelid = c.conrelid and la.attnum = conseq.num '
            . 'join pg_attribute fa on fa.attrelid = c.confrelid and fa.attnum = c.confkey[conseq.ord] '
            . "where c.contype = 'f' and tc.relname = %s and tn.nspname = %s "
            . 'order by c.conname, conseq.ord',
            $this->quoteString($table),
            $schema !== null ? $this->quoteString($schema) : 'current_schema()'
        );
    }

    /**
     * Compile the query to determine the partitions of a table.
     */
    public function compilePartitions(?string $schema, string $table): string
    {
        return sprintf(
            'select c.relname as name, n.nspname as schema, pg_get_expr(c.relpartbound, c.oid) as bounds '
            . 'from pg_inherits i '
            . 'join pg_class c on c.oid = i.inhrelid '
            . 'join pg_namespace n on n.oid = c.relnamespace '
            . 'join pg_class pc on pc.oid = i.inhparent '
            . 'join pg_namespace pn on pn.oid = pc.relnamespace '
            . 'where c.relispartition and pc.relname = %s and pn.nspname = %s '
            . 'order by n.nspname, c.relname',
            $this->quoteString($table),
            $schema !== null ? $this->quoteString($schema) : 'current_schema()'
        );
    }

    /**
     * Compile the query to determine the parents of the given tables and of their ancestors.
     *
     * @param list<string> $tables
     */
    public function compilePartitionAncestors(array $tables): string
    {
        $tables = implode(', ', array_map(
            fn (string $table): string => '(' . $this->quoteString(explode('.', $table, 2)) . ')',
            $tables
        ));

        return 'with recursive links (child, parent) as ('
            . 'select i.inhrelid, i.inhparent from pg_inherits i '
            . 'join pg_class c on c.oid = i.inhrelid join pg_namespace n on n.oid = c.relnamespace '
            . "where c.relispartition and (n.nspname, c.relname) in ({$tables}) "
            . 'union '
            . 'select i.inhrelid, i.inhparent from links l '
            . 'join pg_inherits i on i.inhrelid = l.parent join pg_class c on c.oid = i.inhrelid '
            . 'where c.relispartition) '
            . "select cn.nspname || '.' || c.relname as name, pn.nspname || '.' || pc.relname as partition_of "
            . 'from links l join pg_class c on c.oid = l.child join pg_namespace cn on cn.oid = c.relnamespace '
            . 'join pg_class pc on pc.oid = l.parent join pg_namespace pn on pn.oid = pc.relnamespace';
    }

    /**
     * Compile a create range partition command.
     *
     * @param list<ExpressionContract|float|int|string> $from
     * @param list<ExpressionContract|float|int|string> $to
     */
    public function compileCreateRangePartition(string $table, string $partition, array $from, array $to): string
    {
        return sprintf(
            'create table %s partition of %s for values from (%s) to (%s)',
            $this->wrapTable($partition),
            $this->wrapTable($table),
            $this->compilePartitionBound($from),
            $this->compilePartitionBound($to)
        );
    }

    /**
     * Compile the values of a partition bound.
     *
     * @param list<ExpressionContract|float|int|string> $values
     */
    protected function compilePartitionBound(array $values): string
    {
        // DDL cannot take bound parameters, so the values are embedded as escaped literals.
        return implode(', ', array_map(
            fn (mixed $value): string => $this->isExpression($value) ? $this->getValue($value) : $this->escape($value),
            $values
        ));
    }

    /**
     * Compile a create table command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileCreate(Blueprint $blueprint, Fluent $command): string
    {
        return sprintf(
            '%s table %s (%s)%s',
            $blueprint->temporary ? 'create temporary' : 'create',
            $this->wrapTable($blueprint),
            implode(', ', $this->getColumns($blueprint)),
            is_null($blueprint->rangePartitionColumns) ? '' : ' partition by range (' . $this->columnize($blueprint->rangePartitionColumns) . ')'
        );
    }

    /**
     * Compile a column addition command.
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
     * Compile the auto-incrementing column starting values.
     *
     * @param Fluent<string, *> $command
     */
    public function compileAutoIncrementStartingValues(Blueprint $blueprint, Fluent $command): ?string
    {
        if ($command->column->autoIncrement
            && $value = $command->column->get('startingValue', $command->column->get('from'))) {
            return sprintf(
                'select setval(pg_get_serial_sequence(%s, %s), %s, false)',
                $this->quoteString($this->wrapTable($blueprint)),
                $this->quoteString($command->column->name),
                $value
            );
        }

        return null;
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
        $column = $command->column;

        $changes = ['type ' . $this->getType($column) . $this->modifyCollate($blueprint, $column) . ($column->using !== null ? ' using ' . $this->getValue($column->using) : '')];

        foreach ($this->modifiers as $modifier) {
            if ($modifier === 'Collate') {
                continue;
            }

            if (method_exists($this, $method = "modify{$modifier}")) {
                $constraints = (array) $this->{$method}($blueprint, $column);

                foreach ($constraints as $constraint) {
                    // Keep generated clauses first so DROP EXPRESSION precedes SET/DROP DEFAULT.
                    if ($modifier === 'VirtualAs' || $modifier === 'StoredAs') {
                        array_unshift($changes, $constraint);
                    } else {
                        $changes[] = $constraint;
                    }
                }
            }
        }

        return sprintf(
            'alter table %s %s',
            $this->wrapTable($blueprint),
            implode(', ', $this->prefixArray('alter column ' . $this->wrap($column), $changes))
        );
    }

    /**
     * Compile a primary key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compilePrimary(Blueprint $blueprint, Fluent $command): string
    {
        $columns = $this->columnize($command->columns);

        return 'alter table ' . $this->wrapTable($blueprint) . " add primary key ({$columns})";
    }

    /**
     * Compile a unique key command.
     *
     * @param Fluent<string, *> $command
     * @return string[]
     */
    public function compileUnique(Blueprint $blueprint, Fluent $command): array
    {
        $nullsStatement = '';

        if (! is_null($command->nullsNotDistinct)) {
            $nullsStatement = ' nulls ' . ($command->nullsNotDistinct ? 'not distinct' : 'distinct');
        }
        $uniqueStatement = 'unique' . $nullsStatement;

        if ($command->online || $command->algorithm) {
            $createIndexSql = sprintf(
                'create unique index %s%s on %s%s (%s)%s',
                $command->online ? 'concurrently ' : '',
                $this->wrap($command->index),
                $this->wrapTable($blueprint),
                $command->algorithm ? ' using ' . $command->algorithm : '',
                $this->columnize($command->columns),
                $nullsStatement
            );

            $sql = sprintf(
                'alter table %s add constraint %s unique using index %s',
                $this->wrapTable($blueprint),
                $this->wrap($command->index),
                $this->wrap($command->index)
            );
        } else {
            $sql = sprintf(
                'alter table %s add constraint %s %s (%s)',
                $this->wrapTable($blueprint),
                $this->wrap($command->index),
                $uniqueStatement,
                $this->columnize($command->columns)
            );
        }

        if (! is_null($command->deferrable)) {
            $sql .= $command->deferrable ? ' deferrable' : ' not deferrable';
        }

        if ($command->deferrable && ! is_null($command->initiallyImmediate)) {
            $sql .= $command->initiallyImmediate ? ' initially immediate' : ' initially deferred';
        }

        return isset($createIndexSql) ? [$createIndexSql, $sql] : [$sql];
    }

    /**
     * Compile a plain index key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileIndex(Blueprint $blueprint, Fluent $command): string
    {
        return sprintf(
            'create index %s%s on %s%s (%s)%s',
            $command->online ? 'concurrently ' : '',
            $this->wrap($command->index),
            $this->wrapTable($blueprint),
            $command->algorithm ? ' using ' . $command->algorithm : '',
            $this->columnize($command->columns),
            $this->compileWhereNotNull($command),
        );
    }

    /**
     * Compile a fulltext index key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileFulltext(Blueprint $blueprint, Fluent $command): string
    {
        $language = $command->language ?: 'english';

        $columns = array_map(function ($column) use ($language) {
            return "to_tsvector({$this->quoteString($language)}, {$this->wrap($column)})";
        }, $command->columns);

        // Unlike Laravel, each vector of a multi-column index is coalesced, matching the query grammar's full-text
        // expression so a null column doesn't hide the row and searches can still use the index.
        if (count($columns) > 1) {
            $columns = array_map(fn (string $vector): string => "coalesce({$vector}, ''::tsvector)", $columns);
        }

        return sprintf(
            'create index %s%s on %s using gin ((%s))',
            $command->online ? 'concurrently ' : '',
            $this->wrap($command->index),
            $this->wrapTable($blueprint),
            implode(' || ', $columns)
        );
    }

    /**
     * Compile a spatial index key command.
     *
     * @param Fluent<string, mixed> $command
     */
    public function compileSpatialIndex(Blueprint $blueprint, Fluent $command): string
    {
        $command->algorithm = 'gist';

        if (! is_null($command->operatorClass)) {
            return $this->compileIndexWithOperatorClass($blueprint, $command);
        }

        return $this->compileIndex($blueprint, $command);
    }

    /**
     * Compile a vector index key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileVectorIndex(Blueprint $blueprint, Fluent $command): string
    {
        return $this->compileIndexWithOperatorClass($blueprint, $command);
    }

    /**
     * Compile a spatial index with operator class key command.
     *
     * @param Fluent<string, *> $command
     */
    protected function compileIndexWithOperatorClass(Blueprint $blueprint, Fluent $command): string
    {
        $columns = $this->columnizeWithOperatorClass($command->columns, $command->operatorClass);

        return sprintf(
            'create index %s%s on %s%s (%s)',
            $command->online ? 'concurrently ' : '',
            $this->wrap($command->index),
            $this->wrapTable($blueprint),
            $command->algorithm ? ' using ' . $command->algorithm : '',
            $columns
        );
    }

    /**
     * Convert an array of column names to a delimited string with operator class.
     *
     * @param array<int, ExpressionContract|string> $columns
     */
    protected function columnizeWithOperatorClass(array $columns, string $operatorClass): string
    {
        return implode(', ', array_map(function ($column) use ($operatorClass) {
            return $this->wrap($column) . ' ' . $operatorClass;
        }, $columns));
    }

    /**
     * Compile a foreign key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileForeign(Blueprint $blueprint, Fluent $command): string
    {
        $sql = parent::compileForeign($blueprint, $command);

        if (! is_null($command->deferrable)) {
            $sql .= $command->deferrable ? ' deferrable' : ' not deferrable';
        }

        if ($command->deferrable && ! is_null($command->initiallyImmediate)) {
            $sql .= $command->initiallyImmediate ? ' initially immediate' : ' initially deferred';
        }

        if ($command->notValid) {
            $sql .= ' not valid';
        }

        // @phpstan-ignore return.type (the base grammar always returns SQL)
        return $sql;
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
     *
     * @param array<int, string> $tables
     */
    public function compileDropAllTables(array $tables): string
    {
        return 'drop table ' . implode(', ', $this->escapeNames($tables)) . ' cascade';
    }

    /**
     * Compile the SQL needed to drop all views.
     *
     * @param array<int, string> $views
     */
    public function compileDropAllViews(array $views): string
    {
        return 'drop view ' . implode(', ', $this->escapeNames($views)) . ' cascade';
    }

    /**
     * Compile the SQL needed to drop all types.
     *
     * @param array<int, string> $types
     */
    public function compileDropAllTypes(array $types): string
    {
        return 'drop type ' . implode(', ', $this->escapeNames($types)) . ' cascade';
    }

    /**
     * Compile the SQL needed to drop all domains.
     *
     * @param array<int, string> $domains
     */
    public function compileDropAllDomains(array $domains): string
    {
        return 'drop domain ' . implode(', ', $this->escapeNames($domains)) . ' cascade';
    }

    /**
     * Compile a drop column command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropColumn(Blueprint $blueprint, Fluent $command): string
    {
        $columns = $this->prefixArray('drop column', $this->wrapArray($command->columns));

        return 'alter table ' . $this->wrapTable($blueprint) . ' ' . implode(', ', $columns);
    }

    /**
     * Compile a drop primary key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropPrimary(Blueprint $blueprint, Fluent $command): string
    {
        [, $table] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());
        $index = $this->wrap("{$this->connection->getTablePrefix()}{$table}_pkey");

        return 'alter table ' . $this->wrapTable($blueprint) . " drop constraint {$index}";
    }

    /**
     * Compile a drop unique key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropUnique(Blueprint $blueprint, Fluent $command): string
    {
        $index = $this->wrap($command->index);

        return "alter table {$this->wrapTable($blueprint)} drop constraint {$index}";
    }

    /**
     * Compile a drop index command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropIndex(Blueprint $blueprint, Fluent $command): string
    {
        return "drop index {$this->wrapIndex($blueprint, $command->index)}";
    }

    /**
     * Compile a drop fulltext index command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropFullText(Blueprint $blueprint, Fluent $command): string
    {
        return $this->compileDropIndex($blueprint, $command);
    }

    /**
     * Compile a drop spatial index command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropSpatialIndex(Blueprint $blueprint, Fluent $command): string
    {
        return $this->compileDropIndex($blueprint, $command);
    }

    /**
     * Compile a drop vector index command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropVectorIndex(Blueprint $blueprint, Fluent $command): string
    {
        return $this->compileDropIndex($blueprint, $command);
    }

    /**
     * Compile a drop foreign key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropForeign(Blueprint $blueprint, Fluent $command): string
    {
        $index = $this->wrap($command->index);

        return "alter table {$this->wrapTable($blueprint)} drop constraint {$index}";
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
     */
    public function compileRenameIndex(Blueprint $blueprint, Fluent $command): string
    {
        return sprintf(
            'alter index %s rename to %s',
            $this->wrapIndex($blueprint, $command->from),
            $this->wrap($command->to)
        );
    }

    /**
     * Wrap an index name, qualifying it with the schema of the blueprint's table.
     */
    protected function wrapIndex(Blueprint $blueprint, string $index): string
    {
        [$schema] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($blueprint->getTable());

        return $schema !== null && ! str_contains($index, '.')
            ? $this->wrapValue($schema) . '.' . $this->wrap($index)
            : $this->wrap($index);
    }

    /**
     * Compile the command to enable foreign key constraints.
     */
    #[Override]
    public function compileEnableForeignKeyConstraints(): string
    {
        return 'SET CONSTRAINTS ALL IMMEDIATE;';
    }

    /**
     * Compile the command to disable foreign key constraints.
     */
    #[Override]
    public function compileDisableForeignKeyConstraints(): string
    {
        return 'SET CONSTRAINTS ALL DEFERRED;';
    }

    /**
     * Compile a comment command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileComment(Blueprint $blueprint, Fluent $command): ?string
    {
        if (! is_null($comment = $command->column->comment) || $command->column->change) {
            return sprintf(
                'comment on column %s.%s is %s',
                $this->wrapTable($blueprint),
                $this->wrap($command->column->name),
                is_null($comment) ? 'NULL' : "'" . str_replace("'", "''", $comment) . "'"
            );
        }

        return null;
    }

    /**
     * Compile a table comment command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileTableComment(Blueprint $blueprint, Fluent $command): string
    {
        return sprintf(
            'comment on table %s is %s',
            $this->wrapTable($blueprint),
            "'" . str_replace("'", "''", $command->comment) . "'"
        );
    }

    /**
     * Quote-escape the given tables, views, or types.
     *
     * @param array<int, string> $names
     * @return array<int, string>
     */
    public function escapeNames(array $names): array
    {
        return array_map(
            fn ($name) => (new Stringable($name))->explode('.')->map($this->wrapValue(...))->implode('.'),
            $names
        );
    }

    /**
     * Create the column definition for a char type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeChar(Fluent $column): string
    {
        if ($column->length) {
            return "char({$column->length})";
        }

        return 'char';
    }

    /**
     * Create the column definition for a string type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeString(Fluent $column): string
    {
        if ($column->length) {
            return "varchar({$column->length})";
        }

        return 'varchar';
    }

    /**
     * Create the column definition for a tiny text type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTinyText(Fluent $column): string
    {
        return 'varchar(255)';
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
        return $column->autoIncrement && is_null($column->generatedAs) && ! $column->change ? 'serial' : 'integer';
    }

    /**
     * Create the column definition for a big integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBigInteger(Fluent $column): string
    {
        return $column->autoIncrement && is_null($column->generatedAs) && ! $column->change ? 'bigserial' : 'bigint';
    }

    /**
     * Create the column definition for a medium integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMediumInteger(Fluent $column): string
    {
        return $this->typeInteger($column);
    }

    /**
     * Create the column definition for a tiny integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTinyInteger(Fluent $column): string
    {
        return $this->typeSmallInteger($column);
    }

    /**
     * Create the column definition for a small integer type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeSmallInteger(Fluent $column): string
    {
        return $column->autoIncrement && is_null($column->generatedAs) && ! $column->change ? 'smallserial' : 'smallint';
    }

    /**
     * Create the column definition for a float type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeFloat(Fluent $column): string
    {
        if ($column->precision) {
            return "float({$column->precision})";
        }

        return 'float';
    }

    /**
     * Create the column definition for a double type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDouble(Fluent $column): string
    {
        return 'double precision';
    }

    /**
     * Create the column definition for a real type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeReal(Fluent $column): string
    {
        return 'real';
    }

    /**
     * Create the column definition for a decimal type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeDecimal(Fluent $column): string
    {
        return "decimal({$column->total}, {$column->places})";
    }

    /**
     * Create the column definition for a boolean type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeBoolean(Fluent $column): string
    {
        return 'boolean';
    }

    /**
     * Create the column definition for an enumeration type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeEnum(Fluent $column): string
    {
        return sprintf(
            'varchar(255) check ("%s" in (%s))',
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
        return 'json';
    }

    /**
     * Create the column definition for a jsonb type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeJsonb(Fluent $column): string
    {
        return 'jsonb';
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
     * @param Fluent<string, *> $column
     */
    protected function typeDateTimeTz(Fluent $column): string
    {
        return $this->typeTimestampTz($column);
    }

    /**
     * Create the column definition for a time type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTime(Fluent $column): string
    {
        return 'time' . (is_null($column->precision) ? '' : "({$column->precision})") . ' without time zone';
    }

    /**
     * Create the column definition for a time (with time zone) type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTimeTz(Fluent $column): string
    {
        return 'time' . (is_null($column->precision) ? '' : "({$column->precision})") . ' with time zone';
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

        return 'timestamp' . (is_null($column->precision) ? '' : "({$column->precision})") . ' without time zone';
    }

    /**
     * Create the column definition for a timestamp (with time zone) type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTimestampTz(Fluent $column): string
    {
        if ($column->useCurrent) {
            $column->default(new Expression('CURRENT_TIMESTAMP'));
        }

        return 'timestamp' . (is_null($column->precision) ? '' : "({$column->precision})") . ' with time zone';
    }

    /**
     * Create the column definition for a year type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeYear(Fluent $column): string
    {
        if ($column->useCurrent) {
            $column->default(new Expression('EXTRACT(YEAR FROM CURRENT_DATE)'));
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
        return 'bytea';
    }

    /**
     * Create the column definition for a medium binary type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMediumBinary(Fluent $column): string
    {
        return 'bytea';
    }

    /**
     * Create the column definition for a long binary type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeLongBinary(Fluent $column): string
    {
        return 'bytea';
    }

    /**
     * Create the column definition for a uuid type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeUuid(Fluent $column): string
    {
        return 'uuid';
    }

    /**
     * Create the column definition for an IP address type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeIpAddress(Fluent $column): string
    {
        return 'inet';
    }

    /**
     * Create the column definition for a MAC address type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeMacAddress(Fluent $column): string
    {
        return 'macaddr';
    }

    /**
     * Create the column definition for a spatial Geometry type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeGeometry(Fluent $column): string
    {
        if ($column->subtype) {
            return sprintf(
                'geometry(%s%s)',
                strtolower($column->subtype),
                $column->srid ? ',' . $column->srid : ''
            );
        }

        return 'geometry';
    }

    /**
     * Create the column definition for a spatial Geography type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeGeography(Fluent $column): string
    {
        if ($column->subtype) {
            return sprintf(
                'geography(%s%s)',
                strtolower($column->subtype),
                $column->srid ? ',' . $column->srid : ''
            );
        }

        return 'geography';
    }

    /**
     * Create the column definition for a vector type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeVector(Fluent $column): string
    {
        return isset($column->dimensions) && $column->dimensions !== ''
            ? "vector({$column->dimensions})"
            : 'vector';
    }

    /**
     * Create the column definition for a tsvector type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeTsvector(Fluent $column): string
    {
        return 'tsvector';
    }

    /**
     * Get the SQL for a collation column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyCollate(Blueprint $blueprint, Fluent $column): ?string
    {
        if (! is_null($column->collation)) {
            return ' collate ' . $this->wrapValue($column->collation);
        }

        return null;
    }

    /**
     * Get the SQL for a nullable column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyNullable(Blueprint $blueprint, Fluent $column): string
    {
        if ($column->change) {
            return $column->nullable ? 'drop not null' : 'set not null';
        }

        return $column->nullable ? ' null' : ' not null';
    }

    /**
     * Get the SQL for a default column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyDefault(Blueprint $blueprint, Fluent $column): ?string
    {
        if ($column->change) {
            // A restated generated expression cannot have an implicit DROP DEFAULT.
            if ($column->default === null && ($column->storedAs !== null || $column->virtualAs !== null)) {
                return null;
            }

            if (! $column->autoIncrement || ! is_null($column->generatedAs)) {
                return is_null($column->default) ? 'drop default' : 'set default ' . $this->getDefaultValue($column->default);
            }

            return null;
        }

        if (! is_null($column->default)) {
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
        if (! $column->change
            && ! $this->hasCommand($blueprint, 'primary')
            && (in_array($column->type, $this->serials) || ($column->generatedAs !== null))
            && $column->autoIncrement) {
            return ' primary key';
        }

        return null;
    }

    /**
     * Get the SQL for a generated virtual column modifier.
     *
     * @param Fluent<string, *> $column
     */
    protected function modifyVirtualAs(Blueprint $blueprint, Fluent $column): ?string
    {
        if ($column->change) {
            if (array_key_exists('virtualAs', $column->getAttributes())) {
                return is_null($column->virtualAs)
                    ? 'drop expression if exists'
                    : "set expression as ({$this->getValue($column->virtualAs)})";
            }

            return null;
        }

        if (! is_null($column->virtualAs)) {
            return " generated always as ({$this->getValue($column->virtualAs)}) virtual";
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
        if ($column->change) {
            if (array_key_exists('storedAs', $column->getAttributes())) {
                return is_null($column->storedAs)
                    ? 'drop expression if exists'
                    : "set expression as ({$this->getValue($column->storedAs)})";
            }

            return null;
        }

        if (! is_null($column->storedAs)) {
            return " generated always as ({$this->getValue($column->storedAs)}) stored";
        }

        return null;
    }

    /**
     * Get the SQL for an identity column modifier.
     *
     * @param Fluent<string, *> $column
     * @return null|list<string>|string
     */
    protected function modifyGeneratedAs(Blueprint $blueprint, Fluent $column): array|string|null
    {
        $sql = null;

        if (! is_null($column->generatedAs)) {
            $sql = sprintf(
                ' generated %s as identity%s',
                $column->always ? 'always' : 'by default',
                ! is_bool($column->generatedAs) && ! empty($column->generatedAs) ? " ({$column->generatedAs})" : ''
            );
        }

        if ($column->change) {
            $changes = $column->autoIncrement && is_null($sql) ? [] : ['drop identity if exists'];

            if (! is_null($sql)) {
                $changes[] = 'add ' . $sql;
            }

            return $changes;
        }

        return $sql;
    }
}
