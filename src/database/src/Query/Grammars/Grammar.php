<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Grammars;

use Closure;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Concerns\CompilesJsonPaths;
use Hypervel\Database\Grammar as BaseGrammar;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression as QueryExpression;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Database\Query\JoinLateralClause;
use Hypervel\Support\Arr;
use Hypervel\Support\Enumerable;
use InvalidArgumentException;
use RuntimeException;

use function array_first;
use function array_keys;
use function array_last;
use function array_merge;
use function array_push;
use function array_values;
use function count;
use function explode;
use function gettype;
use function implode;
use function is_array;
use function is_null;
use function is_resource;
use function is_scalar;
use function is_string;
use function json_encode;
use function ltrim;
use function preg_last_error_msg;
use function preg_replace;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function trim;
use function ucfirst;

class Grammar extends BaseGrammar
{
    use CompilesJsonPaths;

    /**
     * The grammar specific operators.
     *
     * @var string[]
     */
    protected array $operators = [];

    /**
     * The grammar specific bitwise operators.
     *
     * @var string[]
     */
    protected array $bitwiseOperators = [];

    /**
     * The components that make up a select clause.
     *
     * @var string[]
     */
    protected array $selectComponents = [
        'aggregate',
        'columns',
        'from',
        'indexHint',
        'joins',
        'wheres',
        'groups',
        'havings',
        'orders',
        'limit',
        'offset',
        'lock',
    ];

    /**
     * The booleans that may join one where or having clause to the next.
     */
    protected const array BOOLEANS = ['and' => true, 'or' => true, 'and not' => true, 'or not' => true];

    /**
     * Compile a select query into SQL.
     */
    public function compileSelect(Builder $query): string
    {
        return $this->compileSelectTimeout(
            $query,
            $this->compileSelectQuery($query),
        );
    }

    /**
     * Arrange binding groups in the order used by a select statement.
     *
     * @return array<string, array<int, mixed>>
     */
    public function prepareBindingsForSelect(Builder $query): array
    {
        $bindings = $query->getRawBindings();

        if (isset($query->groupLimit)) {
            // Window ordering is emitted in the projection, before WHERE bindings.
            // Keep the logical groups intact for callers that copy individual clauses.
            $bindings['select'] = array_merge($bindings['select'], $bindings['order']);
            $bindings['order'] = [];
        }

        return $bindings;
    }

    /**
     * Compile a select query without statement-level decoration.
     *
     * Embedded fragments are assembled by their builder's grammar because connection-owned details
     * such as table prefixes resolve through that grammar. They bypass compileSelect because only a
     * complete executed statement carries statement-level decoration.
     */
    protected function compileSelectQuery(Builder $query): string
    {
        if (($query->unions || $query->havings) && $query->aggregate) {
            return $this->compileUnionAggregate($query);
        }

        // If a "group limit" is in place, we will need to compile the SQL to use a
        // different syntax. This primarily supports limits on eager loads using
        // Eloquent. We'll also set the columns if they have not been defined.
        if (isset($query->groupLimit)) {
            // Group-limit compilers adjust columns, offset and ordering. Compiling
            // SQL must not consume those values on a reusable or embedded builder.
            $query = clone $query;

            if (is_null($query->columns)) {
                $query->columns = ['*'];
            }

            return $this->compileGroupLimit($query);
        }

        // If the query does not have any columns set, we'll set the columns to the
        // * character to just get all of the columns from the database. Then we
        // can build the query and concatenate all the pieces together as one.
        $original = $query->columns;

        $query->columns ??= ['*'];

        try {
            // To compile the query, we'll spin through each component of the query and
            // see if that component exists. If it does we'll just call the compiler
            // function for the component which is responsible for making the SQL.
            $sql = trim($this->concatenate($this->compileComponents($query)));

            return $query->unions
                ? $this->wrapUnion($sql) . ' ' . $this->compileUnions($query)
                : $sql;
        } finally {
            // A failed compile must not leave a wildcard that overrides a later get($columns).
            $query->columns = $original;
        }
    }

    /**
     * Compile the query timeout for a complete select statement.
     */
    protected function compileSelectTimeout(Builder $query, string $sql): string
    {
        return $sql;
    }

    /**
     * Compile the components necessary for a select clause.
     *
     * @return array<string, null|string>
     */
    protected function compileComponents(Builder $query): array
    {
        $sql = [];

        foreach ($this->selectComponents as $component) {
            // Checking with isset() and reading the named property is faster than reading the component into a local.
            if (isset($query->{$component})) {
                // This grammar's own compilers are called by name, which costs less than building
                // each name. A component that only a subclass compiles is found by its name.
                $sql[$component] = match ($component) {
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'aggregate' => $this->compileAggregate($query, $query->aggregate),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'columns' => $this->compileColumns($query, $query->columns),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'from' => $this->compileFrom($query, $query->from),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'joins' => $this->compileJoins($query, $query->joins),
                    'wheres' => $this->compileWheres($query),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'groups' => $this->compileGroups($query, $query->groups),
                    'havings' => $this->compileHavings($query),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'orders' => $this->compileOrders($query, $query->orders),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'limit' => $this->compileLimit($query, $query->limit),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'offset' => $this->compileOffset($query, $query->offset),
                    // @phpstan-ignore argument.type (the loop checked that the component is set)
                    'lock' => $this->compileLock($query, $query->lock),
                    default => $this->{'compile' . ucfirst($component)}($query, $query->{$component}),
                };
            }
        }

        return $sql;
    }

    /**
     * Compile an aggregated select clause.
     *
     * @param array{function: string, columns: array<Expression|string>} $aggregate
     */
    protected function compileAggregate(Builder $query, array $aggregate): string
    {
        $column = $this->columnize($aggregate['columns']);

        // If the query has a "distinct" constraint and we're not asking for all columns
        // we need to prepend "distinct" onto the column name so that the query takes
        // it into account when it performs the aggregating operations on the data.
        if (is_array($query->distinct)) {
            $column = 'distinct ' . $this->columnize($query->distinct);
        } elseif ($query->distinct && $column !== '*') {
            $column = 'distinct ' . $column;
        }

        return 'select ' . $aggregate['function'] . '(' . $column . ') as ' . $this->wrap('aggregate');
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

        if ($query->distinct) {
            $select = 'select distinct ';
        } else {
            $select = 'select ';
        }

        return $select . $this->columnize($columns);
    }

    /**
     * Compile the "from" portion of the query.
     */
    protected function compileFrom(Builder $query, Expression|string $table): string
    {
        return 'from ' . $this->wrapTable($table);
    }

    /**
     * Compile the "join" portions of the query.
     *
     * @param array<int, JoinClause> $joins
     */
    protected function compileJoins(Builder $query, array $joins): string
    {
        $sql = [];

        foreach ($joins as $join) {
            $table = $this->wrapTable($join->table);

            $nestedJoins = is_null($join->joins) ? '' : ' ' . $this->compileJoins($query, $join->joins);

            $tableAndNestedJoins = is_null($join->joins) ? $table : '(' . $table . $nestedJoins . ')';

            if ($join instanceof JoinLateralClause) {
                $sql[] = $this->compileJoinLateral($join, $tableAndNestedJoins);

                continue;
            }

            $joinWord = ($join->type === 'straight_join' && $this->supportsStraightJoins()) ? '' : ' join';

            $sql[] = trim("{$join->type}{$joinWord} {$tableAndNestedJoins} {$this->compileWheres($join)}");
        }

        return implode(' ', $sql);
    }

    /**
     * Compile a "lateral join" clause.
     *
     * @throws RuntimeException
     */
    public function compileJoinLateral(JoinLateralClause $join, string $expression): string
    {
        throw new RuntimeException('This database engine does not support lateral joins.');
    }

    /**
     * Determine if the grammar supports straight joins.
     *
     * @throws RuntimeException
     */
    protected function supportsStraightJoins(): bool
    {
        throw new RuntimeException('This database engine does not support straight joins.');
    }

    /**
     * Compile the "where" portions of the query.
     */
    public function compileWheres(Builder $query): string
    {
        // Each type of where clause has its own compiler function, which is responsible
        // for actually creating the where clauses SQL. This helps keep the code nice
        // and maintainable since each clause has a very small method that it uses.
        if (! $query->wheres) {
            return '';
        }

        // If we actually have some where clauses, we will strip off the first boolean
        // operator, which is added by the query builders for convenience so we can
        // avoid checking for the first clauses in each of the compilers methods.
        return $this->concatenateWhereClauses($query, $this->compileWheresToArray($query));
    }

    /**
     * Get an array of all the where clauses for the query.
     *
     * @return array<int, string>
     */
    protected function compileWheresToArray(Builder $query): array
    {
        $sql = [];

        foreach ($query->wheres as $key => $where) {
            $sql[$key] = $this->normalizeBoolean($where['boolean']) . ' ' . $this->{"where{$where['type']}"}($query, $where);
        }

        return $sql;
    }

    /**
     * Format the where clause statements into one string.
     *
     * @param array<int, string> $sql
     */
    protected function concatenateWhereClauses(Builder $query, array $sql): string
    {
        $conjunction = $query instanceof JoinClause ? 'on' : 'where';

        return $conjunction . ' ' . $this->removeLeadingBoolean(implode(' ', $sql));
    }

    /**
     * Get the query parameter for a value compared with the given columns.
     */
    protected function comparisonParameter(mixed $value, Expression|string ...$columns): string
    {
        return $this->parameter($value);
    }

    /**
     * Get the query parameters for values compared with the given column.
     *
     * @param array<array-key, mixed> $values
     */
    protected function comparisonParameters(Expression|string $column, array $values): string
    {
        return $this->parameterize($values);
    }

    /**
     * Compile a raw where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereRaw(Builder $query, array $where): string
    {
        return $where['sql'] instanceof Expression ? $this->getValue($where['sql']) : $where['sql'];
    }

    /**
     * Compile a basic where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereBasic(Builder $query, array $where): string
    {
        $value = $this->comparisonParameter($where['value'], $where['column']);

        $operator = str_replace('?', '??', $where['operator']);

        return $this->wrap($where['column']) . ' ' . $operator . ' ' . $value;
    }

    /**
     * Compile a "where binary" clause.
     *
     * @param array<string, mixed> $where
     *
     * @throws RuntimeException
     */
    protected function whereBinary(Builder $query, array $where): string
    {
        throw new RuntimeException('This database engine does not support binary comparison operations.');
    }

    /**
     * Compile a bitwise operator where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereBitwise(Builder $query, array $where): string
    {
        return $this->whereBasic($query, $where);
    }

    /**
     * Compile a "where like" clause.
     *
     * @param array<string, mixed> $where
     *
     * @throws RuntimeException
     */
    protected function whereLike(Builder $query, array $where): string
    {
        if ($where['caseSensitive']) {
            throw new RuntimeException('This database engine does not support case sensitive like operations.');
        }

        $where['operator'] = $where['not'] ? 'not like' : 'like';

        return $this->whereBasic($query, $where);
    }

    /**
     * Compile a LIKE pattern whose literal wildcards were escaped with '!'.
     *
     * @internal
     */
    public function compileEscapedLike(Builder $query, string $column, string $pattern): string
    {
        return $this->whereLike($query, [
            'column' => $column,
            'value' => $pattern,
            'caseSensitive' => false,
            'not' => false,
        ]) . " escape '!'";
    }

    /**
     * Compile a "where in" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereIn(Builder $query, array $where): string
    {
        if (! empty($where['values'])) {
            return $this->wrap($where['column']) . ' in (' . $this->comparisonParameters($where['column'], $where['values']) . ')';
        }

        return '0 = 1';
    }

    /**
     * Compile a "where not in" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNotIn(Builder $query, array $where): string
    {
        if (! empty($where['values'])) {
            return $this->wrap($where['column']) . ' not in (' . $this->comparisonParameters($where['column'], $where['values']) . ')';
        }

        return '1 = 1';
    }

    /**
     * Compile JSON membership while retaining native boolean comparisons.
     *
     * @param array<string, mixed> $where
     */
    protected function whereJsonBooleanIn(Builder $query, array $where): string
    {
        $parts = $where['values'] === [] ? [] : [$this->whereIn($query, $where)];

        foreach ($where['booleans'] as $value) {
            $parts[] = $this->compileJsonBooleanInValue($where['column'], $value);
        }

        return ($where['not'] ? 'not ' : '') . '(' . implode(' or ', $parts) . ')';
    }

    /**
     * Compile one JSON boolean membership comparison.
     */
    protected function compileJsonBooleanInValue(string $column, bool $value): string
    {
        return $this->wrapJsonBooleanSelector($column) . ' = ' . $this->wrapJsonBooleanValue($value ? 'true' : 'false');
    }

    /**
     * Compile a "where not in raw" clause.
     *
     * For safety, whereIntegerInRaw ensures this method is only used with integer values.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNotInRaw(Builder $query, array $where): string
    {
        if (! empty($where['values'])) {
            return $this->wrap($where['column']) . ' not in (' . implode(', ', $where['values']) . ')';
        }

        return '1 = 1';
    }

    /**
     * Compile a "where in raw" clause.
     *
     * For safety, whereIntegerInRaw ensures this method is only used with integer values.
     *
     * @param array<string, mixed> $where
     */
    protected function whereInRaw(Builder $query, array $where): string
    {
        if (! empty($where['values'])) {
            return $this->wrap($where['column']) . ' in (' . implode(', ', $where['values']) . ')';
        }

        return '0 = 1';
    }

    /**
     * Compile a "where null" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNull(Builder $query, array $where): string
    {
        return $this->wrap($where['column']) . ' is null';
    }

    /**
     * Compile a "where not null" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNotNull(Builder $query, array $where): string
    {
        return $this->wrap($where['column']) . ' is not null';
    }

    /**
     * Compile a "where null safe equals" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNullSafeEquals(Builder $query, array $where): string
    {
        return $this->wrap($where['column']) . ' is not distinct from ' . $this->comparisonParameter($where['value'], $where['column']);
    }

    /**
     * Compile a "between" where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereBetween(Builder $query, array $where): string
    {
        $between = $where['not'] ? 'not between' : 'between';

        $min = $this->comparisonParameter(array_first($where['values']), $where['column']);

        $max = $this->comparisonParameter(array_last($where['values']), $where['column']);

        return $this->wrap($where['column']) . ' ' . $between . ' ' . $min . ' and ' . $max;
    }

    /**
     * Compile a "between" where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereBetweenColumns(Builder $query, array $where): string
    {
        $between = $where['not'] ? 'not between' : 'between';

        $min = $this->wrap(array_first($where['values']));

        $max = $this->wrap(array_last($where['values']));

        return $this->wrap($where['column']) . ' ' . $between . ' ' . $min . ' and ' . $max;
    }

    /**
     * Compile a "value between" where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereValueBetween(Builder $query, array $where): string
    {
        $between = $where['not'] ? 'not between' : 'between';

        $min = array_first($where['columns']);

        $max = array_last($where['columns']);

        return $this->comparisonParameter($where['value'], $min, $max) . ' ' . $between . ' ' . $this->wrap($min) . ' and ' . $this->wrap($max);
    }

    /**
     * Compile a "where date" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereDate(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('date', $query, $where);
    }

    /**
     * Compile a "where time" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereTime(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('time', $query, $where);
    }

    /**
     * Compile a "where day" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereDay(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('day', $query, $where);
    }

    /**
     * Compile a "where month" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereMonth(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('month', $query, $where);
    }

    /**
     * Compile a "where year" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereYear(Builder $query, array $where): string
    {
        return $this->dateBasedWhere('year', $query, $where);
    }

    /**
     * Compile a date based where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function dateBasedWhere(string $type, Builder $query, array $where): string
    {
        $value = $this->parameter($where['value']);

        return $type . '(' . $this->wrap($where['column']) . ') ' . $where['operator'] . ' ' . $value;
    }

    /**
     * Compile a where clause comparing two columns.
     *
     * @param array<string, mixed> $where
     */
    protected function whereColumn(Builder $query, array $where): string
    {
        if ($where['operator'] === '<=>') {
            $where['column'] = $where['first'];
            $where['value'] = new QueryExpression($this->wrap($where['second']));

            return $this->whereNullSafeEquals($query, $where);
        }

        $operator = str_replace('?', '??', $where['operator']);

        return $this->wrap($where['first']) . ' ' . $operator . ' ' . $this->wrap($where['second']);
    }

    /**
     * Compile a nested where clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNested(Builder $query, array $where): string
    {
        // Here we will calculate what portion of the string we need to remove. If this
        // is a join clause query, we need to remove the "on" portion of the SQL and
        // if it is a normal query we need to take the leading "where" of queries.
        $offset = $where['query'] instanceof JoinClause ? 3 : 6;

        return '(' . substr($this->compileWheres($where['query']), $offset) . ')';
    }

    /**
     * Compile a where condition with a sub-select.
     *
     * @param array<string, mixed> $where
     */
    protected function whereSub(Builder $query, array $where): string
    {
        $subquery = $where['query'];
        $select = $subquery->getGrammar()->compileSelectQuery($subquery);

        if ($where['operator'] === '<=>') {
            $where['value'] = new QueryExpression("({$select})");

            return $this->whereNullSafeEquals($query, $where);
        }

        return $this->wrap($where['column']) . ' ' . $where['operator'] . " ({$select})";
    }

    /**
     * Compile a where exists clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereExists(Builder $query, array $where): string
    {
        $subquery = $where['query'];

        return 'exists (' . $subquery->getGrammar()->compileSelectQuery($subquery) . ')';
    }

    /**
     * Compile a where not exists clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereNotExists(Builder $query, array $where): string
    {
        $subquery = $where['query'];

        return 'not exists (' . $subquery->getGrammar()->compileSelectQuery($subquery) . ')';
    }

    /**
     * Compile a where row values condition.
     *
     * @param array<string, mixed> $where
     */
    protected function whereRowValues(Builder $query, array $where): string
    {
        $columns = $this->columnize($where['columns']);

        $values = $this->parameterize($where['values']);

        return '(' . $columns . ') ' . $where['operator'] . ' (' . $values . ')';
    }

    /**
     * Compile a "where JSON boolean" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereJsonBoolean(Builder $query, array $where): string
    {
        $column = $this->wrapJsonBooleanSelector($where['column']);

        $value = $this->wrapJsonBooleanValue(
            $this->parameter($where['value'])
        );

        if ($where['operator'] === '<=>') {
            $where['column'] = new QueryExpression($column);
            $where['value'] = new QueryExpression($value);

            return $this->whereNullSafeEquals($query, $where);
        }

        return $column . ' ' . $where['operator'] . ' ' . $value;
    }

    /**
     * Compile a "where JSON contains" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereJsonContains(Builder $query, array $where): string
    {
        $not = $where['not'] ? 'not ' : '';

        return $not . $this->compileJsonContains(
            $where['column'],
            $this->parameter($where['value'])
        );
    }

    /**
     * Compile a "JSON contains" statement into SQL.
     *
     * @throws RuntimeException
     */
    protected function compileJsonContains(string $column, string $value): string
    {
        throw new RuntimeException('This database engine does not support JSON contains operations.');
    }

    /**
     * Compile a "where JSON overlaps" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereJsonOverlaps(Builder $query, array $where): string
    {
        $not = $where['not'] ? 'not ' : '';

        return $not . $this->compileJsonOverlaps(
            $where['column'],
            $this->parameter($where['value'])
        );
    }

    /**
     * Compile a "JSON overlaps" statement into SQL.
     *
     * @throws RuntimeException
     */
    protected function compileJsonOverlaps(string $column, string $value): string
    {
        throw new RuntimeException('This database engine does not support JSON overlaps operations.');
    }

    /**
     * Prepare the binding for a "JSON contains" statement.
     */
    public function prepareBindingForJsonContains(mixed $binding): mixed
    {
        return json_encode($binding, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Compile a "where JSON contains key" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereJsonContainsKey(Builder $query, array $where): string
    {
        $not = $where['not'] ? 'not ' : '';

        return $not . $this->compileJsonContainsKey(
            $where['column']
        );
    }

    /**
     * Compile a "JSON contains key" statement into SQL.
     *
     * @throws RuntimeException
     */
    protected function compileJsonContainsKey(string $column): string
    {
        throw new RuntimeException('This database engine does not support JSON contains key operations.');
    }

    /**
     * Compile a "where JSON length" clause.
     *
     * @param array<string, mixed> $where
     */
    protected function whereJsonLength(Builder $query, array $where): string
    {
        return $this->compileJsonLength(
            $where['column'],
            $where['operator'],
            $this->parameter($where['value'])
        );
    }

    /**
     * Compile a "JSON length" statement into SQL.
     *
     * @throws RuntimeException
     */
    protected function compileJsonLength(string $column, string $operator, string $value): string
    {
        throw new RuntimeException('This database engine does not support JSON length operations.');
    }

    /**
     * Compile a "JSON value cast" statement into SQL.
     */
    public function compileJsonValueCast(string $value): string
    {
        return $value;
    }

    /**
     * Compile a "where fulltext" clause.
     *
     * @param array<string, mixed> $where
     *
     * @throws RuntimeException
     */
    public function whereFullText(Builder $query, array $where): string
    {
        throw new RuntimeException('This database engine does not support fulltext search operations.');
    }

    /**
     * Compile a clause based on an expression.
     *
     * @param array<string, mixed> $where
     */
    public function whereExpression(Builder $query, array $where): string
    {
        return $this->getValue($where['column']);
    }

    /**
     * Compile a vector distance expression for the given column.
     *
     * @throws RuntimeException
     */
    public function compileVectorDistanceExpression(Expression|string $column): string
    {
        throw new RuntimeException('This database engine does not support vector distance queries.');
    }

    /**
     * Determine if the grammar supports vector distance queries.
     */
    public function supportsVectorDistance(): bool
    {
        return false;
    }

    /**
     * Compile the "group by" portions of the query.
     *
     * @param array<array-key, Expression|string> $groups
     */
    protected function compileGroups(Builder $query, array $groups): string
    {
        return 'group by ' . $this->columnize($groups);
    }

    /**
     * Compile the "having" portions of the query.
     */
    protected function compileHavings(Builder $query): string
    {
        $sql = [];

        // @phpstan-ignore foreach.nonIterable (called only for a query with that clause)
        foreach ($query->havings as $having) {
            $sql[] = $this->normalizeBoolean($having['boolean']) . ' ' . $this->compileHaving($having);
        }

        return 'having ' . $this->removeLeadingBoolean(implode(' ', $sql));
    }

    /**
     * Compile a single having clause.
     *
     * @param array<string, mixed> $having
     */
    protected function compileHaving(array $having): string
    {
        // If the having clause is "raw", we can just return the clause straight away
        // without doing any more processing on it. Otherwise, we will compile the
        // clause into SQL based on the components that make it up from builder.
        return match ($having['type']) {
            'Raw' => $having['sql'],
            // @phpstan-ignore argument.type (havingBetween supplied the bounds, column and negation flag)
            'between' => $this->compileHavingBetween($having),
            'Null' => $this->compileHavingNull($having),
            'NotNull' => $this->compileHavingNotNull($having),
            'bit' => $this->compileHavingBit($having),
            'Expression' => $this->compileHavingExpression($having),
            'Nested' => $this->compileNestedHavings($having),
            default => $this->compileBasicHaving($having),
        };
    }

    /**
     * Compile a basic having clause.
     *
     * @param array<string, mixed> $having
     */
    protected function compileBasicHaving(array $having): string
    {
        $column = $this->wrap($having['column']);

        $parameter = $this->comparisonParameter($having['value'], $having['column']);

        return $column . ' ' . $having['operator'] . ' ' . $parameter;
    }

    /**
     * Compile a "between" having clause.
     *
     * @param array{type: string, column: string, values: array<int, mixed>, boolean: string, not: bool} $having
     */
    protected function compileHavingBetween(array $having): string
    {
        $between = $having['not'] ? 'not between' : 'between';

        $column = $this->wrap($having['column']);

        $min = $this->comparisonParameter(head($having['values']), $having['column']);

        $max = $this->comparisonParameter(last($having['values']), $having['column']);

        return $column . ' ' . $between . ' ' . $min . ' and ' . $max;
    }

    /**
     * Compile a having null clause.
     *
     * @param array<string, mixed> $having
     */
    protected function compileHavingNull(array $having): string
    {
        $column = $this->wrap($having['column']);

        return $column . ' is null';
    }

    /**
     * Compile a having not null clause.
     *
     * @param array<string, mixed> $having
     */
    protected function compileHavingNotNull(array $having): string
    {
        $column = $this->wrap($having['column']);

        return $column . ' is not null';
    }

    /**
     * Compile a having clause involving a bit operator.
     *
     * @param array<string, mixed> $having
     */
    protected function compileHavingBit(array $having): string
    {
        $column = $this->wrap($having['column']);

        $parameter = $this->parameter($having['value']);

        return '(' . $column . ' ' . $having['operator'] . ' ' . $parameter . ') != 0';
    }

    /**
     * Compile a having clause involving an expression.
     *
     * @param array<string, mixed> $having
     */
    protected function compileHavingExpression(array $having): string
    {
        return $this->getValue($having['column']);
    }

    /**
     * Compile a nested having clause.
     *
     * @param array<string, mixed> $having
     */
    protected function compileNestedHavings(array $having): string
    {
        return '(' . substr($this->compileHavings($having['query']), 7) . ')';
    }

    /**
     * Compile the "order by" portions of the query.
     *
     * @param array<int, array<string, mixed>> $orders
     */
    protected function compileOrders(Builder $query, array $orders): string
    {
        if (! empty($orders)) {
            return 'order by ' . implode(', ', $this->compileOrdersToArray($query, $orders));
        }

        return '';
    }

    /**
     * Compile the query orders to an array.
     *
     * @param array<int, array<string, mixed>> $orders
     * @return array<int, string>
     */
    protected function compileOrdersToArray(Builder $query, array $orders): array
    {
        $sql = [];

        foreach ($orders as $key => $order) {
            if (isset($order['sql']) && $order['sql'] instanceof Expression) {
                $sql[$key] = $query->getGrammar()->getValue($order['sql']);
            } elseif (isset($order['type']) && $order['type'] === 'InOrderOf') {
                $sql[$key] = $this->compileInOrderOf($order);
            } else {
                $sql[$key] = $order['sql'] ?? $this->wrap($order['column']) . ' ' . $order['direction'];
            }
        }

        return $sql;
    }

    /**
     * Compile an "in order of" clause.
     *
     * @param array<string, mixed> $order
     */
    protected function compileInOrderOf(array $order): string
    {
        $column = $this->wrap($order['column']);

        $cases = [];

        foreach (array_values($order['values']) as $index => $value) {
            $cases[] = 'when ' . $column . ' = ' . $this->comparisonParameter($value, $order['column']) . ' then ' . $index;
        }

        return 'case ' . implode(' ', $cases) . ' else ' . count($order['values']) . ' end';
    }

    /**
     * Compile the random statement into SQL.
     */
    public function compileRandom(string|int $seed): string
    {
        return 'RANDOM()';
    }

    /**
     * Compile the "limit" portions of the query.
     */
    protected function compileLimit(Builder $query, int $limit): string
    {
        return 'limit ' . (int) $limit;
    }

    /**
     * Compile a group limit clause.
     */
    protected function compileGroupLimit(Builder $query): string
    {
        // @phpstan-ignore offsetAccess.notFound (called only for a query with a group limit)
        $limit = $query->groupLimit['value'];
        $offset = $query->offset;

        if (isset($offset)) {
            $offset = (int) $offset;
            $limit += $offset;

            $query->offset = null;
        }

        $components = $this->compileComponents($query);

        $components['columns'] .= $this->compileRowNumber(
            // @phpstan-ignore offsetAccess.notFound (called only for a query with a group limit)
            $query->groupLimit['column'],
            $components['orders'] ?? ''
        );

        unset($components['orders']);

        $table = $this->wrap('hypervel_table');
        $row = $this->wrap('hypervel_row');

        $sql = $this->concatenate($components);

        $sql = 'select * from (' . $sql . ') as ' . $table . ' where ' . $row . ' <= ' . $limit;

        if (isset($offset)) {
            $sql .= ' and ' . $row . ' > ' . $offset;
        }

        return $sql . ' order by ' . $row;
    }

    /**
     * Compile a row number clause.
     */
    protected function compileRowNumber(string $partition, string $orders): string
    {
        $over = trim('partition by ' . $this->wrap($partition) . ' ' . $orders);

        return ', row_number() over (' . $over . ') as ' . $this->wrap('hypervel_row');
    }

    /**
     * Compile the "offset" portions of the query.
     */
    protected function compileOffset(Builder $query, int $offset): string
    {
        return 'offset ' . (int) $offset;
    }

    /**
     * Compile the "union" queries attached to the main query.
     */
    protected function compileUnions(Builder $query): string
    {
        $sql = '';

        // @phpstan-ignore foreach.nonIterable (called only for a query with that clause)
        foreach ($query->unions as $union) {
            $sql .= $this->compileUnion($union);
        }

        if (! empty($query->unionOrders)) {
            $sql .= ' ' . $this->compileOrders($query, $query->unionOrders);
        }

        if (isset($query->unionLimit)) {
            $sql .= ' ' . $this->compileLimit($query, $query->unionLimit);
        }

        if (isset($query->unionOffset)) {
            $sql .= ' ' . $this->compileUnionOffset($query, $query->unionOffset);
        }

        return ltrim($sql);
    }

    /**
     * Compile the offset applied to the complete union.
     */
    protected function compileUnionOffset(Builder $query, int $offset): string
    {
        return $this->compileOffset($query, $offset);
    }

    /**
     * Compile a single union statement.
     *
     * @param array{query: Builder, all: bool} $union
     */
    protected function compileUnion(array $union): string
    {
        $conjunction = $union['all'] ? ' union all ' : ' union ';
        $query = $union['query'];

        return $conjunction . $this->wrapUnion(
            $query->getGrammar()->compileSelectQuery($query)
        );
    }

    /**
     * Wrap a union subquery in parentheses.
     */
    protected function wrapUnion(string $sql): string
    {
        return '(' . $sql . ')';
    }

    /**
     * Compile a union aggregate query into SQL.
     */
    protected function compileUnionAggregate(Builder $query): string
    {
        $aggregate = $query->aggregate;
        // @phpstan-ignore argument.type (called only for a query with an aggregate)
        $sql = $this->compileAggregate($query, $aggregate);
        $query->aggregate = null;

        try {
            return $sql . ' from (' . $this->compileSelectQuery($query) . ') as ' . $this->wrapTable('temp_table');
        } finally {
            $query->aggregate = $aggregate;
        }
    }

    /**
     * Compile an exists statement into SQL.
     */
    public function compileExists(Builder $query): string
    {
        $select = $this->compileSelectQuery($query);

        return $this->compileSelectTimeout(
            $query,
            "select exists({$select}) as {$this->wrap('exists')}",
        );
    }

    /**
     * Compile an "exists" subquery as a selectable column.
     */
    public function compileExistsColumn(string $sql): string
    {
        return 'exists(' . $sql . ')';
    }

    /**
     * Compile an insert statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileInsert(Builder $query, array $values): string
    {
        // Essentially we will force every insert to be treated as a batch insert which
        // simply makes creating the SQL easier for us since we can utilize the same
        // basic routine regardless of an amount of records given to us to insert.
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        if (empty($values)) {
            return "insert into {$table} default values";
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        }

        $columns = $this->columnize(array_keys(array_first($values)));

        // We need to build a list of parameter place-holders of values that are bound
        // to the query. Each insert should have the exact same number of parameter
        // bindings so we will loop through the record and parameterize them all.
        $parameters = [];

        foreach ($values as $record) {
            $parameters[] = '(' . $this->parameterize($record) . ')';
        }

        return "insert into {$table} ({$columns}) values " . implode(', ', $parameters);
    }

    /**
     * Compile an insert ignore statement into SQL.
     *
     * @param array<array-key, mixed> $values
     *
     * @throws RuntimeException
     */
    public function compileInsertOrIgnore(Builder $query, array $values): string
    {
        throw new RuntimeException('This database engine does not support inserting while ignoring errors.');
    }

    /**
     * Compile an insert statement with a returning clause into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $returning
     *
     * @throws RuntimeException
     */
    public function compileInsertReturning(Builder $query, array $values, array $returning): string
    {
        throw new RuntimeException('This database engine does not support insert with returning.');
    }

    /**
     * Compile an insert or ignore statement with a returning clause into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $returning
     * @param null|array<array-key, Expression|string> $uniqueBy
     *
     * @throws RuntimeException
     */
    public function compileInsertOrIgnoreReturning(Builder $query, array $values, array $returning, ?array $uniqueBy): string
    {
        throw new RuntimeException('This database engine does not support insert or ignore with returning.');
    }

    /**
     * Compile an insert and get ID statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileInsertGetId(Builder $query, array $values, ?string $sequence): string
    {
        return $this->compileInsert($query, $values);
    }

    /**
     * Compile an insert statement using a subquery into SQL.
     *
     * @param array<array-key, Expression|string> $columns
     */
    public function compileInsertUsing(Builder $query, array $columns, string $sql): string
    {
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        if (empty($columns) || $columns === ['*']) {
            return "insert into {$table} {$sql}";
        }

        return "insert into {$table} ({$this->columnize($columns)}) {$sql}";
    }

    /**
     * Compile an insert ignore statement using a subquery into SQL.
     *
     * @param array<array-key, Expression|string> $columns
     *
     * @throws RuntimeException
     */
    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        throw new RuntimeException('This database engine does not support inserting while ignoring errors.');
    }

    /**
     * Compile an update statement into SQL.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileUpdate(Builder $query, array $values): string
    {
        // Drivers with a row-identifier rewrite handle offsets before reaching direct DML.
        if ($query->offset > 0) {
            throw new RuntimeException('This database engine does not support offsets in this update statement.');
        }

        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        $columns = $this->compileUpdateColumns($query, $values);

        $where = $this->compileWheres($query);

        return trim(
            isset($query->joins)
                ? $this->compileUpdateWithJoins($query, $table, $columns, $where)
                : $this->compileUpdateWithoutJoins($query, $table, $columns, $where)
        );
    }

    /**
     * Compile the columns for an update statement.
     *
     * @param array<array-key, mixed> $values
     */
    protected function compileUpdateColumns(Builder $query, array $values): string
    {
        $columns = [];

        foreach ($values as $key => $value) {
            $columns[] = $this->wrap((string) $key) . ' = ' . $this->parameter($value);
        }

        return implode(', ', $columns);
    }

    /**
     * Compile the columns for an update statement whose targets cannot carry a table name.
     *
     * @param array<array-key, mixed> $values
     */
    protected function compileUnqualifiedUpdateColumns(array $values): string
    {
        $columns = [];

        foreach ($values as $key => $value) {
            $key = (string) $key;
            $columns[] = $this->wrap(($qualifier = strrpos($key, '.')) === false ? $key : substr($key, $qualifier + 1))
                . ' = ' . $this->parameter($value);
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
            // Qualified and unqualified references must share one assignment.
            $column = is_string($key) && str_contains($key, '->') ? explode('->', $key, 2)[0] : (string) $key;

            if (($qualifier = strrpos($column, '.')) !== false) {
                $column = substr($column, $qualifier + 1);
            }

            $groups[$column][$key] = $value;
        }

        return $groups;
    }

    /**
     * Compile an update statement without joins into SQL.
     */
    protected function compileUpdateWithoutJoins(Builder $query, string $table, string $columns, string $where): string
    {
        return "update {$table} set {$columns} {$where}";
    }

    /**
     * Compile an update statement with joins into SQL.
     */
    protected function compileUpdateWithJoins(Builder $query, string $table, string $columns, string $where): string
    {
        if ($query->limit !== null) {
            throw new RuntimeException('This database engine does not support limits in joined update statements.');
        }

        // @phpstan-ignore argument.type (called only for a query with joins)
        $joins = $this->compileJoins($query, $query->joins);

        return "update {$table} {$joins} set {$columns} {$where}";
    }

    /**
     * Compile an "upsert" statement into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $uniqueBy
     * @param array<array-key, mixed> $update
     *
     * @throws RuntimeException
     */
    public function compileUpsert(Builder $query, array $values, array $uniqueBy, array $update): string
    {
        throw new RuntimeException('This database engine does not support upserts.');
    }

    /**
     * Prepare the bindings for an update statement.
     *
     * @param array<string, array<int, mixed>> $bindings
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    public function prepareBindingsForUpdate(array $bindings, array $values): array
    {
        $prepared = array_values($bindings['join']);

        foreach ($values as $value) {
            if ($value instanceof Closure) {
                $value = $value();
            }

            if (is_array($value) || $value instanceof Enumerable) {
                array_push($prepared, ...Arr::flatten([$value]));
            } else {
                $prepared[] = $value;
            }
        }

        unset($bindings['select'], $bindings['join']);

        array_push($prepared, ...$this->flattenBindings($bindings));

        return $prepared;
    }

    /**
     * Prepare the bindings for an update statement with joins.
     *
     * @param array<string, array<int, mixed>> $bindings
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    public function prepareBindingsForUpdateWithJoins(array $bindings, array $values): array
    {
        return $this->prepareBindingsForUpdate($bindings, $values);
    }

    /**
     * Prepare update values in column order, encoding JSON assignments.
     *
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    protected function prepareValueBindingsForUpdate(array $values): array
    {
        $groups = $this->groupJsonColumnsForUpdate($values);

        if ($groups !== null) {
            $values = [];

            foreach ($groups as $group) {
                foreach ($group as $key => $value) {
                    $values[$key] = $value;
                }
            }
        }

        $bindings = [];

        foreach ($values as $key => $value) {
            // Subquery closures contain SQL bindings, not a JSON value to encode.
            if ($value instanceof Closure) {
                $value = $value();
            } elseif (is_array($value) || (is_string($key) && $this->isJsonSelector($key) && ! $this->isExpression($value))) {
                $value = json_encode($value, JSON_THROW_ON_ERROR);
            }

            if (is_array($value) || $value instanceof Enumerable) {
                array_push($bindings, ...Arr::flatten([$value]));
            } else {
                $bindings[] = $value;
            }
        }

        return $bindings;
    }

    /**
     * Flatten the given binding groups into one list.
     *
     * @param array<string, array<int, mixed>> $bindings
     * @return list<mixed>
     */
    protected function flattenBindings(array $bindings): array
    {
        $flattened = [];

        foreach ($bindings as $group) {
            foreach ($group as $binding) {
                if (is_array($binding) || $binding instanceof Enumerable) {
                    array_push($flattened, ...Arr::flatten([$binding]));
                } else {
                    $flattened[] = $binding;
                }
            }
        }

        return $flattened;
    }

    /**
     * Compile a delete statement into SQL.
     */
    public function compileDelete(Builder $query): string
    {
        // Ignoring an offset would delete rows the caller explicitly excluded.
        if ($query->offset > 0) {
            throw new RuntimeException('This database engine does not support offsets in this delete statement.');
        }

        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $table = $this->wrapTable($query->from);

        $where = $this->compileWheres($query);

        return trim(
            isset($query->joins)
                ? $this->compileDeleteWithJoins($query, $table, $where)
                : $this->compileDeleteWithoutJoins($query, $table, $where)
        );
    }

    /**
     * Compile a delete statement without joins into SQL.
     */
    protected function compileDeleteWithoutJoins(Builder $query, string $table, string $where): string
    {
        return "delete from {$table} {$where}";
    }

    /**
     * Compile a delete statement with joins into SQL.
     */
    protected function compileDeleteWithJoins(Builder $query, string $table, string $where): string
    {
        $alias = last(explode(' as ', $table));

        // @phpstan-ignore argument.type (called only for a query with joins)
        $joins = $this->compileJoins($query, $query->joins);

        return "delete {$alias} from {$table} {$joins} {$where}";
    }

    /**
     * Qualify the target column for deletes by ID and limited or joined writes.
     *
     * @internal
     *
     * @throws InvalidArgumentException
     */
    public function qualifyRowIdentifier(Builder $query, string $identifier): string
    {
        $alias = $query->getFromAlias();

        if ($alias !== null) {
            return str_contains($identifier, '.') ? $identifier : $alias . '.' . $identifier;
        }

        // In a join, an unqualified identifier can resolve to the outer query in
        // PostgreSQL or a string literal in SQLite, silently affecting the wrong rows.
        if ($query->joins) {
            throw new InvalidArgumentException('Joined writes on a raw query source require an explicit alias set through from().');
        }

        return $identifier;
    }

    /**
     * Prepare the bindings for a delete statement.
     *
     * @param array<string, array<int, mixed>> $bindings
     * @return list<mixed>
     */
    public function prepareBindingsForDelete(array $bindings): array
    {
        unset($bindings['select']);

        return $this->flattenBindings($bindings);
    }

    /**
     * Compile a truncate table statement into SQL.
     *
     * @return array<string, list<mixed>>
     */
    public function compileTruncate(Builder $query): array
    {
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        return ['truncate table ' . $this->wrapTable($query->from) => []];
    }

    /**
     * Compile the lock into SQL.
     */
    protected function compileLock(Builder $query, bool|string $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Get the lock value for updating rows without blocking foreign key checks.
     *
     * Grammars without a weaker update lock fall back to the regular update lock.
     */
    public function getNoKeyUpdateLock(): bool|string
    {
        return true;
    }

    /**
     * Compile a query to get the number of open connections for a database.
     */
    public function compileThreadCount(): ?string
    {
        return null;
    }

    /**
     * Determine if the grammar supports insert statements with a returning clause.
     */
    public function supportsInsertReturning(): bool
    {
        return false;
    }

    /**
     * Determine if the grammar supports savepoints.
     */
    public function supportsSavepoints(): bool
    {
        return true;
    }

    /**
     * Compile the SQL statement to define a savepoint.
     */
    public function compileSavepoint(string $name): string
    {
        return 'SAVEPOINT ' . $name;
    }

    /**
     * Compile the SQL statement to execute a savepoint rollback.
     */
    public function compileSavepointRollBack(string $name): string
    {
        return 'ROLLBACK TO SAVEPOINT ' . $name;
    }

    /**
     * Wrap the given JSON selector for boolean values.
     */
    protected function wrapJsonBooleanSelector(string $value): string
    {
        return $this->wrapJsonSelector($value);
    }

    /**
     * Wrap the given JSON boolean value.
     */
    protected function wrapJsonBooleanValue(string $value): string
    {
        return $value;
    }

    /**
     * Concatenate an array of segments, removing empties.
     *
     * @param array<array-key, null|string> $segments
     */
    protected function concatenate(array $segments): string
    {
        $sql = '';

        foreach ($segments as $segment) {
            if ($segment === null || $segment === '') {
                continue;
            }

            if ($sql !== '') {
                $sql .= ' ';
            }

            $sql .= $segment;
        }

        return $sql;
    }

    /**
     * Get the boolean that joins a clause to the one before it, in lower case.
     *
     * @throws InvalidArgumentException
     */
    protected function normalizeBoolean(string $boolean): string
    {
        // The boolean is written into the SQL as it is, and callers often take it from a request.
        if (isset(static::BOOLEANS[$boolean])) {
            return $boolean;
        }

        $lower = strtolower($boolean);

        if (isset(static::BOOLEANS[$lower])) {
            return $lower;
        }

        throw new InvalidArgumentException('Clause boolean must be "and", "or", "and not", or "or not".');
    }

    /**
     * Remove the leading boolean from a statement.
     */
    protected function removeLeadingBoolean(string $value): string
    {
        if (str_starts_with($value, 'and ')) {
            return substr($value, 4);
        }

        if (str_starts_with($value, 'or ')) {
            return substr($value, 3);
        }

        return preg_replace('/and |or /i', '', $value, 1) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Substitute the given bindings into the given raw SQL query.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function substituteBindingsIntoRawSql(string $sql, array $bindings): string
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof BinaryParameter) {
                $bindings[$key] = $this->escape($value->value, true);

                continue;
            }

            if (! is_scalar($value) && (is_resource($value) || gettype($value) === 'resource (closed)')) {
                $value = (string) $value;
            }

            $bindings[$key] = $this->escape($value);
        }

        $query = '';
        $bindingIndex = 0;

        $isStringLiteral = false;
        $length = strlen($sql);

        for ($i = 0; $i < $length; ++$i) {
            // Only a quote, a question mark or a backslash needs a look; the text between them is copied whole.
            $plain = strcspn($sql, "'?\\", $i);

            if ($plain > 0) {
                $query .= substr($sql, $i, $plain);
                $i += $plain;

                if ($i === $length) {
                    break;
                }
            }

            $char = $sql[$i];
            $nextChar = $sql[$i + 1] ?? null;

            // Single quotes can be escaped as '' according to the SQL standard while
            // MySQL uses \'. Postgres has operators like ?| that must get encoded
            // in PHP like ??|. We should skip over the escaped characters here.
            if (($char === '\\' && $nextChar === "'") || ($char === "'" && $nextChar === "'") || ($char === '?' && $nextChar === '?')) {
                $query .= $char . $nextChar;
                ++$i;
            } elseif ($char === "'") { // Starting / leaving string literal...
                $query .= $char;
                $isStringLiteral = ! $isStringLiteral;
            } elseif ($char === '?' && ! $isStringLiteral) { // Substitutable binding...
                $query .= $bindings[$bindingIndex++] ?? '?';
            } else { // Normal character...
                $query .= $char;
            }
        }

        return $query;
    }

    /**
     * Get the grammar specific operators.
     *
     * @return string[]
     */
    public function getOperators(): array
    {
        return $this->operators;
    }

    /**
     * Get the grammar specific bitwise operators.
     *
     * @return string[]
     */
    public function getBitwiseOperators(): array
    {
        return $this->bitwiseOperators;
    }
}
