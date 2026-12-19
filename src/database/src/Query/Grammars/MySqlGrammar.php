<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Grammars;

use DateTimeInterface;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\MariaDbConnection;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\IndexHint;
use Hypervel\Database\Query\JoinLateralClause;
use Hypervel\Support\Arr;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Override;
use PDO;
use Stringable;

use function array_key_first;
use function array_map;
use function array_unshift;
use function array_values;
use function explode;
use function Hypervel\Support\enum_value;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_encode;
use function preg_match;
use function preg_replace;
use function reset;
use function str_contains;
use function str_replace;
use function trim;
use function version_compare;

/**
 * @property MySqlConnection $connection
 */
class MySqlGrammar extends Grammar
{
    /**
     * The grammar specific operators.
     *
     * @var string[]
     */
    protected array $operators = ['sounds like'];

    /**
     * Compile the query timeout for a complete select statement.
     */
    #[Override]
    protected function compileSelectTimeout(Builder $query, string $sql): string
    {
        if ($query->timeout === null) {
            return $sql;
        }

        $milliseconds = $query->timeout * 1000;

        return preg_replace(
            '/^(\(*)select\b/i',
            '${1}select /*+ MAX_EXECUTION_TIME(' . $milliseconds . ') */',
            $sql,
            1
        );
    }

    /**
     * Get the query parameter for a value compared with the given columns.
     */
    #[Override]
    protected function comparisonParameter(mixed $value, Expression|string ...$columns): string|int|float
    {
        foreach ($columns as $column) {
            if ($this->needsJsonValueCollation($column)) {
                return $this->jsonComparisonParameter($value);
            }
        }

        return parent::comparisonParameter($value, ...$columns);
    }

    /**
     * Get the query parameters for values compared with the given column.
     *
     * @param array<array-key, mixed> $values
     */
    #[Override]
    protected function comparisonParameters(Expression|string $column, array $values): string
    {
        return $this->needsJsonValueCollation($column)
            ? implode(', ', array_map($this->jsonComparisonParameter(...), $values))
            : parent::comparisonParameters($column, $values);
    }

    /**
     * Determine if text compared with the given column needs the collation of a JSON value.
     */
    protected function needsJsonValueCollation(Expression|string $column): bool
    {
        return is_string($column) && $this->isJsonSelector($column);
    }

    /**
     * Get the query parameter for a value compared with a JSON value.
     */
    private function jsonComparisonParameter(mixed $value): string|int|float
    {
        $parameter = $this->parameter($value);

        // JSON values have the utf8mb4_bin collation, which MySQL cannot compare with text in another
        // binary collation such as utf8mb4_0900_bin. Quoting the text as JSON gives it the same collation.
        return $this->isBoundAsText($value) ? 'json_unquote(json_quote(' . $parameter . '))' : $parameter;
    }

    /**
     * Determine if the given value is bound to the query as text.
     */
    private function isBoundAsText(mixed $value): bool
    {
        // Basic where and having clauses bind the first value of an array.
        $value = enum_value(is_array($value) ? head(Arr::flatten($value)) : $value);

        return is_string($value)
            || is_float($value)
            || $value instanceof DateTimeInterface
            || ($value instanceof Stringable && ! $value instanceof BinaryParameter && ! $this->isExpression($value));
    }

    /**
     * Compile a "where binary" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereBinary(Builder $query, array $where): string
    {
        $operator = $where['not'] ? '!=' : '=';

        return $this->wrap($where['column']) . ' ' . $operator . ' cast(' . $this->parameter($where['value']) . ' as binary)';
    }

    /**
     * Compile a "where like" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereLike(Builder $query, array $where): string
    {
        $where['operator'] = $where['not'] ? 'not like' : 'like';

        if ($where['caseSensitive']) {
            return $this->wrap($where['column']) . ' ' . $where['operator'] . ' cast(' . $this->parameter($where['value']) . ' as binary)';
        }

        return $this->whereBasic($query, $where);
    }

    /**
     * Compile a "where null safe equals" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNullSafeEquals(Builder $query, array $where): string
    {
        return $this->wrap($where['column']) . ' <=> ' . $this->comparisonParameter($where['value'], $where['column']);
    }

    /**
     * Add a "where null" clause to the query.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNull(Builder $query, array $where): string
    {
        $columnValue = (string) $this->getValue($where['column']);

        if ($this->isJsonSelector($columnValue)) {
            [$field, $path] = $this->wrapJsonFieldAndPath($columnValue);

            return '(json_extract(' . $field . $path . ') is null OR json_type(json_extract(' . $field . $path . ')) = json_type(\'null\'))';
        }

        return parent::whereNull($query, $where);
    }

    /**
     * Add a "where not null" clause to the query.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNotNull(Builder $query, array $where): string
    {
        $columnValue = (string) $this->getValue($where['column']);

        if ($this->isJsonSelector($columnValue)) {
            [$field, $path] = $this->wrapJsonFieldAndPath($columnValue);

            return '(json_extract(' . $field . $path . ') is not null AND json_type(json_extract(' . $field . $path . ')) != json_type(\'null\'))';
        }

        return parent::whereNotNull($query, $where);
    }

    /**
     * Compile a where row values condition.
     *
     * @param array<string, mixed> $where
     */
    #[Override]
    protected function whereRowValues(Builder $query, array $where): string
    {
        foreach ($where['columns'] as $column) {
            if ($this->needsJsonValueCollation($column)) {
                $values = array_map($this->comparisonParameter(...), array_values($where['values']), array_values($where['columns']));

                return '(' . $this->columnize($where['columns']) . ') ' . $where['operator'] . ' (' . implode(', ', $values) . ')';
            }
        }

        return parent::whereRowValues($query, $where);
    }

    /**
     * Compile a "where fulltext" clause.
     *
     * @param array<string, mixed> $where
     */
    public function whereFullText(Builder $query, array $where): string
    {
        $columns = $this->columnize($where['columns']);

        $value = $this->parameter($where['value']);

        $mode = ($where['options']['mode'] ?? []) === 'boolean'
            ? ' in boolean mode'
            : ' in natural language mode';

        $expanded = ($where['options']['expanded'] ?? []) && ($where['options']['mode'] ?? []) !== 'boolean'
            ? ' with query expansion'
            : '';

        return "match ({$columns}) against (" . $value . "{$mode}{$expanded})";
    }

    /**
     * Compile the index hints for the query.
     *
     * @throws InvalidArgumentException
     */
    protected function compileIndexHint(Builder $query, IndexHint $indexHint): string
    {
        $index = $indexHint->index;

        $indexes = array_map('trim', explode(',', $index));

        foreach ($indexes as $i) {
            if (! preg_match('/^[a-zA-Z0-9_$]+$/', $i)) {
                throw new InvalidArgumentException('Index name contains invalid characters.');
            }
        }

        return match ($indexHint->type) {
            'hint' => "use index ({$index})",
            'force' => "force index ({$index})",
            default => "ignore index ({$index})",
        };
    }

    /**
     * Compile a group limit clause.
     */
    protected function compileGroupLimit(Builder $query): string
    {
        return $this->useLegacyGroupLimit($query)
            ? $this->compileLegacyGroupLimit($query)
            : parent::compileGroupLimit($query);
    }

    /**
     * Arrange select bindings while retaining legacy group-limit ordering.
     *
     * @return array<string, list<mixed>>
     */
    public function prepareBindingsForSelect(Builder $query): array
    {
        // The legacy form keeps ORDER BY after WHERE instead of in a window projection.
        return isset($query->groupLimit) && $this->useLegacyGroupLimit($query)
            ? $query->getRawBindings()
            : parent::prepareBindingsForSelect($query);
    }

    /**
     * Determine whether to use a legacy group limit clause for MySQL < 8.0.
     */
    public function useLegacyGroupLimit(Builder $query): bool
    {
        if (isset($query->groupLimit['legacy'])) {
            return $query->groupLimit['legacy'];
        }

        return $this->isMySqlBelowVersion($query->getConnection(), '8.0.11', ! $query->useWritePdo);
    }

    /**
     * Determine whether the target server is MySQL older than the given version.
     */
    protected function isMySqlBelowVersion(ConnectionInterface $connection, string $minimumVersion, bool $useReadPdo): bool
    {
        if ($connection instanceof MariaDbConnection) {
            return false;
        }

        if ($connection instanceof PdoConnection) {
            $connection->reconnectIfMissingConnection();
            $version = ($useReadPdo ? $connection->getReadPdo() : $connection->getPdo())
                ->getAttribute(PDO::ATTR_SERVER_VERSION);
        } else {
            $version = $connection->getServerVersion();
        }

        return ! str_contains($version, 'MariaDB') && version_compare($version, $minimumVersion, '<');
    }

    /**
     * Compile a group limit clause for MySQL < 8.0.
     *
     * Derived from https://softonsofa.com/tweaking-eloquent-relations-how-to-get-n-related-models-per-parent/.
     */
    protected function compileLegacyGroupLimit(Builder $query): string
    {
        $limit = $query->groupLimit['value'];
        $offset = $query->offset;

        if (isset($offset)) {
            $offset = (int) $offset;
            $limit += $offset;

            $query->offset = null;
        }

        $column = last(explode('.', $query->groupLimit['column']));
        $column = $this->wrap($column);

        $partition = ', @hypervel_row := if(@hypervel_group = ' . $column . ', @hypervel_row + 1, 1) as `hypervel_row`';
        $partition .= ', @hypervel_group := ' . $column;

        $orders = (array) $query->orders;

        array_unshift($orders, [
            'column' => $query->groupLimit['column'],
            'direction' => 'asc',
        ]);

        $query->orders = $orders;

        $components = $this->compileComponents($query);

        $sql = $this->concatenate($components);

        $from = '(select @hypervel_row := 0, @hypervel_group := 0) as `hypervel_vars`, (' . $sql . ') as `hypervel_table`';

        $sql = 'select `hypervel_table`.*' . $partition . ' from ' . $from . ' having `hypervel_row` <= ' . $limit;

        if (isset($offset)) {
            $sql .= ' and `hypervel_row` > ' . $offset;
        }

        return $sql . ' order by `hypervel_row`';
    }

    /**
     * Compile an insert ignore statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileInsertOrIgnore(Builder $query, array $values): string
    {
        return Str::replaceFirst('insert', 'insert ignore', $this->compileInsert($query, $values));
    }

    /**
     * Compile an insert ignore statement using a subquery into SQL.
     *
     * @param array<array-key, Expression|string> $columns
     */
    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        return Str::replaceFirst('insert', 'insert ignore', $this->compileInsertUsing($query, $columns, $sql));
    }

    /**
     * Compile one JSON boolean membership comparison.
     */
    protected function compileJsonBooleanInValue(string $column, bool $value): string
    {
        // Keep the indexed scalar expression; the type check excludes JSON strings and numbers.
        return '(' . $this->wrap($column) . ' = json_unquote(' . $this->quoteString($value ? 'true' : 'false') . ')'
            . ' and json_type(' . $this->wrapJsonBooleanSelector($column) . ") = json_type('true'))";
    }

    /**
     * Compile a "JSON contains" statement into SQL.
     */
    protected function compileJsonContains(string $column, string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($column);

        return 'json_contains(' . $field . ', ' . $value . $path . ')';
    }

    /**
     * Compile a "JSON overlaps" statement into SQL.
     */
    protected function compileJsonOverlaps(string $column, string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($column);

        if ($path !== '') {
            $field = 'json_extract(' . $field . $path . ')';
        }

        return 'json_overlaps(' . $field . ', ' . $value . ')';
    }

    /**
     * Compile a "JSON contains key" statement into SQL.
     */
    protected function compileJsonContainsKey(string $column): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($column);

        return 'ifnull(json_contains_path(' . $field . ', \'one\'' . $path . '), 0)';
    }

    /**
     * Compile a "JSON length" statement into SQL.
     */
    protected function compileJsonLength(string $column, string $operator, string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($column);

        return 'json_length(' . $field . $path . ') ' . $operator . ' ' . $value;
    }

    /**
     * Compile a "JSON value cast" statement into SQL.
     */
    public function compileJsonValueCast(string $value): string
    {
        return 'cast(' . $value . ' as json)';
    }

    /**
     * Compile the random statement into SQL.
     *
     * @throws InvalidArgumentException
     */
    public function compileRandom(string|int $seed): string
    {
        if ($seed === '') {
            return 'RAND()';
        }

        if (! is_numeric($seed)) {
            throw new InvalidArgumentException('The seed value must be numeric.');
        }

        return 'RAND(' . (int) $seed . ')';
    }

    /**
     * Compile an offset, supplying MySQL's unbounded limit when needed.
     */
    protected function compileOffset(Builder $query, int $offset): string
    {
        return ($query->limit === null ? 'limit 18446744073709551615 ' : '')
            . parent::compileOffset($query, $offset);
    }

    /**
     * Compile nested union members using the syntax supported by the server.
     *
     * @param array{query: Builder, all: bool} $union
     */
    protected function compileUnion(array $union): string
    {
        $query = $union['query'];

        if (! $query->unions || ! $this->isMySqlBelowVersion($this->connection, '8.0.31', $this->compilingReadSelect)) {
            return parent::compileUnion($union);
        }

        // Older MySQL servers cannot parse a union as a union member. Supported
        // MariaDB and newer MySQL servers retain their native nesting and plans.
        return ($union['all'] ? ' union all ' : ' union ')
            . '(select * from (' . $query->getGrammar()->compileSelectQuery($query)
            . ') as ' . $this->wrap('union_table') . ')';
    }

    /**
     * Compile a union offset independently of the first select's limit.
     */
    protected function compileUnionOffset(Builder $query, int $offset): string
    {
        return ($query->unionLimit === null ? 'limit 18446744073709551615 ' : '')
            . parent::compileOffset($query, $offset);
    }

    /**
     * Compile the lock into SQL.
     */
    protected function compileLock(Builder $query, bool|string $value): string
    {
        if (! is_string($value)) {
            if ($query->skipLocked && $this->connection->supportsSkipLocked()) {
                // MySQL's legacy shared-lock syntax cannot take SKIP LOCKED; MariaDB requires it.
                return ($value ? 'for update' : ($this->connection->isMaria() ? 'lock in share mode' : 'for share'))
                    . ' skip locked';
            }

            return $value ? 'for update' : 'lock in share mode';
        }

        return $value;
    }

    /**
     * Compile an insert statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileInsert(Builder $query, array $values): string
    {
        if (empty($values)) {
            $values = [[]];
        }

        return parent::compileInsert($query, $values);
    }

    /**
     * Compile the columns for an update statement.
     *
     * @param array<string, mixed> $values
     */
    protected function compileUpdateColumns(Builder $query, array $values): string
    {
        // Joined updates cannot rely on earlier assignments to the same column.
        $groups = isset($query->joins) ? $this->groupJsonColumnsForUpdate($values) : null;
        $columns = [];

        if ($groups !== null) {
            foreach ($groups as $column => $group) {
                $columns[] = $this->isJsonSelector((string) array_key_first($group))
                    ? $this->compileJsonUpdateColumn((string) $column, $group)
                    : $this->wrap((string) $column) . ' = ' . $this->parameter(reset($group));
            }

            return implode(', ', $columns);
        }

        foreach ($values as $key => $value) {
            $key = (string) $key;
            $columns[] = $this->isJsonSelector($key)
                ? $this->compileJsonUpdateColumn(explode('->', $key, 2)[0], [$key => $value])
                : $this->wrap($key) . ' = ' . $this->parameter($value);
        }

        return implode(', ', $columns);
    }

    /**
     * Group update values by column in order of first appearance.
     *
     * Returns null when no key is a JSON path, which leaves nothing to group.
     *
     * @param array<array-key, mixed> $values
     * @return null|array<array-key, array<array-key, mixed>>
     */
    protected function groupJsonColumnsForUpdate(array $values): ?array
    {
        $plain = true;

        foreach ($values as $key => $value) {
            if (is_string($key) && str_contains($key, '->')) {
                $plain = false;

                break;
            }
        }

        if ($plain) {
            return null;
        }

        $groups = [];

        foreach ($values as $key => $value) {
            // Joined updates can assign columns belonging to different tables.
            $column = is_string($key) && str_contains($key, '->') ? explode('->', $key, 2)[0] : $key;

            $groups[$column][$key] = $value;
        }

        return $groups;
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
        $useUpsertAlias = $query->connection->getConfig('use_upsert_alias');

        $sql = $this->compileInsert($query, $values);

        if ($useUpsertAlias) {
            $sql .= ' as hypervel_upsert_alias';
        }

        $sql .= ' on duplicate key update ';

        $columns = [];
        $alias = null;

        foreach ($update as $key => $value) {
            if (! is_int($key)) {
                $columns[] = $this->wrap($key) . ' = ' . $this->parameter($value);

                continue;
            }

            $column = $this->wrap(is_int($value) ? (string) $value : $value);

            $columns[] = $useUpsertAlias
                ? $column . ' = ' . ($alias ??= $this->wrap('hypervel_upsert_alias')) . '.' . $column
                : $column . ' = values(' . $column . ')';
        }

        return $sql . implode(', ', $columns);
    }

    /**
     * Compile a "lateral join" clause.
     */
    public function compileJoinLateral(JoinLateralClause $join, string $expression): string
    {
        return trim("{$join->type} join lateral {$expression} on true");
    }

    /**
     * Determine if the grammar supports straight joins.
     */
    protected function supportsStraightJoins(): bool
    {
        return true;
    }

    /**
     * Prepare a JSON column being updated using the JSON_SET function.
     *
     * @param array<string, mixed> $values
     */
    protected function compileJsonUpdateColumn(string $key, array $values): string
    {
        $field = $this->wrap($key);
        $paths = [];

        foreach ($values as $path => $value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif (is_array($value)) {
                $value = $this->compileJsonValueCast('?');
            } else {
                $value = $this->parameter($value);
            }

            $path = $this->wrapJsonPath(explode('->', $path, 2)[1]);
            $paths[] = ', ' . $path . ', ' . $value;
        }

        return "{$field} = json_set({$field}" . implode('', $paths) . ')';
    }

    /**
     * Compile an update statement without joins into SQL.
     */
    protected function compileUpdateWithoutJoins(Builder $query, string $table, string $columns, string $where): string
    {
        $sql = parent::compileUpdateWithoutJoins($query, $this->compileTableWithIndexHint($query, $table), $columns, $where);

        if (! empty($query->orders)) {
            $sql .= ' ' . $this->compileOrders($query, $query->orders);
        }

        if (isset($query->limit)) {
            $sql .= ' ' . $this->compileLimit($query, $query->limit);
        }

        return $sql;
    }

    /**
     * Compile an update statement with joins into SQL.
     */
    protected function compileUpdateWithJoins(Builder $query, string $table, string $columns, string $where): string
    {
        return parent::compileUpdateWithJoins($query, $this->compileTableWithIndexHint($query, $table), $columns, $where);
    }

    /**
     * Compile a write target with the query's index hint.
     */
    protected function compileTableWithIndexHint(Builder $query, string $table): string
    {
        // Unlike Laravel, writes honor requested indexes: a scan can lock
        // unrelated rows even when the predicate names only specific IDs.
        return $query->indexHint === null ? $table : $table . ' ' . $this->compileIndexHint($query, $query->indexHint);
    }

    /**
     * Prepare the bindings for an update statement.
     *
     * Booleans, integers, and doubles are inserted into JSON updates as raw values.
     *
     * @param array<string, list<mixed>> $bindings
     * @param array<string, mixed> $values
     * @return list<mixed>
     */
    #[Override]
    public function prepareBindingsForUpdate(array $bindings, array $values): array
    {
        $prepared = [];

        foreach ($values as $column => $value) {
            if (is_bool($value) && $this->isJsonSelector((string) $column)) {
                continue;
            }

            $prepared[$column] = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
        }

        return parent::prepareBindingsForUpdate($bindings, $prepared);
    }

    /**
     * Prepare the bindings for an update statement with joins.
     *
     * @param array<string, list<mixed>> $bindings
     * @param array<string, mixed> $values
     * @return list<mixed>
     */
    public function prepareBindingsForUpdateWithJoins(array $bindings, array $values): array
    {
        $groups = $this->groupJsonColumnsForUpdate($values);

        if ($groups === null) {
            return $this->prepareBindingsForUpdate($bindings, $values);
        }

        $ordered = [];

        foreach ($groups as $group) {
            foreach ($group as $key => $value) {
                $ordered[$key] = $value;
            }
        }

        return $this->prepareBindingsForUpdate($bindings, $ordered);
    }

    /**
     * Compile a delete query that does not use joins.
     */
    protected function compileDeleteWithoutJoins(Builder $query, string $table, string $where): string
    {
        // MySQL and older MariaDB versions accept DELETE hints only in the
        // multi-table form, which cannot preserve single-table ORDER BY/LIMIT.
        if ($query->indexHint !== null && empty($query->orders) && ! isset($query->limit)) {
            return $this->compileDeleteWithIndexHint($query, $table, $where);
        }

        $sql = parent::compileDeleteWithoutJoins($query, $table, $where);

        // When using MySQL, delete statements may contain order by statements and limits
        // so we will compile both of those here. Once we have finished compiling this
        // we will return the completed SQL statement so it will be executed for us.
        if (! empty($query->orders)) {
            $sql .= ' ' . $this->compileOrders($query, $query->orders);
        }

        if (isset($query->limit)) {
            $sql .= ' ' . $this->compileLimit($query, $query->limit);
        }

        return $sql;
    }

    /**
     * Compile a delete query that uses joins.
     *
     * Adds ORDER BY and LIMIT if present, for platforms that allow them (e.g., PlanetScale).
     * Standard MySQL does not support ORDER BY or LIMIT with joined deletes and will throw a syntax error.
     */
    protected function compileDeleteWithJoins(Builder $query, string $table, string $where): string
    {
        $sql = $query->indexHint === null
            ? parent::compileDeleteWithJoins($query, $table, $where)
            : $this->compileDeleteWithIndexHint($query, $table, $where);

        if (! empty($query->orders)) {
            $sql .= ' ' . $this->compileOrders($query, $query->orders);
        }

        if (isset($query->limit)) {
            $sql .= ' ' . $this->compileLimit($query, $query->limit);
        }

        return $sql;
    }

    /**
     * Compile a hinted delete with its target separate from the table reference.
     */
    protected function compileDeleteWithIndexHint(Builder $query, string $table, string $where): string
    {
        $alias = Str::afterLast($table, ' as ');
        $table = $this->compileTableWithIndexHint($query, $table);
        $joins = isset($query->joins) ? ' ' . $this->compileJoins($query, $query->joins) : '';

        return "delete {$alias} from {$table}{$joins} {$where}";
    }

    /**
     * Compile a query to get the number of open connections for a database.
     */
    public function compileThreadCount(): string
    {
        return 'select variable_value as `Value` from performance_schema.session_status where variable_name = \'threads_connected\'';
    }

    /**
     * Quote the given string literal.
     *
     * @param array<string>|string $value
     */
    #[Override]
    public function quoteString(string|array $value): string
    {
        // The parent quotes array members through this method.
        if (is_string($value) && $this->connection->usesBackslashEscapes()) {
            $value = str_replace('\\', '\\\\', $value);
        }

        return parent::quoteString($value);
    }

    /**
     * Wrap a single string in keyword identifiers.
     */
    protected function wrapValue(string $value): string
    {
        return $value === '*' ? $value : '`' . str_replace('`', '``', $value) . '`';
    }

    /**
     * Wrap the given JSON selector.
     */
    protected function wrapJsonSelector(string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($value);

        return 'json_unquote(json_extract(' . $field . $path . '))';
    }

    /**
     * Wrap the given JSON selector for boolean values.
     */
    protected function wrapJsonBooleanSelector(string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($value);

        return 'json_extract(' . $field . $path . ')';
    }
}
