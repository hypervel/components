<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Closure;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Concerns\CompilesPartitions;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Builder as BaseBuilder;
use Hypervel\Database\Query\Grammars\Grammar as BaseGrammar;
use InvalidArgumentException;
use LogicException;

use function array_any;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_null;
use function is_string;
use function ltrim;
use function min;
use function preg_match;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtoupper;
use function substr;
use function trim;

/**
 * @phpstan-import-type CompositeType from Type
 * @phpstan-import-type ResolvedBinding from RequestCompiler
 */
class Grammar extends BaseGrammar
{
    use CompilesPartitions;

    /**
     * The components in ClickHouse SELECT order.
     */
    protected array $selectComponents = [
        'expressions',
        'aggregate',
        'columns',
        'from',
        'sample',
        'joins',
        'arrayJoins',
        'prewheres',
        'wheres',
        'groups',
        'groupingSets',
        'withTotals',
        'havings',
        'qualifies',
        'orders',
        'interpolations',
        'limitBy',
        'limit',
        'offset',
    ];

    /**
     * Share parameter resolution between execution and requested SQL diagnostics.
     */
    public function __construct(
        Connection $connection,
        protected readonly RequestCompiler $compiler = new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
    ) {
        parent::__construct($connection);
    }

    /**
     * Apply global set-operation ordering and pagination through an outer SELECT.
     */
    protected function compileSelectQuery(BaseBuilder $query): string
    {
        // Aggregate compilation clears the aggregate and recursively compiles its source.
        // Return directly so only that inner call applies the set-operation tail.
        if (! $query->unions || $query->aggregate
            || (! $query->unionOrders && ! isset($query->unionInterpolations)
                && $query->unionLimit === null && $query->unionOffset === null)) {
            return parent::compileSelectQuery($query);
        }

        $sql = 'select * from (' . parent::compileSelectQuery($query) . ') as ' . $this->wrapTable('union_table');

        if ($query->unionOrders) {
            $sql .= ' ' . $this->compileOrders($query, $query->unionOrders);
        }

        if ($query instanceof Builder && $query->unionInterpolations !== null) {
            $sql .= ' ' . $this->compileInterpolations($query, $query->unionInterpolations, $query->unionOrders ?? []);
        }

        if ($query->unionLimit !== null) {
            $sql .= ' ' . $this->compileLimit($query, $query->unionLimit);
        }

        if ($query->unionOffset !== null) {
            $sql .= ' ' . $this->compileOffset($query, $query->unionOffset);
        }

        return $sql;
    }

    /**
     * Compile random ordering with an optional deterministic seed.
     */
    public function compileRandom(string|int $seed): string
    {
        return $seed === '' ? 'randCanonical()' : 'cityHash64(tuple(*), ' . $this->escape((string) $seed) . ')';
    }

    /**
     * Count HTTP connections on the selected server, not cluster-wide activity.
     */
    public function compileThreadCount(): string
    {
        return "select value from system.metrics where metric = 'HTTPConnection'";
    }

    /**
     * Compile a SELECT explanation with native display options.
     *
     * @param array<string, bool|int> $options
     */
    public function compileExplain(Builder $query, string $mode = 'PLAN', array $options = []): string
    {
        $mode = strtoupper(trim($mode));

        if (! in_array($mode, ['AST', 'SYNTAX', 'QUERY TREE', 'PLAN', 'PIPELINE', 'ANALYZE', 'ESTIMATE', 'WHATIF'], true)) {
            throw new InvalidArgumentException('Choose a ClickHouse SELECT explanation mode: AST, SYNTAX, QUERY TREE, PLAN, PIPELINE, ANALYZE, ESTIMATE, or WHATIF.');
        }

        $settings = [];

        foreach ($options as $name => $value) {
            if (! is_string($name) || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) || (! is_bool($value) && ! is_int($value))) {
                throw new InvalidArgumentException('EXPLAIN display options require names with boolean or integer values.');
            }

            $settings[] = $name . ' = ' . (int) $value;
        }

        return 'explain ' . $mode . ($settings === [] ? '' : ' ' . implode(', ', $settings)) . ' ' . $this->compileSelect($query);
    }

    /**
     * Empty the whole table, optionally across an explicitly selected cluster.
     */
    public function compileTruncate(BaseBuilder $query): array
    {
        $this->ensureCanWrite($query, allowCluster: true);
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $sql = 'truncate table ' . $this->wrapTable($query->from);

        if ($query instanceof Builder && $query->cluster !== null) {
            $sql .= ' on cluster ' . $this->wrapValue($query->cluster);
        }

        return [$sql => []];
    }

    /**
     * Compile the source table and its FINAL modifier.
     */
    protected function compileFrom(BaseBuilder $query, ExpressionContract|string $table): string
    {
        return parent::compileFrom($query, $table) . ($query instanceof Builder && $query->final ? ' final' : '');
    }

    /**
     * Compile VALUES inserts without discarding unsupported write clauses.
     */
    public function compileInsert(BaseBuilder $query, array $values): string
    {
        $this->ensureCanWrite($query);

        return parent::compileInsert($query, $values);
    }

    /**
     * Reject inserts that ignore conflicts without a native uniqueness guarantee.
     */
    public function compileInsertOrIgnore(BaseBuilder $query, array $values): string
    {
        throw new LogicException('ClickHouse does not support INSERT IGNORE. Use insert() with an explicit ingestion policy.');
    }

    /**
     * Reject inserts with returned rows.
     */
    public function compileInsertReturning(BaseBuilder $query, array $values, array $returning): string
    {
        throw new LogicException('ClickHouse does not support INSERT RETURNING. Use insert() with application-assigned keys.');
    }

    /**
     * Reject conflict-ignoring inserts with returned rows.
     */
    public function compileInsertOrIgnoreReturning(BaseBuilder $query, array $values, array $returning, ?array $uniqueBy): string
    {
        throw new LogicException('ClickHouse does not support INSERT IGNORE or RETURNING. Use insert() with application-assigned keys.');
    }

    /**
     * Reject conflict-ignoring inserts from a subquery.
     */
    public function compileInsertOrIgnoreUsing(BaseBuilder $query, array $columns, string $sql): string
    {
        throw new LogicException('ClickHouse does not support INSERT IGNORE. Use insertUsing() with an explicit ingestion policy.');
    }

    /**
     * Compile INSERT SELECT without discarding unsupported target clauses.
     */
    public function compileInsertUsing(BaseBuilder $query, array $columns, string $sql): string
    {
        $this->ensureCanWrite($query);

        return parent::compileInsertUsing($query, $columns, $sql);
    }

    /**
     * Compile the prefix for a JSONEachRow upload.
     *
     * @param list<string> $columns
     */
    public function compileInsertRows(Builder $query, array $columns): string
    {
        return $this->compileInsertFormat($query, $columns, 'JSONEachRow');
    }

    /**
     * Compile an insert prefix for a caller-selected row format.
     *
     * @param list<string> $columns
     */
    public function compileInsertFormat(Builder $query, array $columns, string $format): string
    {
        if (! preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $format)) {
            throw new InvalidArgumentException('The insert format must be a ClickHouse format name.');
        }

        $this->ensureCanWrite($query);

        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        return 'insert into ' . $this->wrapTable($query->from)
            . ($columns === [] ? '' : ' (' . $this->columnize($columns) . ')') . ' format ' . $format;
    }

    /**
     * Return the storage format for model date attributes.
     *
     * Includes microseconds so that precision is preserved when binding to
     * a `DateTime64` column; ClickHouse silently truncates the fractional
     * part when the target column is a second-precision `DateTime`.
     */
    public function getDateFormat(): string
    {
        return 'Y-m-d\TH:i:s.uP';
    }

    /**
     * Compile a lightweight delete without discarding unsupported clauses.
     */
    public function compileDelete(BaseBuilder $query): string
    {
        $this->ensureCanWrite($query);

        return parent::compileDelete($query);
    }

    /**
     * Quote one identifier component.
     */
    protected function wrapValue(string $value): string
    {
        if ($value !== '*') {
            return '`' . str_replace(['\\', '`'], ['\\\\', '``'], $value) . '`';
        }

        return $value;
    }

    /**
     * Compile set members, leaving global clauses to the outer SELECT.
     */
    protected function compileUnions(BaseBuilder $query): string
    {
        $sql = '';

        // @phpstan-ignore foreach.nonIterable (called only for a query with unions)
        foreach ($query->unions as $union) {
            $sql .= $this->compileUnion($union);
        }

        return ltrim($sql);
    }

    /**
     * Compile a set operation with explicit duplicate handling.
     *
     * @param array{
     *     query: BaseBuilder,
     *     all: bool,
     *     type?: string,
     * } $union
     */
    protected function compileUnion(array $union): string
    {
        $type = $union['type'] ?? 'union';

        return ' ' . $type . ($union['all'] ? ' all ' : ' distinct ')
            . $this->wrapUnion($union['query']->getGrammar()->compileSelectQuery($union['query']));
    }

    /**
     * Compile a date or time predicate without changing its binding.
     *
     * @param array{
     *     'type': string,
     *     'column': mixed,
     *     'operator': string,
     *     'value': mixed,
     *     'boolean': string,
     * } $where
     */
    protected function dateBasedWhere(string $type, BaseBuilder $query, array $where): string
    {
        $function = [
            'date' => 'toDate',
            'day' => 'toDayOfMonth',
            'month' => 'toMonth',
            'year' => 'toYear',
            'time' => 'toTime',
        ][$type];

        $value = $this->parameter($where['value']);

        return $function . '(' . $this->wrap($where['column']) . ') ' . $where['operator'] . ' ' . $value;
    }

    /**
     * Compile a lightweight update without discarding unsupported clauses.
     */
    public function compileUpdate(BaseBuilder $query, array $values): string
    {
        $this->ensureCanWrite($query);

        return parent::compileUpdate($query, $values);
    }

    /**
     * Compile unqualified assignment targets while retaining native dotted column names.
     */
    protected function compileUpdateColumns(BaseBuilder $query, array $values): string
    {
        $prefixes = [];

        if (is_string($query->from)) {
            $prefixes[] = $query->from . '.';

            if (($separator = strrpos($query->from, '.')) !== false) {
                $prefixes[] = substr($query->from, $separator + 1) . '.';
            }
        }

        $columns = [];

        foreach ($values as $key => $value) {
            $column = (string) $key;

            // SET accepts one identifier. Strip Eloquent's table qualifier, not
            // arbitrary dot segments: Nested columns retain names such as n.x.
            foreach ($prefixes as $prefix) {
                if (str_starts_with($column, $prefix)) {
                    $column = substr($column, strlen($prefix));
                    break;
                }
            }

            $columns[] = ($this->isJsonSelector($column) ? $this->wrap($column) : $this->wrapValue($column))
                . ' = ' . $this->parameter($value);
        }

        return implode(', ', $columns);
    }

    /**
     * Compile an explicit heavyweight update with optional partition targeting.
     *
     * @param array<array-key, mixed> $values
     */
    public function compileUpdateMutation(Builder $query, array $values): string
    {
        return $this->compileMutation($query, 'update ' . $this->compileUpdateColumns($query, $values));
    }

    /**
     * Compile an explicit heavyweight delete with optional partition targeting.
     */
    public function compileDeleteMutation(Builder $query): string
    {
        return $this->compileMutation($query, 'delete');
    }

    /**
     * Compile the shared table, cluster, partition, and predicate boundaries.
     */
    protected function compileMutation(Builder $query, string $command): string
    {
        $this->ensureCanWrite($query, allowCluster: true, allowPartition: true);
        // @phpstan-ignore argument.type (a query without a table fails on `wrapTable()`'s parameter type)
        $sql = 'alter table ' . $this->wrapTable($query->from);

        if ($query->cluster !== null) {
            $sql .= ' on cluster ' . $this->wrapValue($query->cluster);
        }

        $sql .= ' ' . $command;

        if ($query->partition !== null) {
            $sql .= ' in partition ' . $this->compilePartition($query->partition);
        }

        $where = $this->compileWheres($query);

        return $sql . ' ' . ($where === '' ? 'where 1' : $where);
    }

    /**
     * Bind SET values, then the partition, then the mutation predicates.
     *
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    public function prepareBindingsForMutation(Builder $query, array $values = []): array
    {
        $bindings = $query->getRawBindings();

        if ($query->partition !== null) {
            $bindings['where'] = array_merge($this->prepareBindingsForPartition($query->partition), $bindings['where']);
        }

        return $this->prepareBindingsForUpdate($bindings, $values);
    }

    /**
     * Preserve each SET operand and flatten only subquery binding lists.
     */
    public function prepareBindingsForUpdate(array $bindings, array $values): array
    {
        $prepared = [];

        foreach ($values as $value) {
            if ($value instanceof Closure) {
                array_push($prepared, ...$value());
            } else {
                $prepared[] = $value;
            }
        }

        return array_merge($bindings['from'], $prepared, $bindings['where']);
    }

    /**
     * Preserve composite values in deletion predicates.
     */
    public function prepareBindingsForDelete(array $bindings): array
    {
        return array_merge($bindings['from'], $bindings['where']);
    }

    /**
     * Compile a lightweight update, including an intentional all-rows update.
     */
    protected function compileUpdateWithoutJoins(BaseBuilder $query, string $table, string $columns, string $where): string
    {
        return "update {$table} set {$columns} " . ($where === '' ? 'where 1' : $where);
    }

    /**
     * Reject updates that depend on a joined target.
     */
    protected function compileUpdateWithJoins(BaseBuilder $query, string $table, string $columns, string $where): string
    {
        throw new LogicException('ClickHouse does not support update with join, please use joinGet or dictGet instead.');
    }

    /**
     * Compile a lightweight delete, including an intentional all-rows delete.
     */
    protected function compileDeleteWithoutJoins(BaseBuilder $query, string $table, string $where): string
    {
        return "delete from {$table} " . ($where === '' ? 'where 1' : $where);
    }

    /**
     * Reject deletes that depend on a joined target.
     */
    protected function compileDeleteWithJoins(BaseBuilder $query, string $table, string $where): string
    {
        throw new LogicException('ClickHouse does not support delete with join.');
    }

    /**
     * Compile a "where empty" clause.
     *
     * @param array{
     *     'type': string,
     *     'column': mixed,
     *     'boolean': string,
     * } $where
     */
    protected function whereEmpty(BaseBuilder $query, array $where): string
    {
        return 'empty(' . $this->wrap($where['column']) . ')';
    }

    /**
     * Compile a "where not empty" clause.
     *
     * @param array{
     *     'type': string,
     *     'column': mixed,
     *     'boolean': string,
     * } $where
     */
    protected function whereNotEmpty(BaseBuilder $query, array $where): string
    {
        return 'not empty(' . $this->wrap($where['column']) . ')';
    }

    /**
     * Compile a native Array or Map function predicate.
     *
     * @param array{function: string, column: ExpressionContract|string, value: mixed, not: bool, ...} $where
     */
    protected function whereFunction(BaseBuilder $query, array $where): string
    {
        return ($where['not'] ? 'not ' : '') . $where['function']
            . '(' . $this->wrap($where['column']) . ', ' . $this->parameter($where['value']) . ')';
    }

    /**
     * Compile the "array join" portions of the query.
     *
     * @param array{
     *     'type': string,
     *     'column': mixed,
     *     'as': null|string,
     * }[] $arrayJoins
     */
    protected function compileArrayJoins(Builder $query, array $arrayJoins): string
    {
        if (count($arrayJoins) === 0) {
            return '';
        }

        $types = array_values(array_unique(array_map(
            static fn (array $arrayJoin) => $arrayJoin['type'],
            $arrayJoins
        )));

        if (count($types) > 1) {
            throw new LogicException('Cannot use array join and left array join at the same time.');
        }

        $conjunction = match ($types[0]) {
            'left' => 'left array join ',
            default => 'array join ',
        };

        $columns = array_map(function (array $arrayJoin) {
            $column = $this->wrap($arrayJoin['column']);
            $as = $arrayJoin['as'] !== null
                ? " as {$this->wrapValue($arrayJoin['as'])}"
                : '';

            return $column . $as;
        }, $arrayJoins);

        return $conjunction . implode(', ', $columns);
    }

    /**
     * Compile common table expressions without adding request settings to SQL.
     *
     * @param list<array{name: string, query: string, recursive: bool, materialized: bool}> $expressions
     */
    protected function compileExpressions(Builder $query, array $expressions): string
    {
        if ($expressions === []) {
            return '';
        }

        return (array_any($expressions, static fn (array $expression): bool => $expression['recursive']) ? 'with recursive ' : 'with ')
            . implode(', ', array_map(fn (array $expression): string => $this->wrapValue($this->connection->getTablePrefix() . $expression['name'])
                . ' as ' . ($expression['materialized'] ? 'materialized ' : '') . '(' . $expression['query'] . ')', $expressions));
    }

    /**
     * Compile grouping keys with their optional subtotal modifier.
     */
    protected function compileGroups(BaseBuilder $query, array $groups): string
    {
        return parent::compileGroups($query, $groups)
            . ($query instanceof Builder && $query->groupModifier !== null ? ' with ' . $query->groupModifier : '');
    }

    /**
     * Compile explicit grouping sets, retaining the empty aggregate set.
     *
     * @param list<list<ExpressionContract|string>> $sets
     */
    protected function compileGroupingSets(Builder $query, array $sets): string
    {
        if ($query->groups || $query->groupModifier !== null) {
            throw new LogicException('Use GROUPING SETS or ordinary grouping keys, not both.');
        }

        return 'group by grouping sets (' . implode(', ', array_map(fn (array $set): string => '(' . $this->columnize($set) . ')', $sets)) . ')';
    }

    /**
     * Include aggregate totals in the result envelope.
     */
    protected function compileWithTotals(Builder $query, bool $enabled): string
    {
        return $enabled ? 'with totals' : '';
    }

    /**
     * Add filling modifiers to their native ordering expressions.
     */
    protected function compileOrdersToArray(BaseBuilder $query, array $orders): array
    {
        $compiled = parent::compileOrdersToArray($query, $orders);

        foreach ($orders as $index => $order) {
            if (! array_key_exists('fill', $order)) {
                continue;
            }

            $compiled[$index] .= ' with fill';

            foreach ($order['fill'] as $clause => $value) {
                $compiled[$index] .= ' ' . $clause . ' ' . $this->parameter($value);
            }
        }

        return $compiled;
    }

    /**
     * Compile the statement-wide interpolation after its complete ordering list.
     *
     * @param array<int|string, mixed> $columns
     * @param null|array<array<string, mixed>> $orders
     */
    protected function compileInterpolations(Builder $query, array $columns, ?array $orders = null): string
    {
        if (! array_any($orders ?? $query->orders ?? [], static fn (array $order): bool => isset($order['fill']))) {
            throw new LogicException('INTERPOLATE requires an ORDER BY WITH FILL on the same query or set-operation tail.');
        }

        $compiled = [];

        foreach ($columns as $column => $value) {
            $compiled[] = is_int($column) ? $this->wrap($value) : $this->wrap($column) . ' as ' . $this->parameter($value);
        }

        return 'interpolate' . ($compiled === [] ? '' : ' (' . implode(', ', $compiled) . ')');
    }

    /**
     * Compile the LIMIT n BY clause for the query.
     *
     * @param array{limit: int, columns: list<ExpressionContract|string>, offset: int} $limitBy
     */
    protected function compileLimitBy(Builder $query, array $limitBy): string
    {
        return 'limit ' . ($limitBy['offset'] === 0 ? '' : $limitBy['offset'] . ', ')
            . $limitBy['limit'] . ' by ' . $this->columnize($limitBy['columns']);
    }

    /**
     * Compile the SAMPLE clause for the query.
     *
     * @param array{factor: ExpressionContract|float|int, offset: null|ExpressionContract|float|int} $sample
     */
    protected function compileSample(Builder $query, array $sample): string
    {
        $sql = 'sample ' . $this->getValue($sample['factor']);

        if (! is_null($sample['offset'])) {
            $sql .= ' offset ' . $this->getValue($sample['offset']);
        }

        return $sql;
    }

    /**
     * Compile a GLOBAL IN clause.
     *
     * @param array{'column': mixed, 'values': array<mixed>} $where
     */
    protected function whereGlobalIn(BaseBuilder $query, array $where): string
    {
        if (! empty($where['values'])) {
            return $this->wrap($where['column']) . ' global in (' . $this->parameterize($where['values']) . ')';
        }

        return '0 = 1';
    }

    /**
     * Compile a GLOBAL NOT IN clause.
     *
     * @param array{'column': mixed, 'values': array<mixed>} $where
     */
    protected function whereGlobalNotIn(BaseBuilder $query, array $where): string
    {
        if (! empty($where['values'])) {
            return $this->wrap($where['column']) . ' global not in (' . $this->parameterize($where['values']) . ')';
        }

        return '1 = 1';
    }

    /**
     * Compile the PREWHERE clauses for the query.
     *
     * @param array<int, array<string, mixed>> $prewheres
     */
    protected function compilePrewheres(Builder $query, array $prewheres): string
    {
        return $this->compilePredicates($query, $prewheres, 'prewhere');
    }

    /**
     * Compile predicates evaluated after window functions.
     *
     * @param array<int, array<string, mixed>> $qualifies
     */
    protected function compileQualifies(Builder $query, array $qualifies): string
    {
        return $this->compilePredicates($query, $qualifies, 'qualify');
    }

    /**
     * Compile an alternate clause through the native predicate compilers.
     *
     * @param array<int, array<string, mixed>> $predicates
     */
    protected function compilePredicates(Builder $query, array $predicates, string $clause): string
    {
        if ($predicates === []) {
            return '';
        }

        $sql = [];

        foreach ($predicates as $where) {
            $sql[] = $this->normalizeBoolean($where['boolean']) . ' ' . $this->{'where' . $where['type']}($query, $where);
        }

        return $clause . ' ' . $this->removeLeadingBoolean(implode(' ', $sql));
    }

    /**
     * Render matched bindings while retaining incomplete diagnostic placeholders.
     */
    public function substituteBindingsIntoRawSql(string $sql, array $bindings): string
    {
        return $this->substituteResolvedBindingsIntoRawSql($sql, $this->compiler->resolve($sql, $bindings, strict: false));
    }

    /**
     * Render an execution snapshot without converting caller-owned values again.
     *
     * @param list<ResolvedBinding> $bindings
     */
    public function substituteResolvedBindingsIntoRawSql(string $sql, array $bindings): string
    {
        $rendered = '';
        $offset = 0;

        foreach ($bindings as $binding) {
            $parameter = $binding['parameter'];
            $rendered .= substr($sql, $offset, $binding['offset'] - $offset)
                . $this->renderParameter($parameter->type, $parameter->value, $parameter->type->getSerializationType());
            $offset = $binding['offset'] + $binding['length'];
        }

        return $rendered . substr($sql, $offset);
    }

    /**
     * Render a normalized value using its declared type and resolved wire shape.
     */
    protected function renderParameter(Type $type, mixed $value, Type $shape): string
    {
        if ($shape->name === 'Identifier') {
            return $this->wrapValue($value);
        }

        if ($value === null) {
            $sql = 'NULL';
        } elseif (in_array($shape->name, ['Nullable', 'LowCardinality', 'SimpleAggregateFunction'], true)) {
            /** @var Type $child */
            $child = $shape->arguments[$shape->name === 'SimpleAggregateFunction' ? 1 : 0];
            $sql = $this->renderParameter($child, $value, $child);
        } elseif ($value instanceof Parameter) {
            $inner = $type->name === 'Geometry' ? $this->getGeometryCastType($value->type) : $value->type;
            $sql = $this->renderParameter($inner, $value->value, $inner->getSerializationType());
        } elseif ($shape->name === 'Map') {
            /** @var CompositeType $shape */
            $entries = [];

            foreach ($value->pairs() as [$key, $entry]) {
                $entries[] = $this->renderParameter($shape->arguments[0], $key, $shape->arguments[0]);
                $entries[] = $this->renderParameter($shape->arguments[1], $entry, $shape->arguments[1]);
            }

            $sql = 'map(' . implode(', ', $entries) . ')';
        } elseif ($shape->name === 'Array' || $shape->name === 'Tuple') {
            $entries = [];

            foreach ($value as $index => $entry) {
                /** @var Type $child */
                $child = $shape->arguments[$shape->name === 'Array' ? 0 : $index];
                $entries[] = $this->renderParameter($child, $entry, $child);
            }

            $sql = $shape->name === 'Array' ? '[' . implode(', ', $entries) . ']' : 'tuple(' . implode(', ', $entries) . ')';
        } else {
            $text = match (true) {
                is_bool($value) => $value ? '1' : '0',
                is_float($value) => RequestCompiler::formatFloat($value),
                default => (string) $value,
            };
            $sql = $this->escape($text, true);

            if ($shape->name === 'DateTime64' && preg_match('/\A-?\d+(?:\.(\d+))?\z/D', $text, $matches)) {
                // Decimal input preserves epoch fractions; a SQL float can lose microseconds.
                $scale = min(strlen($matches[1] ?? ''), 9);
                $sql = 'CAST(' . $sql . ", 'Decimal128({$scale})')";
            } elseif ($shape->name === 'DateTime' && preg_match('/\A-?\d+\z/D', $text)) {
                $sql = $text;
            }
        }

        return in_array($type->name, ['Nothing', 'String'], true)
            ? $sql
            : 'CAST(' . $sql . ', ' . $this->escape((string) $type) . ')';
    }

    /**
     * Select a named Geometry alternative for a structural point-list value.
     */
    protected function getGeometryCastType(Type $type): Type
    {
        if (! in_array($type->name, ['Array', 'Tuple'], true)) {
            return $type;
        }

        $shape = $type->getSerializationType();
        $depth = 0;

        while ($shape->name === 'Array') {
            ++$depth;
            /** @var Type $shape */
            $shape = $shape->arguments[0];
        }

        // Geometry accepts named alternatives, not their equivalent Tuple/Array types.
        return match ($depth) {
            0 => Type::point(),
            1 => Type::lineString(),
            2 => Type::multiLineString(),
            3 => Type::multiPolygon(),
            default => $type,
        };
    }

    /**
     * Reject clauses whose meaning cannot be retained on an ordinary write.
     */
    protected function ensureCanWrite(BaseBuilder $query, bool $allowCluster = false, bool $allowPartition = false): void
    {
        if ($query->joins || $query->orders || $query->limit !== null || $query->offset !== null
            || $query->groups || $query->havings || $query->unions || $query->groupLimit !== null) {
            throw new LogicException('ClickHouse writes do not support joins, grouping, ordering, limits, or set operations. Use a subquery in the predicate.');
        }

        if ($query instanceof Builder && ((! $allowCluster && $query->cluster !== null) || (! $allowPartition && $query->partition !== null)
            || $query->final || $query->sample !== null || $query->arrayJoins || $query->prewheres
            || $query->qualifies || $query->expressions || $query->groupingSets !== null || $query->limitBy !== null || $query->withTotals
            || $query->interpolations !== null || $query->unionInterpolations !== null)) {
            throw new LogicException('ClickHouse ordinary writes do not support these read, cluster, or partition clauses. Use an explicit heavyweight mutation for cluster or partition targeting.');
        }
    }
}
