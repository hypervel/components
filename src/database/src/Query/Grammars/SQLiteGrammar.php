<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Grammars;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\IndexHint;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Override;

use function array_chunk;
use function array_key_first;
use function array_map;
use function array_push;
use function count;
use function explode;
use function implode;
use function is_int;
use function preg_match;
use function reset;
use function str_replace;
use function strtolower;
use function version_compare;

class SQLiteGrammar extends Grammar
{
    /**
     * All of the available clause operators.
     *
     * @var string[]
     */
    protected array $operators = [
        '=', '<', '>', '<=', '>=', '<>', '!=',
        'like', 'not like', 'ilike',
        '&', '|', '<<', '>>',
    ];

    /**
     * Compile an offset, supplying SQLite's unbounded limit when needed.
     */
    protected function compileOffset(Builder $query, int $offset): string
    {
        return ($query->limit === null ? 'limit -1 ' : '')
            . parent::compileOffset($query, $offset);
    }

    /**
     * Compile a union offset independently of the first select's limit.
     */
    protected function compileUnionOffset(Builder $query, int $offset): string
    {
        return ($query->unionLimit === null ? 'limit -1 ' : '')
            . parent::compileOffset($query, $offset);
    }

    /**
     * Compile the lock into SQL.
     */
    protected function compileLock(Builder $query, bool|string $value): string
    {
        return '';
    }

    /**
     * Wrap a union subquery in parentheses.
     */
    protected function wrapUnion(string $sql): string
    {
        return 'select * from (' . $sql . ')';
    }

    /**
     * Compile a "where like" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereLike(Builder $query, array $where): string
    {
        if ($where['caseSensitive'] == false) {
            return parent::whereLike($query, $where);
        }
        $where['operator'] = $where['not'] ? 'not glob' : 'glob';

        return $this->whereBasic($query, $where);
    }

    /**
     * Convert a LIKE pattern to a GLOB pattern using simple string replacement.
     */
    public function prepareWhereLikeBinding(string $value, bool $caseSensitive): string
    {
        return $caseSensitive === false ? $value : str_replace(
            ['*', '?', '%', '_'],
            ['[*]', '[?]', '*', '?'],
            $value
        );
    }

    /**
     * Compile a "where null safe equals" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNullSafeEquals(Builder $query, array $where): string
    {
        $value = $this->parameter($where['value']);

        // SQLite's IS TRUE and IS FALSE test truthiness instead of equality.
        $value = match ($value) {
            'true' => '1',
            'false' => '0',
            default => $value,
        };

        return $this->wrap($where['column']) . ' is ' . $value;
    }

    /**
     * Compile a "where date" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereDate(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('%Y-%m-%d', $query, $where);
    }

    /**
     * Compile a "where day" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereDay(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('%d', $query, $where);
    }

    /**
     * Compile a "where month" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereMonth(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('%m', $query, $where);
    }

    /**
     * Compile a "where year" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereYear(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('%Y', $query, $where);
    }

    /**
     * Compile a "where time" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereTime(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('%H:%M:%S', $query, $where);
    }

    /**
     * Compile a date based where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function dateBasedWhere(string $type, Builder $query, array $where): string
    {
        $value = $this->parameter($where['value']);

        return "strftime('{$type}', {$this->wrap($where['column'])}) {$where['operator']} cast({$value} as text)";
    }

    /**
     * Compile the index hints for the query.
     *
     * @throws InvalidArgumentException
     */
    protected function compileIndexHint(Builder $query, IndexHint $indexHint): string
    {
        if ($indexHint->type !== 'force') {
            return '';
        }

        $indexes = array_map('trim', explode(',', $indexHint->index));

        foreach ($indexes as $index) {
            if (! preg_match('/^[a-zA-Z0-9_$]+$/', $index)) {
                throw new InvalidArgumentException('Index name contains invalid characters.');
            }
        }

        if (count($indexes) > 1 || strtolower($indexes[0]) === 'primary') {
            return '';
        }

        return "indexed by {$indexes[0]}";
    }

    /**
     * Compile a "JSON length" statement into SQL.
     */
    protected function compileJsonLength(string $column, string $operator, string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($column);

        return 'json_array_length(' . $field . $path . ') ' . $operator . ' ' . $value;
    }

    /**
     * Compile a "JSON contains" statement into SQL.
     */
    protected function compileJsonContains(string $column, string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($column);

        // "json_each" is the table-valued function's alias, not a table, so it never takes the table prefix.
        return 'exists (select 1 from json_each(' . $field . $path . ') where ' . $this->wrapValue('json_each') . '.' . $this->wrapValue('value') . ' is ' . $value . ')';
    }

    /**
     * Prepare the binding for a "JSON contains" statement.
     */
    public function prepareBindingForJsonContains(mixed $binding): mixed
    {
        return $binding;
    }

    /**
     * Compile a "JSON contains key" statement into SQL.
     */
    protected function compileJsonContainsKey(string $column): string
    {
        return $this->compileJsonType($column) . ' is not null';
    }

    /**
     * Compile the JSON type of the given JSON path.
     *
     * @internal
     */
    public function compileJsonType(string $column): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($column);

        return 'json_type(' . $field . $path . ')';
    }

    /**
     * Compile an update statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileUpdate(Builder $query, array $values): string
    {
        if (isset($query->joins) || isset($query->limit) || $query->offset > 0) {
            return $this->compileUpdateWithJoinsOrLimit($query, $values);
        }

        return parent::compileUpdate($query, $values);
    }

    /**
     * Compile an update statement without joins into SQL.
     */
    protected function compileUpdateWithoutJoins(Builder $query, string $table, string $columns, string $where): string
    {
        return parent::compileUpdateWithoutJoins($query, $this->compileTableWithIndexHint($query, $table), $columns, $where);
    }

    /**
     * Compile a plain write target with its requested forced index.
     */
    protected function compileTableWithIndexHint(Builder $query, string $table): string
    {
        // Unlike Laravel, plain writes honor forced indexes. Joined and
        // limited writes already apply their hint in the selection subquery.
        $hint = $query->indexHint === null ? '' : $this->compileIndexHint($query, $query->indexHint);

        return $hint === '' ? $table : "{$table} {$hint}";
    }

    /**
     * Compile an insert ignore statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileInsertOrIgnore(Builder $query, array $values): string
    {
        return Str::replaceFirst('insert', 'insert or ignore', $this->compileInsert($query, $values));
    }

    /**
     * Compile an insert statement with a returning clause into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $returning
     */
    #[Override]
    public function compileInsertReturning(Builder $query, array $values, array $returning): string
    {
        return $this->compileInsert($query, $values) . ' returning ' . $this->columnize($returning);
    }

    /**
     * Determine if the grammar supports insert statements with a returning clause.
     */
    #[Override]
    public function supportsInsertReturning(): bool
    {
        return version_compare($this->connection->getServerVersion(), '3.35.0', '>=');
    }

    /**
     * Compile an insert or ignore statement with a returning clause into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $returning
     * @param null|array<array-key, Expression|string> $uniqueBy
     */
    public function compileInsertOrIgnoreReturning(Builder $query, array $values, array $returning, ?array $uniqueBy): string
    {
        $insert = $this->compileInsert($query, $values);

        return match ($uniqueBy) {
            null => "{$insert} on conflict do nothing returning {$this->columnize($returning)}",
            default => "{$insert} on conflict ({$this->columnize($uniqueBy)}) do nothing returning {$this->columnize($returning)}",
        };
    }

    /**
     * Compile an insert ignore statement using a subquery into SQL.
     *
     * @param array<array-key, Expression|string> $columns
     */
    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        return Str::replaceFirst('insert', 'insert or ignore', $this->compileInsertUsing($query, $columns, $sql));
    }

    /**
     * Compile the columns for an update statement.
     *
     * @param array<array-key, mixed> $values
     */
    protected function compileUpdateColumns(Builder $query, array $values): string
    {
        $groups = $this->groupJsonColumnsForUpdate($values);

        if ($groups === null) {
            return $this->compileUnqualifiedUpdateColumns($values);
        }

        $columns = [];

        foreach ($groups as $column => $group) {
            $columns[] = $this->isJsonSelector((string) array_key_first($group))
                ? $this->compileJsonUpdateColumn((string) $column, $group)
                : $this->wrap((string) $column) . ' = ' . $this->parameter(reset($group));
        }

        return implode(', ', $columns);
    }

    /**
     * Compile an "upsert" statement into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $uniqueBy
     * @param array<array-key, mixed> $update
     */
    public function compileUpsert(Builder $query, array $values, array $uniqueBy, array $update): string
    {
        $sql = $this->compileInsert($query, $values);

        $sql .= ' on conflict (' . $this->columnize($uniqueBy) . ') do update set ';

        $columns = [];
        $excluded = null;

        foreach ($update as $key => $value) {
            if (! is_int($key)) {
                $columns[] = $this->wrap($key) . ' = ' . $this->parameter($value);

                continue;
            }

            $column = $this->wrap(is_int($value) ? (string) $value : $value);

            $columns[] = $column . ' = ' . ($excluded ??= $this->wrapValue('excluded')) . '.' . $column;
        }

        return $sql . implode(', ', $columns);
    }

    /**
     * Compile the JSON paths being updated on a column.
     *
     * @param array<string, mixed> $values
     */
    protected function compileJsonUpdateColumn(string $column, array $values): string
    {
        $field = $this->wrap($column);
        $value = "ifnull({$field}, json('{}'))";

        // SQLite before 3.48 permits 127 function arguments: one document and 63 path/value pairs.
        foreach (array_chunk($values, 63, true) as $group) {
            $paths = [];

            foreach ($group as $key => $pathValue) {
                $path = $this->wrapJsonPath(explode('->', $key, 2)[1]);
                $parameter = $this->isExpression($pathValue)
                    ? $this->getValue($pathValue)
                    : 'json(?)';

                $paths[] = ', ' . $path . ', ' . $parameter;
            }

            $value = 'json_set(' . $value . implode('', $paths) . ')';
        }

        return "{$field} = {$value}";
    }

    /**
     * Compile an update statement with joins or limit into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    protected function compileUpdateWithJoinsOrLimit(Builder $query, array $values): string
    {
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        $columns = $this->compileUpdateColumns($query, $values);

        // Selecting row identifiers must not replace a reusable builder's columns or select bindings.
        $key = $query->writeKey ?? 'rowid';
        $selectSql = $this->compileSelectQuery((clone $query)->select($this->qualifyRowIdentifier($query, $key)));

        return "update {$table} set {$columns} where {$this->wrap($key)} in ({$selectSql})";
    }

    /**
     * Prepare the bindings for an update statement.
     *
     * @param array<string, array<int, mixed>> $bindings
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    #[Override]
    public function prepareBindingsForUpdate(array $bindings, array $values): array
    {
        unset($bindings['select']);

        $prepared = $this->prepareValueBindingsForUpdate($values);

        array_push($prepared, ...$this->flattenBindings($bindings));

        return $prepared;
    }

    /**
     * Compile a delete statement into SQL.
     */
    public function compileDelete(Builder $query): string
    {
        if (isset($query->joins) || isset($query->limit) || $query->offset > 0) {
            return $this->compileDeleteWithJoinsOrLimit($query);
        }

        return parent::compileDelete($query);
    }

    /**
     * Compile a plain delete with its requested forced index.
     */
    protected function compileDeleteWithoutJoins(Builder $query, string $table, string $where): string
    {
        return parent::compileDeleteWithoutJoins($query, $this->compileTableWithIndexHint($query, $table), $where);
    }

    /**
     * Compile a delete statement with joins or limit into SQL.
     */
    protected function compileDeleteWithJoinsOrLimit(Builder $query): string
    {
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        // Selecting row identifiers must not replace a reusable builder's columns or select bindings.
        $key = $query->writeKey ?? 'rowid';
        $selectSql = $this->compileSelectQuery((clone $query)->select($this->qualifyRowIdentifier($query, $key)));

        return "delete from {$table} where {$this->wrap($key)} in ({$selectSql})";
    }

    /**
     * Compile a truncate table statement into SQL.
     *
     * @return array<string, list<mixed>>
     */
    public function compileTruncate(Builder $query): array
    {
        // @phpstan-ignore argument.type (the parser requires a table name and rejects other sources)
        [$schema, $table] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($query->from);

        $table = $this->connection->getTablePrefix() . $table;

        // An unqualified sqlite_sequence can resolve to a different schema than the table.
        $sequenceSchema = $this->connection->withoutPretending(
            fn () => $this->connection->scalar(
                "select case when exists (select 1 from pragma_table_info('sqlite_sequence', db.name)) then db.name end "
                . 'from pragma_database_list db where db.name = coalesce(?, db.name) collate nocase '
                . 'and exists (select 1 from pragma_table_info(?, db.name)) '
                . "order by db.name = 'temp' desc, db.seq limit 1",
                [$schema, $table],
                false
            )
        );

        $statements = [];

        if ($sequenceSchema !== null) {
            $statements['delete from ' . $this->wrapValue($sequenceSchema) . '.sqlite_sequence where name = ? collate nocase'] = [$table];
        }

        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $statements['delete from ' . $this->wrapTable($query->from)] = [];

        return $statements;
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
