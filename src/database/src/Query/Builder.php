<?php

declare(strict_types=1);

namespace Hypervel\Database\Query;

use BadMethodCallException;
use Closure;
use DatePeriod;
use DateTimeInterface;
use Hypervel\Contracts\Database\Query\Builder as BuilderContract;
use Hypervel\Contracts\Database\Query\ConditionExpression;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Contracts\Pagination\CursorPaginator as CursorPaginatorContract;
use Hypervel\Contracts\Pagination\Paginator as PaginatorContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Concerns\BuildsQueries;
use Hypervel\Database\Concerns\BuildsWhereDateClauses;
use Hypervel\Database\Concerns\ExplainsQueries;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Enumerable;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Number;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use Hypervel\Support\Stringable;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use JsonException;
use LogicException;
use PDO;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SortDirection;
use stdClass;
use Stringable as BaseStringable;
use UnitEnum;

use function array_any;
use function array_change_key_case;
use function array_column;
use function array_diff_key;
use function array_filter;
use function array_first;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_last;
use function array_map;
use function array_merge;
use function array_merge_recursive;
use function array_push;
use function array_replace;
use function array_reverse;
use function array_slice;
use function array_splice;
use function array_values;
use function compact;
use function count;
use function explode;
use function func_get_args;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_null;
use function is_numeric;
use function is_object;
use function is_resource;
use function is_string;
use function json_encode;
use function ksort;
use function max;
use function method_exists;
use function preg_match;
use function preg_split;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strpbrk;
use function strripos;
use function strrpos;
use function strtolower;
use function substr;
use function usort;

/**
 * @template TKey of array-key = int
 * @template TValue = stdClass
 * @template TBindingType of string = never
 *
 * @phpstan-type BaseBindingType 'select'|'from'|'join'|'where'|'groupBy'|'having'|'order'|'union'|'unionOrder'
 */
class Builder implements BuilderContract
{
    /** @use BuildsQueries<TKey, TValue> */
    use BuildsWhereDateClauses, BuildsQueries, ExplainsQueries, ForwardsCalls, Macroable {
        __call as macroCall;
    }

    /**
     * The comparison operators where() can add without its checks, besides "=".
     *
     * Each is in the operator list and is neither bitwise nor null-safe.
     *
     * @var array<string, true>
     */
    private const array PLAIN_OPERATORS = [
        '<' => true, '>' => true, '<=' => true, '>=' => true, '<>' => true, '!=' => true,
        'like' => true, 'not like' => true, 'ilike' => true, 'not ilike' => true,
    ];

    /**
     * The database connection instance.
     */
    public ConnectionInterface $connection;

    /**
     * The database query grammar instance.
     */
    public Grammar $grammar;

    /**
     * The database query post processor instance.
     */
    public Processor $processor;

    /** @var array<class-string<Processor>, bool> */
    private static array $defaultSelectProcessors = [];

    /**
     * The current query value bindings.
     *
     * @var array<BaseBindingType|TBindingType, array<int, mixed>>
     */
    public array $bindings = [
        'select' => [],
        'from' => [],
        'join' => [],
        'where' => [],
        'groupBy' => [],
        'having' => [],
        'order' => [],
        'union' => [],
        'unionOrder' => [],
    ];

    /**
     * An aggregate function and column to be run.
     *
     * @var null|array{
     *     function: string,
     *     columns: array<ExpressionContract|string>
     * }
     */
    public ?array $aggregate = null;

    /**
     * The columns that should be returned.
     *
     * @var null|array<ExpressionContract|string>
     */
    public ?array $columns = null;

    /**
     * Indicates if the query returns distinct results.
     *
     * Occasionally contains the columns that should be distinct.
     *
     * @var array<array-key, ExpressionContract|string>|bool
     */
    public bool|array $distinct = false;

    /**
     * The table which the query is targeting.
     */
    public ExpressionContract|string|null $from = null;

    /**
     * The logical alias explicitly supplied for the query source.
     */
    protected ?string $fromAlias = null;

    /**
     * The index hint for the query.
     */
    public ?IndexHint $indexHint = null;

    /**
     * The table joins for the query.
     *
     * @var null|list<JoinClause>
     */
    public ?array $joins = null;

    /**
     * The where constraints for the query.
     *
     * @var list<array<string, mixed>>
     */
    public array $wheres = [];

    /**
     * Whether paging predicates belong to this SELECT or its union result.
     */
    protected bool $hasSelectKeysetConditions = false;

    protected bool $hasUnionKeysetConditions = false;

    /**
     * Whether a cursor compares a selected expression.
     */
    protected bool $hasKeysetExpressions = false;

    /**
     * The SELECT orders removed by paging, in removal order.
     *
     * @var list<array{index: int, order: array<string, mixed>, bindingOffset: int, bindings: list<mixed>}>
     */
    protected array $removedKeysetOrders = [];

    /**
     * The groupings for the query.
     *
     * @var null|array<array-key, ExpressionContract|string>
     */
    public ?array $groups = null;

    /**
     * The having constraints for the query.
     *
     * @var null|list<array<string, mixed>>
     */
    public ?array $havings = null;

    /**
     * The orderings for the query.
     *
     * @var null|list<array<string, mixed>>
     */
    public ?array $orders = null;

    /**
     * The unique column identifying target rows in a limited or joined write.
     */
    public ?string $writeKey = null;

    /**
     * The maximum number of records to return.
     */
    public ?int $limit = null;

    /**
     * The maximum number of records to return per group.
     *
     * @var null|array{value: int, column: string}
     */
    public ?array $groupLimit = null;

    /**
     * The number of records to skip.
     */
    public ?int $offset = null;

    /**
     * The query union statements.
     *
     * @var null|list<array{query: self, all: bool}>
     */
    public ?array $unions = null;

    /**
     * The maximum number of union records to return.
     */
    public ?int $unionLimit = null;

    /**
     * The number of union records to skip.
     */
    public ?int $unionOffset = null;

    /**
     * The orderings for the union query.
     *
     * @var null|list<array<string, mixed>>
     */
    public ?array $unionOrders = null;

    /**
     * Indicates whether row locking is being used.
     */
    public string|bool|null $lock = null;

    /**
     * Whether to skip rows locked by another transaction.
     */
    public bool $skipLocked = false;

    /**
     * The query execution timeout in seconds.
     */
    public ?int $timeout = null;

    /**
     * The callbacks that should be invoked before the query is executed.
     *
     * @var list<callable>
     */
    public array $beforeQueryCallbacks = [];

    /**
     * The callbacks that should be invoked after retrieving data from the database.
     *
     * @var list<Closure>
     */
    protected array $afterQueryCallbacks = [];

    /**
     * All of the available clause operators.
     *
     * @var string[]
     */
    public array $operators = [
        '=', '<', '>', '<=', '>=', '<>', '!=', '<=>',
        'like', 'like binary', 'not like', 'ilike',
        '&', '|', '^', '<<', '>>', '&~', 'is', 'is not',
        'rlike', 'not rlike', 'regexp', 'not regexp',
        '~', '~*', '!~', '!~*', 'similar to',
        'not similar to', 'not ilike', '~~*', '!~~*',
    ];

    /**
     * All of the available bitwise operators.
     *
     * @var string[]
     */
    public array $bitwiseOperators = [
        '&', '|', '^', '<<', '>>', '&~',
    ];

    /**
     * Whether to use the write connection for the select.
     */
    public bool $useWritePdo = false;

    /**
     * The PDO fetch mode arguments for the query.
     *
     * @var array<array-key, mixed>
     */
    public array $fetchUsing = [];

    /**
     * The scoped PDO fetch mode arguments for the current query, or null when no override is active.
     *
     * @var null|array<array-key, mixed>
     */
    protected ?array $fetchUsingOverride = null;

    /**
     * Create a new query builder instance.
     */
    public function __construct(
        ConnectionInterface $connection,
        ?Grammar $grammar = null,
        ?Processor $processor = null,
    ) {
        $this->connection = $connection;
        $this->grammar = $grammar ?: $connection->getQueryGrammar();
        $this->processor = $processor ?: $connection->getPostProcessor();
    }

    /**
     * Set the columns to be selected.
     *
     * @return $this
     */
    public function select(mixed $columns = ['*']): static
    {
        $this->columns = [];
        $this->bindings['select'] = [];

        $columns = is_array($columns) ? $columns : func_get_args();

        foreach ($columns as $as => $column) {
            if (is_string($as) && $this->isQueryable($column)) {
                $this->selectSub($column, $as);
            } else {
                $this->columns[] = $column;
            }
        }

        return $this;
    }

    /**
     * Add a subselect expression to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function selectSub(Closure|self|EloquentBuilder|Relation|string $query, string $as): static
    {
        [$query, $bindings] = $this->createSub($query);

        return $this->selectRaw(
            '(' . $query . ') as ' . $this->grammar->wrapIdentifier($as),
            $bindings
        );
    }

    /**
     * Add a select expression to the query.
     *
     * @return $this
     */
    public function selectExpression(ExpressionContract|string $expression, string $as): static
    {
        return $this->selectRaw(
            '(' . $this->grammar->getValue($expression) . ') as ' . $this->grammar->wrapIdentifier($as)
        );
    }

    /**
     * Add a new "raw" select expression to the query.
     *
     * @param array<array-key, mixed> $bindings
     * @return $this
     */
    public function selectRaw(ExpressionContract|string $expression, array $bindings = []): static
    {
        // addSelect would drop a repeated expression but keep its bindings.
        $this->columns[] = $expression instanceof ExpressionContract ? $expression : new Expression($expression);

        if ($bindings) {
            $this->addBinding($bindings, 'select');
        }

        return $this;
    }

    /**
     * Makes "from" fetch from a subquery.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function fromSub(Closure|self|EloquentBuilder|Relation|string $query, string $as): static
    {
        [$query, $bindings] = $this->createSub($query);

        $this->fromRaw('(' . $query . ') as ' . $this->grammar->wrapTable($as), $bindings);

        $this->fromAlias = $as;

        return $this;
    }

    /**
     * Add a raw "from" clause to the query.
     *
     * @return $this
     */
    public function fromRaw(ExpressionContract|string $expression, mixed $bindings = []): static
    {
        if ($this->from instanceof ExpressionContract) {
            $this->bindings['from'] = [];
        }

        $this->from = $expression instanceof ExpressionContract
            ? $expression
            : new Expression($expression);

        $this->fromAlias = null;

        $this->addBinding($bindings, 'from');

        return $this;
    }

    /**
     * Creates a subquery and parse it.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return array{string, list<mixed>}
     */
    protected function createSub(Closure|self|EloquentBuilder|Relation|string $query): array
    {
        return $this->parseSub($query instanceof Closure ? $this->buildSubquery($query) : $query);
    }

    /**
     * Build a subquery using a fresh query for the callback.
     */
    private function buildSubquery(Closure $callback): self
    {
        $callback($query = $this->forSubQuery());

        return $query;
    }

    /**
     * Compile a subquery condition that may later refer to an aliased outer table.
     *
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *> $query
     * @return array{SubqueryExpression, list<mixed>}
     */
    protected function createSubExpression(Closure|self|EloquentBuilder|Relation $query, string $prefix = '', string $suffix = ''): array
    {
        $query = $query instanceof Closure
            ? $this->prepareSubquery($this->buildSubquery($query))
            : $this->prepareSubquery($query, snapshot: true);

        // Result callbacks never run on an embedded select.
        $query->afterQueryCallbacks = [];

        return [new SubqueryExpression($query, $prefix, $suffix), $query->getBindings()];
    }

    /**
     * Parse the subquery into SQL and bindings.
     *
     * @return array{string, list<mixed>}
     *
     * @throws InvalidArgumentException
     */
    protected function parseSub(mixed $query): array
    {
        if (is_string($query)) {
            return [$query, []];
        }

        $query = $this->prepareSubquery($query);

        return [$query->toSql(), $query->getBindings()];
    }

    /**
     * Resolve and prepare a builder for use as a subquery.
     */
    private function prepareSubquery(mixed $query, bool $snapshot = false): self
    {
        if ($query instanceof Relation) {
            $query = $query->getQuery();
        }

        if ($query instanceof EloquentBuilder) {
            $query = $query->toBase();
        }

        if ($query instanceof self) {
            // Consume one-shot callbacks on the original before isolating the captured query.
            $prepared = $this->prependDatabaseNameIfCrossDatabaseQuery($this->prepareQueryForEmbedding($query));

            return $snapshot && $prepared === $query ? clone $prepared : $prepared;
        }

        throw new InvalidArgumentException(
            'A subquery must be a query builder instance, a Closure, or a string.'
        );
    }

    /**
     * Prepend the database name if the given query is on another database.
     */
    protected function prependDatabaseNameIfCrossDatabaseQuery(self $query): self
    {
        $databaseName = $query->getConnection()->getDatabaseName();

        if ($databaseName !== $this->getConnection()->getDatabaseName()
            && $databaseName !== '' && is_string($query->from) && ! str_contains($query->from, '.')) {
            return (clone $query)->from($databaseName . '.' . $query->from);
        }

        return $query;
    }

    /**
     * Add a new select column to the query.
     *
     * @return $this
     */
    public function addSelect(mixed $column): static
    {
        $columns = is_array($column) ? $column : func_get_args();

        foreach ($columns as $as => $column) {
            if (is_string($as) && $this->isQueryable($column)) {
                if (is_null($this->columns)) {
                    $this->select($this->getDefaultSelectColumn());
                }

                $this->selectSub($column, $as);
            } else {
                if (is_array($this->columns) && in_array($column, $this->columns, true)) {
                    continue;
                }

                $this->columns[] = $column;
            }
        }

        return $this;
    }

    /**
     * Get the wildcard selection for the query's primary source.
     *
     * @throws InvalidArgumentException
     */
    public function getDefaultSelectColumn(): string
    {
        // Raw sources need an explicit alias or selection: an unqualified wildcard
        // can introduce duplicate columns into a joined pagination count subquery.
        $alias = $this->getFromAlias();

        if ($alias === null) {
            throw new InvalidArgumentException('Raw query sources need an explicit alias or selection.');
        }

        return $alias . '.*';
    }

    /**
     * Add a vector-similarity selection to the query.
     *
     * @param array<int, float>|Arrayable<array<int, float>>|Collection<int, float>|string $vector
     * @return $this
     *
     * @throws JsonException
     */
    public function selectVectorDistance(ExpressionContract|string $column, Collection|Arrayable|array|string $vector, ?string $as = null): static
    {
        $this->ensureConnectionSupportsVectors();

        if (is_string($vector)) {
            $vector = (new Stringable($vector))->toEmbeddings(cache: true);
        }

        $this->addBinding(
            json_encode(
                $vector instanceof Arrayable
                    ? $vector->toArray()
                    : $vector,
                flags: JSON_THROW_ON_ERROR
            ),
            'select',
        );

        // An alias is a single identifier, even when derived from a qualified column or expression.
        $as = $this->getGrammar()->wrapIdentifier(
            $as ?? last(explode('.', $this->getGrammar()->getValue($column))) . '_distance'
        );

        return $this->addSelect(
            new Expression("{$this->getGrammar()->compileVectorDistanceExpression($column)} as {$as}")
        );
    }

    /**
     * Force the query to only return distinct results.
     *
     * @return $this
     */
    public function distinct(): static
    {
        $columns = func_get_args();

        if ($columns !== []) {
            $this->distinct = is_array($columns[0]) || is_bool($columns[0]) ? $columns[0] : $columns;
        } else {
            $this->distinct = true;
        }

        return $this;
    }

    /**
     * Set the table which the query is targeting.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $table
     * @return $this
     */
    public function from(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $table, ?string $as = null): static
    {
        if ($this->isQueryable($table)) {
            // Laravel uses an empty alias here, which PostgreSQL rejects; every supported database accepts a name.
            return $this->fromSub($table, $as ?? 'hypervel_table');
        }

        // A plain table has no placeholders. Its bindings may be for the incoming expression.
        if ($this->from instanceof ExpressionContract) {
            $this->bindings['from'] = [];
        }

        if ($as === null || $as === '') {
            $this->from = $table;
        } elseif ($table instanceof ExpressionContract) {
            $this->fromRaw($this->grammar->getValue($table) . ' as ' . $this->grammar->wrapTable($as));
        } else {
            $this->from = "{$table} as {$as}";
        }

        $this->fromAlias = $as !== '' ? $as : null;

        return $this;
    }

    /**
     * Copy the source of a query without its selection or constraints.
     *
     * @internal
     * @param self<*, *, *> $source
     */
    public function copyFromClause(self $source): void
    {
        $this->from = $source->from;
        $this->fromAlias = $source->fromAlias;
        $this->bindings['from'] = $source->bindings['from'];
    }

    /**
     * Get the alias or table name that qualifies the query's source columns.
     *
     * Raw sources without an explicit alias return null; raw SQL is not parsed.
     */
    public function getFromAlias(): ?string
    {
        if ($this->fromAlias !== null || ! is_string($this->from)) {
            return $this->fromAlias;
        }

        // A name without whitespace cannot hold an alias.
        return strpbrk($this->from, " \t\n\r\v\f") === false
            ? $this->from
            : static::tableAlias($this->from);
    }

    /**
     * Get the alias or table name from a plain source or join.
     */
    protected static function tableAlias(string $table): string
    {
        // @phpstan-ignore argument.type (preg_split with this fixed pattern returns a list)
        return array_last(preg_split('/\s+as\s+/i', $table));
    }

    /**
     * Add an index hint to suggest a query index.
     *
     * @return $this
     */
    public function useIndex(string $index): static
    {
        $this->indexHint = new IndexHint('hint', $index);

        return $this;
    }

    /**
     * Add an index hint to force a query index.
     *
     * @return $this
     */
    public function forceIndex(string $index): static
    {
        $this->indexHint = new IndexHint('force', $index);

        return $this;
    }

    /**
     * Add an index hint to ignore a query index.
     *
     * @return $this
     */
    public function ignoreIndex(string $index): static
    {
        $this->indexHint = new IndexHint('ignore', $index);

        return $this;
    }

    /**
     * Add a "join" clause to the query.
     *
     * @return $this
     */
    public function join(ExpressionContract|string $table, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, mixed $second = null, string $type = 'inner', bool $where = false): static
    {
        $join = $this->newJoinClause($this, $type, $table);

        // If the first "column" of the join is really a Closure instance the developer
        // is trying to build a join with a complex "on" clause containing more than
        // one condition, so we'll add the join and call a Closure with the query.
        if ($first instanceof Closure) {
            $first($join);

            $this->joins[] = $join;

            $this->addBinding($join->getBindings(), 'join');
        }

        // If the column is simply a string, we can assume the join simply has a basic
        // "on" clause with a single condition. So we will just build the join with
        // this simple join clauses attached to it. There is not a join callback.
        else {
            $method = $where ? 'where' : 'on';

            $this->joins[] = $join->{$method}($first, $operator, $second);

            $this->addBinding($join->getBindings(), 'join');
        }

        return $this;
    }

    /**
     * Add a "join where" clause to the query.
     *
     * @return $this
     */
    public function joinWhere(ExpressionContract|string $table, Closure|ExpressionContract|string $first, string $operator, mixed $second, string $type = 'inner'): static
    {
        return $this->join($table, $first, $operator, $second, $type, true);
    }

    /**
     * Add a "subquery join" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function joinSub(Closure|self|EloquentBuilder|Relation|string $query, string $as, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, mixed $second = null, string $type = 'inner', bool $where = false): static
    {
        [$query, $bindings] = $this->createSub($query);

        $expression = '(' . $query . ') as ' . $this->grammar->wrapTable($as);

        $this->addBinding($bindings, 'join');

        $this->join(new Expression($expression), $first, $operator, $second, $type, $where);

        // UPDATE FROM places source bindings before all join conditions.
        // @phpstan-ignore offsetAccess.notFound (the line updates the clause the method has just added), argument.type (the line updates the clause the method has just added)
        $this->joins[array_key_last($this->joins)]->addBinding($bindings, 'from');

        return $this;
    }

    /**
     * Add a "lateral join" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return $this
     */
    public function joinLateral(Closure|self|EloquentBuilder|Relation|string $query, string $as, string $type = 'inner'): static
    {
        [$query, $bindings] = $this->createSub($query);

        $expression = '(' . $query . ') as ' . $this->grammar->wrapTable($as);

        $this->addBinding($bindings, 'join');

        $this->joins[] = $this->newJoinLateralClause($this, $type, new Expression($expression))->addBinding($bindings, 'from');

        return $this;
    }

    /**
     * Add a lateral left join to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return $this
     */
    public function leftJoinLateral(Closure|self|EloquentBuilder|Relation|string $query, string $as): static
    {
        return $this->joinLateral($query, $as, 'left');
    }

    /**
     * Add a left join to the query.
     *
     * @return $this
     */
    public function leftJoin(ExpressionContract|string $table, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        return $this->join($table, $first, $operator, $second, 'left');
    }

    /**
     * Add a "join where" clause to the query.
     *
     * @return $this
     */
    public function leftJoinWhere(ExpressionContract|string $table, Closure|ExpressionContract|string $first, string $operator, mixed $second): static
    {
        return $this->joinWhere($table, $first, $operator, $second, 'left');
    }

    /**
     * Add a subquery left join to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return $this
     */
    public function leftJoinSub(Closure|self|EloquentBuilder|Relation|string $query, string $as, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        return $this->joinSub($query, $as, $first, $operator, $second, 'left');
    }

    /**
     * Add a right join to the query.
     *
     * @return $this
     */
    public function rightJoin(ExpressionContract|string $table, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        return $this->join($table, $first, $operator, $second, 'right');
    }

    /**
     * Add a "right join where" clause to the query.
     *
     * @return $this
     */
    public function rightJoinWhere(ExpressionContract|string $table, Closure|ExpressionContract|string $first, string $operator, mixed $second): static
    {
        return $this->joinWhere($table, $first, $operator, $second, 'right');
    }

    /**
     * Add a subquery right join to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string  $query
     * @return $this
     */
    public function rightJoinSub(Closure|self|EloquentBuilder|Relation|string $query, string $as, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        return $this->joinSub($query, $as, $first, $operator, $second, 'right');
    }

    /**
     * Add a "cross join" clause to the query.
     *
     * @return $this
     */
    public function crossJoin(ExpressionContract|string $table, Closure|ExpressionContract|string|null $first = null, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        if ($first) {
            return $this->join($table, $first, $operator, $second, 'cross');
        }

        $this->joins[] = $this->newJoinClause($this, 'cross', $table);

        return $this;
    }

    /**
     * Add a subquery cross join to the query.
     *
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string $query
     * @return $this
     */
    public function crossJoinSub(Closure|self|EloquentBuilder|Relation|string $query, string $as): static
    {
        [$query, $bindings] = $this->createSub($query);

        $expression = '(' . $query . ') as ' . $this->grammar->wrapTable($as);

        $this->addBinding($bindings, 'join');

        $this->joins[] = $this->newJoinClause($this, 'cross', new Expression($expression))->addBinding($bindings, 'from');

        return $this;
    }

    /**
     * Add a straight join to the query.
     *
     * @return $this
     */
    public function straightJoin(ExpressionContract|string $table, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        return $this->join($table, $first, $operator, $second, 'straight_join');
    }

    /**
     * Add a straight join where clause to the query.
     *
     * @return $this
     */
    public function straightJoinWhere(ExpressionContract|string $table, Closure|ExpressionContract|string $first, string $operator, mixed $second): static
    {
        return $this->joinWhere($table, $first, $operator, $second, 'straight_join');
    }

    /**
     * Add a subquery straight join to the query.
     *
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string $query
     * @return $this
     */
    public function straightJoinSub(Closure|self|EloquentBuilder|Relation|string $query, string $as, Closure|ExpressionContract|string $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        return $this->joinSub($query, $as, $first, $operator, $second, 'straight_join');
    }

    /**
     * Get a new "join" clause.
     */
    protected function newJoinClause(self $parentQuery, string $type, ExpressionContract|string $table): JoinClause
    {
        return new JoinClause($parentQuery, $type, $table);
    }

    /**
     * Get a new "join lateral" clause.
     */
    protected function newJoinLateralClause(self $parentQuery, string $type, ExpressionContract|string $table): JoinLateralClause
    {
        return new JoinLateralClause($parentQuery, $type, $table);
    }

    /**
     * Merge an array of "where" clauses and bindings.
     *
     * @param array<int, array<string, mixed>> $wheres
     * @param array<array-key, mixed> $bindings
     * @return $this
     */
    public function mergeWheres(array $wheres, array $bindings): static
    {
        $this->wheres = array_merge($this->wheres, $wheres);

        // Unlike Laravel, the bindings are added through addBinding(), which casts enums.
        return $this->addBinding($bindings, 'where');
    }

    /**
     * Add a basic "where" clause to the query.
     *
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|array<array-key, mixed>|string $column
     * @return $this
     */
    public function where(Closure|self|EloquentBuilder|Relation|ExpressionContract|array|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        // A column name compared with an integer, a float or a string by a plain operator passes
        // every check below unchanged, so it is added directly. The checks are overridable, so
        // only this class and JoinClause, which inherit them all, do this.
        if ((static::class === self::class || static::class === JoinClause::class) && is_string($column)) {
            $shorthand = func_num_args() === 2;
            $plainOperator = $shorthand ? '=' : $operator;
            $plainValue = $shorthand ? $operator : $value;

            if ((is_int($plainValue) || is_string($plainValue) || is_float($plainValue))
                && ($plainOperator === '=' || (is_string($plainOperator) && isset(self::PLAIN_OPERATORS[$plainOperator])))
            ) {
                $this->wheres[] = [
                    'type' => 'Basic', 'column' => $column, 'operator' => $plainOperator, 'value' => $plainValue, 'boolean' => $boolean,
                ];

                $this->bindings['where'][] = $plainValue;

                return $this;
            }
        }

        if ($column instanceof ConditionExpression) {
            $type = 'Expression';

            $this->wheres[] = ['type' => $type, 'column' => $column, 'boolean' => $boolean];

            return $this;
        }

        // If the column is an array, we will assume it is an array of key-value pairs
        // and can add them each as a where clause. We will maintain the boolean we
        // received when the method was called and pass it into the nested where.
        if (is_array($column)) {
            return $this->addArrayOfWheres($column, $boolean);
        }

        // Here we will make some assumptions about the operator. If only 2 values are
        // passed to the method, we will assume that the operator is an equals sign
        // and keep going. Otherwise, we'll require the operator to be passed in.
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // If the column is actually a Closure instance, we will assume the developer
        // wants to begin a nested where statement which is wrapped in parentheses.
        // We will add that Closure to the query and return back out immediately.
        if ($column instanceof Closure && is_null($operator) && is_null($value)) {
            return $this->whereNested($column, $boolean);
        }

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $isSubqueryColumn = $this->isQueryable($column);

        // If the column is a queryable instance or a Closure with an operator or value, we will
        // assume the developer wants to run a subquery and then compare the result
        // of that subquery with the given value that was provided to the method.
        if ($isSubqueryColumn) {
            // Emit subquery null checks directly so literal arrows in subquery SQL are not parsed as JSON selectors.
            if (is_null($value)) {
                $suffix = in_array($operator, ['=', '<=>'], true) ? ') is null' : ') is not null';
                [$sub, $bindings] = $this->createSubExpression($column, '(', $suffix);

                return $this->whereRaw($sub, $bindings, $boolean);
            }

            [$column, $bindings] = $this->createSubExpression($column, '(', ')');
            $this->addBinding($bindings, 'where');
        }

        // If the value is a Closure, it means the developer is performing an entire
        // sub-select within the query and we will need to compile the sub-select
        // within the where clause to get the appropriate query record results.
        if ($this->isQueryable($value)) {
            return $this->whereSub($column, $operator, $value, $boolean);
        }

        // If the value is "null", we will just assume the developer wants to add a
        // where null clause to the query. So, we will allow a short-cut here to
        // that method for convenience so the developer doesn't have to check.
        if (is_null($value)) {
            return $this->whereNull($column, $boolean, ! in_array($operator, ['=', '<=>'], true));
        }

        $type = 'Basic';

        // If the column is making a JSON reference we'll check to see if the value
        // is a boolean. If it is, we'll add the raw boolean string as an actual
        // value to the query to ensure this is properly handled by the query.
        if (! $isSubqueryColumn && is_bool($value) && str_contains(
            $column instanceof ExpressionContract ? $this->grammar->getValue($column) : $column,
            '->'
        )) {
            $value = new Expression($value ? 'true' : 'false');

            if (is_string($column)) {
                $type = 'JsonBoolean';
            }
        }

        if ($this->isBitwiseOperator($operator)) {
            $type = 'Bitwise';
        }

        // JSON booleans need their driver's casts before applying null-safe equality.
        if ($operator === '<=>' && $type !== 'JsonBoolean') {
            $type = 'NullSafeEquals';
        }

        // Now that we are working with just a simple query we can put the elements
        // in our array and add the query binding to our array of bindings that
        // will be bound to each SQL statements when it is finally executed.
        $this->wheres[] = [
            'type' => $type, 'column' => $column, 'operator' => $operator, 'value' => $value, 'boolean' => $boolean,
        ];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding($this->flattenValue($value), 'where');
        }

        return $this;
    }

    /**
     * Add an array of "where" clauses to the query.
     *
     * @param array<array-key, mixed> $column
     * @return $this
     */
    protected function addArrayOfWheres(array $column, string $boolean, string $method = 'where'): static
    {
        return $this->whereNested(function ($query) use ($column, $method, $boolean) {
            foreach ($column as $key => $value) {
                if (is_int($key) && is_array($value)) {
                    $query->{$method}(...array_values($value), boolean: $boolean);
                } else {
                    $query->{$method}((string) $key, '=', $value, $boolean);
                }
            }
        }, $boolean);
    }

    /**
     * Prepare the value and operator for a where clause.
     *
     * @return array{mixed, mixed}
     *
     * @throws InvalidArgumentException
     */
    public function prepareValueAndOperator(mixed $value, mixed $operator, bool $useDefault = false): array
    {
        if ($useDefault) {
            return [$operator, '='];
        }
        if ($this->invalidOperatorAndValue($operator, $value)) {
            throw new InvalidArgumentException('Illegal operator and value combination.');
        }

        return [$value, $operator];
    }

    /**
     * Determine if the given operator and value combination is legal.
     *
     * Prevents using Null values with invalid operators.
     */
    protected function invalidOperatorAndValue(mixed $operator, mixed $value): bool
    {
        return is_null($value) && in_array($operator, $this->operators)
             && ! in_array($operator, ['=', '<=>', '<>', '!=']);
    }

    /**
     * Determine if the given operator is supported.
     */
    protected function invalidOperator(mixed $operator): bool
    {
        if (! is_string($operator)) {
            return true;
        }

        $operator = strtolower($operator);

        return ! in_array($operator, $this->operators, true)
            && ! in_array($operator, $this->grammar->getOperators(), true);
    }

    /**
     * Determine if the operator is a bitwise operator.
     */
    protected function isBitwiseOperator(string $operator): bool
    {
        $operator = strtolower($operator);

        return in_array($operator, $this->bitwiseOperators, true)
            || in_array($operator, $this->grammar->getBitwiseOperators(), true);
    }

    /**
     * Add an "or where" clause to the query.
     *
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|array<array-key, mixed>|string $column
     * @return $this
     */
    public function orWhere(Closure|self|EloquentBuilder|Relation|ExpressionContract|array|string $column, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->where($column, $operator, $value, 'or');
    }

    /**
     * Add a basic "where not" clause to the query.
     *
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|array<array-key, mixed>|string $column
     * @return $this
     */
    public function whereNot(Closure|self|EloquentBuilder|Relation|ExpressionContract|array|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        if (is_array($column)) {
            return $this->whereNested(function ($query) use ($column, $operator, $value, $boolean) {
                $query->where($column, $operator, $value, $boolean);
            }, $boolean . ' not');
        }

        return $this->where($column, $operator, $value, $boolean . ' not');
    }

    /**
     * Add an "or where not" clause to the query.
     *
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|array<array-key, mixed>|string $column
     * @return $this
     */
    public function orWhereNot(Closure|self|EloquentBuilder|Relation|ExpressionContract|array|string $column, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereNot($column, $operator, $value, 'or');
    }

    /**
     * Add a "where" clause comparing two columns to the query.
     *
     * @param array<array-key, mixed>|ExpressionContract|string $first
     * @return $this
     */
    public function whereColumn(ExpressionContract|string|array $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null, string $boolean = 'and'): static
    {
        // If the column is an array, we will assume it is an array of key-value pairs
        // and can add them each as a where clause. We will maintain the boolean we
        // received when the method was called and pass it into the nested where.
        if (is_array($first)) {
            return $this->addArrayOfWheres($first, $boolean, 'whereColumn');
        }

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$second, $operator] = [$operator, '='];
        }

        // Finally, we will add this where clause into this array of clauses that we
        // are building for the query. All of them will be compiled via a grammar
        // once the query is about to be executed and run against the database.
        $type = 'Column';

        $this->wheres[] = [
            'type' => $type, 'first' => $first, 'operator' => $operator, 'second' => $second, 'boolean' => $boolean,
        ];

        return $this;
    }

    /**
     * Add an "or where" clause comparing two columns to the query.
     *
     * @param array<array-key, mixed>|ExpressionContract|string $first
     * @return $this
     */
    public function orWhereColumn(ExpressionContract|string|array $first, ExpressionContract|string|null $operator = null, ExpressionContract|string|null $second = null): static
    {
        return $this->whereColumn($first, $operator, $second, 'or');
    }

    /**
     * Add a vector similarity clause to the query, filtering by minimum similarity and ordering by similarity.
     *
     * @param array<int, float>|Arrayable<array<int, float>>|Collection<int, float>|string $vector
     * @param float $minSimilarity A value between 0.0 and 1.0, where 1.0 is identical.
     * @return $this
     *
     * @throws JsonException
     */
    public function whereVectorSimilarTo(ExpressionContract|string $column, Collection|Arrayable|array|string $vector, float $minSimilarity = 0.6, bool $order = true): static
    {
        $this->ensureConnectionSupportsVectors();

        if (is_string($vector)) {
            $vector = (new Stringable($vector))->toEmbeddings(cache: true);
        }

        $this->whereVectorDistanceLessThan($column, $vector, 1 - $minSimilarity);

        if ($order) {
            $this->orderByVectorDistance($column, $vector);
        }

        return $this;
    }

    /**
     * Add a vector distance "where" clause to the query.
     *
     * @param array<int, float>|Arrayable<array<int, float>>|Collection<int, float>|string $vector
     * @return $this
     *
     * @throws JsonException
     */
    public function whereVectorDistanceLessThan(ExpressionContract|string $column, Collection|Arrayable|array|string $vector, float $maxDistance, string $boolean = 'and'): static
    {
        $this->ensureConnectionSupportsVectors();

        if (is_string($vector)) {
            $vector = (new Stringable($vector))->toEmbeddings(cache: true);
        }

        return $this->whereRaw(
            "{$this->getGrammar()->compileVectorDistanceExpression($column)} <= ?",
            [
                json_encode(
                    $vector instanceof Arrayable
                        ? $vector->toArray()
                        : $vector,
                    flags: JSON_THROW_ON_ERROR
                ),
                $maxDistance,
            ],
            $boolean
        );
    }

    /**
     * Add a vector distance "or where" clause to the query.
     *
     * @param array<int, float>|Arrayable<array<int, float>>|Collection<int, float>|string $vector
     * @return $this
     *
     * @throws JsonException
     */
    public function orWhereVectorDistanceLessThan(ExpressionContract|string $column, Collection|Arrayable|array|string $vector, float $maxDistance): static
    {
        return $this->whereVectorDistanceLessThan($column, $vector, $maxDistance, 'or');
    }

    /**
     * Add a raw "where" clause to the query.
     *
     * @return $this
     */
    public function whereRaw(ExpressionContract|string $sql, mixed $bindings = [], string $boolean = 'and'): static
    {
        $this->wheres[] = ['type' => 'raw', 'sql' => $sql, 'boolean' => $boolean];

        $this->addBinding((array) $bindings, 'where');

        return $this;
    }

    /**
     * Add a raw "or where" clause to the query.
     *
     * @return $this
     */
    public function orWhereRaw(ExpressionContract|string $sql, mixed $bindings = []): static
    {
        return $this->whereRaw($sql, $bindings, 'or');
    }

    /**
     * Add a "where binary" clause to the query.
     *
     * @return $this
     */
    public function whereBinary(ExpressionContract|string $column, string $value, string $boolean = 'and', bool $not = false): static
    {
        $type = 'Binary';

        $this->wheres[] = compact('type', 'column', 'value', 'boolean', 'not');

        $this->addBinding($value);

        return $this;
    }

    /**
     * Add an "or where binary" clause to the query.
     *
     * @return $this
     */
    public function orWhereBinary(ExpressionContract|string $column, string $value): static
    {
        return $this->whereBinary($column, $value, 'or');
    }

    /**
     * Add a "where not binary" clause to the query.
     *
     * @return $this
     */
    public function whereNotBinary(ExpressionContract|string $column, string $value, string $boolean = 'and'): static
    {
        return $this->whereBinary($column, $value, $boolean, true);
    }

    /**
     * Add an "or where not binary" clause to the query.
     *
     * @return $this
     */
    public function orWhereNotBinary(ExpressionContract|string $column, string $value): static
    {
        return $this->whereNotBinary($column, $value, 'or');
    }

    /**
     * Add a "where like" clause to the query.
     *
     * @return $this
     */
    public function whereLike(ExpressionContract|string $column, string $value, bool $caseSensitive = false, string $boolean = 'and', bool $not = false): static
    {
        $type = 'Like';

        $this->wheres[] = ['type' => $type, 'column' => $column, 'value' => $value, 'caseSensitive' => $caseSensitive, 'boolean' => $boolean, 'not' => $not];

        if (method_exists($this->grammar, 'prepareWhereLikeBinding')) {
            $value = $this->grammar->prepareWhereLikeBinding($value, $caseSensitive);
        }

        $this->addBinding($value);

        return $this;
    }

    /**
     * Add an "or where like" clause to the query.
     *
     * @return $this
     */
    public function orWhereLike(ExpressionContract|string $column, string $value, bool $caseSensitive = false): static
    {
        return $this->whereLike($column, $value, $caseSensitive, 'or', false);
    }

    /**
     * Add a "where not like" clause to the query.
     *
     * @return $this
     */
    public function whereNotLike(ExpressionContract|string $column, string $value, bool $caseSensitive = false, string $boolean = 'and'): static
    {
        return $this->whereLike($column, $value, $caseSensitive, $boolean, true);
    }

    /**
     * Add an "or where not like" clause to the query.
     *
     * @return $this
     */
    public function orWhereNotLike(ExpressionContract|string $column, string $value, bool $caseSensitive = false): static
    {
        return $this->whereNotLike($column, $value, $caseSensitive, 'or');
    }

    /**
     * Add a null-safe equality clause to the query.
     *
     * @return $this
     */
    public function whereNullSafeEquals(ExpressionContract|string $column, mixed $value, string $boolean = 'and'): static
    {
        if (is_bool($value) && is_string($column) && str_contains($column, '->')) {
            return $this->where($column, '<=>', $value, $boolean);
        }

        $type = 'NullSafeEquals';

        $this->wheres[] = ['type' => $type, 'column' => $column, 'value' => $value, 'boolean' => $boolean];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding($this->flattenValue($value), 'where');
        }

        return $this;
    }

    /**
     * Add an "or" null-safe equality clause to the query.
     *
     * @return $this
     */
    public function orWhereNullSafeEquals(ExpressionContract|string $column, mixed $value): static
    {
        return $this->whereNullSafeEquals($column, $value, 'or');
    }

    /**
     * Add a "where in" clause to the query.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function whereIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        $type = $not ? 'NotIn' : 'In';

        // If the value is a query builder instance we will assume the developer wants to
        // look for any values that exist within this given query. So, we will add the
        // query accordingly so that this query is properly executed when it is run.
        if ($this->isQueryable($values)) {
            [$query, $bindings] = $this->createSubExpression($values);

            $this->wheres[] = ['type' => $type, 'column' => $column, 'values' => [$query], 'boolean' => $boolean];

            return $this->addBinding($bindings, 'where');
        }

        // Next, if the value is Arrayable we need to cast it to its raw array form so we
        // have the underlying array value instead of an Arrayable object which is not
        // able to be added as a binding, etc. We will then add to the wheres array.
        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        // Unlike Laravel, check each nested entry at full depth and unwrap accepted singletons once so
        // empty wrappers cannot mask multi-value lists and wrapped expressions or lazy collections stay intact.
        foreach ($values as $value) {
            if (is_array($value) || $value instanceof Enumerable) {
                foreach ($values as $key => $nested) {
                    if (is_array($nested) || $nested instanceof Enumerable) {
                        $flattened = Arr::flatten([$nested]);

                        if (count($flattened) !== 1) {
                            throw new InvalidArgumentException('Nested arrays may not be passed to whereIn method.');
                        }

                        $values[$key] = $flattened[0];
                    }
                }

                break;
            }
        }

        if (is_string($column) && str_contains($column, '->') && array_any($values, static fn (mixed $value): bool => is_bool($value))) {
            $booleans = [];
            $others = [];

            // Unlike Laravel, keep JSON booleans separate from scalar bindings so
            // membership follows the driver's native boolean-comparison semantics.
            foreach ($values as $value) {
                if (is_bool($value)) {
                    $booleans[(int) $value] = $value;
                } else {
                    $others[] = $value;
                }
            }

            $values = $others;
            $this->wheres[] = ['type' => 'JsonBooleanIn', 'column' => $column, 'values' => $values, 'booleans' => array_values($booleans), 'boolean' => $boolean, 'not' => $not];
        } else {
            $this->wheres[] = ['type' => $type, 'column' => $column, 'values' => $values, 'boolean' => $boolean];
        }

        // Finally, we'll add a binding for each value unless that value is an expression
        // in which case we will just skip over it since it will be the query as a raw
        // string and not as a parameterized place-holder to be replaced by the PDO.
        $this->addBinding($this->cleanBindings($values), 'where');

        return $this;
    }

    /**
     * Add an "or where in" clause to the query.
     *
     * @return $this
     */
    public function orWhereIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->whereIn($column, $values, 'or');
    }

    /**
     * Add a "where not in" clause to the query.
     *
     * @return $this
     */
    public function whereNotIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and'): static
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    /**
     * Add an "or where not in" clause to the query.
     *
     * @return $this
     */
    public function orWhereNotIn(ExpressionContract|string $column, mixed $values): static
    {
        return $this->whereNotIn($column, $values, 'or');
    }

    /**
     * Add a "where in raw" clause for integer values to the query.
     *
     * @param array<array-key, mixed>|Arrayable $values
     * @return $this
     */
    public function whereIntegerInRaw(string $column, Arrayable|array $values, string $boolean = 'and', bool $not = false): static
    {
        $type = $not ? 'NotInRaw' : 'InRaw';

        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        $integers = [];
        $index = 0;

        // Each value keeps the position it has among all values, nulls included, as flattening
        // and then dropping the nulls leaves it.
        foreach ($values as $value) {
            if (is_array($value) || $value instanceof Enumerable) {
                foreach (Arr::flatten($value instanceof Enumerable ? $value->all() : $value) as $nested) {
                    if ($nested !== null) {
                        $integers[$index] = is_int($nested) ? $nested : (int) ($nested instanceof BaseStringable ? (string) $nested : enum_value($nested));
                    }

                    ++$index;
                }

                continue;
            }

            if ($value !== null) {
                $integers[$index] = is_int($value) ? $value : (int) ($value instanceof BaseStringable ? (string) $value : enum_value($value));
            }

            ++$index;
        }

        $this->wheres[] = ['type' => $type, 'column' => $column, 'values' => $integers, 'boolean' => $boolean];

        return $this;
    }

    /**
     * Add an "or where in raw" clause for integer values to the query.
     *
     * @param array<array-key, mixed>|Arrayable $values
     * @return $this
     */
    public function orWhereIntegerInRaw(string $column, Arrayable|array $values): static
    {
        return $this->whereIntegerInRaw($column, $values, 'or');
    }

    /**
     * Add a "where not in raw" clause for integer values to the query.
     *
     * @param array<array-key, mixed>|Arrayable $values
     * @return $this
     */
    public function whereIntegerNotInRaw(string $column, Arrayable|array $values, string $boolean = 'and'): static
    {
        return $this->whereIntegerInRaw($column, $values, $boolean, true);
    }

    /**
     * Add an "or where not in raw" clause for integer values to the query.
     *
     * @param array<array-key, mixed>|Arrayable $values
     * @return $this
     */
    public function orWhereIntegerNotInRaw(string $column, Arrayable|array $values): static
    {
        return $this->whereIntegerNotInRaw($column, $values, 'or');
    }

    /**
     * Add a "where null" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     * @return $this
     */
    public function whereNull(string|array|ExpressionContract $columns, string $boolean = 'and', bool $not = false): static
    {
        $type = $not ? 'NotNull' : 'Null';

        foreach (Arr::wrap($columns) as $column) {
            $this->wheres[] = ['type' => $type, 'column' => $column, 'boolean' => $boolean];
        }

        return $this;
    }

    /**
     * Add an "or where null" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $column
     * @return $this
     */
    public function orWhereNull(string|array|ExpressionContract $column): static
    {
        return $this->whereNull($column, 'or');
    }

    /**
     * Add a "where not null" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $columns
     * @return $this
     */
    public function whereNotNull(string|array|ExpressionContract $columns, string $boolean = 'and'): static
    {
        return $this->whereNull($columns, $boolean, true);
    }

    /**
     * Add a "where between" statement to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function whereBetween(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values, string $boolean = 'and', bool $not = false): static
    {
        $type = 'between';

        if ($this->isQueryable($column)) {
            [$sub, $bindings] = $this->createSubExpression($column, '(', ')');

            return $this->addBinding($bindings, 'where')
                ->whereBetween($sub, $values, $boolean, $not);
        }

        if ($values instanceof DatePeriod) {
            $values = $this->resolveDatePeriodBounds($values);
        }

        // Keep only the two bounds the grammar compiles, so a raw bound never shifts the bindings that follow it.
        $values = array_slice(Arr::flatten($values), 0, 2);

        $this->wheres[] = ['type' => $type, 'column' => $column, 'values' => $values, 'boolean' => $boolean, 'not' => $not];

        $this->addBinding($this->cleanBindings($values), 'where');

        return $this;
    }

    /**
     * Add a "where between" statement using columns to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param array<int, ExpressionContract|string> $values
     * @return $this
     */
    public function whereBetweenColumns(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        $type = 'betweenColumns';

        if ($this->isQueryable($column)) {
            [$sub, $bindings] = $this->createSubExpression($column, '(', ')');

            return $this->addBinding($bindings, 'where')
                ->whereBetweenColumns($sub, $values, $boolean, $not);
        }

        $this->wheres[] = ['type' => $type, 'column' => $column, 'values' => $values, 'boolean' => $boolean, 'not' => $not];

        return $this;
    }

    /**
     * Add an "or where between" statement to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function orWhereBetween(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values): static
    {
        return $this->whereBetween($column, $values, 'or');
    }

    /**
     * Add an "or where between" statement using columns to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param array<int, ExpressionContract|string> $values
     * @return $this
     */
    public function orWhereBetweenColumns(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, array $values): static
    {
        return $this->whereBetweenColumns($column, $values, 'or');
    }

    /**
     * Add a "where not between" statement to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function whereNotBetween(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values, string $boolean = 'and'): static
    {
        return $this->whereBetween($column, $values, $boolean, true);
    }

    /**
     * Add a "where not between" statement using columns to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param array<int, ExpressionContract|string> $values
     * @return $this
     */
    public function whereNotBetweenColumns(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, array $values, string $boolean = 'and'): static
    {
        return $this->whereBetweenColumns($column, $values, $boolean, true);
    }

    /**
     * Add an "or where not between" statement to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function orWhereNotBetween(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values): static
    {
        return $this->whereNotBetween($column, $values, 'or');
    }

    /**
     * Add an "or where not between" statement using columns to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param array<int, ExpressionContract|string> $values
     * @return $this
     */
    public function orWhereNotBetweenColumns(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, array $values): static
    {
        return $this->whereNotBetweenColumns($column, $values, 'or');
    }

    /**
     * Add a "where between columns" statement using a value to the query.
     *
     * @param array{ExpressionContract|string, ExpressionContract|string} $columns
     * @return $this
     */
    public function whereValueBetween(mixed $value, array $columns, string $boolean = 'and', bool $not = false): static
    {
        $type = 'valueBetween';
        $value = $this->flattenValue($value);

        $this->wheres[] = ['type' => $type, 'value' => $value, 'columns' => $columns, 'boolean' => $boolean, 'not' => $not];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding($value, 'where');
        }

        return $this;
    }

    /**
     * Add an "or where between columns" statement using a value to the query.
     *
     * @param array{ExpressionContract|string, ExpressionContract|string} $columns
     * @return $this
     */
    public function orWhereValueBetween(mixed $value, array $columns): static
    {
        return $this->whereValueBetween($value, $columns, 'or');
    }

    /**
     * Add a "where not between columns" statement using a value to the query.
     *
     * @param array{ExpressionContract|string, ExpressionContract|string} $columns
     * @return $this
     */
    public function whereValueNotBetween(mixed $value, array $columns, string $boolean = 'and'): static
    {
        return $this->whereValueBetween($value, $columns, $boolean, true);
    }

    /**
     * Add an "or where not between columns" statement using a value to the query.
     *
     * @param array{ExpressionContract|string, ExpressionContract|string} $columns
     * @return $this
     */
    public function orWhereValueNotBetween(mixed $value, array $columns): static
    {
        return $this->whereValueNotBetween($value, $columns, 'or');
    }

    /**
     * Add an "or where not null" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string $column
     * @return $this
     */
    public function orWhereNotNull(array|ExpressionContract|string $column): static
    {
        return $this->whereNotNull($column, 'or');
    }

    /**
     * Add a "where date" statement to the query.
     *
     * @return $this
     */
    public function whereDate(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $value = $this->flattenValue($value);

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d');
        }

        return $this->addDateBasedWhere('Date', $column, $operator, $value, $boolean);
    }

    /**
     * Add an "or where date" statement to the query.
     *
     * @return $this
     */
    public function orWhereDate(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereDate($column, $operator, $value, 'or');
    }

    /**
     * Add a "where time" statement to the query.
     *
     * @return $this
     */
    public function whereTime(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $value = $this->flattenValue($value);

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('H:i:s');
        }

        return $this->addDateBasedWhere('Time', $column, $operator, $value, $boolean);
    }

    /**
     * Add an "or where time" statement to the query.
     *
     * @return $this
     */
    public function orWhereTime(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereTime($column, $operator, $value, 'or');
    }

    /**
     * Add a "where day" statement to the query.
     *
     * @return $this
     */
    public function whereDay(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $value = $this->flattenValue($value);

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('d');
        }

        // Leave expression and driver-owned value objects to their binding/grammar paths.
        if (! is_object($value)) {
            $value = sprintf('%02d', $value);
        }

        return $this->addDateBasedWhere('Day', $column, $operator, $value, $boolean);
    }

    /**
     * Add an "or where day" statement to the query.
     *
     * @return $this
     */
    public function orWhereDay(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereDay($column, $operator, $value, 'or');
    }

    /**
     * Add a "where month" statement to the query.
     *
     * @return $this
     */
    public function whereMonth(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $value = $this->flattenValue($value);

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('m');
        }

        // Leave expression and driver-owned value objects to their binding/grammar paths.
        if (! is_object($value)) {
            $value = sprintf('%02d', $value);
        }

        return $this->addDateBasedWhere('Month', $column, $operator, $value, $boolean);
    }

    /**
     * Add an "or where month" statement to the query.
     *
     * @return $this
     */
    public function orWhereMonth(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereMonth($column, $operator, $value, 'or');
    }

    /**
     * Add a "where year" statement to the query.
     *
     * @return $this
     */
    public function whereYear(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $value = $this->flattenValue($value);

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y');
        }

        return $this->addDateBasedWhere('Year', $column, $operator, $value, $boolean);
    }

    /**
     * Add an "or where year" statement to the query.
     *
     * @return $this
     */
    public function orWhereYear(ExpressionContract|BaseStringable|string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereYear($column, $operator, $value, 'or');
    }

    /**
     * Add a date based (year, month, day, time) statement to the query.
     *
     * @return $this
     */
    protected function addDateBasedWhere(string $type, ExpressionContract|BaseStringable|string $column, string $operator, mixed $value, string $boolean = 'and'): static
    {
        // The grammars wrap only expressions and strings.
        $column = $column instanceof ExpressionContract ? $column : (string) $column;

        $this->wheres[] = ['column' => $column, 'type' => $type, 'boolean' => $boolean, 'operator' => $operator, 'value' => $value];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding($value, 'where');
        }

        return $this;
    }

    /**
     * Add a nested "where" statement to the query.
     *
     * @return $this
     */
    public function whereNested(Closure $callback, string $boolean = 'and'): static
    {
        $callback($query = $this->forNestedWhere());

        return $this->addNestedWhereQuery($query, $boolean);
    }

    /**
     * Create a new query instance for nested where condition.
     */
    public function forNestedWhere(): static
    {
        $query = $this->newQuery();
        $query->copyFromClause($this);

        return $query;
    }

    /**
     * Add another query builder as a nested where to the query builder.
     *
     * @return $this
     */
    public function addNestedWhereQuery(self $query, string $boolean = 'and'): static
    {
        if (count($query->wheres)) {
            $type = 'Nested';

            $this->wheres[] = ['type' => $type, 'query' => $query, 'boolean' => $boolean];

            $this->addBinding($query->getRawBindings()['where'], 'where');
        }

        return $this;
    }

    /**
     * Add a full sub-select to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>  $callback
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    protected function whereSub(ExpressionContract|string $column, string $operator, Closure|self|EloquentBuilder|Relation $callback, string $boolean): static
    {
        $type = 'Sub';

        if ($callback instanceof Closure) {
            // Once we have the query instance we can simply execute it so it can add all
            // of the sub-select's conditions to itself, and then we can cache it off
            // in the array of where clauses for the "main" parent query instance.
            $callback($query = $this->forSubQuery());
        } else {
            $query = $callback instanceof self ? $callback : $callback->toBase();
        }

        $query = $this->prepareQueryForEmbedding($query);

        $this->wheres[] = [
            'type' => $type, 'column' => $column, 'operator' => $operator, 'query' => $query, 'boolean' => $boolean,
        ];

        $this->addBinding($query->getBindings(), 'where');

        return $this;
    }

    /**
     * Add an "exists" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>  $callback
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function whereExists(Closure|self|EloquentBuilder $callback, string $boolean = 'and', bool $not = false): static
    {
        if ($callback instanceof Closure) {
            $query = $this->forSubQuery();

            // Similar to the sub-select clause, we will create a new query instance so
            // the developer may cleanly specify the entire exists query and we will
            // compile the whole thing in the grammar and insert it into the SQL.
            $callback($query);
        } else {
            $query = $callback instanceof EloquentBuilder ? $callback->toBase() : $callback;
        }

        return $this->addWhereExistsQuery($query, $boolean, $not);
    }

    /**
     * Add an "or where exists" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>  $callback
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function orWhereExists(Closure|self|EloquentBuilder $callback, bool $not = false): static
    {
        return $this->whereExists($callback, 'or', $not);
    }

    /**
     * Add a "where not exists" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>  $callback
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function whereNotExists(Closure|self|EloquentBuilder $callback, string $boolean = 'and'): static
    {
        return $this->whereExists($callback, $boolean, true);
    }

    /**
     * Add an "or where not exists" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>  $callback
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function orWhereNotExists(Closure|self|EloquentBuilder $callback): static
    {
        return $this->orWhereExists($callback, true);
    }

    /**
     * Add an "exists" clause to the query.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function addWhereExistsQuery(self $query, string $boolean = 'and', bool $not = false): static
    {
        $query = $this->prepareQueryForEmbedding($query);

        $type = $not ? 'NotExists' : 'Exists';

        $this->wheres[] = ['type' => $type, 'query' => $query, 'boolean' => $boolean];

        $this->addBinding($query->getBindings(), 'where');

        return $this;
    }

    /**
     * Add a where condition using row values.
     *
     * @param array<array-key, ExpressionContract|string> $columns
     * @param array<array-key, mixed> $values
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function whereRowValues(array $columns, string $operator, array $values, string $boolean = 'and'): static
    {
        if (count($columns) !== count($values)) {
            throw new InvalidArgumentException('The number of columns must match the number of values');
        }

        if ($this->invalidOperator($operator)) {
            throw new InvalidArgumentException('Invalid operator passed to whereRowValues method.');
        }

        $type = 'RowValues';

        $this->wheres[] = ['type' => $type, 'columns' => $columns, 'operator' => $operator, 'values' => $values, 'boolean' => $boolean];

        $this->addBinding($this->cleanBindings($values));

        return $this;
    }

    /**
     * Adds an or where condition using row values.
     *
     * @param array<array-key, ExpressionContract|string> $columns
     * @param array<array-key, mixed> $values
     * @return $this
     */
    public function orWhereRowValues(array $columns, string $operator, array $values): static
    {
        return $this->whereRowValues($columns, $operator, $values, 'or');
    }

    /**
     * Add a "where JSON contains" clause to the query.
     *
     * @return $this
     */
    public function whereJsonContains(string $column, mixed $value, string $boolean = 'and', bool $not = false): static
    {
        $type = 'JsonContains';

        $this->wheres[] = ['type' => $type, 'column' => $column, 'value' => $value, 'boolean' => $boolean, 'not' => $not];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding($this->grammar->prepareBindingForJsonContains($value));
        }

        return $this;
    }

    /**
     * Add an "or where JSON contains" clause to the query.
     *
     * @return $this
     */
    public function orWhereJsonContains(string $column, mixed $value): static
    {
        return $this->whereJsonContains($column, $value, 'or');
    }

    /**
     * Add a "where JSON not contains" clause to the query.
     *
     * @return $this
     */
    public function whereJsonDoesntContain(string $column, mixed $value, string $boolean = 'and'): static
    {
        return $this->whereJsonContains($column, $value, $boolean, true);
    }

    /**
     * Add an "or where JSON not contains" clause to the query.
     *
     * @return $this
     */
    public function orWhereJsonDoesntContain(string $column, mixed $value): static
    {
        return $this->whereJsonDoesntContain($column, $value, 'or');
    }

    /**
     * Add a "where JSON overlaps" clause to the query.
     *
     * @return $this
     */
    public function whereJsonOverlaps(string $column, mixed $value, string $boolean = 'and', bool $not = false): static
    {
        $type = 'JsonOverlaps';

        $this->wheres[] = ['type' => $type, 'column' => $column, 'value' => $value, 'boolean' => $boolean, 'not' => $not];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding($this->grammar->prepareBindingForJsonContains($value));
        }

        return $this;
    }

    /**
     * Add an "or where JSON overlaps" clause to the query.
     *
     * @return $this
     */
    public function orWhereJsonOverlaps(string $column, mixed $value): static
    {
        return $this->whereJsonOverlaps($column, $value, 'or');
    }

    /**
     * Add a "where JSON not overlap" clause to the query.
     *
     * @return $this
     */
    public function whereJsonDoesntOverlap(string $column, mixed $value, string $boolean = 'and'): static
    {
        return $this->whereJsonOverlaps($column, $value, $boolean, true);
    }

    /**
     * Add an "or where JSON not overlap" clause to the query.
     *
     * @return $this
     */
    public function orWhereJsonDoesntOverlap(string $column, mixed $value): static
    {
        return $this->whereJsonDoesntOverlap($column, $value, 'or');
    }

    /**
     * Add a clause that determines if a JSON path exists to the query.
     *
     * @return $this
     */
    public function whereJsonContainsKey(string $column, string $boolean = 'and', bool $not = false): static
    {
        $type = 'JsonContainsKey';

        $this->wheres[] = ['type' => $type, 'column' => $column, 'boolean' => $boolean, 'not' => $not];

        return $this;
    }

    /**
     * Add an "or" clause that determines if a JSON path exists to the query.
     *
     * @return $this
     */
    public function orWhereJsonContainsKey(string $column): static
    {
        return $this->whereJsonContainsKey($column, 'or');
    }

    /**
     * Add a clause that determines if a JSON path does not exist to the query.
     *
     * @return $this
     */
    public function whereJsonDoesntContainKey(string $column, string $boolean = 'and'): static
    {
        return $this->whereJsonContainsKey($column, $boolean, true);
    }

    /**
     * Add an "or" clause that determines if a JSON path does not exist to the query.
     *
     * @return $this
     */
    public function orWhereJsonDoesntContainKey(string $column): static
    {
        return $this->whereJsonDoesntContainKey($column, 'or');
    }

    /**
     * Add a "where JSON length" clause to the query.
     *
     * @return $this
     */
    public function whereJsonLength(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        $type = 'JsonLength';

        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $this->wheres[] = ['type' => $type, 'column' => $column, 'operator' => $operator, 'value' => $value, 'boolean' => $boolean];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding((int) $this->flattenValue($value));
        }

        return $this;
    }

    /**
     * Add an "or where JSON length" clause to the query.
     *
     * @return $this
     */
    public function orWhereJsonLength(string $column, mixed $operator, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereJsonLength($column, $operator, $value, 'or');
    }

    /**
     * Handles dynamic "where" clauses to the query.
     *
     * @param array<int, mixed> $parameters
     * @return $this
     */
    public function dynamicWhere(string $method, array $parameters): static
    {
        $finder = substr($method, 5);

        $segments = preg_split(
            '/(And|Or)(?=[A-Z])/',
            $finder,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );

        // The connector variable will determine which connector will be used for the
        // query condition. We will change it as we come across new boolean values
        // in the dynamic method strings, which could contain a number of these.
        $connector = 'and';

        $index = 0;

        // @phpstan-ignore foreach.nonIterable (preg_split with this fixed pattern returns a list)
        foreach ($segments as $segment) {
            // If the segment is not a boolean connector, we can assume it is a column's name
            // and we will add it to the query as a new constraint as a where clause, then
            // we can keep iterating through the dynamic method string's segments again.
            if ($segment !== 'And' && $segment !== 'Or') {
                $this->addDynamic($segment, $connector, $parameters, $index);

                ++$index;
            }

            // Otherwise, we will store the connector so we know how the next where clause we
            // find in the query should be connected to the previous ones, meaning we will
            // have the proper boolean connector to connect the next where clause found.
            else {
                $connector = $segment;
            }
        }

        return $this;
    }

    /**
     * Add a single dynamic "where" clause statement to the query.
     *
     * @param array<int, mixed> $parameters
     */
    protected function addDynamic(string $segment, string $connector, array $parameters, int $index): void
    {
        // Once we have parsed out the columns and formatted the boolean operators we
        // are ready to add it to this query as a where clause just like any other
        // clause on the query. Then we'll increment the parameter index values.
        $bool = strtolower($connector);

        $this->where(StrCache::snake($segment), '=', $parameters[$index], $bool);
    }

    /**
     * Add a "where fulltext" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|string $columns
     * @param array<string, mixed> $options
     * @return $this
     */
    public function whereFullText(string|array $columns, string $value, array $options = [], string $boolean = 'and'): static
    {
        $type = 'Fulltext';

        $columns = (array) $columns;

        $this->wheres[] = ['type' => $type, 'columns' => $columns, 'value' => $value, 'options' => $options, 'boolean' => $boolean];

        $this->addBinding($value);

        return $this;
    }

    /**
     * Add an "or where fulltext" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|string $columns
     * @param array<string, mixed> $options
     * @return $this
     */
    public function orWhereFullText(string|array $columns, string $value, array $options = []): static
    {
        return $this->whereFullText($columns, $value, $options, 'or');
    }

    /**
     * Add a "where" clause to the query for multiple columns with "and" conditions between them.
     *
     * @param array<Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string> $columns
     * @return $this
     */
    public function whereAll(array $columns, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        $this->whereNested(function ($query) use ($columns, $operator, $value) {
            foreach ($columns as $column) {
                $query->where($column, $operator, $value, 'and');
            }
        }, $boolean);

        return $this;
    }

    /**
     * Add an "or where" clause to the query for multiple columns with "and" conditions between them.
     *
     * @param array<Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string> $columns
     * @return $this
     */
    public function orWhereAll(array $columns, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereAll($columns, $operator, $value, 'or');
    }

    /**
     * Add a "where" clause to the query for multiple columns with "or" conditions between them.
     *
     * @param array<Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string> $columns
     * @return $this
     */
    public function whereAny(array $columns, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        $this->whereNested(function ($query) use ($columns, $operator, $value) {
            foreach ($columns as $column) {
                $query->where($column, $operator, $value, 'or');
            }
        }, $boolean);

        return $this;
    }

    /**
     * Add an "or where" clause to the query for multiple columns with "or" conditions between them.
     *
     * @param array<Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string> $columns
     * @return $this
     */
    public function orWhereAny(array $columns, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereAny($columns, $operator, $value, 'or');
    }

    /**
     * Add a "where not" clause to the query for multiple columns where none of the conditions should be true.
     *
     * @param array<Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string> $columns
     * @return $this
     */
    public function whereNone(array $columns, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereAny($columns, $operator, $value, $boolean . ' not');
    }

    /**
     * Add an "or where not" clause to the query for multiple columns where none of the conditions should be true.
     *
     * @param array<Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string> $columns
     * @return $this
     */
    public function orWhereNone(array $columns, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->whereNone($columns, $operator, $value, 'or');
    }

    /**
     * Add a "group by" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|ExpressionContract|string ...$groups
     * @return $this
     */
    public function groupBy(array|ExpressionContract|string ...$groups): static
    {
        foreach ($groups as $group) {
            $this->groups = array_merge(
                (array) $this->groups,
                Arr::wrap($group)
            );
        }

        return $this;
    }

    /**
     * Add a raw "groupBy" clause to the query.
     *
     * @param array<array-key, mixed> $bindings
     * @return $this
     */
    public function groupByRaw(ExpressionContract|string $sql, array $bindings = []): static
    {
        $this->groups[] = $sql instanceof ExpressionContract ? $sql : new Expression($sql);

        $this->addBinding($bindings, 'groupBy');

        return $this;
    }

    /**
     * Add a "having" clause to the query.
     *
     * @return $this
     */
    public function having(
        ExpressionContract|Closure|string $column,
        mixed $operator = null,
        mixed $value = null,
        string $boolean = 'and',
    ): static {
        $type = 'Basic';

        if ($column instanceof ConditionExpression) {
            $type = 'Expression';

            $this->havings[] = ['type' => $type, 'column' => $column, 'boolean' => $boolean];

            return $this;
        }

        // Here we will make some assumptions about the operator. If only 2 values are
        // passed to the method, we will assume that the operator is an equals sign
        // and keep going. Otherwise, we'll require the operator to be passed in.
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        if ($column instanceof Closure && is_null($operator)) {
            return $this->havingNested($column, $boolean);
        }

        // If the given operator is not found in the list of valid operators we will
        // assume that the developer is just short-cutting the '=' operators and
        // we will set the operators to '=' and set the values appropriately.
        if (is_null($operator)) {
            $operator = '=';
        } elseif ($this->invalidOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        if ($this->isBitwiseOperator($operator)) {
            $type = 'Bitwise';
        }

        $this->havings[] = ['type' => $type, 'column' => $column, 'operator' => $operator, 'value' => $value, 'boolean' => $boolean];

        if (! $value instanceof ExpressionContract) {
            $this->addBinding($this->flattenValue($value), 'having');
        }

        return $this;
    }

    /**
     * Add an "or having" clause to the query.
     *
     * @return $this
     */
    public function orHaving(
        ExpressionContract|Closure|string $column,
        mixed $operator = null,
        mixed $value = null,
    ): static {
        [$value, $operator] = $this->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        return $this->having($column, $operator, $value, 'or');
    }

    /**
     * Add a nested "having" statement to the query.
     *
     * @return $this
     */
    public function havingNested(Closure $callback, string $boolean = 'and'): static
    {
        $callback($query = $this->forNestedWhere());

        return $this->addNestedHavingQuery($query, $boolean);
    }

    /**
     * Add another query builder as a nested having to the query builder.
     *
     * @return $this
     */
    public function addNestedHavingQuery(self $query, string $boolean = 'and'): static
    {
        if (! empty($query->havings)) {
            $type = 'Nested';

            $this->havings[] = ['type' => $type, 'query' => $query, 'boolean' => $boolean];

            $this->addBinding($query->getRawBindings()['having'], 'having');
        }

        return $this;
    }

    /**
     * Add a "having null" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|string $columns
     * @return $this
     */
    public function havingNull(array|string $columns, string $boolean = 'and', bool $not = false): static
    {
        $type = $not ? 'NotNull' : 'Null';

        foreach (Arr::wrap($columns) as $column) {
            $this->havings[] = ['type' => $type, 'column' => $column, 'boolean' => $boolean];
        }

        return $this;
    }

    /**
     * Add an "or having null" clause to the query.
     *
     * @return $this
     */
    public function orHavingNull(string $column): static
    {
        return $this->havingNull($column, 'or');
    }

    /**
     * Add a "having not null" clause to the query.
     *
     * @param array<array-key, ExpressionContract|string>|string $columns
     * @return $this
     */
    public function havingNotNull(array|string $columns, string $boolean = 'and'): static
    {
        return $this->havingNull($columns, $boolean, true);
    }

    /**
     * Add an "or having not null" clause to the query.
     *
     * @return $this
     */
    public function orHavingNotNull(string $column): static
    {
        return $this->havingNotNull($column, 'or');
    }

    /**
     * Add a "having between" clause to the query.
     *
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function havingBetween(string $column, iterable $values, string $boolean = 'and', bool $not = false): static
    {
        $type = 'between';

        if ($values instanceof DatePeriod) {
            $values = $this->resolveDatePeriodBounds($values);
        }

        // Keep only the two bounds the grammar compiles, so a raw bound never shifts the bindings that follow it.
        $values = array_slice(Arr::flatten($values), 0, 2);

        $this->havings[] = ['type' => $type, 'column' => $column, 'values' => $values, 'boolean' => $boolean, 'not' => $not];

        $this->addBinding($this->cleanBindings($values), 'having');

        return $this;
    }

    /**
     * Add a "having not between" clause to the query.
     *
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function havingNotBetween(string $column, iterable $values, string $boolean = 'and'): static
    {
        return $this->havingBetween($column, $values, $boolean, true);
    }

    /**
     * Add an "or having between" clause to the query.
     *
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function orHavingBetween(string $column, iterable $values): static
    {
        return $this->havingBetween($column, $values, 'or');
    }

    /**
     * Add an "or having not between" clause to the query.
     *
     * @param iterable<array-key, mixed> $values
     * @return $this
     */
    public function orHavingNotBetween(string $column, iterable $values): static
    {
        return $this->havingBetween($column, $values, 'or', true);
    }

    /**
     * Resolve the start and end dates from a DatePeriod.
     *
     * @param DatePeriod<DateTimeInterface, null|DateTimeInterface, null|int> $period
     * @return array{DateTimeInterface, DateTimeInterface}
     */
    protected function resolveDatePeriodBounds(DatePeriod $period): array
    {
        [$start, $end] = [$period->getStartDate(), $period->getEndDate()];

        if ($end === null) {
            $end = clone $start;
            $recurrences = $period->getRecurrences();

            for ($i = 0; $i < $recurrences; ++$i) {
                $end = $end->add($period->getDateInterval());
            }
        }

        return [$start, $end];
    }

    /**
     * Add a raw "having" clause to the query.
     *
     * @param array<array-key, mixed> $bindings
     * @return $this
     */
    public function havingRaw(string $sql, array $bindings = [], string $boolean = 'and'): static
    {
        $type = 'Raw';

        $this->havings[] = ['type' => $type, 'sql' => $sql, 'boolean' => $boolean];

        $this->addBinding($bindings, 'having');

        return $this;
    }

    /**
     * Add a raw "or having" clause to the query.
     *
     * @param array<array-key, mixed> $bindings
     * @return $this
     */
    public function orHavingRaw(string $sql, array $bindings = []): static
    {
        return $this->havingRaw($sql, $bindings, 'or');
    }

    /**
     * Add an "order by" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @param 'asc'|'desc'|SortDirection $direction
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function orderBy(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column, SortDirection|string $direction = SortDirection::Ascending): static
    {
        if ($this->isQueryable($column)) {
            [$query, $bindings] = $this->createSub($column);

            $column = new Expression('(' . $query . ')');

            $this->addBinding($bindings, $this->unions ? 'unionOrder' : 'order');
        }

        $direction = match (true) {
            $direction instanceof SortDirection => match ($direction) {
                SortDirection::Ascending => 'asc',
                SortDirection::Descending => 'desc',
            },
            strtolower($direction) === 'asc' => 'asc',
            strtolower($direction) === 'desc' => 'desc',
            default => throw new InvalidArgumentException('Order direction must be a SortDirection, "asc" or "desc".'),
        };

        $this->{$this->unions ? 'unionOrders' : 'orders'}[] = [
            'column' => $column,
            'direction' => $direction,
        ];

        return $this;
    }

    /**
     * Add a descending "order by" clause to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @return $this
     */
    public function orderByDesc(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column): static
    {
        return $this->orderBy($column, SortDirection::Descending);
    }

    /**
     * Add an "order by" clause for a timestamp to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @return $this
     */
    public function latest(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column = 'created_at'): static
    {
        return $this->orderBy($column, SortDirection::Descending);
    }

    /**
     * Add an "order by" clause for a timestamp to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string  $column
     * @return $this
     */
    public function oldest(Closure|self|EloquentBuilder|Relation|ExpressionContract|string $column = 'created_at'): static
    {
        return $this->orderBy($column, SortDirection::Ascending);
    }

    /**
     * Add a vector-distance "order by" clause to the query.
     *
     * @param array<int, float>|Arrayable<array<int, float>>|Collection<int, float>|string $vector
     * @return $this
     *
     * @throws JsonException
     */
    public function orderByVectorDistance(ExpressionContract|string $column, Collection|Arrayable|array|string $vector): static
    {
        $this->ensureConnectionSupportsVectors();

        if (is_string($vector)) {
            $vector = (new Stringable($vector))->toEmbeddings(cache: true);
        }

        $this->addBinding(
            json_encode(
                $vector instanceof Arrayable
                    ? $vector->toArray()
                    : $vector,
                flags: JSON_THROW_ON_ERROR
            ),
            $this->unions ? 'unionOrder' : 'order'
        );

        $this->{$this->unions ? 'unionOrders' : 'orders'}[] = [
            'column' => new Expression($this->getGrammar()->compileVectorDistanceExpression($column)),
            'direction' => 'asc',
        ];

        return $this;
    }

    /**
     * Put the query's results in random order.
     *
     * @return $this
     */
    public function inRandomOrder(string|int $seed = ''): static
    {
        return $this->orderByRaw($this->grammar->compileRandom($seed));
    }

    /**
     * Add an "order by" clause to order results by a given sequence of values.
     *
     * @param array<bool|float|int|string|UnitEnum>|Arrayable $values
     * @return $this
     */
    public function inOrderOf(ExpressionContract|string $column, Arrayable|array $values): static
    {
        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        $values = array_values($values);

        if ($values === []) {
            return $this;
        }

        $hasUnions = $this->unions !== null && $this->unions !== [];

        $this->{$hasUnions ? 'unionOrders' : 'orders'}[] = [
            'type' => 'InOrderOf',
            'column' => $column,
            'values' => $values,
        ];

        $this->addOrderBindings($this->cleanBindings($values));

        return $this;
    }

    /**
     * Add a raw "order by" clause to the query.
     *
     * @return $this
     */
    public function orderByRaw(ExpressionContract|string $sql, mixed $bindings = []): static
    {
        $type = 'Raw';

        $this->{$this->unions ? 'unionOrders' : 'orders'}[] = ['type' => $type, 'sql' => $sql];

        $this->addBinding($bindings, $this->unions ? 'unionOrder' : 'order');

        return $this;
    }

    /**
     * Attach bindings to the last column order so removing it also removes its parameters.
     *
     * @param array<array-key, mixed> $bindings
     */
    protected function addOrderBindings(array $bindings): void
    {
        if ($bindings === []) {
            return;
        }

        $property = $this->unions ? 'unionOrders' : 'orders';
        $slot = $this->unions ? 'unionOrder' : 'order';
        // @phpstan-ignore argument.type (the line updates the clause the method has just added)
        $index = array_key_last($this->{$property});
        $offset = count($this->bindings[$slot]);

        $this->addBinding($bindings, $slot);

        $this->{$property}[$index]['bindings'] ??= ['offset' => $offset, 'count' => 0];
        $this->{$property}[$index]['bindings']['count'] += count($this->bindings[$slot]) - $offset;
    }

    /**
     * Alias to set the "offset" value of the query.
     *
     * @return $this
     */
    public function skip(?int $value): static
    {
        return $this->offset($value);
    }

    /**
     * Set the "offset" value of the query.
     *
     * @return $this
     */
    public function offset(?int $value): static
    {
        $property = $this->unions ? 'unionOffset' : 'offset';

        $this->{$property} = max(0, (int) $value);

        return $this;
    }

    /**
     * Alias to set the "limit" value of the query.
     *
     * @return $this
     */
    public function take(?int $value): static
    {
        return $this->limit($value);
    }

    /**
     * Set the "limit" value of the query.
     *
     * @return $this
     */
    public function limit(?int $value): static
    {
        $property = $this->unions ? 'unionLimit' : 'limit';

        if (is_null($value) || $value >= 0) {
            $this->{$property} = $value;
        }

        return $this;
    }

    /**
     * Add a "group limit" clause to the query.
     *
     * @return $this
     */
    public function groupLimit(int $value, string $column): static
    {
        if ($value >= 0) {
            $this->groupLimit = ['value' => $value, 'column' => $column];
        }

        return $this;
    }

    /**
     * Set the limit and offset for a given page.
     *
     * @return $this
     */
    public function forPage(int $page, int $perPage = 15): static
    {
        return $this->offset(($page - 1) * $perPage)->limit($perPage);
    }

    /**
     * Constrain the query to the previous "page" of results before a given ID.
     *
     * @param null|BinaryParameter|int|resource|string $lastId
     * @return $this
     */
    public function forPageBeforeId(int $perPage = 15, mixed $lastId = 0, string $column = 'id'): static
    {
        if (is_resource($lastId)) {
            $lastId = BinaryParameter::fromStream($lastId);
        }

        $orderColumn = $this->unions ? $this->getKeysetOutputColumn($column, source: true) : $column;
        if ($this->unions) {
            $this->unionOrders = $this->removeOrdersFor($this->unionOrders ?? [], $this->bindings['unionOrder'], $orderColumn);
        } else {
            $this->orders = $this->removeExistingOrdersFor($column);
        }
        $bindingOffset = count($this->bindings['where']);

        if (is_null($lastId)) {
            $this->whereNotNull($column);
        } else {
            $this->where($column, '<', $lastId);
        }

        $this->markKeysetCondition($bindingOffset, $column);
        $this->orderBy($orderColumn, SortDirection::Descending)->limit($perPage);
        $property = $this->unions ? 'unionOrders' : 'orders';
        // @phpstan-ignore argument.type (the line updates the clause the method has just added)
        $this->{$property}[array_key_last($this->{$property})]['keyset'] = $column;

        return $this;
    }

    /**
     * Constrain the query to the next "page" of results after a given ID.
     *
     * @param null|BinaryParameter|int|resource|string $lastId
     * @return $this
     */
    public function forPageAfterId(int $perPage = 15, mixed $lastId = 0, string $column = 'id'): static
    {
        if (is_resource($lastId)) {
            $lastId = BinaryParameter::fromStream($lastId);
        }

        $orderColumn = $this->unions ? $this->getKeysetOutputColumn($column, source: true) : $column;
        if ($this->unions) {
            $this->unionOrders = $this->removeOrdersFor($this->unionOrders ?? [], $this->bindings['unionOrder'], $orderColumn);
        } else {
            $this->orders = $this->removeExistingOrdersFor($column);
        }
        $bindingOffset = count($this->bindings['where']);

        if (is_null($lastId)) {
            $this->whereNotNull($column);
        } else {
            $this->where($column, '>', $lastId);
        }

        $this->markKeysetCondition($bindingOffset, $column);
        $this->orderBy($orderColumn, SortDirection::Ascending)->limit($perPage);
        $property = $this->unions ? 'unionOrders' : 'orders';
        // @phpstan-ignore argument.type (the line updates the clause the method has just added)
        $this->{$property}[array_key_last($this->{$property})]['keyset'] = $column;

        return $this;
    }

    /**
     * Remove all existing orders and optionally add a new order.
     *
     * @param null|Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string $column
     * @param 'asc'|'desc'|SortDirection $direction
     * @return $this
     */
    public function reorder(Closure|self|EloquentBuilder|Relation|ExpressionContract|string|null $column = null, SortDirection|string $direction = SortDirection::Ascending): static
    {
        $this->removedKeysetOrders = [];
        $this->orders = null;
        $this->unionOrders = null;
        $this->bindings['order'] = [];
        $this->bindings['unionOrder'] = [];

        if ($column !== null && $column !== '') {
            return $this->orderBy($column, $direction);
        }

        return $this;
    }

    /**
     * Add descending "reorder" clause to the query.
     *
     * @param null|Closure|self|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string $column
     * @return $this
     */
    public function reorderDesc(Closure|self|EloquentBuilder|Relation|ExpressionContract|string|null $column): static
    {
        return $this->reorder($column, SortDirection::Descending);
    }

    /**
     * Get an array with all orders with a given column removed.
     *
     * @return list<array<string, mixed>>
     */
    protected function removeExistingOrdersFor(string $column): array
    {
        return $this->removeOrdersFor($this->orders ?? [], $this->bindings['order'], $column);
    }

    /**
     * Remove matching orders and only their owned parameters.
     *
     * @param list<array<string, mixed>> $orders
     * @param array<int, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    protected function removeOrdersFor(array $orders, array &$bindings, string $column): array
    {
        $remaining = [];
        $removed = 0;
        $membershipOrders = 0;

        foreach ($orders as $order) {
            if (isset($order['bindings'])) {
                $order['bindings']['offset'] -= $removed;
            }

            if (isset($order['column']) && $order['column'] === $column) {
                if (! $this->unions && ! isset($order['keyset'])) {
                    // Paging orders may move first, but only original orders select membership.
                    // Retained bindings stay live; copy only values actually removed.
                    $this->removedKeysetOrders[] = [
                        'index' => $membershipOrders,
                        'order' => $order,
                        'bindingOffset' => $order['bindings']['offset'] ?? count($bindings),
                        'bindings' => isset($order['bindings'])
                            ? array_slice($bindings, $order['bindings']['offset'], $order['bindings']['count'])
                            : [],
                    ];
                }
                // Column orders can own parameters (inOrderOf and driver extensions).
                // Paging must not leave them bound after removing their SQL clause.
                if (isset($order['bindings'])) {
                    array_splice($bindings, $order['bindings']['offset'], $order['bindings']['count']);
                    $removed += $order['bindings']['count'];
                }

                continue;
            }

            $membershipOrders += isset($order['keyset']) ? 0 : 1;
            $remaining[] = $order;
        }

        return $remaining;
    }

    /**
     * Add a "union" statement to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>  $query
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function union(Closure|self|EloquentBuilder $query, bool $all = false): static
    {
        if ($query instanceof Closure) {
            $query($query = $this->newQuery());
        }

        if ($query instanceof EloquentBuilder) {
            $query = $query->toBase();
        }

        $query = $this->prepareQueryForEmbedding($query);

        $this->unions[] = ['query' => $query, 'all' => $all];

        $this->addBinding($query->getBindings(), 'union');

        return $this;
    }

    /**
     * Add a "union all" statement to the query.
     *
     * @param  Closure|self|EloquentBuilder<*>  $query
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function unionAll(Closure|self|EloquentBuilder $query): static
    {
        return $this->union($query, true);
    }

    /**
     * Lock the selected rows in the table.
     *
     * @return $this
     */
    public function lock(string|bool $value = true): static
    {
        if ($this->skipLocked && is_string($value) && $value !== $this->grammar->getNoKeyUpdateLock()) {
            throw new InvalidArgumentException('Skip locked requires lockForUpdate(), lockForNoKeyUpdate() or sharedLock().');
        }

        $this->lock = $value;
        $this->useWritePdo();

        return $this;
    }

    /**
     * Lock the selected rows in the table for updating.
     *
     * @return $this
     */
    public function lockForUpdate(): static
    {
        return $this->lock(true);
    }

    /**
     * Lock the selected rows in the table for updating, without blocking foreign key checks on PostgreSQL.
     *
     * @return $this
     */
    public function lockForNoKeyUpdate(): static
    {
        return $this->lock($this->grammar->getNoKeyUpdateLock());
    }

    /**
     * Share lock the selected rows in the table.
     *
     * @return $this
     */
    public function sharedLock(): static
    {
        return $this->lock(false);
    }

    /**
     * Skip rows locked by another transaction when supported by the server.
     *
     * @return $this
     */
    public function skipLocked(): static
    {
        if (! is_bool($this->lock) && $this->lock !== $this->grammar->getNoKeyUpdateLock()) {
            throw new InvalidArgumentException('Skip locked requires lockForUpdate(), lockForNoKeyUpdate() or sharedLock().');
        }

        $this->skipLocked = true;

        return $this;
    }

    /**
     * Set a query execution timeout in seconds.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function timeout(?int $seconds): static
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Timeout must be greater than zero.');
        }

        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Register a closure to be invoked before the query is executed.
     *
     * @return $this
     */
    public function beforeQuery(callable $callback): static
    {
        $this->beforeQueryCallbacks[] = $callback;

        return $this;
    }

    /**
     * Invoke the "before query" modification callbacks.
     */
    public function applyBeforeQueryCallbacks(): void
    {
        foreach ($this->beforeQueryCallbacks as $callback) {
            $callback($this);
        }

        $this->beforeQueryCallbacks = [];
    }

    /**
     * Register a closure to be invoked after the query is executed.
     *
     * @return $this
     */
    public function afterQuery(Closure $callback): static
    {
        $this->afterQueryCallbacks[] = $callback;

        return $this;
    }

    /**
     * Invoke the "after query" modification callbacks.
     *
     * A callback that replaces the collection type owns the resulting type change.
     *
     * @template TCollection of Collection
     *
     * @param TCollection $result
     * @return TCollection
     */
    public function applyAfterQueryCallbacks(Collection $result): Collection
    {
        foreach ($this->afterQueryCallbacks as $afterQueryCallback) {
            $result = $afterQueryCallback($result) ?: $result;
        }

        return $result;
    }

    /**
     * Get the SQL representation of the query.
     */
    public function toSql(): string
    {
        $this->applyBeforeQueryCallbacks();

        return $this->grammar->compileSelect($this->prepareForSelect());
    }

    /**
     * Get the raw SQL representation of the query with embedded bindings.
     */
    public function toRawSql(): string
    {
        return $this->grammar->substituteBindingsIntoRawSql(
            $this->toSql(),
            $this->connection->prepareBindings($this->getBindings())
        );
    }

    /**
     * Execute a query for a single record by ID.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @return null|TValue
     */
    public function find(int|string $id, ExpressionContract|array|string $columns = ['*']): mixed
    {
        return $this->where('id', '=', $id)->first($columns instanceof ExpressionContract ? [$columns] : $columns);
    }

    /**
     * Execute a query for a single record by ID or call a callback.
     *
     * @template TFindOrValue
     *
     * @param array<ExpressionContract|string>|(Closure(): TFindOrValue)|ExpressionContract|string $columns
     * @param null|(Closure(): TFindOrValue) $callback
     * @return TFindOrValue|TValue
     */
    public function findOr(mixed $id, Closure|ExpressionContract|array|string $columns = ['*'], ?Closure $callback = null): mixed
    {
        if ($columns instanceof Closure) {
            $callback = $columns;

            $columns = ['*'];
        }

        // Inspect collection presence so a matching scalar null row is not mistaken for no row.
        $results = $this->where('id', '=', $id)->limit(1)->get($columns);

        if ($results->isNotEmpty()) {
            return $results->first();
        }

        // @phpstan-ignore callable.nonCallable (a call without a callback fails here)
        return $callback();
    }

    /**
     * Get a single column's value from the first result of a query.
     */
    public function value(ExpressionContract|string $column): mixed
    {
        $previousOverride = $this->fetchUsingOverride;
        $this->fetchUsingOverride = [];

        try {
            $result = (array) $this->first([$column]);
        } finally {
            $this->fetchUsingOverride = $previousOverride;
        }

        return $result !== [] ? array_first($result) : null;
    }

    /**
     * Get a single expression value from the first result of a query.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function rawValue(string $expression, array $bindings = []): mixed
    {
        $previousOverride = $this->fetchUsingOverride;
        $this->fetchUsingOverride = [];

        try {
            $result = (array) $this->selectRaw($expression, $bindings)->first();
        } finally {
            $this->fetchUsingOverride = $previousOverride;
        }

        return $result !== [] ? array_first($result) : null;
    }

    /**
     * Get a single column's value from the first result of a query if it's the sole matching record.
     *
     * @throws RecordsNotFoundException
     * @throws MultipleRecordsFoundException
     */
    public function soleValue(ExpressionContract|string $column): mixed
    {
        $previousOverride = $this->fetchUsingOverride;
        $this->fetchUsingOverride = [];

        try {
            $result = (array) $this->sole([$column]);
        } finally {
            $this->fetchUsingOverride = $previousOverride;
        }

        return array_first($result);
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @return Collection<TKey, TValue>
     */
    public function get(ExpressionContract|array|string $columns = ['*']): Collection
    {
        // Only the base builder can skip the overridable onceWithColumns(), runSelect() and toSql().
        if (static::class === self::class) {
            $items = new Collection($this->selectRows($columns));

            if ($this->afterQueryCallbacks === [] && ! isset($this->groupLimit)) {
                return $items;
            }
        } else {
            $items = new Collection($this->onceWithColumns(Arr::wrap($columns), function (): array {
                $this->applyBeforeQueryCallbacks();
                $query = $this->prepareForSelect();

                return $this->processor->processSelect($query, $query->runSelect());
            }));
        }

        return $this->finishSelect($items);
    }

    /**
     * Get rows for model hydration, building a collection only when needed.
     *
     * @internal
     *
     * @param array<ExpressionContract|string>|string $columns
     * @return array<TKey, array<array-key, mixed>|TValue>
     */
    public function getForModels(array|string $columns = ['*']): array
    {
        if (static::class !== self::class) {
            return $this->get($columns)->all();
        }

        $rows = $this->selectRows($columns, forModels: true);

        return $this->afterQueryCallbacks === [] && ! isset($this->groupLimit)
            ? $rows
            : $this->finishSelect(new Collection($rows))->all();
    }

    /**
     * Execute a select with the requested columns and process its rows.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @return ($forModels is true ? array<TKey, array<array-key, mixed>|TValue> : array<TKey, TValue>)
     */
    private function selectRows(ExpressionContract|array|string $columns, bool $forModels = false): array
    {
        $original = $this->columns;
        $this->columns ??= is_array($columns) ? $columns : [$columns];

        try {
            if ($this->beforeQueryCallbacks !== []) {
                $this->applyBeforeQueryCallbacks();
            }

            $query = $this->prepareForSelect();

            return $this->processor->processSelect($query, $query->runPreparedSelect($forModels));
        } finally {
            $this->columns = $original;
        }
    }

    /**
     * Remove group limit keys before passing the results to callbacks.
     *
     * @template TRow
     *
     * @param Collection<TKey, TRow> $items
     * @return Collection<TKey, TRow>
     */
    private function finishSelect(Collection $items): Collection
    {
        return $this->applyAfterQueryCallbacks(
            isset($this->groupLimit) ? $this->withoutGroupLimitKeys($items) : $items
        );
    }

    /**
     * Run the query as a "select" statement against the connection.
     *
     * @return array<TKey, TValue>
     */
    protected function runSelect(): array
    {
        $this->applyBeforeQueryCallbacks();
        $query = $this->prepareForSelect();

        return $query->connection->select(
            $query->toSql(),
            $query->getBindings(),
            ! $query->useWritePdo,
            $query->fetchUsingOverride ?? $query->fetchUsing
        );
    }

    /**
     * Run the query as a "select" statement once its callbacks are applied and it is prepared.
     *
     * @return ($forModels is true ? array<TKey, array<array-key, mixed>|TValue> : array<TKey, TValue>)
     */
    private function runPreparedSelect(bool $forModels = false): array
    {
        // Fetch arrays for this select only. Hydration would cast each object back to an array, and the builder may be reused.
        return $this->connection->select(
            $this->grammar->compileSelect($this),
            $this->getBindings(),
            ! $this->useWritePdo,
            $this->fetchUsingOverride ?? ($forModels && $this->fetchUsing === [] && $this->canFetchArrayRows()
                ? [PDO::FETCH_ASSOC]
                : $this->fetchUsing)
        );
    }

    /**
     * Determine whether the connection and query hooks allow associative rows.
     */
    private function canFetchArrayRows(): bool
    {
        return $this->afterQueryCallbacks === []
            && $this->connection instanceof PdoConnection
            && $this->connection->canFetchArrayRows()
            && (self::$defaultSelectProcessors[$this->processor::class] ??=
                (new ReflectionMethod($this->processor, 'processSelect'))->class === Processor::class);
    }

    /**
     * Determine whether Eloquent can read the query's attribute arrays before hydration.
     *
     * @internal
     */
    public function supportsAttributeRows(): bool
    {
        return static::class === self::class
            && $this->beforeQueryCallbacks === []
            && $this->fetchUsing === []
            && $this->fetchUsingOverride === null
            && $this->canFetchArrayRows();
    }

    /**
     * Remove the group limit keys from the results in the collection.
     *
     * @template TRow
     *
     * @param Collection<TKey, TRow> $items
     * @return Collection<TKey, TRow>
     */
    protected function withoutGroupLimitKeys(Collection $items): Collection
    {
        // @phpstan-ignore offsetAccess.notFound (called only for a query with a group limit)
        $column = last(explode('.', $this->groupLimit['column']));

        $keysToRemove = [
            'hypervel_row',
            '@hypervel_group := ' . $this->grammar->wrap($column),
            '@hypervel_group := ' . $this->grammar->wrap('pivot_' . $column),
        ];

        return $items->transform(function ($item) use ($keysToRemove) {
            foreach ($keysToRemove as $key) {
                if (is_array($item)) {
                    unset($item[$key]);
                } elseif (is_object($item)) {
                    unset($item->{$key});
                }
            }

            return $item;
        });
    }

    /**
     * Paginate the given query into a simple paginator.
     *
     * @param (Closure(int): int)|int $perPage
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @param null|(Closure(): ?int)|int $total
     * @return LengthAwarePaginator<TKey, TValue, Collection<TKey, TValue>>
     */
    public function paginate(
        int|Closure $perPage = 15,
        ExpressionContract|array|string $columns = ['*'],
        string $pageName = 'page',
        ?int $page = null,
        Closure|int|null $total = null,
    ): LengthAwarePaginator {
        $page = $page ?? Paginator::resolveCurrentPage($pageName);

        $total = value($total) ?? $this->getCountForPagination();

        $perPage = value($perPage, $total);

        $results = $total ? $this->forPage($page, $perPage)->get($columns) : new Collection;

        return $this->paginator($results, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * Get a paginator only supporting simple next and previous links.
     *
     * This is more efficient on larger data-sets, etc.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @return PaginatorContract<TKey, TValue>
     */
    public function simplePaginate(
        int $perPage = 15,
        ExpressionContract|array|string $columns = ['*'],
        string $pageName = 'page',
        ?int $page = null,
    ): PaginatorContract {
        $page = $page ?? Paginator::resolveCurrentPage($pageName);

        $this->offset(($page - 1) * $perPage)->limit($perPage + 1);

        return $this->simplePaginator($this->get($columns), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * Get a paginator only supporting simple next and previous links.
     *
     * This is more efficient on larger data-sets, etc.
     *
     * @param array<ExpressionContract|string>|ExpressionContract|string $columns
     * @return CursorPaginatorContract<int, TValue>
     */
    public function cursorPaginate(
        int $perPage = 15,
        ExpressionContract|array|string $columns = ['*'],
        string $cursorName = 'cursor',
        Cursor|string|null $cursor = null,
    ): CursorPaginatorContract {
        return $this->paginateUsingCursor(
            $perPage,
            $columns instanceof ExpressionContract ? [$columns] : $columns,
            $cursorName,
            $cursor
        );
    }

    /**
     * Ensure the proper order by required for cursor pagination.
     *
     * @return Collection<int, array{column: string, direction: string, ...}>
     */
    protected function ensureOrderForCursorPagination(bool $shouldReverse = false): Collection
    {
        $this->enforceOrderBy();

        return $this->cursorOrders($this, $shouldReverse);
    }

    /**
     * Record the paging predicate and the bindings it owns.
     */
    protected function markKeysetCondition(int $offset, ?string $column = null): void
    {
        $index = array_key_last($this->wheres);
        $union = (bool) $this->unions;
        // Like limit() and orderBy(), a page retains the owner it had when added.
        // @phpstan-ignore assign.propertyType (this updates the predicate just appended), offsetAccess.invalidOffset (the line updates the clause the method has just added)
        $this->wheres[$index]['keyset'] = [
            'offset' => $offset,
            'count' => count($this->bindings['where']) - $offset,
            'union' => $union,
        ];
        if ($column !== null) {
            // @phpstan-ignore assign.propertyType (this updates the predicate just appended), offsetAccess.invalidOffset (the line updates the clause the method has just added)
            $this->wheres[$index]['keysetSourceColumn'] = $column;
        }
        if ($union) {
            $this->hasUnionKeysetConditions = true;
        } else {
            $this->hasSelectKeysetConditions = true;
        }
    }

    /**
     * Retain membership ordering before cursor traversal reverses it.
     *
     * @internal paging hook for framework and database-driver builders
     */
    public function prepareCursorOrdering(): void
    {
        if ($this->unions) {
            foreach ($this->unionOrders ?? [] as $index => $order) {
                $this->unionOrders[$index]['keysetCursor'] = true;
            }

            return;
        }

        foreach ($this->orders ?? [] as $index => $order) {
            $this->orders[$index]['keysetCursor'] = true;
            if (isset($order['direction'])) {
                $this->orders[$index]['keysetDirection'] ??= $order['direction'];
            }
        }
    }

    /**
     * Restore the operation's ordering when a global scope replaces its paging orders.
     *
     * @internal paging hook for framework and database-driver builders
     */
    public function restoreKeysetOrdersFrom(self $source): bool
    {
        $isKeyset = static fn (array $order): bool => isset($order['keyset']) || isset($order['keysetCursor']);
        $property = $source->unions ? 'unionOrders' : 'orders';

        $sourceOrders = $source->{$property} ?? [];

        if (! array_any($sourceOrders, $isKeyset) || array_any($this->{$property} ?? [], $isKeyset)) {
            return false;
        }

        // A bounded iteration cannot silently replace the set a scope's new order chooses.
        foreach ($sourceOrders as $order) {
            if (isset($order['keysetLimited'])) {
                // The marker retains the WHERE source; a union's order names its output.
                $this->ensureLimitedIterationOrdersById($order['keyset'], $order['direction'] === 'desc');
            }
        }

        // Pages compare against the operation's order. Restore its bindings and inner
        // ordering together so a scope cannot also change which rows belong to it.
        $this->orders = $source->orders;
        $this->unionOrders = $source->unionOrders;
        $this->bindings['order'] = $source->bindings['order'];
        $this->bindings['unionOrder'] = $source->bindings['unionOrder'];
        $this->removedKeysetOrders = $source->removedKeysetOrders;

        return true;
    }

    /**
     * Sort an ID iteration by its paging column before any other order.
     *
     * @internal
     * @return $this
     */
    public function prioritizeKeysetOrders(bool $limited = false): static
    {
        // The next page compares IDs alone; another leading sort can skip unseen IDs.
        $property = $this->unions ? 'unionOrders' : 'orders';
        $orders = $this->{$property} ?? [];
        $keyset = array_filter($orders, static fn (array $order): bool => isset($order['keyset']));

        if ($keyset !== []) {
            // Remember the caller's bound; even unlimited iteration gives each page a limit.
            if ($limited) {
                foreach ($keyset as $index => $order) {
                    $keyset[$index]['keysetLimited'] = true;
                }
            }

            // These orders own no bindings. Retain other orders for driver-owned row selection.
            $this->{$property} = [...$keyset, ...array_diff_key($orders, $keyset)];
        }

        return $this;
    }

    /**
     * Reject limited ID iteration when another order would choose different rows.
     *
     * @internal
     */
    public function ensureLimitedIterationOrdersById(string $column, bool $descending): void
    {
        if ($this->getLimit() !== 0 && ($this->getLimit() !== null || $this->getOffset())
            && ! $this->canIterateById($column, $descending)) {
            throw new InvalidArgumentException('Cannot limit an ID-based iteration by another order. Select the rows with fromSub() first, then iterate them.');
        }
    }

    /**
     * Determine whether ID pagination preserves the leading order.
     *
     * @internal
     */
    public function canIterateById(string $column, bool $descending = false): bool
    {
        $first = ($this->unions ? $this->unionOrders : $this->orders)[0] ?? null;
        if ($first === null) {
            return true;
        }

        $source = fn (string $name): string => Str::chopStart(
            $this->getOriginalColumnNameForCursorPagination($this, $name),
            $this->getFromAlias() . '.'
        );

        // Compare source names without conflating equally named columns from different joins.
        return is_string($first['column'] ?? null)
            && ($first['direction'] ?? null) === ($descending ? 'desc' : 'asc')
            && $source($first['column']) === $source($this->resolveKeysetOrderColumn($column));
    }

    /**
     * Add cursor comparisons resolved by the calling query or Eloquent builder.
     *
     * @param list<array{column: string, original: ExpressionContract|string, direction: string}> $orders
     * @param array<array-key, mixed> $bindings
     * @return $this
     * @internal
     */
    public function addCursorPaginationConditions(array $orders, array $bindings): static
    {
        $this->groupOrWheresForKeyset();
        $offset = count($this->bindings['where']);
        $this->addCursorComparisons($orders, $bindings, 0);
        $this->markKeysetCondition($offset);
        // Bare references cannot be aggregates; keep their grouped pages on the direct
        // index path. Other raw expressions retain isolation without parsing their SQL.
        $this->hasKeysetExpressions = $this->hasKeysetExpressions
            || array_any($orders, fn (array $order): bool => $order['original'] instanceof ExpressionContract
                && preg_match('/\A[\w.]+\z/', $this->grammar->getValue($order['original'])) !== 1);

        return $this;
    }

    /**
     * Keep existing "or" conditions from bypassing the page boundary.
     */
    protected function groupOrWheresForKeyset(): void
    {
        if (array_any($this->wheres, static fn (array $where): bool => str_contains($where['boolean'], 'or'))) {
            $existing = $this->forNestedWhere();
            $existing->wheres = $this->wheres;
            $this->wheres = [['type' => 'Nested', 'query' => $existing, 'boolean' => 'and']];
        }
    }

    /**
     * Add the ordered comparisons for a compound cursor.
     *
     * @param list<array{column: string, original: ExpressionContract|string, direction: string}> $orders
     * @param array<array-key, mixed> $bindings
     */
    protected function addCursorComparisons(array $orders, array $bindings, int $index): void
    {
        ['column' => $parameter, 'original' => $column, 'direction' => $direction] = $orders[$index];
        $this->where(function (self $query) use ($orders, $bindings, $index, $parameter, $column, $direction): void {
            $query->where($column, $direction === 'asc' ? '>' : '<', $bindings[$parameter]);
            // @phpstan-ignore assign.propertyType (this updates the predicate just appended), offsetAccess.invalidOffset (the line updates the clause the method has just added)
            $query->wheres[array_key_last($query->wheres)]['keysetColumn'] = $parameter;
            if ($index < count($orders) - 1) {
                $query->orWhere(function (self $query) use ($orders, $bindings, $index, $parameter, $column): void {
                    $query->where($column, '=', $bindings[$parameter]);
                    // @phpstan-ignore assign.propertyType (this updates the predicate just appended), offsetAccess.invalidOffset (the line updates the clause the method has just added)
                    $query->wheres[array_key_last($query->wheres)]['keysetColumn'] = $parameter;
                    $query->addCursorComparisons($orders, $bindings, $index + 1);
                });
            }
        });
    }

    /**
     * Determine whether paging must filter the result of this SELECT.
     */
    protected function requiresKeysetIsolation(bool $limitSelectsRows): bool
    {
        return ($limitSelectsRows && ($this->limit !== null || $this->offset !== null))
            || ($this->hasKeysetExpressions && ($this->groups || $this->havings));
    }

    /**
     * Prepare a SELECT without changing the logical query retained by its caller.
     */
    protected function prepareForSelect(): static
    {
        // Only keyset conditions and a keyset sort are prepared below, and most selects have neither.
        if (! $this->hasSelectKeysetConditions && ! $this->hasUnionKeysetConditions && ! isset($this->orders[0]['keyset'])) {
            return $this;
        }

        $isolateSelect = $this->hasSelectKeysetConditions && $this->requiresKeysetIsolation(false);
        $orders = $this->orders;
        // The unique paging key settles the sort; later keys make MySQL sort every remaining row.
        $sortsByPageOnly = ! $isolateSelect && isset($orders[0]['keyset']);
        if ($sortsByPageOnly) {
            $orders = [$orders[0]];
        }
        // Keep logical source names for repeated ID calls; resolve aliases only
        // after scopes and get() have completed the executable projection.
        if (! $isolateSelect && $this->hasSelectKeysetConditions && $this->columns !== null && $this->columns !== ['*']) {
            foreach ($orders ?? [] as $index => $order) {
                if (isset($order['keyset']) && is_string($order['column'])) {
                    $column = $this->resolveKeysetOrderColumn($order['column']);
                    if ($column !== $order['column']) {
                        $orders[$index]['column'] = $column;
                    }
                }
            }
        }
        if (! $isolateSelect && ! $this->hasUnionKeysetConditions && $orders === $this->orders) {
            return $this;
        }

        $query = $this->clone();
        $query->orders = $orders;
        if ($sortsByPageOnly) {
            $query->bindings['order'] = [];
        }
        $query->hasSelectKeysetConditions = $query->hasUnionKeysetConditions = false;
        $conditions = [];
        $query->wheres = $query->collectKeysetConditions($query->wheres, $conditions, $isolateSelect);
        $ranges = array_column($conditions, 'range');
        usort($ranges, static fn (array $left, array $right): int => $right['offset'] <=> $left['offset']);
        foreach ($ranges as $range) {
            array_splice($query->bindings['where'], $range['offset'], $range['count']);
        }

        $selectConditions = array_values(array_filter($conditions, static fn (array $condition): bool => ! $condition['range']['union']));
        $unionConditions = array_values(array_filter($conditions, static fn (array $condition): bool => $condition['range']['union']));
        if ($isolateSelect) {
            // Only the sort belongs outside; driver clauses and their parameters stay in the result.
            $pageOrders = [];
            foreach ($query->orders ?? [] as $order) {
                if (isset($order['direction']) && (isset($order['keyset']) || isset($order['keysetCursor']))) {
                    $pageOrders[] = [
                        'column' => is_string($order['column'])
                            ? $this->getKeysetOutputColumn($order['column'], source: isset($order['keyset'])) : $order['column'],
                        'direction' => $order['direction'],
                    ];
                }
            }
            $query->isolateKeysetSelect(false);
            $query->appendKeysetConditions($selectConditions, [], true);
            $query->orders = $pageOrders;
        }

        if ($unionConditions !== []) {
            $parameters = [];
            foreach ($unionConditions as $condition) {
                $this->collectKeysetParameters($condition['where'], $parameters);
            }
            // UNION columns correspond by position, not by each member's aliases.
            $this->mapUnionKeysetColumns($this, array_keys($parameters));
            $isolateUnionSelect = $query->requiresKeysetIsolation(true);
            if ($isolateUnionSelect) {
                $query->isolateKeysetSelect(true);
            }
            $query->appendKeysetConditions($unionConditions, [], $isolateSelect || $isolateUnionSelect);
            $query->bindings['union'] = [];
            foreach ($query->unions ?? [] as $index => $union) {
                $member = clone $union['query'];
                $member = $member->applyUnionKeysetConditions($this, $unionConditions, array_keys($parameters));
                // @phpstan-ignore assign.propertyType (replacing an existing union member's query preserves the list)
                $query->unions[$index]['query'] = $member;
                $query->addBinding($member->getBindings(), 'union');
            }
        }

        $query->hasKeysetExpressions = false;

        return $query;
    }

    /**
     * Collect paging constraints without rewriting nested groups shared with another query.
     *
     * @param list<array<string, mixed>> $wheres
     * @param list<array{where: array<string, mixed>, bindings: list<mixed>, range: array{offset: int, count: int, union: bool}}> $conditions
     * @return list<array<string, mixed>>
     */
    protected function collectKeysetConditions(array $wheres, array &$conditions, bool $includeSelect): array
    {
        foreach ($wheres as $index => $where) {
            if (isset($where['keyset']) && ($includeSelect || $where['keyset']['union'])) {
                /** @var array{offset: int, count: int, union: bool} $range */
                $range = $where['keyset'];
                unset($where['keyset']);
                $conditions[] = [
                    'where' => $this->normalizeKeysetColumns($where),
                    'bindings' => array_slice($this->bindings['where'], $range['offset'], $range['count']),
                    'range' => $range,
                ];
                unset($wheres[$index]);
            } elseif ($where['type'] === 'Nested') {
                $nested = $this->collectKeysetConditions($where['query']->wheres, $conditions, $includeSelect);
                if ($nested === []) {
                    unset($wheres[$index]);
                } elseif ($nested !== $where['query']->wheres) {
                    $where['query'] = clone $where['query'];
                    // @phpstan-ignore property.notFound (nested predicates always hold query builders)
                    $where['query']->wheres = $nested;
                    $wheres[$index] = $where;
                }
            }
        }

        return array_values($wheres);
    }

    /**
     * Normalize only framework-owned comparison columns to selected output names.
     *
     * @param array<string, mixed> $where
     * @return array<string, mixed>
     */
    protected function normalizeKeysetColumns(array $where): array
    {
        if (isset($where['keysetSourceColumn'])) {
            $where['keysetColumn'] = $this->getKeysetOutputColumn($where['keysetSourceColumn'], source: true);
            unset($where['keysetSourceColumn']);
        } elseif (isset($where['keysetColumn'])) {
            $where['keysetColumn'] = $this->getKeysetOutputColumn($where['keysetColumn']);
        }
        if ($where['type'] === 'Nested') {
            $where['query'] = clone $where['query'];
            // @phpstan-ignore property.notFound (nested predicates always hold query builders), property.notFound (nested predicates always hold query builders)
            $where['query']->wheres = array_map($this->normalizeKeysetColumns(...), $where['query']->wheres);
        }

        return $where;
    }

    /**
     * Get the source column and output name of a selected entry.
     *
     * @return array{string, string}
     */
    protected function getKeysetSelection(string $column): array
    {
        if (($position = strripos($column, ' as ')) === false) {
            return [$column, Str::afterLast($column, '.')];
        }

        $original = substr($column, 0, $position);
        $alias = substr($column, $position + 4);
        $quotes = $this->grammar->wrap('');
        if (str_starts_with($alias, $quotes[0]) && str_ends_with($alias, $quotes[-1])) {
            $alias = str_replace($quotes[-1] . $quotes[-1], $quotes[-1], substr($alias, 1, -1));
        }

        return [$original, $alias];
    }

    /**
     * Get the selected output name for a paging column.
     *
     * @internal
     */
    public function getKeysetOutputColumn(string $parameter, bool $source = false): string
    {
        // ID methods name a WHERE source; cursors name ORDER BY outputs. An alias
        // can shadow another source, so those two lookups need different precedence.
        if ($source && ($output = $this->getKeysetSourceOutputColumn($parameter)) !== null) {
            return $output;
        }

        $outputName = $source ? Str::afterLast($parameter, '.') : $parameter;
        foreach ($this->getColumns() as $column) {
            [, $alias] = $this->getKeysetSelection($column);
            if ($alias === $outputName) {
                if ($source) {
                    throw new InvalidArgumentException("Cannot paginate the unselected source column [{$parameter}] through a shadowing alias. Select the paging column under its own output name.");
                }

                return $alias;
            }
        }

        return ($source ? null : $this->getKeysetSourceOutputColumn($parameter)) ?? Str::afterLast($parameter, '.');
    }

    /**
     * Find the selected output that represents a paging source column.
     */
    protected function getKeysetSourceOutputColumn(string $column): ?string
    {
        foreach ($this->getColumns() as $selection) {
            [$original, $alias] = $this->getKeysetSelection($selection);
            if ($this->isSameKeysetSourceColumn($original, $column)) {
                return $alias;
            }
        }

        return null;
    }

    /**
     * Compare source references without conflating two explicitly qualified columns.
     */
    protected function isSameKeysetSourceColumn(string $left, string $right): bool
    {
        return $left === $right || ((! str_contains($left, '.') || ! str_contains($right, '.'))
            && Str::afterLast($left, '.') === Str::afterLast($right, '.'));
    }

    /**
     * Keep an ID page ordered by its WHERE source when an output alias shadows it.
     */
    protected function resolveKeysetOrderColumn(string $column): string
    {
        if (str_contains($column, '.')) {
            return $column;
        }

        foreach ($this->getColumns() as $selection) {
            [$original, $alias] = $this->getKeysetSelection($selection);
            if ($alias !== $column || $this->isSameKeysetSourceColumn($original, $column)) {
                continue;
            }

            if (($output = $this->getKeysetSourceOutputColumn($column)) !== null) {
                return $output;
            }
            if (! $this->joins && ($source = $this->getFromAlias()) !== null) {
                return $source . '.' . $column;
            }

            throw new InvalidArgumentException("Qualify the paging column [{$column}] or select it under its own output name; an alias shadows its unresolved source.");
        }

        return $column;
    }

    /**
     * Collect the output columns used by a compound paging constraint.
     *
     * @param array<string, mixed> $where
     * @param array<array-key, true> $parameters
     */
    protected function collectKeysetParameters(array $where, array &$parameters): void
    {
        if (isset($where['keysetColumn'])) {
            $parameters[$where['keysetColumn']] = true;
        }
        if ($where['type'] === 'Nested') {
            foreach ($where['query']->wheres as $nested) {
                $this->collectKeysetParameters($nested, $parameters);
            }
        }
    }

    /**
     * Map union output columns only when their correspondence can be proven.
     *
     * @param list<array-key> $parameters
     * @return array<array-key, array{string, string}>
     */
    protected function mapUnionKeysetColumns(self $member, array $parameters): array
    {
        $mapping = [];
        $sameLayout = is_string($this->from) && is_string($member->from)
            && $this->selectsAllSourceColumns() && $member->selectsAllSourceColumns()
            && $this->connection === $member->connection
            // @phpstan-ignore offsetAccess.nonOffsetAccessible (a source name splits into at least one part), offsetAccess.nonOffsetAccessible (a source name splits into at least one part)
            && preg_split('/\s+as\s+/i', $this->from)[0] === preg_split('/\s+as\s+/i', $member->from)[0];

        $columns = array_values($this->columns ?? []);
        $memberColumns = array_values($member->columns ?? []);

        foreach ($parameters as $parameter) {
            $parameter = (string) $parameter;
            if ($sameLayout) {
                $mapping[$parameter] = [$member->getFromAlias() . '.' . $parameter, $parameter];
                continue;
            }

            foreach ($columns as $position => $column) {
                $memberColumn = $memberColumns[$position] ?? null;
                if (! is_string($column) || $column === '*' || str_ends_with($column, '.*')
                    || ! is_string($memberColumn) || $memberColumn === '*' || str_ends_with($memberColumn, '.*')) {
                    break;
                }

                if ($this->getKeysetSelection($column)[1] === $parameter) {
                    $mapping[$parameter] = $member->getKeysetSelection($memberColumn);
                    break;
                }
            }

            if (! isset($mapping[$parameter])) {
                // Raw SQL can select several columns. Guessing its width can skip rows.
                throw new InvalidArgumentException('Cannot automatically paginate this union. Select explicit plain columns in corresponding positions, or wrap the union with fromSub() and paginate its output.');
            }
        }

        return $mapping;
    }

    /**
     * Determine whether the projection selects only the source's wildcard columns.
     */
    protected function selectsAllSourceColumns(): bool
    {
        $columns = $this->columns ?? ['*'];
        if ($this->joins || count($columns) !== 1) {
            return false;
        }

        $column = array_first($columns);

        return $column === '*' || $column === $this->getFromAlias() . '.*';
    }

    /**
     * Apply inherited paging outside member bounds and through unbounded nested unions.
     *
     * @param list<array{where: array<string, mixed>, bindings: list<mixed>, range: array{offset: int, count: int, union: bool}}> $conditions
     * @param list<array-key> $parameters
     */
    protected function applyUnionKeysetConditions(self $root, array $conditions, array $parameters): static
    {
        $mapping = $root->mapUnionKeysetColumns($this, $parameters);
        if ($this->unions && ($this->unionLimit !== null || $this->unionOffset !== null)) {
            return $this->newQuery()->fromSub($this, 'cursor_table')->appendKeysetConditions($conditions, $mapping, true);
        }

        $isolate = $this->requiresKeysetIsolation(true);
        if ($isolate) {
            $this->isolateKeysetSelect(true);
        }
        $this->appendKeysetConditions($conditions, $mapping, $isolate);
        if ($this->unions) {
            $this->bindings['union'] = [];
            foreach ($this->unions as $index => $union) {
                $member = clone $union['query'];
                $member = $member->applyUnionKeysetConditions($root, $conditions, $parameters);
                // @phpstan-ignore assign.propertyType (replacing an existing union member's query preserves the list)
                $this->unions[$index]['query'] = $member;
                $this->addBinding($member->getBindings(), 'union');
            }
        }

        return $this;
    }

    /**
     * Append comparisons using the member's source columns or isolated output names.
     *
     * @param list<array{where: array<string, mixed>, bindings: list<mixed>, range: array{offset: int, count: int, union: bool}}> $conditions
     * @param array<array-key, array{string, string}> $mapping
     * @return $this
     */
    protected function appendKeysetConditions(array $conditions, array $mapping = [], bool $output = false): static
    {
        $this->groupOrWheresForKeyset();

        foreach ($conditions as $condition) {
            $this->wheres[] = $this->rebindKeysetColumns($condition['where'], $mapping, $output);
            $this->addBinding($condition['bindings'], 'where');
        }

        return $this;
    }

    /**
     * Rebind only owned comparisons, preserving user predicates and shared nested groups.
     *
     * @param array<string, mixed> $where
     * @param array<array-key, array{string, string}> $mapping
     * @return array<string, mixed>
     */
    protected function rebindKeysetColumns(array $where, array $mapping, bool $output): array
    {
        if (isset($where['keysetColumn'])) {
            $parameter = $where['keysetColumn'];
            if (isset($mapping[$parameter])) {
                $where['column'] = $mapping[$parameter][$output ? 1 : 0];
            } elseif ($output) {
                $where['column'] = $parameter;
            }
            unset($where['keysetColumn']);
        }
        if ($where['type'] === 'Nested') {
            $where['query'] = clone $where['query'];
            // @phpstan-ignore property.notFound (nested predicates always hold query builders)
            foreach ($where['query']->wheres as $index => $nested) {
                $where['query']->wheres[$index] = $this->rebindKeysetColumns($nested, $mapping, $output);
            }
        }

        return $where;
    }

    /**
     * Restore membership ordering from live entries and the orders paging removed.
     *
     * Drivers use this when their clauses select rows according to the original order.
     */
    protected function restoreKeysetOrdering(): void
    {
        $orders = array_values(array_filter($this->orders ?? [], static fn (array $order): bool => ! isset($order['keyset'])));
        foreach (array_reverse($this->removedKeysetOrders) as $removed) {
            array_splice($orders, $removed['index'], 0, [$removed['order']]);
            array_splice($this->bindings['order'], $removed['bindingOffset'], 0, $removed['bindings']);
        }
        $this->orders = [];
        foreach ($orders as $order) {
            if (isset($order['keysetDirection'])) {
                $order['direction'] = $order['keysetDirection'];
            }
            $this->orders[] = $order;
        }
        $this->removedKeysetOrders = [];
    }

    /**
     * Move row selection inside a derived table while retaining the page outside it.
     */
    protected function isolateKeysetSelect(bool $limitSelectsRows): void
    {
        $aggregate = $this->aggregate;
        $inner = $this->cloneWithoutClauses(
            ['aggregate', 'unions', 'unionOrders', 'unionLimit', 'unionOffset', 'timeout'],
            ['union', 'unionOrder'],
        );
        $inner->columns ??= ['*'];
        $limit = $this->limit;
        $offset = $this->offset;
        if (! $limitSelectsRows) {
            $inner->limit = $inner->offset = null;
            // Grouped rows need only the outer page order; sorting them again adds no selection guarantee.
            $inner->orders = null;
            $inner->bindings['order'] = [];
        }
        $this->resetProperties([
            'aggregate', 'columns', 'distinct', 'from', 'indexHint', 'joins', 'wheres', 'groups', 'havings',
            'orders', 'limit', 'groupLimit', 'offset', 'lock',
        ]);
        foreach (['select', 'from', 'join', 'where', 'groupBy', 'having', 'order'] as $binding) {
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
     * Get the count of the total records for the paginator.
     *
     * @param array<ExpressionContract|string> $columns
     * @return int<0, max>
     */
    public function getCountForPagination(array $columns = ['*']): int
    {
        $previousOverride = $this->fetchUsingOverride;
        $this->fetchUsingOverride = [];

        try {
            $query = $this;

            // Count preparation needs the completed clauses without consuming the page's callbacks.
            if ($this->beforeQueryCallbacks !== []) {
                $query = $this->clone();
                $query->applyBeforeQueryCallbacks();
            }

            $results = $query->prepareForSelect()->runPaginationCountQuery($columns);
        } finally {
            $this->fetchUsingOverride = $previousOverride;
        }

        // Once we have run the pagination count query, we will get the resulting count and
        // take into account what type of query it was. When there is a group by we will
        // just return the count of the entire results set since that will be correct.
        if (! isset($results[0])) {
            return 0;
        }
        if (is_object($results[0])) {
            // @phpstan-ignore return.type (SQL counts are nonnegative)
            return (int) $results[0]->aggregate;
        }

        // @phpstan-ignore return.type (SQL counts are nonnegative)
        return (int) array_change_key_case((array) $results[0])['aggregate'];
    }

    /**
     * Run a pagination count query.
     *
     * @param array<ExpressionContract|string> $columns
     * @return array<array-key, array<string, mixed>|object{aggregate: mixed}|stdClass>
     */
    protected function runPaginationCountQuery(array $columns = ['*']): array
    {
        if ($this->groups || $this->havings) {
            $clone = $this->cloneForPaginationCount();
            $countQuery = $this->newQuery();

            // The clone becomes an inner derived table, so its timeout belongs on the executed count statement.
            $countQuery->timeout = $clone->timeout;
            $countQuery->useWritePdo = $clone->useWritePdo;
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

        $without = $this->unions ? ['unionOrders', 'unionLimit', 'unionOffset'] : ['columns', 'orders', 'limit', 'offset'];

        return $this->cloneWithoutClauses($without, $this->unions ? ['unionOrder'] : ['select', 'order'])
            ->setAggregate('count', $this->withoutSelectAliases($columns))
            ->get()->all();
    }

    /**
     * Clone the existing query instance for usage in a pagination subquery.
     */
    protected function cloneForPaginationCount(): static
    {
        // A union's page bounds belong to the union, not its first SELECT.
        // Retain that SELECT's limits and ordering so the count sees the same rows.
        return $this->cloneWithoutClauses(
            $this->unions ? ['unionOrders', 'unionLimit', 'unionOffset'] : ['orders', 'limit', 'offset'],
            [$this->unions ? 'unionOrder' : 'order'],
        );
    }

    /**
     * Remove the column aliases since they will break count queries.
     *
     * @param array<ExpressionContract|string> $columns
     * @return array<ExpressionContract|string>
     */
    protected function withoutSelectAliases(array $columns): array
    {
        foreach ($columns as $key => $column) {
            if (is_string($column) && ($aliasPosition = stripos($column, ' as ')) !== false) {
                $columns[$key] = substr($column, 0, $aliasPosition);
            }
        }

        return $columns;
    }

    /**
     * Get a lazy collection for the given query.
     *
     * @return LazyCollection<int, TValue>
     */
    public function cursor(): LazyCollection
    {
        $this->columns ??= ['*'];

        return new LazyCollection(function () {
            $this->applyBeforeQueryCallbacks();
            $query = $this->prepareForSelect();
            // toSql() and applyAfterQueryCallbacks() are overridable, so only this class skips them.
            $isBaseBuilder = static::class === self::class;
            // Deferred execution must read the public query mode, not a scoped terminal override.
            foreach ($query->connection->cursor(
                $isBaseBuilder ? $query->grammar->compileSelect($query) : $query->toSql(),
                $query->getBindings(),
                ! $query->useWritePdo,
                $query->fetchUsing
            ) as $key => $item) {
                // With no callback registered, a row comes back as it is.
                if ($isBaseBuilder && $this->afterQueryCallbacks === []) {
                    yield $key => $item;

                    continue;
                }

                $items = $this->applyAfterQueryCallbacks(new Collection([$item]));

                if ($items->isNotEmpty()) {
                    yield $key => $items->first();
                }
            }
        });
    }

    /**
     * Throw an exception if the query doesn't have an orderBy clause.
     *
     * @throws RuntimeException
     */
    protected function enforceOrderBy(): void
    {
        // A union's inner orders select member rows; only its outer order sorts the result.
        if (empty($this->unions ? $this->unionOrders : $this->orders)) {
            throw new RuntimeException($this->unions
                ? 'You must specify an orderBy clause after the union when using this function.'
                : 'You must specify an orderBy clause when using this function.');
        }
    }

    /**
     * Get a collection instance containing the values of a given column.
     *
     * @return Collection<array-key, mixed>
     */
    public function pluck(ExpressionContract|string $column, ?string $key = null): Collection
    {
        return $this->pluckWithColumn($column, $key)[0];
    }

    /**
     * Get column values and the returned field name for Eloquent attribute conversion.
     *
     * @return array{Collection<array-key, mixed>, null|string}
     */
    public function pluckWithColumn(ExpressionContract|string $column, ?string $key = null): array
    {
        $previousOverride = $this->fetchUsingOverride;
        $this->fetchUsingOverride = [];

        try {
            $fetchColumn = false;
            $columns = is_null($key) || $key === $column ? [$column] : [$column, $key];

            // First, we will need to select the results of the query accounting for the
            // given columns / key. Once we have the results, we will be able to take
            // the results and get the exact data that was requested for the query.
            if (static::class === self::class) {
                // onceWithColumns() is overridable and needs a closure, so only this class sets the columns itself.
                $original = $this->columns;
                $this->columns ??= $columns;

                try {
                    $queryResult = $this->selectForPluck($column, $key, $fetchColumn);
                } finally {
                    $this->columns = $original;
                }
            } else {
                $queryResult = $this->onceWithColumns($columns, function () use ($column, $key, &$fetchColumn): array {
                    return $this->selectForPluck($column, $key, $fetchColumn);
                });
            }

            if (empty($queryResult)) {
                return [new Collection, null];
            }

            if ($fetchColumn) {
                return [$this->applyAfterQueryCallbacks(new Collection($queryResult)), $this->stripTableForPluck($column)];
            }

            // If the columns are qualified with a table or have an alias, we cannot use
            // those directly in the "pluck" operations since the results from the DB
            // are only keyed by the column itself. We'll strip the table out here.
            // Databases choose different names for unaliased expressions. Use the
            // returned field name instead of trying to infer it from the SQL.
            $column = $column instanceof ExpressionContract
                ? (string) array_key_first((array) $queryResult[0])
                : $this->stripTableForPluck($column);

            $key = $this->stripTableForPluck($key);

            return [$this->applyAfterQueryCallbacks(
                is_array($queryResult[0])
                    ? $this->pluckFromArrayColumn($queryResult, $column, $key)
                    : $this->pluckFromObjectColumn($queryResult, $column, $key)
            ), $column];
        } finally {
            $this->fetchUsingOverride = $previousOverride;
        }
    }

    /**
     * Run the select for a pluck and report whether its rows are the column's bare values.
     *
     * @return array<array-key, mixed>
     */
    private function selectForPluck(ExpressionContract|string $column, ?string $key, bool &$fetchColumn): array
    {
        // PDO-only fetch modes require the projection finalized by callbacks.
        $this->applyBeforeQueryCallbacks();
        $fetchColumn = $this->connection instanceof PdoConnection
            && is_string($column) && $key === null && $this->columns === [$column];

        if ($fetchColumn) {
            $this->fetchUsingOverride = [PDO::FETCH_COLUMN];
        }

        // runSelect() and toSql() are overridable and prepare the query again, so only this class skips them.
        $results = static::class === self::class
            ? $this->prepareForSelect()->runPreparedSelect()
            : $this->runSelect();
        $this->fetchUsingOverride = [];

        return $this->processor->processSelect($this, $results);
    }

    /**
     * Strip off the table name or alias from a column identifier.
     *
     * @return ($column is null ? null : string)
     */
    protected function stripTableForPluck(ExpressionContract|string|null $column): ?string
    {
        if (is_null($column)) {
            return $column;
        }

        $columnString = $column instanceof ExpressionContract
            ? $this->grammar->getValue($column)
            : $column;

        if (($position = strripos($columnString, ' as ')) !== false) {
            return substr($columnString, $position + 4);
        }

        $position = strrpos($columnString, '.');

        return $position === false ? $columnString : substr($columnString, $position + 1);
    }

    /**
     * Retrieve column values from rows represented as objects.
     *
     * @param array<array-key, mixed> $queryResult
     * @return Collection<array-key, mixed>
     */
    protected function pluckFromObjectColumn(array $queryResult, string $column, ?string $key): Collection
    {
        $results = [];

        if (is_null($key)) {
            foreach ($queryResult as $row) {
                $results[] = $row->{$column};
            }
        } else {
            foreach ($queryResult as $row) {
                $results[$row->{$key}] = $row->{$column};
            }
        }

        return new Collection($results);
    }

    /**
     * Retrieve column values from rows represented as arrays.
     *
     * @param array<array-key, mixed> $queryResult
     * @return Collection<array-key, mixed>
     */
    protected function pluckFromArrayColumn(array $queryResult, string $column, ?string $key): Collection
    {
        $results = [];

        if (is_null($key)) {
            foreach ($queryResult as $row) {
                $results[] = $row[$column];
            }
        } else {
            foreach ($queryResult as $row) {
                $results[$row[$key]] = $row[$column];
            }
        }

        return new Collection($results);
    }

    /**
     * Concatenate values of a given column as a string.
     */
    public function implode(string $column, string $glue = ''): string
    {
        return $this->pluck($column)->implode($glue);
    }

    /**
     * Determine if any rows exist for the current query.
     */
    public function exists(): bool
    {
        $this->applyBeforeQueryCallbacks();
        $query = $this->prepareForSelect();

        $results = $query->connection->select(
            $query->grammar->compileExists($query),
            $query->getBindings(),
            ! $query->useWritePdo
        );

        // If the results have rows, we will get the row and see if the exists column is a
        // boolean true. If there are no results for this query we will return false as
        // there are no rows for this query at all, and we can return that info here.
        if (isset($results[0])) {
            $results = (array) $results[0];

            return (bool) $results['exists'];
        }

        return false;
    }

    /**
     * Determine if no rows exist for the current query.
     */
    public function doesntExist(): bool
    {
        return ! $this->exists();
    }

    /**
     * Execute the given callback if no rows exist for the current query.
     */
    public function existsOr(Closure $callback): mixed
    {
        return $this->exists() ? true : $callback();
    }

    /**
     * Execute the given callback if rows exist for the current query.
     */
    public function doesntExistOr(Closure $callback): mixed
    {
        return $this->doesntExist() ? true : $callback();
    }

    /**
     * Retrieve the "count" result of the query.
     *
     * @return int<0, max>
     */
    public function count(ExpressionContract|string $columns = '*'): int
    {
        // @phpstan-ignore return.type (SQL counts are nonnegative)
        return (int) $this->aggregate(__FUNCTION__, Arr::wrap($columns));
    }

    /**
     * Retrieve the minimum value of a given column.
     */
    public function min(ExpressionContract|string $column): mixed
    {
        return $this->aggregate(__FUNCTION__, [$column]);
    }

    /**
     * Retrieve the maximum value of a given column.
     */
    public function max(ExpressionContract|string $column): mixed
    {
        return $this->aggregate(__FUNCTION__, [$column]);
    }

    /**
     * Retrieve the sum of the values of a given column.
     *
     * @return float|int|string
     */
    public function sum(ExpressionContract|string $column): mixed
    {
        $result = $this->aggregate(__FUNCTION__, [$column]);

        return $result ?: 0;
    }

    /**
     * Retrieve the average of the values of a given column.
     *
     * @return null|float|int|string
     */
    public function avg(ExpressionContract|string $column): mixed
    {
        return $this->aggregate(__FUNCTION__, [$column]);
    }

    /**
     * Alias for the "avg" method.
     *
     * @return null|float|int|string
     */
    public function average(ExpressionContract|string $column): mixed
    {
        return $this->avg($column);
    }

    /**
     * Execute an aggregate function on the database.
     *
     * @param array<array-key, ExpressionContract|string> $columns
     */
    public function aggregate(string $function, array $columns = ['*']): mixed
    {
        $previousOverride = $this->fetchUsingOverride;
        $this->fetchUsingOverride = [];

        try {
            $query = $this;
            // Callbacks may add projections, unions or HAVING. Decide what to retain
            // after those clauses exist, without consuming the original query's callbacks.
            if ($this->beforeQueryCallbacks !== []) {
                $query = $this->clone();
                $query->applyBeforeQueryCallbacks();
            }

            $query = $query->prepareForSelect();
            $keepsColumns = $query->unions || $query->havings;
            $results = $query->cloneWithoutClauses($keepsColumns ? [] : ['columns'], $keepsColumns ? [] : ['select'])
                ->setAggregate($function, $columns)
                ->get($columns);
        } finally {
            $this->fetchUsingOverride = $previousOverride;
        }

        if (! $results->isEmpty()) {
            return array_change_key_case((array) $results[0])['aggregate'];
        }

        return null;
    }

    /**
     * Execute a numeric aggregate function on the database.
     *
     * @param array<array-key, ExpressionContract|string> $columns
     */
    public function numericAggregate(string $function, array $columns = ['*']): float|int
    {
        $result = $this->aggregate($function, $columns);

        // If there is no result, we can obviously just return 0 here. Next, we will check
        // if the result is an integer or float. If it is already one of these two data
        // types we can just return the result as-is, otherwise we will convert this.
        if (! $result) {
            return 0;
        }

        if (is_int($result) || is_float($result)) {
            return $result;
        }

        // If the result doesn't contain a decimal place, we will assume it is an int then
        // cast it to one. When it does we will cast it to a float since it needs to be
        // cast to the expected data type for the developers out of pure convenience.
        return ! str_contains((string) $result, '.')
            ? (int) $result
            : (float) $result;
    }

    /**
     * Set the aggregate property without running the query.
     *
     * @param array<ExpressionContract|string> $columns
     * @return $this
     */
    protected function setAggregate(string $function, array $columns): static
    {
        $this->aggregate = ['function' => $function, 'columns' => $columns];

        if (! $this->shouldPreserveAggregateOrdering()) {
            $this->orders = null;

            $this->bindings['order'] = [];
        }

        return $this;
    }

    /**
     * Determine whether ordering selects rows retained by the aggregate's inner query.
     */
    protected function shouldPreserveAggregateOrdering(): bool
    {
        // Bounded union members need their original order to select the same rows.
        return (bool) $this->groups || ($this->unions && ($this->limit !== null || $this->offset !== null));
    }

    /**
     * Execute the given callback while selecting the given columns.
     *
     * After running the callback, the columns are reset to the original value.
     *
     * @template TResult
     *
     * @param array<ExpressionContract|string> $columns
     * @param callable(): TResult $callback
     * @return TResult
     */
    protected function onceWithColumns(array $columns, callable $callback): mixed
    {
        $original = $this->columns;

        if (is_null($original)) {
            $this->columns = $columns;
        }

        try {
            return $callback();
        } finally {
            $this->columns = $original;
        }
    }

    /**
     * Insert new records into the database.
     *
     * @param array<array-key, mixed> $values
     */
    public function insert(array $values): bool
    {
        // Since every insert gets treated like a batch insert, we will make sure the
        // bindings are structured in a way that is convenient when building these
        // inserts statements by verifying these elements are actually an array.
        if (empty($values)) {
            return true;
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        }

        // Here, we will sort the insert keys for every record so that each insert is
        // in the same order for the record. We need to make sure this is the case
        // so there are not any errors or problems when inserting these records.
        else {
            foreach ($values as $key => $value) {
                // Numeric comparison can tie distinct column names such as "1" and "01".
                ksort($value, SORT_STRING);

                $values[$key] = $value;
            }
        }

        $this->applyBeforeQueryCallbacks();

        // Finally, we will run this query against the database connection and return
        // the results. We will need to also flatten these bindings before running
        // the query so they are all in one huge, flattened array for execution.
        return $this->connection->insert(
            $this->grammar->compileInsert($this, $values),
            $this->recordBindings($values)
        );
    }

    /**
     * Insert new records into the database while ignoring errors.
     *
     * @param array<array-key, mixed> $values
     * @return int<0, max>
     */
    public function insertOrIgnore(array $values): int
    {
        if (empty($values)) {
            return 0;
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        } else {
            foreach ($values as $key => $value) {
                ksort($value, SORT_STRING);

                $values[$key] = $value;
            }
        }

        $this->applyBeforeQueryCallbacks();

        // @phpstan-ignore return.type (affected row counts are nonnegative)
        return $this->connection->affectingStatement(
            $this->grammar->compileInsertOrIgnore($this, $values),
            $this->recordBindings($values)
        );
    }

    /**
     * Insert new records into the database and return the specified columns.
     *
     * @param array<array-key, mixed> $values
     * @param non-empty-array<string> $returning
     * @return Collection<int, object>
     */
    public function insertReturning(array $values, array $returning = ['*']): Collection
    {
        if ($values === []) {
            return new Collection;
        }

        if ($returning === []) {
            throw new InvalidArgumentException('The returning columns must not be empty.');
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        } else {
            foreach ($values as $key => $value) {
                ksort($value, SORT_STRING);

                $values[$key] = $value;
            }
        }

        $this->applyBeforeQueryCallbacks();

        $sql = $this->grammar->compileInsertReturning($this, $values, $returning);

        $this->connection->recordsHaveBeenModified();

        return new Collection(
            $this->connection->selectFromWriteConnection($sql, $this->recordBindings($values))
        );
    }

    /**
     * Insert records while ignoring conflicts and return the inserted rows.
     *
     * @param array<array-key, mixed> $values
     * @param non-empty-array<string> $returning
     * @param null|non-empty-array<non-empty-string>|non-empty-string $uniqueBy
     * @return Collection<int, object>
     */
    public function insertOrIgnoreReturning(array $values, array $returning = ['*'], array|string|null $uniqueBy = null): Collection
    {
        if ($values === []) {
            return new Collection;
        }

        if ($uniqueBy === [] || $uniqueBy === '') {
            throw new InvalidArgumentException('The unique columns must not be empty.');
        }

        if ($returning === []) {
            throw new InvalidArgumentException('The returning columns must not be empty.');
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        } else {
            foreach ($values as $key => $value) {
                ksort($value, SORT_STRING);

                $values[$key] = $value;
            }
        }

        $this->applyBeforeQueryCallbacks();

        $sql = $this->grammar->compileInsertOrIgnoreReturning(
            $this,
            $values,
            $returning,
            $uniqueBy === null ? null : Arr::wrap($uniqueBy)
        );

        $result = new Collection(
            $this->connection->selectFromWriteConnection(
                $sql,
                $this->recordBindings($values)
            )
        );

        $this->connection->recordsHaveBeenModified($result->isNotEmpty());

        return $result;
    }

    /**
     * Insert a new record and get the value of the primary key.
     *
     * @param array<array-key, mixed> $values
     */
    public function insertGetId(array $values, ?string $sequence = null): int|string
    {
        $this->applyBeforeQueryCallbacks();

        $sql = $this->grammar->compileInsertGetId($this, $values, $sequence);

        $values = $this->cleanBindings($values);

        return $this->processor->processInsertGetId($this, $sql, $values, $sequence);
    }

    /**
     * Insert new records into the table using a subquery.
     *
     * @param array<array-key, ExpressionContract|string> $columns
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function insertUsing(array $columns, Closure|self|EloquentBuilder|Relation|string $query): int
    {
        $this->applyBeforeQueryCallbacks();

        [$sql, $bindings] = $this->createSub($query);

        return $this->connection->affectingStatement(
            $this->grammar->compileInsertUsing($this, $columns, $sql),
            $this->cleanBindings($bindings)
        );
    }

    /**
     * Insert new records into the table using a subquery while ignoring errors.
     *
     * @param array<array-key, ExpressionContract|string> $columns
     * @param Closure|self|EloquentBuilder<*>|Relation<*, *, *>|string $query
     */
    public function insertOrIgnoreUsing(array $columns, Closure|self|EloquentBuilder|Relation|string $query): int
    {
        $this->applyBeforeQueryCallbacks();

        [$sql, $bindings] = $this->createSub($query);

        return $this->connection->affectingStatement(
            $this->grammar->compileInsertOrIgnoreUsing($this, $columns, $sql),
            $this->cleanBindings($bindings)
        );
    }

    /**
     * Update records in the database.
     *
     * @param array<array-key, mixed> $values
     * @return int<0, max>
     */
    public function update(array $values): int
    {
        $this->applyBeforeQueryCallbacks();

        $columns = [];
        $bindings = [];

        foreach ($values as $key => $value) {
            if (! is_object($value)) {
                $columns[$key] = $bindings[$key] = $value;

                continue;
            }

            if ($value instanceof Collection) {
                $columns[$key] = $bindings[$key] = $value->all();
            } elseif ($value instanceof self || $value instanceof EloquentBuilder || $value instanceof Relation) {
                [$query, $subBindings] = $this->parseSub($value);

                $columns[$key] = new Expression("({$query})");
                $bindings[$key] = fn (): array => $subBindings;
            } else {
                $columns[$key] = $value;
                $bindings[$key] = $value instanceof UnitEnum ? enum_value($value) : $value;
            }
        }

        $sql = $this->grammar->compileUpdate($this, $columns);

        // @phpstan-ignore return.type (affected row counts are nonnegative)
        return $this->connection->update($sql, $this->cleanBindings(
            isset($this->joins)
                ? $this->grammar->prepareBindingsForUpdateWithJoins($this->bindings, $bindings)
                : $this->grammar->prepareBindingsForUpdate($this->bindings, $bindings)
        ));
    }

    /**
     * Update records in a PostgreSQL database using the update from syntax.
     *
     * @param array<array-key, mixed> $values
     *
     * @throws LogicException
     */
    public function updateFrom(array $values): int
    {
        if (! method_exists($this->grammar, 'compileUpdateFrom')) {
            throw new LogicException('This database engine does not support the updateFrom method.');
        }

        $this->applyBeforeQueryCallbacks();

        // @phpstan-ignore method.notFound (driver-specific method checked by method_exists above)
        $sql = $this->grammar->compileUpdateFrom($this, $values);

        $bindings = $this->bindings;
        $bindings['join'] = [];

        foreach ($this->joins ?? [] as $join) {
            foreach ($join->getRawBindings() as $type => $joinBindings) {
                if ($type === 'from') {
                    array_push($bindings['from'], ...$joinBindings);

                    continue;
                }

                foreach ($joinBindings as $binding) {
                    if (is_array($binding) || $binding instanceof Enumerable) {
                        // Laravel flattens these groups with Arr::flatten(), which flattens a nested value too.
                        array_push($bindings['join'], ...Arr::flatten([$binding]));
                    } else {
                        $bindings['join'][] = $binding;
                    }
                }
            }
        }

        return $this->connection->update($sql, $this->cleanBindings(
            // @phpstan-ignore method.notFound (driver-specific method checked by method_exists above)
            $this->grammar->prepareBindingsForUpdateFrom($bindings, $values)
        ));
    }

    /**
     * Insert or update a record matching the attributes, and fill it with values.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(callable(bool): array<array-key, mixed>) $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): bool
    {
        $exists = $this->where($attributes)->exists();

        if (! is_array($values)) {
            $values = $values($exists);
        }

        if (! $exists) {
            return $this->insert(array_replace($attributes, $values));
        }

        if (empty($values)) {
            return true;
        }

        return (bool) $this->limit(1)->update($values);
    }

    /**
     * Insert new records or update the existing ones.
     *
     * Integer keys in $update list columns by value. Only string keys assign values
     * to columns, and PHP converts integer strings such as '2024' to integer keys.
     *
     * @param array<array-key, mixed> $values
     * @param non-empty-array<int, non-empty-string>|non-empty-string $uniqueBy
     * @param null|array<array-key, mixed> $update
     *
     * @throws InvalidArgumentException
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        if ($uniqueBy === [] || $uniqueBy === '') {
            throw new InvalidArgumentException('The unique columns must not be empty.');
        }

        if (empty($values)) {
            return 0;
        }
        if ($update === []) {
            return (int) $this->insert($values);
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        } else {
            foreach ($values as $key => $value) {
                ksort($value, SORT_STRING);

                $values[$key] = $value;
            }
        }

        $update ??= array_keys(array_first($values));

        $this->applyBeforeQueryCallbacks();

        $updates = [];

        foreach ($update as $key => $value) {
            if (! is_int($key)) {
                $updates[] = $value;
            }
        }

        $bindings = $this->recordBindings($values, $updates);

        return $this->connection->affectingStatement(
            $this->grammar->compileUpsert($this, $values, (array) $uniqueBy, $update),
            $bindings
        );
    }

    /**
     * Increment a column's value by a given amount.
     *
     * @param array<array-key, mixed> $extra
     * @return int<0, max>
     *
     * @throws InvalidArgumentException
     */
    public function increment(string $column, mixed $amount = 1, array $extra = []): int
    {
        if (! is_numeric($amount)) {
            throw new InvalidArgumentException('Non-numeric value passed to increment method.');
        }

        // PHP turns canonical integer names into array keys that incrementEach rejects as list input.
        if ((string) (int) $column === $column) {
            $columns = [$column => $this->arithmeticExpression($column, '+', $amount)];

            return $this->update($extra === [] ? $columns : array_replace($columns, $extra));
        }

        return $this->incrementEach([$column => $amount], $extra);
    }

    /**
     * Increment the given column's values by the given amounts.
     *
     * @param array<string, float|int|numeric-string> $columns
     * @param array<array-key, mixed> $extra
     * @return int<0, max>
     *
     * @throws InvalidArgumentException
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        foreach ($columns as $column => $amount) {
            if (! is_numeric($amount)) {
                throw new InvalidArgumentException("Non-numeric value passed as increment amount for column: '{$column}'.");
            }
            if (! is_string($column)) {
                throw new InvalidArgumentException('Non-associative array passed to incrementEach method.');
            }

            $columns[$column] = $this->arithmeticExpression($column, '+', $amount);
        }

        return $this->update($extra === [] ? $columns : array_replace($columns, $extra));
    }

    /**
     * Decrement a column's value by a given amount.
     *
     * @param array<array-key, mixed> $extra
     * @return int<0, max>
     *
     * @throws InvalidArgumentException
     */
    public function decrement(string $column, mixed $amount = 1, array $extra = []): int
    {
        if (! is_numeric($amount)) {
            throw new InvalidArgumentException('Non-numeric value passed to decrement method.');
        }

        if ((string) (int) $column === $column) {
            $columns = [$column => $this->arithmeticExpression($column, '-', $amount)];

            return $this->update($extra === [] ? $columns : array_replace($columns, $extra));
        }

        return $this->decrementEach([$column => $amount], $extra);
    }

    /**
     * Decrement the given column's values by the given amounts.
     *
     * @param array<string, float|int|numeric-string> $columns
     * @param array<array-key, mixed> $extra
     * @return int<0, max>
     *
     * @throws InvalidArgumentException
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        foreach ($columns as $column => $amount) {
            if (! is_numeric($amount)) {
                throw new InvalidArgumentException("Non-numeric value passed as decrement amount for column: '{$column}'.");
            }
            if (! is_string($column)) {
                throw new InvalidArgumentException('Non-associative array passed to decrementEach method.');
            }

            $columns[$column] = $this->arithmeticExpression($column, '-', $amount);
        }

        return $this->update($extra === [] ? $columns : array_replace($columns, $extra));
    }

    /**
     * Build an assignment expression for a validated increment or decrement.
     */
    private function arithmeticExpression(string $column, string $operator, int|float|string $amount): ExpressionContract
    {
        $amount = is_float($amount) ? Number::toString($amount) : $amount;

        return $this->raw("{$this->grammar->wrap($column)} {$operator} {$amount}");
    }

    /**
     * Delete records from the database.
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

        return $this->connection->delete(
            $this->grammar->compileDelete($this),
            $this->cleanBindings(
                $this->grammar->prepareBindingsForDelete($this->bindings)
            )
        );
    }

    /**
     * Run a "truncate" statement on the table.
     */
    public function truncate(): void
    {
        $this->applyBeforeQueryCallbacks();

        foreach ($this->grammar->compileTruncate($this) as $sql => $bindings) {
            $this->connection->statement($sql, $bindings);
        }
    }

    /**
     * Get a new instance of the query builder.
     */
    public function newQuery(): static
    {
        // @phpstan-ignore return.type (Constructor arguments do not carry the template types bound by the subclass.)
        return new static($this->connection, $this->grammar, $this->processor);
    }

    /**
     * Create a new query instance for a sub-query.
     *
     * @return self<TKey, TValue, TBindingType>
     */
    protected function forSubQuery(): self
    {
        return $this->newQuery();
    }

    /**
     * Get all of the query builder's columns in a text-only array with all expressions evaluated.
     *
     * @return array<array-key, string>
     */
    public function getColumns(): array
    {
        return ! is_null($this->columns)
            ? array_map(fn ($column) => $this->grammar->getValue($column), $this->columns)
            : [];
    }

    /**
     * Create a raw database expression.
     */
    public function raw(string|int|float $value): ExpressionContract
    {
        return $this->connection->raw($value);
    }

    /**
     * Get the query builder instances that are used in the union of the query.
     *
     * @return Collection<int, self>
     */
    protected function getUnionBuilders(): Collection
    {
        return isset($this->unions)
            ? (new Collection($this->unions))->pluck('query')
            : new Collection;
    }

    /**
     * Get the "limit" value for the query or null if it's not set.
     */
    public function getLimit(): ?int
    {
        $value = $this->unions ? $this->unionLimit : $this->limit;

        return ! is_null($value) ? (int) $value : null;
    }

    /**
     * Get the "offset" value for the query or null if it's not set.
     */
    public function getOffset(): ?int
    {
        $value = $this->unions ? $this->unionOffset : $this->offset;

        return ! is_null($value) ? (int) $value : null;
    }

    /**
     * Get the current query value bindings in a flattened array.
     *
     * @return list<mixed>
     */
    public function getBindings(): array
    {
        $bindings = [];

        foreach ($this->getBindingsForSelect() as $group) {
            foreach ($group as $binding) {
                if (is_array($binding) || $binding instanceof Enumerable) {
                    // Laravel flattens the groups with Arr::flatten(), which flattens a nested value too.
                    array_push($bindings, ...Arr::flatten([$binding]));
                } else {
                    $bindings[] = $binding;
                }
            }
        }

        return $bindings;
    }

    /**
     * Get the binding groups in the order used by this select statement.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function getBindingsForSelect(): array
    {
        return $this->grammar->prepareBindingsForSelect($this->prepareForSelect());
    }

    /**
     * Get the raw array of bindings.
     *
     * @return array<BaseBindingType|TBindingType, array<int, mixed>>
     */
    public function getRawBindings(): array
    {
        return $this->bindings;
    }

    /**
     * Set the bindings on the query builder.
     *
     * @param array<int, mixed> $bindings
     * @param BaseBindingType|TBindingType $type
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function setBindings(array $bindings, string $type = 'where'): static
    {
        if (! array_key_exists($type, $this->bindings)) {
            throw new InvalidArgumentException("Invalid binding type: {$type}.");
        }

        foreach ($bindings as $key => $binding) {
            $bindings[$key] = $this->castBinding($binding);
        }

        $this->bindings[$type] = $bindings;

        return $this;
    }

    /**
     * Add a binding to the query.
     *
     * @param BaseBindingType|TBindingType $type
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function addBinding(mixed $value, string $type = 'where'): static
    {
        if (! array_key_exists($type, $this->bindings)) {
            throw new InvalidArgumentException("Invalid binding type: {$type}.");
        }

        if (is_array($value)) {
            if (! array_is_list($this->bindings[$type])) {
                $this->bindings[$type] = array_values($this->bindings[$type]);
            }

            // Unlike Laravel, only the new values are cast: setBindings() casts what it stores.
            $bindings = &$this->bindings[$type];

            if (static::class === self::class || static::class === JoinClause::class) {
                // castBinding() is overridable, so only this class and JoinClause, which inherit it, cast in place.
                foreach ($value as $binding) {
                    $bindings[] = $binding instanceof UnitEnum ? enum_value($binding) : $binding;
                }
            } else {
                foreach ($value as $binding) {
                    $bindings[] = $this->castBinding($binding);
                }
            }
        } else {
            $this->bindings[$type][] = $this->castBinding($value);
        }

        return $this;
    }

    /**
     * Cast the given binding value.
     */
    public function castBinding(mixed $value): mixed
    {
        if ($value instanceof UnitEnum) {
            return enum_value($value);
        }

        return $value;
    }

    /**
     * Merge an array of bindings into our bindings.
     *
     * @return $this
     */
    public function mergeBindings(self $query): static
    {
        $query->applyBeforeQueryCallbacks();
        $this->bindings = array_merge_recursive($this->bindings, $query->getBindingsForSelect());

        return $this;
    }

    /**
     * Remove all of the expressions from a list of bindings.
     *
     * @param array<mixed> $bindings
     * @return list<mixed>
     */
    public function cleanBindings(array $bindings): array
    {
        $cleaned = [];

        if (static::class === self::class || static::class === JoinClause::class) {
            // castBinding() is overridable, so only this class and JoinClause, which inherit it, cast in place.
            foreach ($bindings as $binding) {
                if (! is_object($binding)) {
                    $cleaned[] = $binding;
                } elseif (! $binding instanceof ExpressionContract) {
                    $cleaned[] = $binding instanceof UnitEnum ? enum_value($binding) : $binding;
                }
            }

            return $cleaned;
        }

        foreach ($bindings as $binding) {
            if (! $binding instanceof ExpressionContract) {
                $cleaned[] = $this->castBinding($binding);
            }
        }

        return $cleaned;
    }

    /**
     * Get the bindings for the values of the given records, followed by any extra values.
     *
     * @param array<array-key, array<array-key, mixed>> $records
     * @param list<mixed> $extra
     * @return list<mixed>
     */
    private function recordBindings(array $records, array $extra = []): array
    {
        $bindings = [];

        if (static::class === self::class) {
            // cleanBindings() and castBinding() are overridable, so only this class, which inherits them, does their work here.
            foreach ($records as $record) {
                foreach ($record as $value) {
                    if (! is_object($value)) {
                        $bindings[] = $value;
                    } elseif (! $value instanceof ExpressionContract) {
                        $bindings[] = $value instanceof UnitEnum ? enum_value($value) : $value;
                    }
                }
            }

            if ($extra !== []) {
                array_push($bindings, ...$this->cleanBindings($extra));
            }

            return $bindings;
        }

        foreach ($records as $record) {
            foreach ($record as $value) {
                $bindings[] = $value;
            }
        }

        if ($extra !== []) {
            array_push($bindings, ...$extra);
        }

        return $this->cleanBindings($bindings);
    }

    /**
     * Get a scalar type value from an unknown type of input.
     */
    protected function flattenValue(mixed $value): mixed
    {
        return is_array($value) ? head(Arr::flatten($value)) : $value;
    }

    /**
     * Get the default key name of the table.
     */
    protected function defaultKeyName(): string
    {
        return 'id';
    }

    /**
     * Get the database connection instance.
     */
    public function getConnection(): ConnectionInterface
    {
        return $this->connection;
    }

    /**
     * Ensure the database connection supports vector queries.
     *
     * @throws RuntimeException
     */
    protected function ensureConnectionSupportsVectors(): void
    {
        if (! $this->getGrammar()->supportsVectorDistance()) {
            throw new RuntimeException('Vector distance queries are only supported by Postgres and MariaDB.');
        }
    }

    /**
     * Get the database query processor instance.
     */
    public function getProcessor(): Processor
    {
        return $this->processor;
    }

    /**
     * Get the query grammar instance.
     */
    public function getGrammar(): Grammar
    {
        return $this->grammar;
    }

    /**
     * Set the unique, non-null column that identifies rows for limited or joined SQLite writes.
     * Joined mass pruning on MySQL and MariaDB also uses this column in place of the model's primary key.
     *
     * @return $this
     */
    public function identifiedBy(string $column): static
    {
        $this->writeKey = $column;

        return $this;
    }

    /**
     * Use the write connection when executing the query.
     *
     * @return $this
     */
    public function useWritePdo(): static
    {
        $this->useWritePdo = true;

        return $this;
    }

    /**
     * Set the PDO fetch mode arguments for the query.
     *
     * The @return $this tag lets @phpstan-this-out reach a chained call.
     *
     * @return $this
     *
     * @phpstan-this-out self<array-key, mixed, TBindingType>
     */
    public function fetchUsing(mixed ...$fetchUsing): static
    {
        $this->fetchUsing = $fetchUsing;

        return $this;
    }

    /**
     * Determine if the value is a query builder instance or a Closure.
     *
     * @phpstan-assert-if-true Closure|self|EloquentBuilder<*>|Relation<*, *, *> $value
     */
    protected function isQueryable(mixed $value): bool
    {
        return $value instanceof self
               || $value instanceof EloquentBuilder
               || $value instanceof Relation
               || $value instanceof Closure;
    }

    /**
     * Prepare a relationship query owned by Eloquent for use in an outer statement.
     *
     * @internal
     */
    public function prepareRelationshipSubquery(self $query): self
    {
        $query = $this->prepareQueryForEmbedding($query);
        $query->afterQueryCallbacks = [];

        return $query;
    }

    /**
     * Prepare the query for embedding in another statement.
     *
     * @throws InvalidArgumentException
     */
    protected function prepareQueryForEmbedding(self $query): self
    {
        // Callbacks can change both bindings and statement options. Complete them
        // before validation and before the parent captures the embedded query.
        $query->applyBeforeQueryCallbacks();

        if ($query->timeout !== null) {
            throw new InvalidArgumentException(
                'An embedded query cannot define its own timeout. Apply the timeout to the outer query instead.'
            );
        }

        return $query->prepareForSelect();
    }

    /**
     * Clone the query.
     */
    public function clone(): static
    {
        return clone $this;
    }

    /**
     * Clone the query without the given properties.
     *
     * @param array<int, string> $properties
     */
    public function cloneWithout(array $properties): static
    {
        $clone = $this->clone();
        $clone->resetProperties($properties);

        return $clone;
    }

    /**
     * Clear query properties while retaining defaults required by non-nullable types.
     *
     * @param array<int, string> $properties
     */
    protected function resetProperties(array $properties): void
    {
        foreach ($properties as $property) {
            // This class's clauses are reset by name. Reflection finds the default of any other property.
            $this->{$property} = match ($property) {
                'aggregate', 'columns', 'from', 'indexHint', 'joins', 'groups', 'havings', 'orders', 'limit',
                'groupLimit', 'offset', 'unions', 'unionLimit', 'unionOffset', 'unionOrders', 'lock', 'timeout' => null,
                'wheres' => [],
                'distinct' => false,
                default => (new ReflectionProperty($this, $property))->getType()?->allowsNull() === false
                    ? (new ReflectionProperty($this, $property))->getDefaultValue()
                    : null,
            };
        }
    }

    /**
     * Clone the query without the given bindings.
     *
     * @param array<int, BaseBindingType|TBindingType> $except
     */
    public function cloneWithoutBindings(array $except): static
    {
        $clone = $this->clone();

        foreach ($except as $type) {
            $clone->bindings[$type] = [];
        }

        return $clone;
    }

    /**
     * Clone the query without the given properties and bindings.
     *
     * @param array<int, string> $properties
     * @param list<BaseBindingType|TBindingType> $bindings
     */
    private function cloneWithoutClauses(array $properties, array $bindings): static
    {
        // cloneWithout() and cloneWithoutBindings() are overridable and each make a clone,
        // so only this class makes one clone for both.
        if (static::class !== self::class) {
            return $this->cloneWithout($properties)->cloneWithoutBindings($bindings);
        }

        $clone = clone $this;
        $clone->resetProperties($properties);

        foreach ($bindings as $type) {
            $clone->bindings[$type] = [];
        }

        return $clone;
    }

    /**
     * Dump the current SQL and bindings.
     *
     * @return $this
     */
    public function dump(mixed ...$args): static
    {
        dump(
            $this->toSql(),
            $this->getBindings(),
            ...$args,
        );

        return $this;
    }

    /**
     * Dump the raw current SQL with embedded bindings.
     *
     * @return $this
     */
    public function dumpRawSql(): static
    {
        dump($this->toRawSql());

        return $this;
    }

    /**
     * Die and dump the current SQL and bindings.
     */
    public function dd(): never
    {
        dd($this->toSql(), $this->getBindings());
    }

    /**
     * Die and dump the current SQL with embedded bindings.
     */
    public function ddRawSql(): never
    {
        dd($this->toRawSql());
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
        self::$defaultSelectProcessors = [];
    }

    /**
     * Handle dynamic method calls into the method.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (str_starts_with($method, 'where')) {
            return $this->dynamicWhere($method, $parameters);
        }

        static::throwBadMethodCallException($method);
    }
}
