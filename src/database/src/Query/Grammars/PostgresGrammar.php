<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Grammars;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\JoinLateralClause;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use Override;
use RuntimeException;

use function abs;
use function array_filter;
use function array_key_first;
use function array_merge;
use function array_pop;
use function array_push;
use function array_shift;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function filter_var;
use function func_get_arg;
use function func_num_args;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_string;
use function preg_match;
use function preg_match_all;
use function reset;
use function sprintf;
use function str_contains;
use function str_replace;
use function strtolower;
use function trim;
use function version_compare;
use function vsprintf;

class PostgresGrammar extends Grammar
{
    /**
     * All of the available clause operators.
     *
     * @var string[]
     */
    protected array $operators = [
        '=', '<', '>', '<=', '>=', '<>', '!=',
        'like', 'not like', 'between', 'ilike', 'not ilike',
        '~', '&', '|', '#', '<<', '>>', '<<=', '>>=',
        '&&', '@>', '<@', '?', '?|', '?&', '||', '-', '@?', '@@', '#-',
        'is distinct from', 'is not distinct from',
    ];

    /**
     * The Postgres grammar specific custom operators.
     *
     * @var string[]
     */
    protected static array $customOperators = [];

    /**
     * The grammar specific bitwise operators.
     *
     * @var string[]
     */
    protected array $bitwiseOperators = [
        '~', '&', '|', '#', '<<', '>>', '<<=', '>>=',
    ];

    /**
     * Indicates if the cascade option should be used when truncating.
     */
    protected static bool $cascadeTruncate = true;

    /**
     * Compile a basic where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereBasic(Builder $query, array $where): string
    {
        if (str_contains(strtolower($where['operator']), 'like')) {
            return sprintf(
                '%s::text %s %s',
                $this->wrap($where['column']),
                $where['operator'],
                $this->parameter($where['value'])
            );
        }

        return parent::whereBasic($query, $where);
    }

    /**
     * Compile a bitwise operator where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereBitwise(Builder $query, array $where): string
    {
        $value = $this->parameter($where['value']);

        $operator = str_replace('?', '??', $where['operator']);

        return '(' . $this->wrap($where['column']) . ' ' . $operator . ' ' . $value . ')::bool';
    }

    /**
     * Compile a "where like" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereLike(Builder $query, array $where): string
    {
        $where['operator'] = $where['not'] ? 'not ' : '';

        $where['operator'] .= $where['caseSensitive'] ? 'like' : 'ilike';

        return $this->whereBasic($query, $where);
    }

    /**
     * Compile a "where date" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereDate(Builder $query, array $where): string
    {
        $column = $this->wrap($where['column']);
        $value = $this->parameter($where['value']);

        if ($this->isJsonSelector($column)) {
            $column = '(' . $column . ')';
        }

        return $column . '::date ' . $where['operator'] . ' ' . $value;
    }

    /**
     * Compile a "where time" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereTime(Builder $query, array $where): string
    {
        $column = $this->wrap($where['column']);
        $value = $this->parameter($where['value']);

        if ($this->isJsonSelector($column)) {
            $column = '(' . $column . ')';
        }

        return $column . '::time ' . $where['operator'] . ' ' . $value;
    }

    /**
     * Compile a date based where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function dateBasedWhere(string $type, Builder $query, array $where): string
    {
        $value = $this->parameter($where['value']);

        return 'extract(' . $type . ' from ' . $this->wrap($where['column']) . ') ' . $where['operator'] . ' ' . $value;
    }

    /**
     * Compile a "where fulltext" clause.
     *
     * @param array<string, mixed> $where
     */
    public function whereFullText(Builder $query, array $where): string
    {
        $language = $where['options']['language'] ?? 'english';

        if (! in_array($language, $this->validFullTextLanguages(), true)
            || ! $this->serverSupportsFullTextLanguage($language)
        ) {
            $language = 'english';
        }

        $isVector = $where['options']['vector'] ?? false;

        // Unlike Laravel, each vector of a multi-column search is coalesced, since a null column would make the whole
        // concatenation null and hide the row. The schema grammar's full-text index uses the same expression, which
        // PostgreSQL requires before it can use the index.
        $coalesce = count($where['columns']) > 1;
        $columns = [];

        foreach ($where['columns'] as $column) {
            $vector = $isVector
                ? $this->wrap($column)
                : "to_tsvector('{$language}', {$this->wrap($column)})";

            $columns[] = $coalesce ? "coalesce({$vector}, ''::tsvector)" : $vector;
        }

        $columns = implode(' || ', $columns);

        $mode = 'plainto_tsquery';

        if (($where['options']['mode'] ?? []) === 'phrase') {
            $mode = 'phraseto_tsquery';
        }

        if (($where['options']['mode'] ?? []) === 'websearch') {
            $mode = 'websearch_to_tsquery';
        }

        if (($where['options']['mode'] ?? []) === 'raw') {
            $mode = 'to_tsquery';
        }

        return "({$columns}) @@ {$mode}('{$language}', {$this->parameter($where['value'])})";
    }

    /**
     * Get an array of valid full text languages.
     *
     * @return string[]
     */
    protected function validFullTextLanguages(): array
    {
        return [
            'simple',
            'arabic',
            'armenian',
            'basque',
            'catalan',
            'danish',
            'dutch',
            'english',
            'esperanto',
            'estonian',
            'finnish',
            'french',
            'german',
            'greek',
            'hindi',
            'hungarian',
            'indonesian',
            'irish',
            'italian',
            'lithuanian',
            'nepali',
            'norwegian',
            'polish',
            'portuguese',
            'romanian',
            'russian',
            'serbian',
            'spanish',
            'swedish',
            'tamil',
            'turkish',
            'yiddish',
        ];
    }

    /**
     * Determine if the database server ships with the given full text language.
     */
    protected function serverSupportsFullTextLanguage(string $language): bool
    {
        $version = match ($language) {
            'estonian' => '18',
            'esperanto', 'polish' => '19',
            default => null,
        };

        if ($version === null) {
            return true;
        }

        // Reopen a closed connection first, just like running the query would...
        $this->connection->reconnectIfMissingConnection();

        return version_compare($this->connection->getServerVersion(), $version, '>=');
    }

    /**
     * Compile a vector distance expression for the given column.
     */
    public function compileVectorDistanceExpression(Expression|string $column): string
    {
        return "({$this->wrap($column)} <=> ?)";
    }

    /**
     * Determine if the grammar supports vector distance queries.
     */
    public function supportsVectorDistance(): bool
    {
        return true;
    }

    /**
     * Compile the "select *" portion of the query.
     *
     * @param array<array-key, Expression|string> $columns
     */
    protected function compileColumns(Builder $query, array $columns): ?string
    {
        // If the query is actually performing an aggregating select, we will let that
        // compiler handle the building of the select clauses, as it will need some
        // more syntax that is best handled by that function to keep things neat.
        if (! is_null($query->aggregate)) {
            return null;
        }

        if (is_array($query->distinct)) {
            $select = 'select distinct on (' . $this->columnize($query->distinct) . ') ';
        } elseif ($query->distinct) {
            $select = 'select distinct ';
        } else {
            $select = 'select ';
        }

        return $select . $this->columnize($columns);
    }

    /**
     * Compile one JSON boolean membership comparison.
     */
    protected function compileJsonBooleanInValue(string $column, bool $value): string
    {
        // Keep text-expression indexes usable without equating JSON booleans with strings.
        return '(' . $this->wrap($column) . ' = ' . $this->quoteString($value ? 'true' : 'false')
            . ' and jsonb_typeof(' . $this->wrapJsonBooleanSelector($column) . ") = 'boolean')";
    }

    /**
     * Compile a "JSON contains" statement into SQL.
     */
    protected function compileJsonContains(string $column, string $value): string
    {
        $column = str_replace('->>', '->', $this->wrap($column));

        return '(' . $column . ')::jsonb @> ' . $value;
    }

    /**
     * Compile a "JSON contains key" statement into SQL.
     */
    protected function compileJsonContainsKey(string $column): string
    {
        $segments = explode('->', $column);

        $lastSegment = array_pop($segments);

        if (filter_var($lastSegment, FILTER_VALIDATE_INT) !== false) {
            $i = (int) $lastSegment;
        } elseif (preg_match('/\[(-?[0-9]+)\]$/', $lastSegment, $matches)) {
            $segments[] = Str::beforeLast($lastSegment, $matches[0]);

            $i = (int) $matches[1];
        }

        $column = str_replace('->>', '->', $this->wrap(implode('->', $segments)));

        if (isset($i)) {
            return vsprintf('case when %s then %s else false end', [
                'jsonb_typeof((' . $column . ")::jsonb) = 'array'",
                'jsonb_array_length((' . $column . ')::jsonb) >= ' . ($i < 0 ? abs($i) : $i + 1),
            ]);
        }

        $key = "'" . str_replace("'", "''", $lastSegment) . "'";

        return 'coalesce((' . $column . ')::jsonb ?? ' . $key . ', false)';
    }

    /**
     * Compile a "JSON length" statement into SQL.
     */
    protected function compileJsonLength(string $column, string $operator, string $value): string
    {
        $column = str_replace('->>', '->', $this->wrap($column));

        return 'jsonb_array_length((' . $column . ')::jsonb) ' . $operator . ' ' . $value;
    }

    /**
     * Compile a single having clause.
     *
     * @param array<string, mixed> $having
     */
    protected function compileHaving(array $having): string
    {
        if ($having['type'] === 'Bitwise') {
            return $this->compileHavingBitwise($having);
        }

        return parent::compileHaving($having);
    }

    /**
     * Compile a having clause involving a bitwise operator.
     *
     * @param array<string, mixed> $having
     */
    protected function compileHavingBitwise(array $having): string
    {
        $column = $this->wrap($having['column']);

        $parameter = $this->parameter($having['value']);

        return '(' . $column . ' ' . $having['operator'] . ' ' . $parameter . ')::bool';
    }

    /**
     * Compile the lock into SQL.
     */
    protected function compileLock(Builder $query, bool|string $value): string
    {
        if (is_string($value) && $value !== $this->getNoKeyUpdateLock()) {
            return $value;
        }

        $lock = is_string($value) ? $value : ($value ? 'for update' : 'for share');

        return $query->skipLocked && $this->connection->supportsSkipLocked()
            ? $lock . ' skip locked'
            : $lock;
    }

    /**
     * Get the lock value for updating rows without blocking foreign key checks.
     */
    public function getNoKeyUpdateLock(): string
    {
        return 'for no key update';
    }

    /**
     * Compile an insert ignore statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileInsertOrIgnore(Builder $query, array $values): string
    {
        return $this->compileInsert($query, $values) . ' on conflict do nothing';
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
        return true;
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
        return $this->compileInsertUsing($query, $columns, $sql) . ' on conflict do nothing';
    }

    /**
     * Compile an insert and get ID statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileInsertGetId(Builder $query, array $values, ?string $sequence): string
    {
        return $this->compileInsert($query, $values) . ' returning ' . $this->wrap($sequence !== null && $sequence !== '' ? $sequence : 'id');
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

        // Joined sources can share the JSON column name; its source must name the updated table.
        $alias = $query->joins ? $query->getFromAlias() : null;
        $columns = [];

        foreach ($groups as $column => $group) {
            $columns[] = $this->isJsonSelector((string) array_key_first($group))
                ? $this->compileJsonUpdateColumn($alias === null ? (string) $column : $alias . '.' . $column, $group)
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
     * Compile a "lateral join" clause.
     */
    public function compileJoinLateral(JoinLateralClause $join, string $expression): string
    {
        return trim("{$join->type} join lateral {$expression} on true");
    }

    /**
     * Prepare a JSON column being updated using the JSONB_SET function.
     *
     * @param array<string, mixed> $values
     */
    protected function compileJsonUpdateColumn(string $key, array $values): string
    {
        $field = $this->wrap($key);
        $value = $field . '::jsonb';

        foreach ($values as $path => $pathValue) {
            $segments = explode('->', $path);
            array_shift($segments);

            $path = "'{" . implode(',', $this->wrapJsonPathAttributes($segments, '"')) . "}'";
            $value = "jsonb_set({$value}, {$path}, {$this->parameter($pathValue)})";
        }

        // PostgreSQL requires an unqualified SET target even when the source is qualified.
        return $this->wrap(last(explode('.', $key))) . " = {$value}";
    }

    /**
     * Compile an update from statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileUpdateFrom(Builder $query, array $values): string
    {
        if ($query->limit !== null || $query->offset > 0) {
            throw new RuntimeException('PostgreSQL does not support limits or offsets in updateFrom statements.');
        }

        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        // Each one of the columns in the update statements needs to be wrapped in the
        // keyword identifiers, also a place-holder needs to be created for each of
        // the values in the list of bindings so we can make the sets statements.
        $columns = $this->compileUpdateColumns($query, $values);

        $from = '';

        if (isset($query->joins)) {
            // When using Postgres, updates with joins list the joined tables in the from
            // clause, which is different than other systems like MySQL. Here, we will
            // compile out the tables that are joined and add them to a from clause.
            $froms = [];

            foreach ($query->joins as $join) {
                $froms[] = $this->wrapTable($join->table);
            }

            if (count($froms) > 0) {
                $from = ' from ' . implode(', ', $froms);
            }
        }

        $where = $this->compileUpdateWheres($query);

        return trim("update {$table} set {$columns}{$from} {$where}");
    }

    /**
     * Compile the additional where clauses for updates with joins.
     */
    protected function compileUpdateWheres(Builder $query): string
    {
        $baseWheres = $this->compileWheres($query);

        if (! isset($query->joins)) {
            return $baseWheres;
        }

        // Once we compile the join constraints, we will either use them as the where
        // clause or append them to the existing base where clauses. If we need to
        // strip the leading boolean we will do so when using as the only where.
        $joinWheres = $this->compileUpdateJoinWheres($query);

        if (trim($baseWheres) === '') {
            return 'where ' . $this->removeLeadingBoolean($joinWheres);
        }

        return $baseWheres . ' ' . $joinWheres;
    }

    /**
     * Compile the "join" clause where clauses for an update.
     */
    protected function compileUpdateJoinWheres(Builder $query): string
    {
        $joinWheres = [];

        // Here we will just loop through all of the join constraints and compile them
        // all out then implode them. This should give us "where" like syntax after
        // everything has been built and then we will join it to the real wheres.
        // @phpstan-ignore foreach.nonIterable (called only for a query with joins)
        foreach ($query->joins as $join) {
            foreach ($join->wheres as $where) {
                $method = "where{$where['type']}";

                $joinWheres[] = $this->normalizeBoolean($where['boolean']) . ' ' . $this->{$method}($query, $where);
            }
        }

        return implode(' ', $joinWheres);
    }

    /**
     * Prepare the bindings for an update statement.
     *
     * @param array<string, array<int, mixed>> $bindings
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    public function prepareBindingsForUpdateFrom(array $bindings, array $values): array
    {
        $remainingBindings = $bindings;

        unset($remainingBindings['select'], $remainingBindings['from'], $remainingBindings['where'], $remainingBindings['join']);

        return array_values(
            array_merge($this->prepareValueBindingsForUpdate($values), $bindings['from'], $bindings['where'], $bindings['join'], $this->flattenBindings($remainingBindings))
        );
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

        return "update {$table} set {$columns} {$this->compileRowIdentifierWhere($query)}";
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
     * Compile a delete statement with joins or limit into SQL.
     */
    protected function compileDeleteWithJoinsOrLimit(Builder $query): string
    {
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        return "delete from {$table} {$this->compileRowIdentifierWhere($query)}";
    }

    /**
     * Compile the where clause matching the rows selected by a limited or joined write.
     */
    protected function compileRowIdentifierWhere(Builder $query): string
    {
        // A ctid is unique only within one physical table, and the partitions of a
        // partitioned table reuse them, so rows are matched by table and ctid.
        // Selecting row identifiers must not replace a reusable builder's columns or select bindings.
        $selectSql = $this->compileSelectQuery((clone $query)->select([
            $this->qualifyRowIdentifier($query, 'tableoid'),
            $this->qualifyRowIdentifier($query, 'ctid'),
        ]));

        return "where ({$this->wrap('tableoid')}, {$this->wrap('ctid')}) in ({$selectSql})";
    }

    /**
     * Compile a truncate table statement into SQL.
     *
     * @return array<string, list<mixed>>
     */
    public function compileTruncate(Builder $query): array
    {
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        return ['truncate ' . $this->wrapTable($query->from) . ' restart identity' . (static::$cascadeTruncate ? ' cascade' : '') => []];
    }

    /**
     * Compile a query to get the number of open connections for a database.
     */
    public function compileThreadCount(): ?string
    {
        return 'select count(*) as "Value" from pg_stat_activity';
    }

    /**
     * Wrap the given JSON selector.
     */
    protected function wrapJsonSelector(string $value): string
    {
        $path = explode('->', $value);

        $field = $this->wrapSegments(explode('.', array_shift($path)));

        $wrappedPath = $this->wrapJsonPathAttributes($path);

        $attribute = array_pop($wrappedPath);

        if (! empty($wrappedPath)) {
            return $field . '->' . implode('->', $wrappedPath) . '->>' . $attribute;
        }

        return $field . '->>' . $attribute;
    }

    /**
     * Wrap the given JSON selector for boolean values.
     */
    protected function wrapJsonBooleanSelector(string $value): string
    {
        $selector = str_replace(
            '->>',
            '->',
            $this->wrapJsonSelector($value)
        );

        return '(' . $selector . ')::jsonb';
    }

    /**
     * Wrap the given JSON boolean value.
     */
    protected function wrapJsonBooleanValue(string $value): string
    {
        return "'" . $value . "'::jsonb";
    }

    /**
     * Wrap the attributes of the given JSON path.
     *
     * @param array<int, string> $path
     * @return array<int, string>
     */
    protected function wrapJsonPathAttributes(array $path): array
    {
        $quote = func_num_args() === 2 ? func_get_arg(1) : "'";

        $attributes = [];

        foreach ($path as $segment) {
            foreach ($this->parseJsonPathArrayKeys($segment) as $attribute) {
                if (filter_var($attribute, FILTER_VALIDATE_INT) !== false) {
                    $attributes[] = $attribute;

                    continue;
                }

                $attribute = str_replace("'", "''", $attribute);

                if ($quote !== "'") {
                    // Update paths are array literals inside an SQL string.
                    $attribute = str_replace(['\\', $quote], ['\\\\', '\\' . $quote], $attribute);
                }

                $attributes[] = $quote . $attribute . $quote;
            }
        }

        return $attributes;
    }

    /**
     * Parse the given JSON path attribute for array keys.
     *
     * @return array<int, string>
     */
    protected function parseJsonPathArrayKeys(string $attribute): array
    {
        if (preg_match('/(\[[^\]]+\])+$/', $attribute, $parts)) {
            $key = Str::beforeLast($attribute, $parts[0]);

            preg_match_all('/\[([^\]]+)\]/', $parts[0], $keys);

            return $key === '' ? $keys[1] : [$key, ...$keys[1]];
        }

        return [$attribute];
    }

    /**
     * Substitute the given bindings into the given raw SQL query.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function substituteBindingsIntoRawSql(string $sql, array $bindings): string
    {
        $query = parent::substituteBindingsIntoRawSql($sql, $bindings);

        // Every operator restored below holds a doubled question mark in the query.
        if (! str_contains($query, '??')) {
            return $query;
        }

        foreach ($this->operators as $operator) {
            if (! str_contains($operator, '?')) {
                continue;
            }

            $query = str_replace(str_replace('?', '??', $operator), $operator, $query);
        }

        return $query;
    }

    /**
     * Get the Postgres grammar specific operators.
     *
     * @return string[]
     */
    public function getOperators(): array
    {
        return array_values(array_unique(array_merge(parent::getOperators(), static::$customOperators)));
    }

    /**
     * Set any Postgres grammar specific custom operators.
     *
     * The operator list persists in a static property for the worker lifetime
     * and applies to every Postgres query built across all coroutines.
     *
     * @param string[] $operators
     */
    #[BootOnly]
    public static function customOperators(array $operators): void
    {
        static::$customOperators = array_values(
            array_merge(static::$customOperators, array_filter(array_filter($operators, 'is_string')))
        );
    }

    /**
     * Enable or disable the "cascade" option when compiling the truncate statement.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every truncate() across all coroutines.
     */
    #[BootOnly]
    public static function cascadeOnTruncate(bool $value = true): void
    {
        static::$cascadeTruncate = $value;
    }

    // REMOVED: Laravel's deprecated cascadeOnTrucate() typo is omitted;
    // use cascadeOnTruncate().

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$customOperators = [];
        static::$cascadeTruncate = true;
    }
}
