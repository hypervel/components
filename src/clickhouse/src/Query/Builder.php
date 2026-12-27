<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Mutations\MutationResult;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Query\Concerns\PreservesBindings;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as BaseBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar as BaseGrammar;
use Hypervel\Database\Query\Processors\Processor as BaseProcessor;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;
use SortDirection;
use stdClass;
use Stringable;
use UnitEnum;

use function array_filter;
use function array_first;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_map;
use function compact;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function is_finite;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function ksort;
use function strtolower;

/**
 * @template TKey of array-key = int
 * @template TValue = stdClass
 *
 * @extends BaseBuilder<TKey, TValue, 'arrayJoin'|'expressions'|'interpolate'|'prewhere'|'qualify'|'unionInterpolate'>
 */
class Builder extends BaseBuilder implements Transient
{
    use PreservesBindings;

    /** @var Connection */
    public ConnectionInterface $connection;

    /** @var Grammar */
    public BaseGrammar $grammar;

    /**
     * The current query value bindings in SQL clause order.
     */
    public array $bindings = [
        'expressions' => [],
        'select' => [],
        'from' => [],
        'join' => [],
        'arrayJoin' => [],
        'prewhere' => [],
        'where' => [],
        'groupBy' => [],
        'having' => [],
        'qualify' => [],
        'order' => [],
        'interpolate' => [],
        'union' => [],
        'unionOrder' => [],
        'unionInterpolate' => [],
    ];

    /**
     * The array joins for the query.
     *
     * @var list<array{
     *     type: string,
     *     column: mixed,
     *     as: null|string,
     * }>
     */
    public array $arrayJoins = [];

    /**
     * The common table expressions for the query.
     *
     * @var list<array{name: string, query: string, recursive: bool, materialized: bool}>
     */
    public array $expressions = [];

    /**
     * The request options for this statement.
     */
    protected QueryOptions $options;

    /**
     * Whether decoded selects should request ISO-8601 UTC datetimes by default.
     */
    protected bool $isoDateTimes = false;

    /**
     * The pre-where clauses for the query (PREWHERE).
     *
     * @var list<array<string, mixed>>
     */
    public array $prewheres = [];

    /**
     * The predicates applied after window functions.
     *
     * @var list<array<string, mixed>>
     */
    public array $qualifies = [];

    /**
     * The cluster name for ON CLUSTER queries.
     */
    public ?string $cluster = null;

    /**
     * The partition selected for a heavyweight mutation.
     */
    public mixed $partition = null;

    /**
     * Whether to merge rows according to the table engine when reading.
     */
    public bool $final = false;

    /**
     * Whether to return aggregate totals.
     */
    public bool $withTotals = false;

    /**
     * The aggregate grouping modifier.
     */
    public ?string $groupModifier = null;

    /**
     * The explicit grouping sets.
     *
     * @var null|list<list<ExpressionContract|string>>
     */
    public ?array $groupingSets = null;

    /**
     * The sample factor for SAMPLE queries.
     *
     * @var null|array{factor: ExpressionContract|float|int, offset: null|ExpressionContract|float|int}
     */
    public ?array $sample = null;

    /**
     * The limit-by clause for LIMIT n BY queries.
     *
     * @var null|array{limit: int, columns: list<ExpressionContract|string>, offset: int}
     */
    public ?array $limitBy = null;

    /**
     * The columns to interpolate after ordinary ordering with fill.
     *
     * @var null|array<int|string, mixed>
     */
    public ?array $interpolations = null;

    /**
     * The columns to interpolate after global set-operation ordering with fill.
     *
     * @var null|array<int|string, mixed>
     */
    public ?array $unionInterpolations = null;

    /**
     * Create a query with statement-local request options.
     */
    public function __construct(ConnectionInterface $connection, ?BaseGrammar $grammar = null, ?BaseProcessor $processor = null)
    {
        parent::__construct($connection, $grammar, $processor);
        $this->options = QueryOptions::make();
    }

    /**
     * Get the connection used to execute this query.
     */
    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /**
     * Merge rows according to the table engine when reading.
     */
    public function final(bool $enabled = true): static
    {
        $this->final = $enabled;

        return $this;
    }

    /**
     * Create a join that preserves composite parameter values.
     */
    protected function newJoinClause(BaseBuilder $parentQuery, string $type, ExpressionContract|string $table): JoinClause
    {
        return new JoinClause($parentQuery, $type, $table);
    }

    /**
     * Run the select with its statement-local request options.
     *
     * @return array<int, stdClass>
     */
    protected function runSelect(): array
    {
        return $this->runSelectResult()->rows()->all();
    }

    /**
     * Run the select while retaining its analytical metadata.
     */
    protected function runSelectResult(): Result
    {
        $this->applyBeforeQueryCallbacks();
        $query = $this->prepareForSelect();
        $sql = $query->toSql();

        if (($query->fetchUsingOverride ?? $query->fetchUsing) !== []) {
            throw new LogicException('ClickHouse returns object rows and does not support PDO fetch modes. Use result() or streamFormat() for other representations.');
        }

        $connection = $query->getConnection();

        return $connection->selectResult($sql, $query->getBindings(), ! $query->useWritePdo, $query->selectQueryOptions());
    }

    /**
     * Get the processed rows together with their analytical metadata.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @return Result<TKey, TValue>
     */
    public function result(ExpressionContract|array|string $columns = ['*']): Result
    {
        $original = $this->columns;
        $this->columns ??= is_array($columns) ? $columns : [$columns];

        try {
            $this->applyBeforeQueryCallbacks();
            $query = $this->prepareForSelect();

            $result = $query->runSelectResult();
            $rows = new Collection($query->processor->processSelect($query, $result->rows()->all()));
            // Release the original rows before callbacks can build another collection.
            $result = $result->withRows($rows);
        } finally {
            $this->columns = $original;
        }

        $processed = $this->applyAfterQueryCallbacks(
            isset($this->groupLimit) ? $this->withoutGroupLimitKeys($rows) : $rows,
        );

        // @phpstan-ignore return.type (The builder describes the processed rows, while selectResult only knows the driver's stdClass rows.)
        return $processed === $rows ? $result : $result->withRows($processed);
    }

    /**
     * Capture this query for a single-use stream with analytical metadata.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @return ResultStream<TKey, TValue>
     */
    public function stream(ExpressionContract|array|string $columns = ['*']): ResultStream
    {
        /** @var ResultStream<TKey, TValue> $stream */
        $stream = $this->onceWithColumns(is_array($columns) ? $columns : [$columns], function (): ResultStream {
            $this->applyBeforeQueryCallbacks();
            $query = $this->prepareForSelect();
            $sql = $query->toSql();

            if ($query->fetchUsing !== []) {
                throw new LogicException('ClickHouse returns object rows and does not support PDO fetch modes. Use result() or streamFormat() for other representations.');
            }

            $connection = $query->getConnection();

            return $connection->selectStream($sql, $query->getBindings(), ! $query->useWritePdo, $query->selectQueryOptions());
        });

        if ($this->afterQueryCallbacks === []) {
            return $stream;
        }

        // Callback execution must see the same query snapshot as the captured SQL.
        $query = clone $this;

        return $stream->afterQueryRows($query->applyAfterQueryCallbacks(...));
    }

    /**
     * Capture this query for a single-use export in a native format.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function streamFormat(string $format, ExpressionContract|array|string $columns = ['*']): RawStream
    {
        $original = $this->columns;
        $this->columns ??= is_array($columns) ? $columns : [$columns];

        try {
            $this->applyBeforeQueryCallbacks();
            $query = $this->prepareForSelect();
            $sql = $query->toSql();
            $connection = $query->getConnection();

            return $connection->streamFormat($sql, $format, $query->getBindings(), ! $query->useWritePdo, $query->getQueryOptions());
        } finally {
            $this->columns = $original;
        }
    }

    /**
     * Get a lazy collection with request options captured when iteration starts.
     *
     * @return LazyCollection<TKey, TValue>
     */
    public function cursor(): LazyCollection
    {
        if (is_null($this->columns)) {
            $this->columns = ['*'];
        }

        return new LazyCollection(function () {
            $this->applyBeforeQueryCallbacks();
            $query = $this->prepareForSelect();
            $sql = $query->toSql();

            // A deferred cursor uses the public mode, never a temporary aggregate override.
            if ($query->fetchUsing !== []) {
                throw new LogicException('ClickHouse returns object rows and does not support PDO fetch modes. Use result() or streamFormat() for other representations.');
            }

            $connection = $query->getConnection();

            foreach ($connection->selectStream($sql, $query->getBindings(), ! $query->useWritePdo, $query->selectQueryOptions()) as $key => $item) {
                $items = $this->applyAfterQueryCallbacks(new Collection([$item]));

                if ($items->isNotEmpty()) {
                    yield $key => $items->first();
                }
            }
        });
    }

    /**
     * Preserve the paging predicate's column resolution in its order.
     */
    protected function resolveKeysetOrderColumn(string $column): string
    {
        // ClickHouse resolves names identically in WHERE and ORDER BY: aliases first
        // by default, or columns first with prefer_column_name_to_alias enabled.
        return $column;
    }

    /**
     * Validate outer union filling before cursor ordering is prepared.
     */
    public function prepareCursorOrdering(): void
    {
        $this->ensureUnionFillIsNotPaged($this->unionOrders ?? []);

        parent::prepareCursorOrdering();
    }

    /**
     * Restore interpolation with the paging order that owns its filled rows.
     */
    public function restoreKeysetOrdersFrom(BaseBuilder $source): bool
    {
        if (! parent::restoreKeysetOrdersFrom($source)) {
            return false;
        }

        /** @var self $source */
        $this->interpolations = $source->interpolations;
        $this->unionInterpolations = $source->unionInterpolations;
        $this->bindings['interpolate'] = $source->bindings['interpolate'];
        $this->bindings['unionInterpolate'] = $source->bindings['unionInterpolate'];

        return true;
    }

    /**
     * Reject union filling before an ID page removes its order and bindings.
     */
    protected function removeOrdersFor(array $orders, array &$bindings, string $column): array
    {
        $this->ensureUnionFillIsNotPaged($orders);

        return parent::removeOrdersFor($orders, $bindings, $column);
    }

    /**
     * Validate filling added by scopes or callbacks before union conditions are mapped.
     */
    protected function mapUnionKeysetColumns(BaseBuilder $member, array $parameters): array
    {
        $this->ensureUnionFillIsNotPaged($this->unionOrders ?? []);

        return parent::mapUnionKeysetColumns($member, $parameters);
    }

    /**
     * Require an explicit result boundary for a union's generated rows.
     *
     * @param list<array<string, mixed>> $orders
     */
    protected function ensureUnionFillIsNotPaged(array $orders): void
    {
        // Member predicates cannot page rows generated by the union's outer fill.
        if ($this->unions && $this->hasFill($orders)) {
            throw new InvalidArgumentException("Cannot paginate rows generated by a union's outer fill. Wrap the union with fromSub() and paginate its output.");
        }
    }

    /**
     * Determine whether analytical clauses select their rows before paging can filter them.
     */
    protected function requiresKeysetIsolation(bool $limitSelectsRows): bool
    {
        if (parent::requiresKeysetIsolation($limitSelectsRows) || $this->limitBy !== null || $this->qualifies !== []
            || $this->hasFill($this->orders ?? [])) {
            return true;
        }

        foreach ($this->removedKeysetOrders as $removed) {
            if (isset($removed['order']['fill'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether an order uses WITH FILL to generate rows.
     *
     * @param list<array<string, mixed>> $orders
     */
    private function hasFill(array $orders): bool
    {
        foreach ($orders as $order) {
            if (isset($order['fill'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep analytical membership inside the query and paging outside it.
     */
    protected function isolateKeysetSelect(bool $limitSelectsRows): void
    {
        $aggregate = $this->aggregate;
        $inner = $this->cloneWithout(['aggregate', 'unions', 'unionOrders', 'unionLimit', 'unionOffset', 'unionInterpolations', 'timeout']);
        $inner->bindings['union'] = $inner->bindings['unionOrder'] = $inner->bindings['unionInterpolate'] = [];
        $inner->options = QueryOptions::make();
        $inner->columns ??= ['*'];
        $limit = $this->limit;
        $offset = $this->offset;

        // Analytical clauses and fill determine the result before paging. Reversing
        // a page must preserve that result, and request options belong outside it.
        if (! $limitSelectsRows) {
            $inner->limit = $inner->offset = null;
            $inner->restoreKeysetOrdering();
        }

        $this->resetProperties([
            'aggregate', 'columns', 'distinct', 'from', 'indexHint', 'joins', 'wheres', 'groups', 'havings',
            'orders', 'limit', 'groupLimit', 'offset', 'lock', 'expressions', 'sample', 'arrayJoins',
            'prewheres', 'groupingSets', 'withTotals', 'qualifies', 'interpolations', 'limitBy', 'final', 'groupModifier',
        ]);
        foreach ([
            'expressions', 'select', 'from', 'join', 'arrayJoin', 'prewhere', 'where', 'groupBy', 'having',
            'qualify', 'order', 'interpolate',
        ] as $binding) {
            $this->bindings[$binding] = [];
        }
        $this->columns = ['*'];
        $this->aggregate = $aggregate;
        $this->fromSub($inner, 'cursor_table');

        if (! $limitSelectsRows) {
            $this->limit = $limit;
            $this->offset = $offset;
        }
    }

    /**
     * Count the full result while retaining cardinality-changing analytical clauses.
     *
     * @param array<ExpressionContract|string> $columns
     * @return array<array-key, array<string, mixed>|object{aggregate: mixed}|stdClass>
     */
    protected function runPaginationCountQuery(array $columns = ['*']): array
    {
        if ($this->groups || $this->havings || $this->groupingSets !== null || $this->qualifies
            || $this->limitBy !== null || $this->unions || $this->hasFill($this->orders ?? [])) {
            $clone = $this->cloneForPaginationCount();
            $countQuery = $this->newQuery();

            // The clone becomes an inner derived table; request options belong to the outer count.
            $countQuery->options = $clone->options->queryId(null)->onProgress(null);
            $countQuery->timeout = $clone->timeout;
            $countQuery->useWritePdo = $clone->useWritePdo;
            $clone->options = QueryOptions::make();
            $clone->timeout = null;

            if (is_null($clone->columns) && ! empty($this->joins)) {
                $clone->select($clone->getDefaultSelectColumn());
            }

            $sql = $clone->toSql();

            // Inner bindings belong to the derived table, not outer clauses that aggregation may clear.
            return $countQuery
                ->fromRaw('(' . $sql . ') as ' . $this->grammar->wrap('aggregate_table'), $clone->getBindings())
                ->setAggregate('count', $this->withoutSelectAliases($columns))
                ->get()->all();
        }

        $clone = $this->cloneWithout(['columns', 'orders', 'limit', 'offset']);
        $clone->bindings['select'] = $clone->bindings['order'] = [];

        return $clone
            ->queryId(null)->onProgress(null)
            ->setAggregate('count', $this->withoutSelectAliases($columns))
            ->get()->all();
    }

    /**
     * Remove page limits without discarding rows generated by ordering with fill.
     */
    protected function cloneForPaginationCount(): static
    {
        $clone = $this->cloneWithout($this->unions ? ['unionLimit', 'unionOffset'] : ['limit', 'offset']);
        $orders = $this->unions ? 'unionOrders' : 'orders';

        // Filling depends on preceding sort keys, so retain the complete ordering when it generates rows.
        if (! $this->hasFill($clone->{$orders} ?? [])) {
            $clone->{$orders} = null;
            $clone->bindings[$this->unions ? 'unionOrder' : 'order'] = [];
            $clone->{$this->unions ? 'unionInterpolations' : 'interpolations'} = null;
            $clone->bindings[$this->unions ? 'unionInterpolate' : 'interpolate'] = [];
        }

        return $clone;
    }

    /**
     * Determine whether the query matches any rows.
     */
    public function exists(): bool
    {
        $this->applyBeforeQueryCallbacks();
        $query = $this->prepareForSelect();
        $connection = $query->getConnection();

        $result = $connection->selectResult(
            $query->grammar->compileExists($query),
            $query->getBindings(),
            ! $query->useWritePdo,
            $query->getQueryOptions(),
        );

        return (bool) ($result->rows()->first()->exists ?? false);
    }

    /**
     * Explain this query using a native mode and optional display settings.
     *
     * @param array<string, bool|int> $options
     * @return Collection<int, stdClass>
     */
    public function explain(string $mode = 'PLAN', array $options = []): Collection
    {
        $this->applyBeforeQueryCallbacks();
        $query = $this->prepareForSelect();
        $connection = $query->getConnection();

        return $connection->selectResult(
            $query->grammar->compileExplain($query, $mode, $options),
            $query->getBindings(),
            ! $query->useWritePdo,
            $query->getQueryOptions()->settings(['explain_syntax_single_record' => 1]),
        )->rows();
    }

    /**
     * Empty the table while preserving request options and cluster targeting.
     */
    public function truncate(): void
    {
        $this->applyBeforeQueryCallbacks();
        $connection = $this->getConnection();

        foreach ($this->grammar->compileTruncate($this) as $sql => $bindings) {
            $connection->statementResult($sql, $bindings, $this->getQueryOptions()->settings(Connection::DDL_COMPLETION_SETTINGS + ['alter_sync' => 2]));
        }
    }

    /**
     * Add a union to the query.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*> $query
     */
    public function union(Closure|BaseBuilder|EloquentBuilder $query, bool $all = false): static
    {
        return $this->addSetOperation($query, 'union', $all);
    }

    /**
     * Intersect the query with another result set.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*> $query
     */
    public function intersect(Closure|BaseBuilder|EloquentBuilder $query, bool $all = false): static
    {
        return $this->addSetOperation($query, 'intersect', $all);
    }

    /**
     * Intersect result sets while retaining duplicate rows.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*> $query
     */
    public function intersectAll(Closure|BaseBuilder|EloquentBuilder $query): static
    {
        return $this->intersect($query, true);
    }

    /**
     * Exclude another result set from this query.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*> $query
     */
    public function except(Closure|BaseBuilder|EloquentBuilder $query, bool $all = false): static
    {
        return $this->addSetOperation($query, 'except', $all);
    }

    /**
     * Exclude result sets while retaining duplicate rows.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*> $query
     */
    public function exceptAll(Closure|BaseBuilder|EloquentBuilder $query): static
    {
        return $this->except($query, true);
    }

    /**
     * Attach a set operation through the framework's subquery validation.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*> $query
     * @return $this
     */
    protected function addSetOperation(Closure|BaseBuilder|EloquentBuilder $query, string $type, bool $all): static
    {
        parent::union($query, $all);
        // @phpstan-ignore assign.propertyType (this sets the type of the union just appended), argument.type (the union was just appended)
        $this->unions[array_key_last($this->unions)]['type'] = $type;

        return $this;
    }

    /**
     * Add a common table expression.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function withExpression(
        string $name,
        Closure|BaseBuilder|EloquentBuilder|Relation|string $query,
        bool $recursive = false,
        bool $materialized = false,
    ): static {
        [$query, $bindings] = $this->createSub($query);
        $this->expressions[] = compact('name', 'query', 'recursive', 'materialized');
        $this->addBinding($bindings, 'expressions');

        if ($materialized) {
            $this->settings(['enable_materialized_cte' => 1]);
        }

        return $this;
    }

    /**
     * Add a recursive common table expression.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function withRecursiveExpression(string $name, Closure|BaseBuilder|EloquentBuilder|Relation|string $query): static
    {
        return $this->withExpression($name, $query, recursive: true);
    }

    /**
     * Materialize a common table expression once for this statement.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function withMaterializedExpression(string $name, Closure|BaseBuilder|EloquentBuilder|Relation|string $query): static
    {
        return $this->withExpression($name, $query, materialized: true);
    }

    /**
     * An array in the first position identifies a batch. Wrap a single row that starts with an array.
     */
    public function insert(array $values): bool
    {
        if ($values === []) {
            return true;
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        } else {
            foreach ($values as $key => $row) {
                ksort($row, SORT_STRING);
                $values[$key] = $row;
            }
        }

        $this->applyBeforeQueryCallbacks();

        $connection = $this->getConnection();

        foreach ($values as $row) {
            foreach ($row as $value) {
                if ($value instanceof ExpressionContract) {
                    $expectedColumns = array_keys(array_first($values));
                    $bindings = [];

                    foreach ($values as $record) {
                        if (array_keys($record) !== $expectedColumns) {
                            throw new InvalidArgumentException('Every insert row must contain exactly the same column keys.');
                        }

                        foreach ($record as $binding) {
                            $bindings[] = $binding;
                        }
                    }

                    $connection->insertResult(
                        $this->grammar->compileInsert($this, $values),
                        $this->cleanBindings($bindings),
                        $this->getQueryOptions(),
                    );

                    return true;
                }
            }
        }

        $columns = array_map(strval(...), array_keys(array_first($values)));

        return $connection->insertBatch(
            $this->grammar->compileInsertRows($this, $columns),
            $columns,
            $values,
            $this->getQueryOptions(),
        );
    }

    /**
     * Reject server-generated IDs, which ClickHouse does not provide.
     */
    #[Unsupported('Assign the key before inserting and call insert().')]
    public function insertGetId(array $values, ?string $sequence = null): int|string
    {
        throw new LogicException('ClickHouse does not generate insert IDs. Assign the key before inserting.');
    }

    /**
     * Stream rows and retain their completed insertion metadata.
     *
     * @param Closure(): iterable<array-key, array<array-key, mixed>>|iterable<array-key, array<array-key, mixed>> $rows
     * @param list<string> $columns
     */
    public function insertRows(iterable|Closure $rows, array $columns = [], ?InsertOptions $options = null): InsertResult
    {
        $this->applyBeforeQueryCallbacks();
        $connection = $this->getConnection();

        return $connection->insertRows($this->grammar->compileInsertRows($this, $columns), $rows, $columns, $options, $this->getQueryOptions());
    }

    /**
     * Stream rows and acknowledge acceptance without waiting for insertion.
     *
     * @param Closure(): iterable<array-key, array<array-key, mixed>>|iterable<array-key, array<array-key, mixed>> $rows
     * @param list<string> $columns
     */
    public function insertRowsWithoutWaiting(iterable|Closure $rows, array $columns = [], ?InsertOptions $options = null): string
    {
        $this->applyBeforeQueryCallbacks();
        $connection = $this->getConnection();

        return $connection->insertRowsWithoutWaiting($this->grammar->compileInsertRows($this, $columns), $rows, $columns, $options, $this->getQueryOptions());
    }

    /**
     * Upload caller-owned bytes in an explicit native input format.
     *
     * @param Closure(): iterable<array-key, string>|iterable<array-key, string>|resource $source
     * @param list<string> $columns
     */
    public function insertFormat(mixed $source, string $format, array $columns = [], ?InsertOptions $options = null): InsertResult
    {
        $this->applyBeforeQueryCallbacks();
        $connection = $this->getConnection();

        return $connection->insertFormat($this->grammar->compileInsertFormat($this, $columns, $format), $source, $format, $options, $this->getQueryOptions());
    }

    /**
     * Insert a subquery synchronously and return the server's written-row count.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function insertUsing(array $columns, Closure|BaseBuilder|EloquentBuilder|Relation|string $query): int
    {
        $this->applyBeforeQueryCallbacks();

        [$sql, $bindings] = $this->createSub($query);
        $connection = $this->getConnection();

        return $connection->insertResult(
            $this->grammar->compileInsertUsing($this, $columns, $sql),
            $this->cleanBindings($bindings),
            $this->getQueryOptions(),
            InsertOptions::make()->synchronous(),
        )->summary()->writtenRows;
    }

    /**
     * Update matching rows with synchronous execution on the issuing replica.
     *
     * @return int<0, max>
     */
    public function update(array $values): int
    {
        $this->applyBeforeQueryCallbacks();
        [$columns, $bindings] = $this->prepareUpdateValues($values);

        $sql = $this->grammar->compileUpdate($this, $columns);
        $connection = $this->getConnection();

        $connection->statementResult(
            $sql,
            $this->cleanBindings($this->grammar->prepareBindingsForUpdate($this->bindings, $bindings)),
            $this->getQueryOptions()->settings(Connection::DDL_COMPLETION_SETTINGS + ['update_sequential_consistency' => 1]),
        );

        // ClickHouse confirms completion but does not report an updated-row count.
        return 0;
    }

    /**
     * Rewrite matching data parts with explicit replica synchronization.
     *
     * @param array<array-key, mixed> $values
     */
    public function updateMutation(array $values, MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        $this->applyBeforeQueryCallbacks();
        [$columns, $bindings] = $this->prepareUpdateValues($values);

        return $this->runMutation(
            $this->grammar->compileUpdateMutation($this, $columns),
            $this->grammar->prepareBindingsForMutation($this, $bindings),
            $sync,
        );
    }

    /**
     * Normalize update operands while retaining subquery binding lists.
     *
     * @param array<array-key, mixed> $values
     * @return array{array<array-key, mixed>, array<array-key, mixed>} The values to compile, then their bindings
     */
    protected function prepareUpdateValues(array $values): array
    {
        $columns = [];
        $bindings = [];

        foreach ($values as $key => $value) {
            if (! is_object($value)) {
                $columns[$key] = $bindings[$key] = $value;
            } elseif ($value instanceof BaseBuilder || $value instanceof EloquentBuilder || $value instanceof Relation) {
                [$query, $subBindings] = $this->parseSub($value);

                $columns[$key] = new Expression("({$query})");
                $bindings[$key] = fn (): array => $subBindings;
            } else {
                $columns[$key] = $value;
                $bindings[$key] = match (true) {
                    $value instanceof Collection => $value->all(),
                    $value instanceof UnitEnum => enum_value($value),
                    default => $value,
                };
            }
        }

        return [$columns, $bindings];
    }

    /**
     * Reject conditional persistence that cannot enforce a unique match.
     */
    #[Unsupported('Use explicit insert() or update() operations instead.')]
    public function updateOrInsert(array $attributes, array|callable $values = []): bool
    {
        throw new LogicException('ClickHouse cannot enforce a unique match or limit an update to one row. Use explicit insert or update operations.');
    }

    /**
     * Reject upserts because ClickHouse does not enforce unique constraints.
     */
    #[Unsupported('Use explicit inserts with a suitable table engine instead.')]
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        throw new LogicException('ClickHouse does not enforce unique constraints. Use an explicit insert and a suitable table engine instead of upsert.');
    }

    /**
     * Delete matching rows and wait for deletion-mask mutations on all replicas.
     */
    public function delete(mixed $id = null): int
    {
        // If an ID is passed to the method, we will set the where clause to check the
        // ID to let developers to simply and quickly remove a single row from this
        // database without manually specifying the "where" clauses on the query.
        if (! is_null($id)) {
            $this->where($this->grammar->qualifyRowIdentifier($this, 'id'), '=', $id);
        }

        $this->applyBeforeQueryCallbacks();

        $connection = $this->getConnection();

        $connection->statementResult(
            $this->grammar->compileDelete($this),
            $this->cleanBindings($this->grammar->prepareBindingsForDelete($this->bindings)),
            $this->getQueryOptions()->settings(Connection::DDL_COMPLETION_SETTINGS + [
                // Patch-style deletion bypasses lightweight_deletes_sync and only completes locally.
                'lightweight_delete_mode' => 'alter_update',
                'lightweight_deletes_sync' => 2,
            ]),
        );

        // ClickHouse confirms completion but does not report a deleted-row count.
        return 0;
    }

    /**
     * Rewrite matching data parts to remove rows with explicit synchronization.
     */
    public function deleteMutation(MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        $this->applyBeforeQueryCallbacks();

        return $this->runMutation($this->grammar->compileDeleteMutation($this), $this->grammar->prepareBindingsForMutation($this), $sync);
    }

    /**
     * Execute a non-retryable mutation through the normal statement lifecycle.
     *
     * @param array<array-key, mixed> $bindings
     */
    protected function runMutation(string $sql, array $bindings, MutationSync $sync): MutationResult
    {
        $connection = $this->getConnection();
        $result = $connection->statementResult(
            $sql,
            $this->cleanBindings($bindings),
            $this->getQueryOptions()->settings(Connection::DDL_COMPLETION_SETTINGS + ['mutations_sync' => $sync->value]),
        );

        return new MutationResult($result->queryId(), $sync, $sql, ! $connection->pretending());
    }

    /**
     * Reject row locks, which ClickHouse does not provide.
     */
    #[Unsupported]
    public function lock(string|bool $value = true): static
    {
        throw new LogicException('ClickHouse does not support row locks.');
    }

    /**
     * Reject relational index hints.
     */
    #[Unsupported]
    public function useIndex(string $index): static
    {
        throw new LogicException('ClickHouse does not support relational index hints.');
    }

    /**
     * Reject forced relational indexes.
     */
    #[Unsupported]
    public function forceIndex(string $index): static
    {
        throw new LogicException('ClickHouse does not support relational index hints.');
    }

    /**
     * Reject ignored relational indexes.
     */
    #[Unsupported]
    public function ignoreIndex(string $index): static
    {
        throw new LogicException('ClickHouse does not support relational index hints.');
    }

    /**
     * Add a PREWHERE clause to the query.
     *
     * @param mixed $column Closure, string, array or expression
     */
    public function prewhere(mixed $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->where($column, $operator, $value, $boolean));
    }

    /**
     * Add an OR PREWHERE clause to the query.
     *
     * @param mixed $column Closure, string, array or expression
     */
    public function orPrewhere(mixed $column, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->prewhere($column, $operator, $value, 'or');
    }

    /**
     * Add a raw PREWHERE clause to the query.
     *
     * @param array<mixed> $bindings
     */
    public function prewhereRaw(ExpressionContract|string $sql, array $bindings = [], string $boolean = 'and'): static
    {
        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereRaw($sql, $bindings, $boolean));
    }

    /**
     * Add a raw OR PREWHERE clause to the query.
     *
     * @param array<mixed> $bindings
     */
    public function orPrewhereRaw(ExpressionContract|string $sql, array $bindings = []): static
    {
        return $this->prewhereRaw($sql, $bindings, 'or');
    }

    /**
     * Add a PREWHERE IN clause to the query.
     *
     * @param mixed $values Closure, query builder, Eloquent builder or array
     */
    public function prewhereIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereIn($column, $values, $boolean, $not));
    }

    /**
     * Add a PREWHERE NOT IN clause to the query.
     *
     * @param mixed $values Closure, query builder, Eloquent builder or array
     */
    public function prewhereNotIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and'): static
    {
        return $this->prewhereIn($column, $values, $boolean, true);
    }

    /**
     * Add a PREWHERE NULL clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function prewhereNull(ExpressionContract|string|array $columns, string $boolean = 'and', bool $not = false): static
    {
        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereNull($columns, $boolean, $not));
    }

    /**
     * Add a PREWHERE NOT NULL clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function prewhereNotNull(ExpressionContract|string|array $columns, string $boolean = 'and'): static
    {
        return $this->prewhereNull($columns, $boolean, true);
    }

    /**
     * Add an OR PREWHERE IN predicate.
     */
    public function orPrewhereIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->prewhereIn($column, $values, 'or');
    }

    /**
     * Add an OR PREWHERE NOT IN predicate.
     */
    public function orPrewhereNotIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->prewhereIn($column, $values, 'or', true);
    }

    /**
     * Add an OR PREWHERE NULL predicate.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function orPrewhereNull(ExpressionContract|string|array $columns): static
    {
        return $this->prewhereNull($columns, 'or');
    }

    /**
     * Add an OR PREWHERE NOT NULL predicate.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function orPrewhereNotNull(ExpressionContract|string|array $columns): static
    {
        return $this->prewhereNull($columns, 'or', true);
    }

    /**
     * Reject nested closures that place clauses into separate prewhere or qualify buckets.
     */
    public function addNestedWhereQuery(BaseBuilder $query, string $boolean = 'and'): static
    {
        if ($query instanceof self && ($query->prewheres !== [] || $query->qualifies !== [])) {
            throw new InvalidArgumentException('Nested ClickHouse where, prewhere, and qualify closures must use where() or orWhere() instead of prewhere() or qualify().');
        }

        return parent::addNestedWhereQuery($query, $boolean);
    }

    /**
     * Group PREWHERE predicates using the normal where methods.
     */
    public function prewhereNested(Closure $callback, string $boolean = 'and'): static
    {
        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereNested($callback, $boolean));
    }

    /**
     * Compare columns before reading the remaining columns.
     *
     * @param array<array-key, mixed>|ExpressionContract|string $first
     */
    public function prewhereColumn(ExpressionContract|string|array $first, ?string $operator = null, ?string $second = null, string $boolean = 'and'): static
    {
        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereColumn($first, $operator, $second, $boolean));
    }

    /**
     * Add an OR PREWHERE column comparison.
     *
     * @param array<array-key, mixed>|ExpressionContract|string $first
     */
    public function orPrewhereColumn(ExpressionContract|string|array $first, ?string $operator = null, ?string $second = null): static
    {
        return $this->prewhereColumn($first, $operator, $second, 'or');
    }

    /**
     * Add a PREWHERE range predicate.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function prewhereBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereBetween($column, $values, $boolean, $not));
    }

    /**
     * Exclude a range in PREWHERE.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function prewhereNotBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values, string $boolean = 'and'): static
    {
        return $this->prewhereBetween($column, $values, $boolean, true);
    }

    /**
     * Add an OR PREWHERE range predicate.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function orPrewhereBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values): static
    {
        return $this->prewhereBetween($column, $values, 'or');
    }

    /**
     * Exclude a range in an OR PREWHERE predicate.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function orPrewhereNotBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values): static
    {
        return $this->prewhereBetween($column, $values, 'or', true);
    }

    /**
     * Compare a calendar date in PREWHERE.
     */
    public function prewhereDate(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereDate($column, $operator, $value, $boolean));
    }

    /**
     * Compare a calendar date in an OR PREWHERE predicate.
     */
    public function orPrewhereDate(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->prewhereDate($column, $operator, $value, 'or');
    }

    /**
     * Compare a time in PREWHERE.
     */
    public function prewhereTime(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereTime($column, $operator, $value, $boolean));
    }

    /**
     * Compare a time in an OR PREWHERE predicate.
     */
    public function orPrewhereTime(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->prewhereTime($column, $operator, $value, 'or');
    }

    /**
     * Compare the day of the month in PREWHERE.
     */
    public function prewhereDay(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereDay($column, $operator, $value, $boolean));
    }

    /**
     * Compare the day of the month in an OR PREWHERE predicate.
     */
    public function orPrewhereDay(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->prewhereDay($column, $operator, $value, 'or');
    }

    /**
     * Compare the month in PREWHERE.
     */
    public function prewhereMonth(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereMonth($column, $operator, $value, $boolean));
    }

    /**
     * Compare the month in an OR PREWHERE predicate.
     */
    public function orPrewhereMonth(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->prewhereMonth($column, $operator, $value, 'or');
    }

    /**
     * Compare the year in PREWHERE.
     */
    public function prewhereYear(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->redirectWheres('prewheres', 'prewhere', fn () => $this->whereYear($column, $operator, $value, $boolean));
    }

    /**
     * Compare the year in an OR PREWHERE predicate.
     */
    public function orPrewhereYear(ExpressionContract|Stringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->prewhereYear($column, $operator, $value, 'or');
    }

    /**
     * Filter rows after window functions have been evaluated.
     */
    public function qualify(mixed $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->redirectWheres('qualifies', 'qualify', fn () => $this->where($column, $operator, $value, $boolean));
    }

    /**
     * Add an OR predicate after window functions.
     */
    public function orQualify(mixed $column, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

        return $this->qualify($column, $operator, $value, 'or');
    }

    /**
     * Add a raw QUALIFY predicate.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function qualifyRaw(ExpressionContract|string $sql, array $bindings = [], string $boolean = 'and'): static
    {
        return $this->redirectWheres('qualifies', 'qualify', fn () => $this->whereRaw($sql, $bindings, $boolean));
    }

    /**
     * Add a raw OR QUALIFY predicate.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function orQualifyRaw(ExpressionContract|string $sql, array $bindings = []): static
    {
        return $this->qualifyRaw($sql, $bindings, 'or');
    }

    /**
     * Group QUALIFY predicates using the normal where methods.
     */
    public function qualifyNested(Closure $callback, string $boolean = 'and'): static
    {
        return $this->redirectWheres('qualifies', 'qualify', fn () => $this->whereNested($callback, $boolean));
    }

    /**
     * Compare columns after window functions.
     *
     * @param array<array-key, mixed>|ExpressionContract|string $first
     */
    public function qualifyColumn(ExpressionContract|string|array $first, ?string $operator = null, ?string $second = null, string $boolean = 'and'): static
    {
        return $this->redirectWheres('qualifies', 'qualify', fn () => $this->whereColumn($first, $operator, $second, $boolean));
    }

    /**
     * Add an OR QUALIFY column comparison.
     *
     * @param array<array-key, mixed>|ExpressionContract|string $first
     */
    public function orQualifyColumn(ExpressionContract|string|array $first, ?string $operator = null, ?string $second = null): static
    {
        return $this->qualifyColumn($first, $operator, $second, 'or');
    }

    /**
     * Add a QUALIFY IN predicate.
     */
    public function qualifyIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->redirectWheres('qualifies', 'qualify', fn () => $this->whereIn($column, $values, $boolean, $not));
    }

    /**
     * Add a QUALIFY NOT IN predicate.
     */
    public function qualifyNotIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and'): static
    {
        return $this->qualifyIn($column, $values, $boolean, true);
    }

    /**
     * Add an OR QUALIFY IN predicate.
     */
    public function orQualifyIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->qualifyIn($column, $values, 'or');
    }

    /**
     * Add an OR QUALIFY NOT IN predicate.
     */
    public function orQualifyNotIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->qualifyIn($column, $values, 'or', true);
    }

    /**
     * Test for null after window functions.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function qualifyNull(ExpressionContract|string|array $columns, string $boolean = 'and', bool $not = false): static
    {
        return $this->redirectWheres('qualifies', 'qualify', fn () => $this->whereNull($columns, $boolean, $not));
    }

    /**
     * Test for non-null values after window functions.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function qualifyNotNull(ExpressionContract|string|array $columns, string $boolean = 'and'): static
    {
        return $this->qualifyNull($columns, $boolean, true);
    }

    /**
     * Add an OR QUALIFY NULL predicate.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function orQualifyNull(ExpressionContract|string|array $columns): static
    {
        return $this->qualifyNull($columns, 'or');
    }

    /**
     * Add an OR QUALIFY NOT NULL predicate.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function orQualifyNotNull(ExpressionContract|string|array $columns): static
    {
        return $this->qualifyNull($columns, 'or', true);
    }

    /**
     * Add a QUALIFY range predicate.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function qualifyBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->redirectWheres('qualifies', 'qualify', fn () => $this->whereBetween($column, $values, $boolean, $not));
    }

    /**
     * Exclude a range after window functions.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function qualifyNotBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values, string $boolean = 'and'): static
    {
        return $this->qualifyBetween($column, $values, $boolean, true);
    }

    /**
     * Add an OR QUALIFY range predicate.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function orQualifyBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values): static
    {
        return $this->qualifyBetween($column, $values, 'or');
    }

    /**
     * Exclude a range in an OR QUALIFY predicate.
     *
     * @param BaseBuilder|EloquentBuilder<*>|ExpressionContract|Relation<*, *, *>|string $column
     * @param iterable<array-key, mixed> $values
     */
    public function orQualifyNotBetween(BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values): static
    {
        return $this->qualifyBetween($column, $values, 'or', true);
    }

    /**
     * Target a cluster for heavyweight mutations and truncation.
     */
    public function onCluster(?string $cluster = null): static
    {
        $this->cluster = $cluster ?? $this->connection->getConfig('cluster')
            ?? throw new InvalidArgumentException('No ClickHouse cluster is configured for this connection.');

        return $this;
    }

    /**
     * Restrict heavyweight mutations and truncation to this server.
     */
    public function withoutCluster(): static
    {
        $this->cluster = null;

        return $this;
    }

    /**
     * Select a partition for a heavyweight mutation.
     */
    public function inPartition(mixed $partition): static
    {
        $this->partition = $partition;

        return $this;
    }

    /**
     * Fill missing ordered values using optional bounds and intervals.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string $column
     * @param 'asc'|'desc'|SortDirection $direction
     */
    public function orderByWithFill(
        Closure|BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string $column,
        SortDirection|string $direction = SortDirection::Ascending,
        mixed $from = null,
        mixed $to = null,
        mixed $step = null,
        mixed $staleness = null,
    ): static {
        $this->orderBy($column, $direction);

        $property = $this->unions ? 'unionOrders' : 'orders';
        $fill = array_filter(compact('from', 'to', 'step', 'staleness'), static fn (mixed $value): bool => $value !== null);
        $bindings = $this->cleanBindings(\array_values($fill));
        // @phpstan-ignore argument.type (`orderBy()` just appended an order clause)
        $index = array_key_last($this->{$property});
        $this->{$property}[$index]['fill'] = $fill;
        $this->addOrderBindings($bindings);

        return $this;
    }

    /**
     * Interpolate generated rows after the complete ordering list.
     *
     * @param null|array<int|string, mixed> $columns column names or column => value/expression entries
     */
    public function interpolate(?array $columns = []): static
    {
        $bindings = [];

        foreach ($columns ?? [] as $column => $value) {
            if (is_int($column)) {
                if (! is_string($value)) {
                    throw new InvalidArgumentException('Interpolation list entries must be column names.');
                }
            } else {
                $bindings[] = $value;
            }
        }

        $this->{$this->unions ? 'unionInterpolations' : 'interpolations'} = $columns;
        $this->setBindings($this->cleanBindings($bindings), $this->unions ? 'unionInterpolate' : 'interpolate');

        return $this;
    }

    /**
     * Remove ordering and its statement-wide interpolation.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string|null $column
     * @param 'asc'|'desc'|SortDirection $direction
     */
    public function reorder(
        Closure|BaseBuilder|EloquentBuilder|Relation|ExpressionContract|string|null $column = null,
        SortDirection|string $direction = SortDirection::Ascending,
    ): static {
        $this->interpolations = null;
        $this->unionInterpolations = null;
        $this->bindings['interpolate'] = [];
        $this->bindings['unionInterpolate'] = [];

        return parent::reorder($column, $direction);
    }

    /**
     * Aggregate the rows retained by analytical filters without discarding their projection.
     *
     * @param array<ExpressionContract|string> $columns
     */
    public function aggregate(string $function, array $columns = ['*']): mixed
    {
        if ($this->beforeQueryCallbacks !== []) {
            $query = clone $this;
            $query->applyBeforeQueryCallbacks();

            return $query->aggregate($function, $columns);
        }

        if ($this->qualifies === [] && $this->limitBy === null) {
            return parent::aggregate($function, $columns);
        }

        // Like HAVING aggregates, these filters need the original projection. Applying
        // COUNT or SUM first either loses window aliases or limits the aggregate row itself.
        $inner = clone $this;
        $outer = $this->newQuery();
        $outer->options = $inner->options;
        $outer->isoDateTimes = $inner->isoDateTimes;
        $outer->timeout = $inner->timeout;
        $outer->useWritePdo = $inner->useWritePdo;
        $outer->afterQueryCallbacks = $inner->afterQueryCallbacks;
        $inner->options = QueryOptions::make();
        $inner->timeout = null;
        $inner->afterQueryCallbacks = [];

        return $outer->fromSub($inner, 'aggregate_table')->aggregate($function, $columns);
    }

    /**
     * Preserve LIMIT BY ordering when a union aggregate reads the selected rows.
     */
    protected function shouldPreserveAggregateOrdering(): bool
    {
        return parent::shouldPreserveAggregateOrdering() || ($this->unions && $this->limitBy !== null);
    }

    /**
     * Clear interpolation when aggregate preparation discards its ordering.
     *
     * @param array<ExpressionContract|string> $columns
     */
    protected function setAggregate(string $function, array $columns): static
    {
        parent::setAggregate($function, $columns);

        if (! $this->shouldPreserveAggregateOrdering()) {
            $this->interpolations = null;
            $this->bindings['interpolate'] = [];
        }

        return $this;
    }

    /**
     * Add a SAMPLE clause to the query.
     *
     * @param ExpressionContract|float|int $factor sampling fraction or absolute row count
     * @param null|ExpressionContract|float|int $offset sampling offset fraction
     */
    public function sample(ExpressionContract|float|int $factor, ExpressionContract|float|int|null $offset = null): static
    {
        if (! $factor instanceof ExpressionContract && (! is_finite($factor) || $factor < 0)) {
            throw new InvalidArgumentException('The sample size must be finite and non-negative.');
        }

        if ($offset !== null && ! $offset instanceof ExpressionContract && (! is_finite($offset) || $offset < 0 || $offset > 1)) {
            throw new InvalidArgumentException('The sample offset must be a finite fraction between zero and one.');
        }

        $this->sample = compact('factor', 'offset');

        return $this;
    }

    /**
     * Add a LIMIT n BY clause to the query.
     *
     * @param ExpressionContract|list<ExpressionContract|string>|string $columns
     */
    public function limitBy(int $limit, ExpressionContract|string|array $columns, int $offset = 0): static
    {
        if ($limit < 0 || $offset < 0) {
            throw new InvalidArgumentException('LIMIT BY requires a non-negative limit and offset.');
        }

        $columns = is_array($columns) ? \array_values($columns) : [$columns];

        if ($columns === []) {
            throw new InvalidArgumentException('LIMIT BY requires at least one column.');
        }

        $this->limitBy = compact('limit', 'columns', 'offset');

        return $this;
    }

    /**
     * Include an aggregate totals row in the result metadata.
     */
    public function withTotals(bool $enabled = true): static
    {
        $this->withTotals = $enabled;

        return $this;
    }

    /**
     * Include minimum and maximum rows in the result metadata.
     */
    public function withExtremes(bool $enabled = true): static
    {
        return $this->settings(['extremes' => (int) $enabled]);
    }

    /**
     * Include subtotals for successive grouping-key prefixes.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string ...$groups
     */
    public function groupByWithRollup(array|ExpressionContract|string ...$groups): static
    {
        $this->groupBy(...$groups);
        $this->groupModifier = 'rollup';

        return $this;
    }

    /**
     * Include subtotals for every grouping-key combination.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string ...$groups
     */
    public function groupByWithCube(array|ExpressionContract|string ...$groups): static
    {
        $this->groupBy(...$groups);
        $this->groupModifier = 'cube';

        return $this;
    }

    /**
     * Aggregate the selected grouping sets, including an empty total set.
     *
     * @param list<list<ExpressionContract|string>> $sets
     */
    public function groupByGroupingSets(array $sets): static
    {
        if ($sets === []) {
            throw new InvalidArgumentException('GROUPING SETS requires at least one set; use [[]] for the total set.');
        }

        $this->groupingSets = array_map(array_values(...), \array_values($sets));

        return $this;
    }

    /**
     * Add a GLOBAL IN clause to the query.
     *
     * @param mixed $values Closure, query builder, Eloquent builder or array
     */
    public function whereGlobalIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        $this->whereIn($column, $values, $boolean, $not);
        // @phpstan-ignore assign.propertyType (this sets the type of the predicate just appended), offsetAccess.invalidOffset (the predicate was just appended)
        $this->wheres[array_key_last($this->wheres)]['type'] = $not ? 'GlobalNotIn' : 'GlobalIn';

        return $this;
    }

    /**
     * Add a GLOBAL NOT IN clause to the query.
     *
     * @param mixed $values Closure, query builder, Eloquent builder or array
     */
    public function whereGlobalNotIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and'): static
    {
        return $this->whereGlobalIn($column, $values, $boolean, true);
    }

    /**
     * Add an OR GLOBAL IN clause to the query.
     *
     * @param mixed $values Closure, query builder, Eloquent builder or array
     */
    public function orWhereGlobalIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->whereGlobalIn($column, $values, 'or');
    }

    /**
     * Add an OR GLOBAL NOT IN clause to the query.
     *
     * @param mixed $values Closure, query builder, Eloquent builder or array
     */
    public function orWhereGlobalNotIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->whereGlobalIn($column, $values, 'or', true);
    }

    /**
     * Test whether an array is empty.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function whereArrayEmpty(ExpressionContract|string|array $columns, string $boolean = 'and', bool $not = false): static
    {
        $type = $not ? 'NotEmpty' : 'Empty';

        foreach ((is_array($columns) ? $columns : [$columns]) as $column) {
            $this->wheres[] = compact('type', 'column', 'boolean');
        }

        return $this;
    }

    /**
     * Test whether an array contains elements.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function whereArrayNotEmpty(ExpressionContract|string|array $columns, string $boolean = 'and'): static
    {
        return $this->whereArrayEmpty($columns, $boolean, true);
    }

    /**
     * Add an OR predicate for an empty array.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function orWhereArrayEmpty(ExpressionContract|string|array $columns): static
    {
        return $this->whereArrayEmpty($columns, 'or');
    }

    /**
     * Add an OR predicate for a nonempty array.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     */
    public function orWhereArrayNotEmpty(ExpressionContract|string|array $columns): static
    {
        return $this->whereArrayEmpty($columns, 'or', true);
    }

    /**
     * Test whether an array contains a value.
     */
    public function whereArrayContains(ExpressionContract|string $column, mixed $value, string $boolean = 'and', bool $not = false): static
    {
        return $this->whereFunction('has', $column, $value, $boolean, $not);
    }

    /**
     * Test whether an array does not contain a value.
     */
    public function whereArrayDoesntContain(ExpressionContract|string $column, mixed $value, string $boolean = 'and'): static
    {
        return $this->whereArrayContains($column, $value, $boolean, true);
    }

    /**
     * Add an OR array-containment predicate.
     */
    public function orWhereArrayContains(ExpressionContract|string $column, mixed $value): static
    {
        return $this->whereArrayContains($column, $value, 'or');
    }

    /**
     * Add an OR predicate excluding an array value.
     */
    public function orWhereArrayDoesntContain(ExpressionContract|string $column, mixed $value): static
    {
        return $this->whereArrayContains($column, $value, 'or', true);
    }

    /**
     * Test whether an array contains every supplied value.
     */
    public function whereArrayContainsAll(ExpressionContract|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->whereFunction('hasAll', $column, $values, $boolean, $not);
    }

    /**
     * Add an OR predicate requiring every supplied array value.
     */
    public function orWhereArrayContainsAll(ExpressionContract|string $column, mixed $values): static
    {
        return $this->whereArrayContainsAll($column, $values, 'or');
    }

    /**
     * Test whether an array contains any supplied value.
     */
    public function whereArrayContainsAny(ExpressionContract|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->whereFunction('hasAny', $column, $values, $boolean, $not);
    }

    /**
     * Add an OR predicate requiring any supplied array value.
     */
    public function orWhereArrayContainsAny(ExpressionContract|string $column, mixed $values): static
    {
        return $this->whereArrayContainsAny($column, $values, 'or');
    }

    /**
     * Test whether a Map contains a key.
     */
    public function whereMapContainsKey(ExpressionContract|string $column, mixed $key, string $boolean = 'and', bool $not = false): static
    {
        return $this->whereFunction('mapContains', $column, $key, $boolean, $not);
    }

    /**
     * Add an OR Map-key predicate.
     */
    public function orWhereMapContainsKey(ExpressionContract|string $column, mixed $key): static
    {
        return $this->whereMapContainsKey($column, $key, 'or');
    }

    /**
     * Add a native two-argument predicate without flattening its value.
     */
    protected function whereFunction(string $function, ExpressionContract|string $column, mixed $value, string $boolean, bool $not): static
    {
        $type = 'Function';
        $this->wheres[] = compact('type', 'function', 'column', 'value', 'boolean', 'not');
        $this->addBinding($this->cleanBindings([$value]), 'where');

        return $this;
    }

    /**
     * Join a table with optional ClickHouse matching and distribution semantics.
     */
    public function join(
        ExpressionContract|string $table,
        Closure|ExpressionContract|string $first,
        ExpressionContract|string|null $operator = null,
        mixed $second = null,
        string $type = 'inner',
        bool $where = false,
        ?JoinStrictness $strictness = null,
        bool $global = false,
    ): static {
        $type = strtolower($type);
        $type = match ($type) {
            'left outer' => 'left',
            'right outer' => 'right',
            'full outer' => 'full',
            default => $type,
        };

        if ($type === 'straight_join') {
            throw new LogicException('ClickHouse does not support STRAIGHT_JOIN. Choose the join algorithm through settings() instead.');
        }

        if (! in_array($type, ['inner', 'left', 'right', 'full', 'cross'], true)) {
            throw new InvalidArgumentException('ClickHouse join types are inner, left, right, full, and cross.');
        }

        $supported = match ($strictness) {
            JoinStrictness::Any, JoinStrictness::All => $type !== 'cross',
            JoinStrictness::Asof => $type === 'inner' || $type === 'left',
            JoinStrictness::Semi, JoinStrictness::Anti => $type === 'left' || $type === 'right',
            null => true,
        };

        if (! $supported) {
            throw new InvalidArgumentException("ClickHouse does not support {$type} {$strictness->value} joins.");
        }

        $type = ($global ? 'global ' : '') . $type . ($strictness === null ? '' : ' ' . $strictness->value);

        return parent::join($table, $first, $operator, $second, $type, $where);
    }

    /**
     * Join a subquery with optional matching and distribution semantics.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function joinSub(
        Closure|BaseBuilder|EloquentBuilder|Relation|string $query,
        string $as,
        Closure|ExpressionContract|string $first,
        ExpressionContract|string|null $operator = null,
        mixed $second = null,
        string $type = 'inner',
        bool $where = false,
        ?JoinStrictness $strictness = null,
        bool $global = false,
    ): static {
        [$query, $bindings] = $this->createSub($query);

        $expression = '(' . $query . ') as ' . $this->grammar->wrapTable($as);

        $this->addBinding($bindings, 'join');

        return $this->join(new Expression($expression), $first, $operator, $second, $type, $where, $strictness, $global);
    }

    /**
     * Expand array elements into rows.
     *
     * @param mixed $columns Column name(s), query builder or Eloquent builder
     */
    public function arrayJoin(
        mixed $columns,
        ?string $as = null,
        string $type = 'inner'
    ): static {
        if (! in_array($type, ['inner', 'left'], true)) {
            throw new InvalidArgumentException('Array joins support only inner and left joins.');
        }

        if (is_array($columns)) {
            foreach ($columns as $alias => $column) {
                $this->arrayJoin($column, is_string($alias) ? $alias : null, $type);
            }

            return $this;
        }

        if ($this->isQueryable($columns)) {
            if ($as === null) {
                throw new InvalidArgumentException('An array-join subquery requires an alias.');
            }

            return $this->arrayJoinSub($columns, $as, $type);
        }

        $column = $columns;
        $this->arrayJoins[] = compact('type', 'column', 'as');

        return $this;
    }

    /**
     * Expand the array returned by a subquery.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function arrayJoinSub(
        Closure|BaseBuilder|EloquentBuilder|Relation|string $query,
        string $as,
        string $type = 'inner'
    ): static {
        [$query, $bindings] = $this->createSub($query);

        $this->arrayJoin(new Expression('(' . $query . ')'), $as, $type);
        $this->addBinding($bindings, 'arrayJoin');

        return $this;
    }

    /**
     * Expand array elements while retaining rows with empty arrays.
     *
     * @param mixed $columns Column name(s), query builder or Eloquent builder
     */
    public function leftArrayJoin(
        mixed $columns,
        ?string $as = null
    ): static {
        return $this->arrayJoin($columns, $as, 'left');
    }

    /**
     * Expand a subquery's array while retaining empty arrays.
     *
     * @param Closure|BaseBuilder|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function leftArrayJoinSub(
        Closure|BaseBuilder|EloquentBuilder|Relation|string $query,
        string $as
    ): static {
        return $this->arrayJoinSub($query, $as, 'left');
    }

    /**
     * Merge settings for the outer HTTP request, not SQL bindings.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    public function settings(array $settings): static
    {
        $this->options = $this->options->settings($settings);

        return $this;
    }

    /**
     * Set the query ID, or allow execution to generate one.
     */
    public function queryId(?string $queryId): static
    {
        $this->options = $this->options->queryId($queryId);

        return $this;
    }

    /**
     * Set a progress callback for the consuming coroutine.
     *
     * @param null|callable(Progress): void $callback
     */
    public function onProgress(?callable $callback): static
    {
        $this->options = $this->options->onProgress($callback);

        return $this;
    }

    /**
     * Enable or disable replay-safe reads before results become observable.
     */
    public function retryOnConnectionLoss(bool $enabled = true): static
    {
        $this->options = $this->options->retryOnConnectionLoss($enabled);

        return $this;
    }

    /**
     * Attach an external table to this statement without consuming its source.
     */
    public function externalTable(ExternalTable $table): static
    {
        $this->options = $this->options->externalTable($table);

        return $this;
    }

    /**
     * Allow direct reads from stream-like engines without automatic replay.
     */
    public function allowStreamLikeDirectSelect(bool $enabled = true): static
    {
        $this->options = $this->options->allowStreamLikeDirectSelect($enabled);

        return $this;
    }

    /**
     * Enable or disable automatic compression of large request bodies.
     */
    public function compressUploads(bool $enabled = true): static
    {
        $this->options = $this->options->compressUploads($enabled);

        return $this;
    }

    /**
     * Request ISO-8601 UTC datetimes on decoded selects.
     *
     * Stored outside QueryOptions so model queries can still be embedded as subqueries.
     *
     * @internal
     */
    public function useIsoDateTimes(bool $enabled = true): static
    {
        $this->isoDateTimes = $enabled;

        return $this;
    }

    /**
     * Capture request options with the framework's current timeout.
     */
    public function getQueryOptions(): QueryOptions
    {
        return $this->options->timeout === $this->timeout
            ? $this->options
            : $this->options->timeout($this->timeout);
    }

    /**
     * Capture request options for decoded row selects, applying default ISO datetime formatting when enabled.
     */
    protected function selectQueryOptions(): QueryOptions
    {
        $options = $this->getQueryOptions();

        if (! $this->isoDateTimes || array_key_exists('date_time_output_format', $options->settings)) {
            return $options;
        }

        return $options->settings(['date_time_output_format' => 'iso']);
    }

    /**
     * Require request options to belong to the outer statement.
     */
    protected function prepareQueryForEmbedding(BaseBuilder $query): BaseBuilder
    {
        $query = parent::prepareQueryForEmbedding($query);

        if ($query instanceof self && ! $query->getQueryOptions()->isEmpty()) {
            throw new InvalidArgumentException('Request options belong to the outer statement, not an embedded query.');
        }

        return $query;
    }

    /**
     * Normalize scalar date parts while preserving expressions and typed parameters.
     */
    protected function addDateBasedWhere(string $type, ExpressionContract|Stringable|string $column, string $operator, mixed $value, string $boolean = 'and'): static
    {
        if (! in_array($type, ['Date', 'Time'], true) && ! $value instanceof ExpressionContract && ! $value instanceof Parameter) {
            $value = (int) $value;
        }

        return parent::addDateBasedWhere($type, $column, $operator, $value, $boolean);
    }

    /**
     * Reuse native predicate construction for a different SQL clause.
     *
     * @param 'prewheres'|'qualifies' $property
     * @param 'prewhere'|'qualify' $binding
     */
    protected function redirectWheres(string $property, string $binding, Closure $callback): static
    {
        [$this->wheres, $this->{$property}] = [$this->{$property}, $this->wheres];
        [$this->bindings['where'], $this->bindings[$binding]] = [$this->bindings[$binding], $this->bindings['where']];

        try {
            $callback();
        } finally {
            [$this->wheres, $this->{$property}] = [$this->{$property}, $this->wheres];
            [$this->bindings['where'], $this->bindings[$binding]] = [$this->bindings[$binding], $this->bindings['where']];
        }

        return $this;
    }
}
