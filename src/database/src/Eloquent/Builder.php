<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use BadMethodCallException;
use Closure;
use Exception;
use Hypervel\Contracts\Database\Eloquent\Builder as BuilderContract;
use Hypervel\Contracts\Database\Eloquent\SupportsPartialRelations;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Concerns\BuildsQueries;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Concerns\QueriesRelationships;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasOneOrManyThrough;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\InvalidCursorException;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Enumerable;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\ForwardsCalls;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use SortDirection;
use Stringable;
use Symfony\Component\Uid\Exception\InvalidArgumentException as InvalidIdentifierException;
use UnitEnum;

use function array_diff;
use function array_diff_key;
use function array_first;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_replace;
use function array_slice;
use function array_unique;
use function array_unshift;
use function array_values;
use function call_user_func;
use function count;
use function explode;
use function func_get_args;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function method_exists;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * Forwarded query methods operate on this builder, so their value type is TModel.
 * Keep toBase() and getQuery() unparameterized because raw queries return stdClass rows.
 *
 * @template TModel of Model
 *
 * @property-read $this|HigherOrderBuilderProxy $orWhere
 * @property-read $this|HigherOrderBuilderProxy $whereNot
 * @property-read $this|HigherOrderBuilderProxy $orWhereNot
 *
 * @method $this whereCan(UnitEnum|string $ability, mixed $user = null)
 * @method $this withCan(UnitEnum|string|list<UnitEnum|string> $abilities, mixed $user = null)
 * @method $this fetchUsing(mixed ...$fetchUsing)
 * @method $this useWritePdo()
 * @method $this requireWriter()
 *
 * @mixin QueryBuilder<int, TModel>
 */
class Builder implements BuilderContract
{
    /**
     * @use BuildsQueries<int, TModel, Collection<int, TModel>>
     * @use QueriesRelationships<TModel>
     */
    use BuildsQueries, ForwardsCalls, QueriesRelationships {
        BuildsQueries::sole as baseSole;
    }

    /**
     * The base query builder instance.
     */
    protected QueryBuilder $query;

    /**
     * The model being queried.
     *
     * @var TModel
     */
    protected Model $model;

    /**
     * The attributes that should be added to new models created by this builder.
     *
     * @var array<array-key, mixed>
     */
    public array $pendingAttributes = [];

    /**
     * The relationships that should be eager loaded.
     *
     * @var array<array-key, Closure>
     */
    protected array $eagerLoad = [];

    /**
     * The columns requested for each joined eager load.
     *
     * @var array<string, list<string>>
     */
    private array $joinedRelations = [];

    /**
     * All of the globally registered builder macros.
     *
     * @var array<string, callable>
     */
    protected static array $macros = [];

    /**
     * Whether each builder class creates new model instances with the framework's own method.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultModelCreation = [];

    /**
     * Whether each model class forwards hydrate calls through the framework's default dispatch.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultModelHydration = [];

    /** @var array<class-string, bool> */
    private static array $defaultBuilderHydration = [];

    /** @var array<string, bool> */
    private static array $acceptsArrayRows = [];

    /**
     * All of the locally registered builder macros.
     *
     * @var array<string, callable>
     */
    protected array $localMacros = [];

    /**
     * A replacement for the typical delete function.
     */
    protected ?Closure $onDelete = null;

    /**
     * The properties that should be returned from query builder.
     *
     * @var list<string>
     */
    protected array $propertyPassthru = [
        'from',
    ];

    protected const array FORWARDED_QUERY_MUTATIONS = [
        'insert' => true,
        'insertorignore' => true,
        'insertorignorereturning' => true,
        'insertreturning' => true,
        'insertgetid' => true,
        'insertusing' => true,
        'insertorignoreusing' => true,
        'updateorinsert' => true,
        'truncate' => true,
    ];

    /**
     * The methods that should be returned from query builder.
     *
     * @var list<string>
     */
    protected array $passthru = [
        'aggregate',
        'average',
        'avg',
        'count',
        'dd',
        'ddrawsql',
        'doesntexist',
        'doesntexistor',
        'dump',
        'dumprawsql',
        'exists',
        'existsor',
        'explain',
        'getbindings',
        'getcolumns',
        'getconnection',
        'getcountforpagination',
        'getfromalias',
        'getgrammar',
        'getprocessor',
        'getrawbindings',
        'implode',
        'insert',
        'insertgetid',
        'insertorignore',
        'insertorignorereturning',
        'insertreturning',
        'insertusing',
        'insertorignoreusing',
        'max',
        'min',
        'numericaggregate',
        'raw',
        'rawvalue',
        'sum',
        'tosql',
        'torawsql',
        'updateorinsert',
    ];

    /**
     * Applied global scopes.
     *
     * @var array<int|string, Closure|Scope<TModel>>
     */
    protected array $scopes = [];

    /**
     * Removed global scopes.
     *
     * @var list<int|string>
     */
    protected array $removedScopes = [];

    /**
     * The callbacks that should be invoked after retrieving data from the database.
     *
     * @var list<Closure>
     */
    protected array $afterQueryCallbacks = [];

    /**
     * The callbacks that should be invoked on clone.
     *
     * @var list<Closure>
     */
    protected array $onCloneCallbacks = [];

    /**
     * Create a new Eloquent query builder instance.
     */
    public function __construct(QueryBuilder $query)
    {
        $this->query = $query;
    }

    /**
     * Create and return an un-saved model instance.
     *
     * @param array<array-key, mixed> $attributes
     * @return TModel
     */
    public function make(array $attributes = []): Model
    {
        return $this->newModelInstance($attributes);
    }

    /**
     * Register a new global scope.
     *
     * @param Closure|Scope<TModel> $scope
     * @return $this
     */
    public function withGlobalScope(int|string $identifier, Closure|Scope $scope): static
    {
        $this->scopes[$identifier] = $scope;

        if (method_exists($scope, 'extend')) {
            $scope->extend($this);
        }

        return $this;
    }

    /**
     * Remove a registered global scope.
     *
     * @param Scope<*>|int|string $scope
     * @return $this
     */
    public function withoutGlobalScope(Scope|int|string $scope): static
    {
        if (is_object($scope)) {
            $scope = $scope::class;
        }

        unset($this->scopes[$scope]);

        $this->removedScopes[] = $scope;

        return $this;
    }

    /**
     * Remove all or passed registered global scopes.
     *
     * @param null|array<int, Scope<*>|int|string> $scopes
     * @return $this
     */
    public function withoutGlobalScopes(?array $scopes = null): static
    {
        if (! is_array($scopes)) {
            $scopes = array_keys($this->scopes);
        }

        foreach ($scopes as $scope) {
            $this->withoutGlobalScope($scope);
        }

        return $this;
    }

    /**
     * Remove all global scopes except the given scopes.
     *
     * @param array<int, int|string> $scopes
     * @return $this
     */
    public function withoutGlobalScopesExcept(array $scopes = []): static
    {
        $this->withoutGlobalScopes(
            array_diff(array_keys($this->scopes), $scopes)
        );

        return $this;
    }

    /**
     * Get an array of global scopes that were removed from the query.
     *
     * @return list<int|string>
     */
    public function removedScopes(): array
    {
        return $this->removedScopes;
    }

    /**
     * Add a where clause on the primary key to the query.
     *
     * @return $this
     */
    public function whereKey(mixed $id, string $boolean = 'and', bool $not = false): static
    {
        if ($id instanceof Model) {
            $id = $id->getKeyForDatabase();
        }

        $key = $this->getQualifiedKeyName();

        if ($id instanceof Closure || $id instanceof QueryBuilder || $id instanceof self || $id instanceof Relation) {
            $this->query->whereIn($key, $id, $boolean, $not);

            return $this;
        }

        if (is_array($id) || $id instanceof Arrayable) {
            $id = $this->normalizeFindIds($id);

            if (in_array($type = $this->model->getKeyType(), ['int', 'integer'], true)) {
                $this->query->whereIntegerInRaw($key, $id, $boolean, $not);
            } else {
                $this->query->whereIn($key, Model::normalizeKeyValues($id, $type), $boolean, $not);
            }

            return $this;
        }

        if ($id !== null && $this->model->getKeyType() === 'string') {
            // A failed lookup that returned false must not find the key "0".
            $id = is_bool($id) ? (string) $id : Model::normalizeKeyValue($id, 'string');
        }

        return $this->where($key, $not ? '!=' : '=', $id, $boolean);
    }

    /**
     * Add a where clause on the primary key to the query.
     *
     * @return $this
     */
    public function whereKeyNot(mixed $id, string $boolean = 'and'): static
    {
        return $this->whereKey($id, $boolean, true);
    }

    /**
     * Add an "or where" clause on the primary key to the query.
     *
     * @return $this
     */
    public function orWhereKey(mixed $id): static
    {
        return $this->whereKey($id, 'or');
    }

    /**
     * Add an "or where not" clause on the primary key to the query.
     *
     * @return $this
     */
    public function orWhereKeyNot(mixed $id): static
    {
        return $this->whereKeyNot($id, 'or');
    }

    /**
     * Exclude the given models from the query results.
     */
    public function except(mixed $models): static
    {
        return $this->whereKeyNot($models instanceof Model ? $models : Collection::wrap($models));
    }

    /**
     * Add a basic where clause to the query.
     *
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? static : QueryBuilder) : QueryBuilder)): mixed)|Builder<*>|QueryBuilder|Relation<*, *, *>|Expression|string $column
     * @return $this
     */
    public function where(array|Closure|self|QueryBuilder|Relation|Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if ($column instanceof Closure && is_null($operator) && is_null($value)) {
            $query = $this->model->newQueryWithoutRelationships();

            if ($this->query->from !== $query->getQuery()->from) {
                $query->getQuery()->copyFromClause($this->query);
            }

            // @phpstan-ignore argument.type (closure receives Builder instance, static type not required)
            $column($query);

            $this->mergeEagerLoads($query->getEagerLoads());

            $this->withoutGlobalScopes(
                $query->removedScopes()
            );
            $this->query->addNestedWhereQuery($query->getQuery(), $boolean);
        } else {
            $this->query->where(...func_get_args());
        }

        return $this;
    }

    /**
     * Add a basic where clause to the query, and return the first result.
     *
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? static : QueryBuilder) : QueryBuilder)): mixed)|Builder<*>|QueryBuilder|Relation<*, *, *>|Expression|string $column
     * @return null|TModel
     */
    public function firstWhere(array|Closure|self|QueryBuilder|Relation|Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): ?Model
    {
        return $this->where(...func_get_args())->first();
    }

    /**
     * Add an "or where" clause to the query.
     *
     * A null operator passed as the second of two arguments becomes a comparison with null, which
     * makes a callback a subquery, so the signature leaves both builders open when both are null.
     *
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<static|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|Builder<*>|QueryBuilder|Relation<*, *, *>|Expression|string $column
     * @return $this
     */
    public function orWhere(array|Closure|self|QueryBuilder|Relation|Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        [$value, $operator] = $this->query->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        // @phpstan-ignore argument.type (the argument count determines the callback's builder before forwarding)
        return $this->where($column, $operator, $value, 'or');
    }

    /**
     * Add a basic "where not" clause to the query.
     *
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<static|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|Builder<*>|QueryBuilder|Relation<*, *, *>|Expression|string $column
     * @return $this
     */
    public function whereNot(array|Closure|self|QueryBuilder|Relation|Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        if (is_array($column)) {
            $this->query->whereNot($column, $operator, $value, $boolean);

            return $this;
        }

        // @phpstan-ignore argument.type (the argument count determines the callback's builder before forwarding)
        return $this->where($column, $operator, $value, $boolean . ' not');
    }

    /**
     * Add an "or where not" clause to the query.
     *
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<static|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|Builder<*>|QueryBuilder|Relation<*, *, *>|Expression|string $column
     * @return $this
     */
    public function orWhereNot(array|Closure|self|QueryBuilder|Relation|Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        // @phpstan-ignore argument.type (the argument count determines the callback's builder before forwarding)
        return $this->whereNot($column, $operator, $value, 'or');
    }

    /**
     * Add an "order by" clause for a timestamp to the query.
     *
     * @param null|Closure|Builder<*>|QueryBuilder|Relation<*, *, *>|Expression|string $column
     * @return $this
     */
    public function latest(Closure|self|QueryBuilder|Relation|Expression|string|null $column = null): static
    {
        if (is_null($column)) {
            $column = $this->model->getCreatedAtColumn() ?? 'created_at';

            if (! empty($this->query->joins) && empty($this->query->unions) && is_string($this->query->from)) {
                $column = $this->qualifyColumn($column);
            }
        }

        $this->query->latest($column);

        return $this;
    }

    /**
     * Add an "order by" clause for a timestamp to the query.
     *
     * @param null|Closure|Builder<*>|QueryBuilder|Relation<*, *, *>|Expression|string $column
     * @return $this
     */
    public function oldest(Closure|self|QueryBuilder|Relation|Expression|string|null $column = null): static
    {
        if (is_null($column)) {
            $column = $this->model->getCreatedAtColumn() ?? 'created_at';

            if (! empty($this->query->joins) && empty($this->query->unions) && is_string($this->query->from)) {
                $column = $this->qualifyColumn($column);
            }
        }

        $this->query->oldest($column);

        return $this;
    }

    /**
     * Create a collection of models from plain arrays.
     *
     * @param array<int, array<array-key, mixed>|object> $items
     * @return Collection<int, TModel>
     */
    public function hydrate(array $items): Collection
    {
        // Reuse the query's model unless the builder customizes how new instances are created.
        if (self::usesDefaultModelCreation()) {
            $instance = $this->model;
            $connection = $this->query->getConnection()->getWritableName();
        } else {
            $instance = $this->newHydrationInstance();
            $connection = null;
        }

        $preventsLazyLoading = count($items) > 1 && Model::preventsLazyLoading();

        // Only models without custom per-instance setup can share a prototype.
        if (count($items) > 1 && ($models = $instance->newManyFromBuilder($items, $preventsLazyLoading, $connection)) !== null) {
            return $instance->newCollection($models);
        }

        $models = [];

        foreach ($items as $key => $item) {
            $model = $instance->newFromBuilder($item, $connection);

            // Preserve a model's own lazy-loading opt-in when the global default is off.
            if ($preventsLazyLoading) {
                $model->preventsLazyLoading = true;
            }

            $models[$key] = $model;
        }

        return $instance->newCollection($models);
    }

    /**
     * Insert into the database after merging the model's default attributes, setting timestamps, and casting values.
     *
     * @param array<array-key, mixed> $values
     */
    public function fillAndInsert(array $values): bool
    {
        $this->ensureWritableConnection();

        return $this->insert($this->fillForInsert($values));
    }

    /**
     * Insert (ignoring errors) into the database after merging the model's default attributes, setting timestamps, and casting values.
     *
     * @param array<array-key, mixed> $values
     */
    public function fillAndInsertOrIgnore(array $values): int
    {
        $this->ensureWritableConnection();

        return $this->insertOrIgnore($this->fillForInsert($values));
    }

    /**
     * Insert a record into the database and get its ID after merging the model's default attributes, setting timestamps, and casting values.
     *
     * @param array<array-key, mixed> $values
     */
    public function fillAndInsertGetId(array $values): int|string
    {
        $this->ensureWritableConnection();

        $values = $this->fillForInsert([$values])[0];
        $keyName = $this->model->hasPrimaryKey() ? $this->model->getKeyName() : null;
        // SQLite and MySQL report a rowid or zero for keys assigned by the model.
        $key = $keyName === null || $this->model->getIncrementing() ? null : ($values[$keyName] ?? null);

        if ($key instanceof BinaryParameter) {
            $key = $this->model->newInstance()->setRawAttributes([$keyName => $key->value])->getKey();
        }

        if (is_int($key) || is_string($key)) {
            $this->insert([$values]);

            return $key;
        }

        return $this->insertGetId($values, $keyName);
    }

    /**
     * Enrich the given values by merging in the model's default attributes, adding timestamps, and casting values.
     *
     * @param array<array-key, mixed> $values
     * @return array<($values is array<int, mixed> ? int : ($values is array<array<mixed>> ? array-key : int)), array<array-key, mixed>>
     */
    public function fillForInsert(array $values): array
    {
        if (empty($values)) {
            return [];
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        }

        $this->model::unguarded(function () use (&$values) {
            foreach ($values as $key => $rowValues) {
                $model = $this->newModelInstance($rowValues);
                $model->setUniqueIds();

                $values[$key] = $model->prepareBinaryAttributesForDatabase($model->getAttributes());
            }
        });

        return $this->addTimestampsToUpsertValues($values);
    }

    /**
     * Create a collection of models from a raw query.
     *
     * @param array<array-key, mixed> $bindings
     * @return Collection<int, TModel>
     */
    public function fromQuery(string $query, array $bindings = []): Collection
    {
        return $this->hydrate(
            $this->query->getConnection()->select($query, $bindings)
        );
    }

    /**
     * Find a model by its primary key.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return ($id is Model ? null|TModel : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? Collection<int, TModel> : null|TModel))
     */
    public function find(mixed $id, array|string $columns = ['*']): Model|Collection|null
    {
        if (! $id instanceof Model && (is_array($id) || $id instanceof Arrayable)) {
            return $this->findMany($id, $columns);
        }

        return $this->whereKey($id)->first($columns);
    }

    /**
     * Find a sole model by its primary key.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return TModel
     *
     * @throws ModelNotFoundException<TModel>
     * @throws MultipleRecordsFoundException
     */
    public function findSole(mixed $id, array|string $columns = ['*']): Model
    {
        return $this->whereKey($id)->sole($columns);
    }

    /**
     * Find multiple models by their primary keys.
     *
     * @param array<array-key, mixed>|Arrayable<array<array-key, mixed>> $ids
     * @param array<array-key, Expression|string>|string $columns
     * @return Collection<int, TModel>
     */
    public function findMany(Arrayable|array $ids, array|string $columns = ['*']): Collection
    {
        // Keep models intact so whereKey() queries their keys rather than their attributes.
        $ids = $ids instanceof Model ? [$ids] : Arr::from($ids);

        if (empty($ids)) {
            return $this->model->newCollection();
        }

        return $this->whereKey($ids)->get($columns);
    }

    /**
     * Find a model by its primary key or throw an exception.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return ($id is Model ? TModel : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? Collection<int, TModel> : TModel))
     *
     * @throws ModelNotFoundException<TModel>
     */
    public function findOrFail(mixed $id, array|string $columns = ['*']): Model|Collection
    {
        if ($id instanceof LazyCollection) {
            // find() and the comparison below both read the IDs, which a lazy source may only produce once.
            $id = $id->eager();
        }

        $result = $this->find($id, $columns);

        if ($result instanceof Collection) {
            if (($missing = $result->missingKeys($this->normalizeFindIds($id), forDatabase: true)) !== []) {
                throw (new ModelNotFoundException)->setModel($this->model::class, $missing);
            }

            return $result;
        }

        if (is_null($result)) {
            throw (new ModelNotFoundException)->setModel(
                $this->model::class,
                $id instanceof Model ? $id->getKey() : $id
            );
        }

        return $result;
    }

    /**
     * Find a model by its primary key or return fresh model instance.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return ($id is Model ? TModel : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? Collection<int, TModel> : TModel))
     */
    public function findOrNew(mixed $id, array|string $columns = ['*']): Model|Collection
    {
        if (! is_null($model = $this->find($id, $columns))) {
            return $model;
        }

        return $this->newModelInstance();
    }

    /**
     * Find a model by its primary key or call a callback.
     *
     * @template TValue
     *
     * @param array<array-key, Expression|string>|(Closure(): TValue)|string $columns
     * @param null|(Closure(): TValue) $callback
     * @return (
     *     $id is Model ? TModel|TValue : (
     *         $id is (Arrayable<array<array-key, mixed>>|array<mixed>)
     *         ? Collection<int, TModel>|TValue
     *         : TModel|TValue
     *     )
     * )
     */
    public function findOr(mixed $id, Closure|array|string $columns = ['*'], ?Closure $callback = null): mixed
    {
        if ($columns instanceof Closure) {
            $callback = $columns;

            $columns = ['*'];
        }

        if ($id instanceof LazyCollection) {
            // find() and the comparison below both read the IDs, which a lazy source may only produce once.
            $id = $id->eager();
        }

        $result = $this->find($id, $columns);

        if ($result instanceof Collection) {
            if ($result->missingKeys($this->normalizeFindIds($id), forDatabase: true) === []) {
                return $result;
            }
        } elseif ($result !== null) {
            return $result;
        }

        // @phpstan-ignore callable.nonCallable (a call without a callback fails here)
        return $callback();
    }

    /**
     * Normalize the given identifiers into a comparable list of keys.
     *
     * Enumerable keeps the models of any collection, including a lazy one, instead of converting them to attribute arrays.
     */
    protected function normalizeFindIds(mixed $id): mixed
    {
        $id = match (true) {
            $id instanceof Enumerable => $id->all(),
            $id instanceof Arrayable => $id->toArray(),
            default => $id,
        };

        if (! is_array($id)) {
            return $id;
        }

        return array_map(
            static fn (mixed $id): mixed => enum_value($id instanceof Model ? $id->getKeyForDatabase() : $id),
            $id
        );
    }

    /**
     * Get the first record matching the attributes or instantiate it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TModel
     */
    public function firstOrNew(array $attributes = [], Closure|array $values = []): Model
    {
        if (! is_null($instance = $this->where($attributes)->first())) {
            return $instance;
        }

        return $this->newModelInstance(array_replace($attributes, value($values)));
    }

    /**
     * Get the first record matching the attributes. If the record is not found, create it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TModel
     */
    public function firstOrCreate(array $attributes = [], Closure|array $values = []): Model
    {
        $this->ensureCanCreateOrFirst();

        if (! is_null($instance = (clone $this)->useWritePdo()->where($attributes)->first())) {
            return $instance;
        }

        return $this->createOrFirst($attributes, $values);
    }

    /**
     * Attempt to create the record. If a unique constraint violation occurs, attempt to find the matching record.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TModel
     *
     * @throws UniqueConstraintViolationException
     */
    public function createOrFirst(array $attributes = [], Closure|array $values = []): Model
    {
        $this->ensureCanCreateOrFirst();

        try {
            return $this->withSavepointIfNeeded(fn () => $this->create(array_replace($attributes, value($values))));
        } catch (UniqueConstraintViolationException $e) {
            return (clone $this)->useWritePdo()->where($attributes)->first() ?? throw $e;
        }
    }

    /**
     * Validate first-or-create and create-or-first operations, including relationship calls.
     *
     * Helpers delegate to each other, so this may run more than once per operation; keep overrides side-effect-free.
     */
    public function ensureCanCreateOrFirst(): void
    {
        $this->ensureWritableConnection();
    }

    protected function ensureWritableConnection(): void
    {
        ConnectionName::requireWritable($this->query->getConnection()->getNameWithReadWriteType());
    }

    /**
     * Create or update a record matching the attributes, and fill it with values.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TModel
     */
    public function updateOrCreate(array $attributes, Closure|array $values = []): Model
    {
        return tap($this->firstOrCreate($attributes, $values), function ($instance) use ($values) {
            if ($instance->exists && ! $instance->wasRecentlyCreated) {
                $instance->fill(value($values))->save();
            }
        });
    }

    /**
     * Create a record matching the attributes, or increment the existing record.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $extra
     * @return TModel
     */
    public function incrementOrCreate(array $attributes, string $column = 'count', float|int $default = 1, float|int $step = 1, array $extra = []): Model
    {
        return tap($this->firstOrCreate($attributes, array_replace($extra, [$column => $default])), function ($instance) use ($column, $step, $extra) {
            if ($instance->exists && ! $instance->wasRecentlyCreated) {
                $instance->increment($column, $step, $extra);
            }
        });
    }

    /**
     * Execute the query and get the first result or throw an exception.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return TModel
     *
     * @throws ModelNotFoundException<TModel>
     */
    public function firstOrFail(array|string $columns = ['*']): Model
    {
        if (! is_null($model = $this->first($columns))) {
            return $model;
        }

        throw (new ModelNotFoundException)->setModel($this->model::class);
    }

    /**
     * Execute the query and get the first result or call a callback.
     *
     * @template TValue
     *
     * @param array<array-key, Expression|string>|(Closure(): TValue) $columns
     * @param null|(Closure(): TValue) $callback
     * @return TModel|TValue
     */
    public function firstOr(Closure|array $columns = ['*'], ?Closure $callback = null): mixed
    {
        if ($columns instanceof Closure) {
            $callback = $columns;

            $columns = ['*'];
        }

        if (! is_null($model = $this->first($columns))) {
            return $model;
        }

        // @phpstan-ignore callable.nonCallable (a call without a callback fails here)
        return $callback();
    }

    /**
     * Execute the query and get the first result if it's the sole matching record.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return TModel
     *
     * @throws ModelNotFoundException<TModel>
     * @throws MultipleRecordsFoundException
     */
    public function sole(array|string $columns = ['*']): Model
    {
        try {
            return $this->baseSole($columns);
        } catch (RecordsNotFoundException) {
            throw (new ModelNotFoundException)->setModel($this->model::class);
        }
    }

    /**
     * Get a single column's value from the first result of a query.
     */
    public function value(Expression|string $column): mixed
    {
        if ($result = $this->first([$column])) {
            return $this->getValueFromModel($result, $column);
        }

        return null;
    }

    /**
     * Get a single column's value from the first result of a query if it's the sole matching record.
     *
     * @throws ModelNotFoundException<TModel>
     * @throws MultipleRecordsFoundException
     */
    public function soleValue(Expression|string $column): mixed
    {
        return $this->getValueFromModel($this->sole([$column]), $column);
    }

    /**
     * Get a single column's value from the first result of the query or throw an exception.
     *
     * @throws ModelNotFoundException<TModel>
     */
    public function valueOrFail(Expression|string $column): mixed
    {
        return $this->getValueFromModel($this->firstOrFail([$column]), $column);
    }

    /**
     * Get the selected value through the model's attribute accessors.
     */
    protected function getValueFromModel(Model $model, Expression|string $column): mixed
    {
        // The returned field name accounts for aliases and driver-specific names
        // for unaliased expressions without interpreting their SQL.
        $column = $column instanceof Expression
            ? (string) array_key_first($model->getAttributes())
            : Str::afterLast($column, '.');

        return $model->{$column};
    }

    /**
     * Read the results of this query as serialized arrays.
     */
    public function asArray(): ArrayReader
    {
        return new ArrayReader(clone $this);
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @phpstan-return Collection<int, TModel>
     */
    public function get(array|string $columns = ['*']): BaseCollection
    {
        return $this->getAfterScopes($this->applyScopes(), $columns);
    }

    /**
     * Fetch models from the scoped query and run the original builder's callbacks.
     *
     * @param self<TModel> $builder
     * @param array<array-key, Expression|string>|string $columns
     * @return Collection<int, TModel>
     */
    private function getAfterScopes(self $builder, array|string $columns): BaseCollection
    {
        // Joining before an offset can look up related rows for every skipped parent.
        if ($builder->joinedRelations !== [] && ! $builder->query->offset
            && $builder->canReadAttributeRows() && JoinedRelationLoader::supportsQuery($builder)
        ) {
            $models = $builder->getJoinedModels($columns);
        } elseif (count($models = $builder->getModels($columns)) > 0) {
            $models = $builder->eagerLoadRelations($models);
        }

        return $this->applyAfterQueryCallbacks(
            $builder->getModel()->newCollection($models)
        );
    }

    /**
     * Read chunks for array conversion while paging by the number of rows fetched.
     *
     * @internal
     *
     * @param callable(ArrayBatch|BaseCollection<int, TModel>, int): mixed $callback
     */
    public function chunkForArrayReader(int $count, callable $callback): bool
    {
        return $this->chunkUsing($count, $callback, static fn (self $query) => $query->getForArrayReader());
    }

    /**
     * Fetch a batch of attributes, keeping models when the query or its results need them.
     *
     * @internal
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return ArrayBatch|BaseCollection<int, TModel>
     */
    public function getForArrayReader(array|string $columns = ['*']): ArrayBatch|BaseCollection
    {
        $builder = $this->applyScopes();

        if ($this->afterQueryCallbacks !== [] || $builder->afterQueryCallbacks !== []
            || $builder->joinedRelations !== [] || ! $builder->canReadAttributeRows()) {
            return $this->getAfterScopes($builder, $columns);
        }

        $rows = $builder->query->getForModels($columns);
        // @phpstan-ignore argument.type (canReadAttributeRows() means the parent query fetches associative arrays)
        $batch = $rows === [] ? null : $builder->model->newArrayBatch($rows, $builder->query->getConnection()->getWritableName());

        if ($batch === null) {
            $models = $builder->hydrate($rows)->all();

            if ($models !== []) {
                $models = $builder->eagerLoadRelations($models);
            }
        } else {
            $models = $builder->loadArrayRelations($batch);

            if ($models === null) {
                return $batch;
            }
        }

        return $this->applyAfterQueryCallbacks($builder->model->newCollection($models));
    }

    /**
     * Load in declaration order so a constraint can depend on an earlier query.
     *
     * @return null|array<int, TModel> models if a relation required hydration
     */
    private function loadArrayRelations(ArrayBatch $batch): ?array
    {
        $models = null;

        foreach ($this->eagerLoad as $name => $constraints) {
            $name = (string) $name;

            if (str_contains($name, '.')) {
                continue;
            }

            if ($models !== null) {
                $models = $this->eagerLoadRelation($models, $name, $constraints);

                continue;
            }

            $relation = $this->getRelation($name);
            $keys = null;

            if ($relation::class === BelongsTo::class && ($keys = $relation->constrainArrayBatch($batch)) !== null) {
                $constraints($relation);
                $owners = $relation->matchArrayKeys($keys);

                if ($owners !== null) {
                    $batch->relations[$name] = $owners;

                    continue;
                }
            }

            // Resume from this relation. Replaying factories or constraints could issue queries twice.
            $models = $this->hydrate($batch->rows)->all();

            foreach ($batch->relations as $loaded => $matches) {
                foreach ($models as $index => $model) {
                    $model->setRelation((string) $loaded, $matches[$index]);
                }
            }

            if ($keys === null) {
                $relation->addEagerConstraints($models);
                $constraints($relation);
            }

            $models = $relation->match($relation->initRelation($models, $name), $relation->getEager(), $name);
        }

        return $models;
    }

    /**
     * Get the hydrated models without eager loading.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return array<int, TModel>
     */
    public function getModels(array|string $columns = ['*']): array
    {
        if ($this->query::class === QueryBuilder::class && $this->canHydrateArrayRows()) {
            return $this->hydrate($this->query->getForModels($columns))->all();
        }

        $items = $this->query->get($columns)->all();

        // Hydrate here to avoid building a second query unless the model handles hydration
        // itself or a custom newModelInstance() would apply this builder's pending attributes.
        return (! self::usesDefaultModelHydration($this->model::class)
            || ($this->pendingAttributes !== [] && ! self::usesDefaultModelCreation())
            ? $this->model->hydrate($items)
            : $this->hydrate($items))->all();
    }

    /**
     * Determine whether the standard query and model hydration paths are in use.
     */
    private function canReadAttributeRows(): bool
    {
        return static::class === self::class && $this->query->supportsAttributeRows() && $this->canHydrateArrayRows();
    }

    /**
     * Load joins on a copy so counts, writes and later reads use the original query.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return array<int, TModel>
     */
    private function getJoinedModels(array|string $columns): array
    {
        $query = clone $this->query;
        $query->columns ??= (array) $columns;
        $loaders = [];

        foreach ($this->joinedRelations as $name => $selection) {
            $relation = $this->getRelation($name);
            $loader = new JoinedRelationLoader($relation, $name, $selection);

            if ($relation->getQuery()->canReadAttributeRows()) {
                ($this->eagerLoad[$name])($relation);
                $loader->join($query, count($loaders));
            }

            $loaders[$name] = $loader;
        }

        $rows = $query->getForModels();

        if ($rows === []) {
            return [];
        }

        foreach ($loaders as $loader) {
            // @phpstan-ignore argument.type (canReadAttributeRows() means the parent query fetches associative arrays)
            $loader->extract($rows);
        }

        $models = $this->hydrate($rows)->all();

        foreach ($this->eagerLoad as $name => $constraints) {
            $name = (string) $name;

            if (isset($loaders[$name])) {
                $models = $loaders[$name]->match($models, $constraints);
            } elseif (! str_contains($name, '.')) {
                $models = $this->eagerLoadRelation($models, $name, $constraints);
            }
        }

        return $models;
    }

    /**
     * Determine whether the framework handles every step that receives the raw rows.
     */
    private function canHydrateArrayRows(): bool
    {
        // A custom factory can substitute a different model for hydration.
        $defaultBuilder = self::$defaultBuilderHydration[static::class] ??= self::usesDefaultModelCreation()
            && (new ReflectionMethod(static::class, 'hydrate'))->class === self::class;

        if (! $defaultBuilder) {
            return false;
        }

        $class = $this->model::class;

        return self::$acceptsArrayRows[$class] ??= self::usesDefaultModelHydration($class)
            && (new ReflectionMethod($class, 'newFromBuilder'))->class === Model::class
            && (new ReflectionMethod($class, 'newManyFromBuilder'))->class === Model::class;
    }

    /**
     * Determine whether this builder class creates new model instances with the framework's own method.
     */
    private static function usesDefaultModelCreation(): bool
    {
        return static::$defaultModelCreation[static::class] ??= (new ReflectionMethod(static::class, 'newModelInstance'))->class === self::class;
    }

    /**
     * Determine whether the model class forwards hydrate calls through the framework's default dispatch.
     *
     * @param class-string<Model> $modelClass
     */
    private static function usesDefaultModelHydration(string $modelClass): bool
    {
        return static::$defaultModelHydration[$modelClass] ??= ! method_exists($modelClass, 'hydrate')
            && (new ReflectionMethod($modelClass, '__call'))->class === Model::class;
    }

    /**
     * Eager load the relationships for the models.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TModel> $models
     * @return array<TKey, TModel>
     */
    public function eagerLoadRelations(array $models): array
    {
        foreach ($this->eagerLoad as $name => $constraints) {
            $name = (string) $name;

            // For nested eager loads we'll skip loading them here and they will be set as an
            // eager load on the query to retrieve the relation so that they will be eager
            // loaded on that query, because that is where they get hydrated as models.
            if (! str_contains($name, '.')) {
                $models = $this->eagerLoadRelation($models, $name, $constraints);
            }
        }

        return $models;
    }

    /**
     * Eagerly load the relationship on a set of models.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TModel> $models
     * @return array<TKey, TModel>
     */
    protected function eagerLoadRelation(array $models, string $name, Closure $constraints): array
    {
        // First we will "back up" the existing where conditions on the query so we can
        // add our eager constraints. Then we will merge the wheres that were on the
        // query back to it in order that any where conditions might be specified.
        $relation = $this->getRelation($name);

        $relation->addEagerConstraints($models);

        $constraints($relation);

        // Once we have the results, we just match those back up to their parent models
        // using the relationship instance. Then we just return the finished arrays
        // of models which have been eagerly hydrated and are readied for return.
        return $relation->match(
            $relation->initRelation($models, $name),
            $relation->getEager(),
            $name
        );
    }

    /**
     * Get the relation instance for the given relation name.
     *
     * @return Relation<Model, TModel, *>
     */
    public function getRelation(string $name): Relation
    {
        // We want to do a relationship query without any constraints so that we will
        // not have to remove these where clauses manually which gets really hacky
        // and error prone. We don't want constraints because we add eager ones.
        $relation = Relation::noConstraintsForRelation(function () use ($name): Relation {
            try {
                return $this->getModel()->newInstance()->{$name}();
            } catch (BadMethodCallException) {
                throw RelationNotFoundException::make($this->getModel(), $name);
            }
        });

        $nested = $this->relationsNestedUnder($name);

        // If there are nested relationships set on the query, we will put those onto
        // the query instances so that they can be handled after this relationship
        // is loaded. In this way they will all trickle down as they are loaded.
        if (count($nested) > 0) {
            $relation->getQuery()->with($nested);
        }

        return $relation;
    }

    /**
     * Get the deeply nested relations for a given top-level relation.
     *
     * @return array<array-key, Closure>
     */
    protected function relationsNestedUnder(string $relation): array
    {
        $nested = [];

        // We are basically looking for any relationships that are nested deeper than
        // the given top-level relationship. We will just check for any relations
        // that start with the given top relations and adds them to our arrays.
        foreach ($this->eagerLoad as $name => $constraints) {
            $name = (string) $name;

            if ($this->isNestedUnder($relation, $name)) {
                $nested[substr($name, strlen($relation . '.'))] = $constraints;
            }
        }

        return $nested;
    }

    /**
     * Determine if the relationship is nested.
     */
    protected function isNestedUnder(string $relation, string $name): bool
    {
        return str_contains($name, '.') && str_starts_with($name, $relation . '.');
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
     * @template TCollection of BaseCollection
     *
     * @param TCollection $result
     * @return TCollection
     */
    public function applyAfterQueryCallbacks(BaseCollection $result): BaseCollection
    {
        foreach ($this->afterQueryCallbacks as $afterQueryCallback) {
            $result = $afterQueryCallback($result) ?: $result;
        }

        return $result;
    }

    /**
     * Get a lazy collection for the given query.
     *
     * @return LazyCollection<int, TModel>
     */
    public function cursor(): LazyCollection
    {
        $builder = $this->applyScopes();
        // Scopes can replace the model when adding query-time casts.
        $instance = $builder->newHydrationInstance();
        $preventsLazyLoading = Model::preventsLazyLoading();
        $records = $builder->query->cursor();

        return new LazyCollection(function () use ($records, $instance, $preventsLazyLoading) {
            $direct = null;

            foreach ($records as $key => $record) {
                $model = $instance->newFromBuilder($record);

                // Preserve a model's own lazy-loading opt-in when the global default is off.
                if ($preventsLazyLoading) {
                    $model->preventsLazyLoading = true;
                }

                // Both callbacks and automatic eager loading can change between rows.
                if ($direct && $this->afterQueryCallbacks === [] && ! Model::isAutomaticallyEagerLoadingRelationships()) {
                    yield $key => $model;

                    continue;
                }

                $collection = $instance->newCollection([$model]);
                $direct ??= static::class === self::class && $collection::class === Collection::class
                    && (new ReflectionMethod($instance, 'newCollection'))->class === Model::class;

                $model = $this->applyAfterQueryCallbacks($collection)->first();

                if ($model !== null) {
                    yield $key => $model;
                }
            }
        });
    }

    /**
     * Add a generic "order by" clause if the query doesn't already have one.
     */
    protected function enforceOrderBy(): void
    {
        // A union's outer order uses the selected key output. Qualify its source
        // so a joined table's ID cannot match first.
        if (empty($this->query->unions ? $this->query->unionOrders : $this->query->orders)) {
            $key = $this->getQualifiedKeyName();

            $this->orderBy($this->query->unions ? $this->query->getKeysetOutputColumn($key) : $key, SortDirection::Ascending);
        }
    }

    /**
     * Get a collection with the values of a given column.
     *
     * @return BaseCollection<array-key, mixed>
     */
    public function pluck(Expression|string $column, ?string $key = null): BaseCollection
    {
        $builder = $this->applyScopes();
        $model = $builder->getModel();

        if ($column instanceof Expression) {
            // Casts and accessors use the returned field name, which cannot be
            // recovered from the values alone or reliably inferred from raw SQL.
            [$results, $column] = $builder->query->pluckWithColumn($column, $key);
        } else {
            $results = $builder->query->pluck($column, $key);

            $column = $builder->getModelAttributeName($model, $column);
        }

        // If the model has a mutator for the requested column, we will spin through
        // the results and mutate the values so that the mutated version of these
        // columns are returned as you would expect from these Eloquent models.
        if (is_null($column) || (! $model->hasAnyGetMutator($column)
            && ! $model->hasCast($column)
            && ! in_array($column, $model->getDates(), true))) {
            return $this->applyAfterQueryCallbacks($results);
        }

        return $this->applyAfterQueryCallbacks(
            $results->map(function ($value) use ($column, $model) {
                return $model->newFromBuilder([$column => $value])->{$column};
            })
        );
    }

    /**
     * Get an array of primary keys from the query result.
     *
     * @return array<int, array-key>
     */
    public function modelKeys(): array
    {
        return $this->pluck($this->getQualifiedKeyName())->all();
    }

    /**
     * Paginate the given query.
     *
     * @param null|(Closure(int): ?int)|int $perPage
     * @param array<array-key, Expression|string>|string $columns
     * @param null|(Closure(): ?int)|int $total
     * @return LengthAwarePaginator<int, TModel, Collection<int, TModel>>
     *
     * @throws InvalidArgumentException
     */
    public function paginate(Closure|int|null $perPage = null, array|string $columns = ['*'], string $pageName = 'page', ?int $page = null, Closure|int|null $total = null): LengthAwarePaginator
    {
        $page = $page ?? Paginator::resolveCurrentPage($pageName);

        $total = value($total) ?? $this->toBase()->getCountForPagination();

        $perPage = value($perPage, $total) ?: $this->model->getPerPage();

        $results = $total
            ? $this->forPage($page, $perPage)->get($columns)
            : $this->model->newCollection();

        return $this->paginator($results, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * Paginate the given query into a simple paginator.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return Paginator<int, TModel, Collection<int, TModel>>
     */
    public function simplePaginate(?int $perPage = null, array|string $columns = ['*'], string $pageName = 'page', ?int $page = null): Paginator
    {
        $page = $page ?? Paginator::resolveCurrentPage($pageName);

        $perPage = $perPage ?: $this->model->getPerPage();

        // Next we will set the limit and offset for this query so that when we get the
        // results we get the proper section of results. Then, we'll create the full
        // paginator instances for these results with the given page and per page.
        $this->offset(($page - 1) * $perPage)->limit($perPage + 1);

        return $this->simplePaginator($this->get($columns), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * Paginate the given query into a cursor paginator.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return CursorPaginator<int, TModel, Collection<int, TModel>>
     */
    public function cursorPaginate(?int $perPage = null, array|string $columns = ['*'], string $cursorName = 'cursor', Cursor|string|null $cursor = null): CursorPaginator
    {
        $perPage = $perPage ?: $this->model->getPerPage();

        return $this->paginateUsingCursor($perPage, $columns, $cursorName, $cursor);
    }

    /**
     * Ensure the proper order by required for cursor pagination.
     *
     * @return BaseCollection<int, array{column: string, direction: string, ...}>
     */
    protected function ensureOrderForCursorPagination(bool $shouldReverse, ?Cursor $clientCursor): BaseCollection
    {
        $this->enforceOrderBy();

        return $this->cursorOrders($this->query, $shouldReverse, $clientCursor);
    }

    /**
     * Get the builder that owns cursor binding and page execution.
     */
    protected function getBuilderForCursorPage(): static
    {
        $builder = $this->applyScopes();

        // Scope-added casts must encode the cursor and hydrate the page together.
        // Avoid a second scope pass in get(), preserving its original callback ownership.
        $builder->scopes = [];
        $builder->afterQueryCallbacks = $this->afterQueryCallbacks;

        return $builder;
    }

    /**
     * Get a cursor parameter for database binding.
     *
     * @param bool $fromClient whether the cursor was decoded from a request or an encoded string
     *
     * @throws InvalidCursorException
     */
    protected function getCursorParameterBinding(Cursor $cursor, string $parameter, bool $fromClient): mixed
    {
        // Reverse the cast that produced the readable cursor, preserving qualified pivot casts.
        $key = $this->getPagingAttribute($this->model, $parameter);
        $value = $cursor->parameter($parameter);

        if (! $fromClient) {
            return $this->model->encodeBinaryAttributeForDatabase($key, $value);
        }

        // A client can put anything in a cursor. Only a string can be a binary identifier, one the built-in
        // codec cannot read is a bad request, and a blank one would encode to null, which cannot bound a page.
        $message = 'The cursor holds a value this page cannot use.';

        if (! is_string($value) && AsBinary::isDeclaredBy($this->model->getCasts()[$key] ?? null)) {
            throw new InvalidCursorException($message);
        }

        try {
            return $this->model->encodeBinaryAttributeForDatabase($key, $value)
                ?? throw new InvalidCursorException($message);
        } catch (InvalidIdentifierException $exception) {
            throw new InvalidCursorException($message, previous: $exception);
        }
    }

    /**
     * Save a new model and return the instance.
     *
     * @param array<array-key, mixed> $attributes
     * @return TModel
     */
    public function create(array $attributes = []): Model
    {
        $this->ensureWritableConnection();

        return tap($this->newModelInstance($attributes), function ($instance) {
            $instance->save();
        });
    }

    /**
     * Save a new model and return the instance without raising model events.
     *
     * @param array<array-key, mixed> $attributes
     * @return TModel
     */
    public function createQuietly(array $attributes = []): Model
    {
        return Model::withoutEvents(fn () => $this->create($attributes));
    }

    /**
     * Save a new model and return the instance. Allow mass-assignment.
     *
     * @param array<array-key, mixed> $attributes
     * @return TModel
     */
    public function forceCreate(array $attributes): Model
    {
        return $this->model::unguarded(function () use ($attributes) {
            return $this->create($attributes);
        });
    }

    /**
     * Save a new model instance with mass assignment without raising model events.
     *
     * @param array<array-key, mixed> $attributes
     * @return TModel
     */
    public function forceCreateQuietly(array $attributes = []): Model
    {
        return Model::withoutEvents(fn () => $this->forceCreate($attributes));
    }

    /**
     * Update records in the database.
     *
     * @param array<array-key, mixed> $values
     */
    public function update(array $values): int
    {
        $this->ensureWritableConnection();

        $builder = $this->applyScopes()->withoutGlobalScopes();

        return $builder->toBase()->update($builder->addUpdatedAtColumn($values));
    }

    /**
     * Update records in a PostgreSQL database using the update from syntax.
     *
     * @param array<array-key, mixed> $values
     */
    public function updateFrom(array $values): int
    {
        $this->ensureWritableConnection();

        return $this->toBase()->updateFrom($this->addUpdatedAtColumn($values));
    }

    /**
     * Insert new records or update the existing ones.
     *
     * @param array<array-key, mixed> $values
     * @param non-empty-array<int, non-empty-string>|non-empty-string $uniqueBy
     * @param null|array<array-key, mixed> $update
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        $this->ensureWritableConnection();

        if (empty($values)) {
            return 0;
        }

        if (! is_array(array_first($values))) {
            $values = [$values];
        }

        $update ??= array_map(strval(...), array_keys(array_first($values)));

        return $this->toBase()->upsert(
            $this->addTimestampsToUpsertValues($this->addUniqueIdsToUpsertValues($values)),
            $uniqueBy,
            $this->addUpdatedAtToUpsertColumns($update)
        );
    }

    /**
     * Update the column's update timestamp.
     *
     * @param null|array<int, string>|string $column
     */
    public function touch(array|string|null $column = null): false|int
    {
        $this->ensureWritableConnection();

        $time = $this->model->freshTimestamp();

        if ($column !== null && $column !== '' && $column !== []) {
            $columns = (new BaseCollection(Arr::wrap($column)))
                ->mapWithKeys(fn ($column) => [$column => $time])
                ->all();

            return $this->toBase()->update($columns);
        }

        $column = $this->model->getUpdatedAtColumn();

        if (! $this->model->usesTimestamps() || is_null($column)) {
            return false;
        }

        // Global scopes may add joins or alias the table, so qualify against the scoped builder.
        $builder = $this->applyScopes()->withoutGlobalScopes();
        $query = $builder->toBase();

        if (! empty($query->joins)) {
            $column = $builder->qualifyColumn($column);
        }

        return $query->update([$column => $time]);
    }

    /**
     * Increment a column's value by a given amount.
     *
     * @param array<array-key, mixed> $extra
     */
    public function increment(string $column, mixed $amount = 1, array $extra = []): int
    {
        $this->ensureWritableConnection();

        $builder = $this->applyScopes()->withoutGlobalScopes();

        return $builder->toBase()->increment(
            $column,
            $amount,
            $builder->addUpdatedAtColumn($extra)
        );
    }

    /**
     * Decrement a column's value by a given amount.
     *
     * @param array<array-key, mixed> $extra
     */
    public function decrement(string $column, mixed $amount = 1, array $extra = []): int
    {
        $this->ensureWritableConnection();

        $builder = $this->applyScopes()->withoutGlobalScopes();

        return $builder->toBase()->decrement(
            $column,
            $amount,
            $builder->addUpdatedAtColumn($extra)
        );
    }

    /**
     * Increment the given column's values by the given amounts.
     *
     * @param array<string, float|int|numeric-string> $columns
     * @param array<array-key, mixed> $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->ensureWritableConnection();

        $builder = $this->applyScopes()->withoutGlobalScopes();

        return $builder->toBase()->incrementEach(
            $columns,
            $builder->addUpdatedAtColumn($extra)
        );
    }

    /**
     * Decrement the given column's values by the given amounts.
     *
     * @param array<string, float|int|numeric-string> $columns
     * @param array<array-key, mixed> $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->ensureWritableConnection();

        $builder = $this->applyScopes()->withoutGlobalScopes();

        return $builder->toBase()->decrementEach(
            $columns,
            $builder->addUpdatedAtColumn($extra)
        );
    }

    /**
     * Add the "updated at" column to an array of values.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    protected function addUpdatedAtColumn(array $values): array
    {
        if (! $this->model->usesTimestamps()
            || is_null($this->model->getUpdatedAtColumn())) {
            return $values;
        }

        $column = $this->model->getUpdatedAtColumn();

        // Scopes may alias the table; writes that retain this qualifier must prepare scopes first.
        $alias = $this->query->getFromAlias();

        // Opaque raw sources cannot safely qualify an automatic timestamp.
        if ($alias === null) {
            return $values;
        }

        $qualifiedColumn = $alias . '.' . $column;

        // A dotted lookup could read the timestamp from an array stored under the table name.
        if (! array_key_exists($qualifiedColumn, $values)) {
            if (array_key_exists($column, $values)) {
                $timestamp = $values[$column];
            } else {
                $timestamp = $this->model->freshTimestampString();

                if (
                    $this->model->hasSetMutator($column)
                    || $this->model->hasAttributeSetMutator($column)
                    || $this->model->hasCast($column)
                ) {
                    $timestamp = $this->model->newInstance()
                        ->forceFill([$column => $timestamp])
                        ->getAttributes()[$column] ?? $timestamp;
                }
            }

            $values[$qualifiedColumn] = $timestamp;
        }

        unset($values[$column]);

        return $values;
    }

    /**
     * Add unique IDs to the inserted values.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array<array-key, mixed>> $values
     * @return array<TKey, array<array-key, mixed>>
     */
    protected function addUniqueIdsToUpsertValues(array $values): array
    {
        if (! $this->model->usesUniqueIds()) {
            return $values;
        }

        foreach ($this->model->uniqueIds() as $uniqueIdAttribute) {
            foreach ($values as &$row) {
                if (! array_key_exists($uniqueIdAttribute, $row)) {
                    $row = array_replace([$uniqueIdAttribute => $this->model->newUniqueId()], $row);
                }
            }
        }

        return $values;
    }

    /**
     * Add timestamps to the inserted values.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array<array-key, mixed>> $values
     * @return array<TKey, array<array-key, mixed>>
     */
    protected function addTimestampsToUpsertValues(array $values): array
    {
        if (! $this->model->usesTimestamps()) {
            return $values;
        }

        $timestamp = $this->model->freshTimestampString();

        $createdAt = $this->model->getCreatedAtColumn();
        $updatedAt = $this->model->getUpdatedAtColumn();
        $defaults = [];

        // Keep the updated column first and let each row supply its own timestamps.
        foreach ([$updatedAt, $createdAt] as $column) {
            if ($column !== null && $column !== '') {
                $defaults[$column] = $timestamp;
            }
        }

        if ($defaults !== []) {
            foreach ($values as $index => $row) {
                $values[$index] = array_replace($defaults, $row);
            }
        }

        return $values;
    }

    /**
     * Add the "updated at" column to the updated columns.
     *
     * @param array<array-key, mixed> $update
     * @return array<array-key, mixed>
     */
    protected function addUpdatedAtToUpsertColumns(array $update): array
    {
        if (! $this->model->usesTimestamps()) {
            return $update;
        }

        $column = $this->model->getUpdatedAtColumn();

        if (is_null($column)) {
            return $update;
        }

        // Keyed entries assign literal values; only list entries name columns.
        foreach ($update as $key => $value) {
            $name = is_int($key) ? $value : $key;

            if ((is_int($name) ? (string) $name : $name) === $column) {
                return $update;
            }
        }

        $update[] = $column;

        return $update;
    }

    /**
     * Delete records from the database.
     */
    public function delete(): mixed
    {
        $this->ensureWritableConnection();

        if (isset($this->onDelete)) {
            return call_user_func($this->onDelete, $this);
        }

        return $this->toBase()->delete();
    }

    /**
     * Run the default delete function on the builder.
     *
     * Since we do not apply scopes here, the row will actually be deleted.
     */
    public function forceDelete(): mixed
    {
        $this->ensureWritableConnection();

        return $this->query->delete();
    }

    /**
     * Return a builder carrying any scopes that forceDelete() retains.
     *
     * @internal
     */
    public function applyForceDeleteScopes(): static
    {
        return $this;
    }

    /**
     * Register a replacement for the default delete function.
     */
    public function onDelete(Closure $callback): void
    {
        $this->onDelete = $callback;
    }

    /**
     * Determine if the given model has a scope.
     */
    public function hasNamedScope(string $scope): bool
    {
        return isset($this->model) && $this->model->hasNamedScope($scope);
    }

    /**
     * Call the given local model scopes.
     *
     * @param array<array-key, mixed>|string $scopes
     */
    public function scopes(array|string $scopes): mixed
    {
        $builder = $this;

        foreach (Arr::wrap($scopes) as $scope => $parameters) {
            // If the scope key is an integer, then the scope was passed as the value and
            // the parameter list is empty, so we will format the scope name and these
            // parameters here. Then, we'll be ready to call the scope on the model.
            if (is_int($scope)) {
                [$scope, $parameters] = [$parameters, []];
            }

            // Next we'll pass the scope callback to the callScope method which will take
            // care of grouping the "wheres" properly so the logical order doesn't get
            // messed up when adding scopes. Then we'll return back out the builder.
            $builder = $builder->callNamedScope(
                $scope,
                Arr::wrap($parameters)
            );
        }

        return $builder;
    }

    /**
     * Apply the scopes to the Eloquent builder instance and return it.
     */
    public function applyScopes(): static
    {
        if (! $this->scopes) {
            return $this;
        }

        $builder = clone $this;

        foreach ($this->scopes as $identifier => $scope) {
            if (! isset($builder->scopes[$identifier])) {
                continue;
            }

            $builder->callScope(function (self $builder) use ($scope) {
                // If the scope is a Closure we will just go ahead and call the scope with the
                // builder instance. The "callScope" method will properly group the clauses
                // that are added to this query so "where" clauses maintain proper logic.
                if ($scope instanceof Closure) {
                    $scope($builder);
                }

                // If the scope is a scope object, we will call the apply method on this scope
                // passing in the builder and the model instance. After we run all of these
                // scopes we will return back the builder instance to the outside caller.
                if ($scope instanceof Scope) {
                    $scope->apply($builder, $this->getModel());
                }
            });
        }

        // A replacement sort cannot change the ordering a cursor or ID page compares against.
        $builder->query->restoreKeysetOrdersFrom($this->query);

        return $builder;
    }

    /**
     * Apply a scope callback to the query.
     *
     * Keep existing and callback-added WHERE constraints logically separate
     * so conditions in either group cannot change the meaning of the other,
     * including when later constraints are added.
     *
     * @return $this
     */
    public function applyScopeCallback(callable $scope): static
    {
        $this->callScope($scope);

        return $this;
    }

    /**
     * Apply the given scope on the current builder instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function callScope(callable $scope, array $parameters = []): mixed
    {
        array_unshift($parameters, $this);

        $query = $this->getQuery();

        // We will keep track of how many wheres are on the query before running the
        // scope so that we can properly group the added scope constraints in the
        // query as their own isolated nested where statement and avoid issues.
        $originalWhereCount = count($query->wheres);

        $result = $scope(...$parameters) ?? $this;

        if (count($query->wheres) > $originalWhereCount) {
            $this->addNewWheresWithinGroup($query, $originalWhereCount);
        }

        return $result;
    }

    /**
     * Apply the given named scope on the current builder instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function callNamedScope(string $scope, array $parameters = []): mixed
    {
        return $this->callScope(function (...$parameters) use ($scope) {
            return $this->model->callNamedScope($scope, $parameters);
        }, $parameters);
    }

    /**
     * Nest where conditions by slicing them at the given where count.
     */
    protected function addNewWheresWithinGroup(QueryBuilder $query, int $originalWhereCount): void
    {
        // Here, we totally remove all of the where clauses since we are going to
        // rebuild them as nested queries by slicing the groups of wheres into
        // their own sections. This is to prevent any confusing logic order.
        $allWheres = $query->wheres;

        $query->wheres = [];

        $this->groupWhereSliceForScope($query, $originalWhereCount === 0 ? [] : array_slice($allWheres, 0, $originalWhereCount));
        $this->groupWhereSliceForScope($query, $originalWhereCount === 0 ? $allWheres : array_slice($allWheres, $originalWhereCount));
    }

    /**
     * Slice where conditions at the given offset and add them to the query as a nested condition.
     *
     * @param list<array<string, mixed>> $whereSlice
     */
    protected function groupWhereSliceForScope(QueryBuilder $query, array $whereSlice): void
    {
        if ($whereSlice === []) {
            return;
        }

        // Raw fragments and expressions may contain logical operators the builder cannot inspect,
        // and later constraints must not change a scope's meaning.
        $query->wheres[] = $this->createNestedWhere(
            $whereSlice,
            str_replace(' not', '', $whereSlice[0]['boolean']),
        );
    }

    /**
     * Create a where array with nested where conditions.
     *
     * @param list<array<string, mixed>> $whereSlice
     * @return array{type: 'Nested', query: QueryBuilder, boolean: string}
     */
    protected function createNestedWhere(array $whereSlice, string $boolean = 'and'): array
    {
        $whereGroup = $this->getQuery()->forNestedWhere();

        $whereGroup->wheres = $whereSlice;

        return ['type' => 'Nested', 'query' => $whereGroup, 'boolean' => $boolean];
    }

    /**
     * Specify relationships that should be eager loaded.
     *
     * @param ($callback is Closure ? string : array<array-key, array<array-key, mixed>|(callable(Relation<*, *, *>): mixed)|string>|string) $relations
     * @param null|(Closure(Relation<*, *, *>): mixed)|string $callback
     * @return $this
     */
    public function with(array|string $relations, Closure|string|null $callback = null): static
    {
        if ($callback instanceof Closure) {
            $relations = [$relations => $callback];
        } elseif (is_string($relations)) {
            $relations = self::eagerLoadArguments(func_get_args());
        }

        $this->mergeEagerLoads($this->parseWithRelations($relations));

        return $this;
    }

    /**
     * Normalize positional eager loads before a callback's position can become a relationship name.
     *
     * @internal
     * @param list<mixed> $arguments
     * @return array<array-key, mixed>
     */
    public static function eagerLoadArguments(array $arguments): array
    {
        if (is_array($arguments[0] ?? null)) {
            return $arguments[0];
        }

        if (is_string($arguments[0] ?? null) && ($arguments[1] ?? null) instanceof Closure) {
            return [$arguments[0] => $arguments[1]];
        }

        foreach ($arguments as $index => $name) {
            if ($name === null || $name === '') {
                unset($arguments[$index]);
            }
        }

        return $arguments;
    }

    /**
     * Replace eager loads and discard any join preference for the replaced constraints.
     *
     * @param array<array-key, Closure> $relations
     */
    private function mergeEagerLoads(array $relations): void
    {
        if ($relations === []) {
            return;
        }

        // PHP stores numeric relationship names as integer keys. Merging would renumber them.
        $this->eagerLoad = $this->eagerLoad === [] ? $relations : array_replace($this->eagerLoad, $relations);

        if ($this->joinedRelations !== []) {
            $this->joinedRelations = array_diff_key($this->joinedRelations, $relations);
        }
    }

    /**
     * Prefer a left join for belongs-to relations with explicit columns and unmodified stored keys.
     * The __hypervel_join_ prefix is reserved for the joined columns and tables.
     *
     * @param array<array-key, (Closure(BelongsTo<*, *>): mixed)|string>|string $relations
     * @param null|(Closure(BelongsTo<*, *>): mixed) $callback
     * @return $this
     */
    public function withJoined(array|string $relations, ?Closure $callback = null): static
    {
        if (is_array($relations) && $callback !== null) {
            throw new InvalidArgumentException('Specify a constraint for each joined relationship in the array.');
        }

        $eagerLoad = $this->eagerLoad;
        $joinedRelations = $this->joinedRelations;

        foreach ((array) $relations as $key => $value) {
            $specification = is_int($key) ? $value : $key;
            $constraint = is_int($key) ? $callback : $value;

            if (! is_string($specification) || ($constraint !== null && ! $constraint instanceof Closure)
                || ! preg_match('/^([a-zA-Z_]\w*):([a-zA-Z_]\w*(?:,[a-zA-Z_]\w*)*)$/D', $specification, $matches)
            ) {
                throw new InvalidArgumentException('Specify a belongs-to relationship and its columns, such as "author:id,name".');
            }

            $name = $matches[1];
            $columns = array_values(array_unique(explode(',', $matches[2])));
            $eagerLoad[$name] = static function (BelongsTo $relation) use ($columns, $constraint): void {
                $relation->getQuery()->select($columns);

                if ($constraint !== null) {
                    $constraint($relation);
                }
            };
            $joinedRelations[$name] = $columns;
        }

        $this->eagerLoad = $eagerLoad;
        $this->joinedRelations = $joinedRelations;

        return $this;
    }

    /**
     * Prevent the specified relations from being eager loaded.
     *
     * @return $this
     */
    public function without(mixed $relations): static
    {
        $this->eagerLoad = array_diff_key($this->eagerLoad, array_flip(
            is_string($relations) ? func_get_args() : $relations
        ));

        if ($this->joinedRelations !== []) {
            $this->joinedRelations = array_intersect_key($this->joinedRelations, $this->eagerLoad);
        }

        return $this;
    }

    /**
     * Set the relationships that should be eager loaded while removing any previously added eager loading specifications.
     *
     * @param array<array-key, array<array-key, mixed>|(callable(Relation<*, *, *>): mixed)|string>|string $relations
     * @return $this
     */
    public function withOnly(array|string $relations): static
    {
        $this->eagerLoad = [];
        $this->joinedRelations = [];

        return $this->with($relations);
    }

    /**
     * Create a new instance of the model being queried.
     *
     * @param array<array-key, mixed> $attributes
     * @return TModel
     */
    public function newModelInstance(array $attributes = []): Model
    {
        if ($this->pendingAttributes !== []) {
            $attributes = array_replace($this->pendingAttributes, $attributes);
        }

        return $this->model->newInstance($attributes)->setConnection(
            $this->query->getConnection()->getNameWithReadWriteType()
        );
    }

    /**
     * Only retrieved rows may drop the reader role for a subsequent save.
     *
     * @return TModel
     */
    protected function newHydrationInstance(): Model
    {
        $instance = $this->newModelInstance();
        $name = $instance->getConnectionName();
        if ($name !== null && str_ends_with($name, '::' . ConnectionName::READ)) {
            $instance->setConnection(ConnectionName::parse($name)->base);
        }

        return $instance;
    }

    /**
     * Parse a list of relations into individuals.
     *
     * @param array<array-key, mixed> $relations
     * @return array<array-key, Closure>
     */
    protected function parseWithRelations(array $relations): array
    {
        if ($relations === []) {
            return [];
        }

        $results = [];

        foreach ($this->prepareNestedWithRelationships($relations) as $name => $constraints) {
            // Build parents in place to avoid copying the growing map on each pass.
            // Subclasses can customize expansion even for a single name.
            if (static::class !== self::class) {
                $results = $this->addNestedWiths((string) $name, $results);
            } elseif (is_string($name) && str_contains($name, '.')) {
                self::addParentRelations($name, $results);
            }

            $results[$name] = $constraints;
        }

        return $results;
    }

    /**
     * Prepare nested with relationships.
     *
     * @param array<array-key, mixed> $relations
     * @return array<array-key, Closure>
     */
    protected function prepareNestedWithRelationships(array $relations, string $prefix = ''): array
    {
        $preparedRelationships = [];

        if ($prefix !== '') {
            $prefix .= '.';
        }

        // If any of the relationships are formatted with the [$attribute => array()]
        // syntax, we shall loop over the nested relations and prepend each key of
        // this array while flattening into the traditional dot notation format.
        foreach ($relations as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            [$attribute, $attributeSelectConstraint] = $this->parseNameAndAttributeSelectionConstraint((string) $key);

            $name = $prefix . $attribute;
            $preparedRelationships[$name] = $attributeSelectConstraint;

            foreach ($this->prepareNestedWithRelationships($value, $name) as $nested => $constraint) {
                $preparedRelationships[$nested] = $constraint;
            }

            unset($relations[$key]);
        }

        // We now know that the remaining relationships are in a dot notation format
        // and may be a string or Closure. We'll loop over them and ensure all of
        // the present Closures are merged + strings are made into constraints.
        foreach ($relations as $key => $value) {
            if (is_numeric($key) && is_string($value)) {
                [$key, $value] = $this->parseNameAndAttributeSelectionConstraint($value);
            }

            $name = $prefix . $key;
            $constraints = [$value];

            if (isset($preparedRelationships[$name])) {
                $constraints[] = $preparedRelationships[$name];
            }

            $preparedRelationships[$name] = $this->combineConstraints($constraints);
        }

        return $preparedRelationships;
    }

    /**
     * Combine an array of constraints into a single constraint.
     *
     * @param array<int, callable> $constraints
     */
    protected function combineConstraints(array $constraints): Closure
    {
        return static function ($builder) use ($constraints) {
            foreach ($constraints as $constraint) {
                $builder = $constraint($builder) ?? $builder;
            }

            return $builder;
        };
    }

    /**
     * Parse the attribute select constraints from the name.
     *
     * @return array{string, Closure}
     */
    protected function parseNameAndAttributeSelectionConstraint(string $name): array
    {
        return str_contains($name, ':')
            ? $this->createSelectWithConstraint($name)
            : [$name, static function () {
            }];
    }

    /**
     * Create a constraint to select the given columns for the relation.
     *
     * @return array{string, Closure}
     */
    protected function createSelectWithConstraint(string $name): array
    {
        return [explode(':', $name)[0], static function ($query) use ($name) {
            $query->select(array_map(static function ($column) use ($query) {
                return $query instanceof BelongsToMany
                    || $query instanceof HasOneOrManyThrough
                    || ($query instanceof SupportsPartialRelations && $query->isOneOfMany())
                    ? $query->getRelated()->qualifyColumn($column)
                    : $column;
            }, explode(',', explode(':', $name)[1])));
        }];
    }

    /**
     * Parse the nested relationships in a relation.
     *
     * @param array<array-key, Closure> $results
     * @return array<array-key, Closure>
     */
    protected function addNestedWiths(string $name, array $results): array
    {
        self::addParentRelations($name, $results);
        $results[$name] ??= static function () {
        };

        return $results;
    }

    /**
     * Add missing parents of a dotted relationship without replacing existing constraints.
     *
     * @param array<array-key, Closure> $results
     */
    private static function addParentRelations(string $name, array &$results): void
    {
        $offset = 0;

        while (($dot = strpos($name, '.', $offset)) !== false) {
            $results[substr($name, 0, $dot)] ??= static function () {
            };
            $offset = $dot + 1;
        }
    }

    /**
     * Specify attributes that should be added to any new models created by this builder.
     *
     * The given key / value pairs will also be added as where conditions to the query.
     *
     * @param array<array-key, mixed>|string $attributes
     * @return $this
     */
    public function withAttributes(array|string $attributes, mixed $value = null, bool $asConditions = true): static
    {
        if (! is_array($attributes)) {
            $attributes = [$attributes => $value];
        }

        if ($asConditions) {
            foreach ($attributes as $column => $value) {
                $this->where($this->qualifyColumn((string) $column), $value);
            }
        }

        $this->pendingAttributes = array_replace($this->pendingAttributes, $attributes);

        return $this;
    }

    /**
     * Apply query-time casts to the model instance.
     *
     * @param array<array-key, list{string, ...<int|string>}|string|Stringable> $casts
     * @return $this
     */
    public function withCasts(array $casts): static
    {
        $this->model = (clone $this->model)->mergeCasts($casts);

        return $this;
    }

    /**
     * Execute the given Closure within a transaction savepoint if needed.
     *
     * @template TModelValue
     *
     * @param Closure(): TModelValue $scope
     * @return TModelValue
     */
    public function withSavepointIfNeeded(Closure $scope): mixed
    {
        return $this->getQuery()->getConnection()->transactionLevel() > 0
            ? $this->getQuery()->getConnection()->transaction($scope)
            : $scope();
    }

    /**
     * Get the query builder instances that are used in the union of the query.
     *
     * @return BaseCollection<int, QueryBuilder>
     */
    protected function getUnionBuilders(): BaseCollection
    {
        return isset($this->query->unions)
            ? (new BaseCollection($this->query->unions))->pluck('query')
            : new BaseCollection;
    }

    /**
     * Get the underlying query builder instance.
     */
    public function getQuery(): QueryBuilder
    {
        return $this->query;
    }

    /**
     * Set the underlying query builder instance.
     *
     * @return $this
     */
    public function setQuery(QueryBuilder $query): static
    {
        $this->query = $query;

        return $this;
    }

    /**
     * Get a base query builder instance.
     */
    public function toBase(): QueryBuilder
    {
        return $this->applyScopes()->getQuery();
    }

    /**
     * Get the relationships being eagerly loaded.
     *
     * @return array<array-key, Closure>
     */
    public function getEagerLoads(): array
    {
        return $this->eagerLoad;
    }

    /**
     * Set the relationships being eagerly loaded.
     *
     * @param array<array-key, Closure> $eagerLoad
     * @return $this
     */
    public function setEagerLoads(array $eagerLoad): static
    {
        $this->eagerLoad = $eagerLoad;
        $this->joinedRelations = [];

        return $this;
    }

    /**
     * Indicate that the given relationships should not be eagerly loaded.
     *
     * @param array<int, string> $relations
     * @return $this
     */
    public function withoutEagerLoad(array $relations): static
    {
        // Keep the model's other loaded relations without replacing constraints already on the query.
        $this->without($relations);

        $loaded = array_diff(array_keys($this->model->getRelations()), $relations, array_keys($this->eagerLoad));
        $remaining = [];

        foreach ($loaded as $name) {
            if (is_string($name) || $this->model->isRelation((string) $name)) {
                $remaining[] = (string) $name;
            }
        }

        return $remaining === [] ? $this : $this->with($remaining);
    }

    /**
     * Flush the relationships being eagerly loaded.
     *
     * @return $this
     */
    public function withoutEagerLoads(): static
    {
        return $this->setEagerLoads([]);
    }

    /**
     * Get the "limit" value from the query or null if it's not set.
     */
    public function getLimit(): ?int
    {
        return $this->query->getLimit();
    }

    /**
     * Get the "offset" value from the query or null if it's not set.
     */
    public function getOffset(): ?int
    {
        return $this->query->getOffset();
    }

    /**
     * Get the default key name of the table.
     */
    protected function defaultKeyName(): string
    {
        return $this->getModel()->getKeyName();
    }

    /**
     * Get the model instance being queried.
     *
     * @return TModel
     */
    public function getModel(): Model
    {
        return $this->model;
    }

    /**
     * Get a fresh query builder with the model's default scopes and eager loads.
     *
     * @return Builder<TModel>
     */
    public function newQuery(): Builder
    {
        return $this->getModel()->newQuery();
    }

    /**
     * Set a model instance for the model being queried.
     *
     * @template TModelNew of Model
     *
     * @param TModelNew $model
     * @phpstan-this-out static<TModelNew>
     * @return static<TModelNew>
     */
    public function setModel(Model $model): static
    {
        // @phpstan-ignore assign.propertyType (the receiver's new model type takes effect after the call)
        $this->model = $model;

        $this->query->from($model->getTable());

        // @phpstan-ignore return.type (PHPDoc expresses type change that PHP can't verify at compile time)
        return $this;
    }

    /**
     * Qualify the given column name by the model's table.
     */
    public function qualifyColumn(Expression|string $column): string
    {
        $column = $column instanceof Expression ? $this->getGrammar()->getValue($column) : $column;

        return $this->applyTableAlias($column) ?? $this->model->qualifyColumn($column);
    }

    /**
     * Qualify the model's primary key for this query.
     */
    private function getQualifiedKeyName(): string
    {
        $key = $this->model->getQualifiedKeyName();

        return $this->applyTableAlias($key) ?? $key;
    }

    /**
     * Apply the query's table alias when it changes the column's qualifier.
     */
    private function applyTableAlias(string $column): ?string
    {
        $alias = $this->getTableAlias();

        if ($alias === null || $alias === ($table = $this->model->getTable())) {
            return null;
        }

        if (! str_contains($column, '.')) {
            return $alias . '.' . $column;
        }

        return str_starts_with($column, $table . '.') ? $alias . substr($column, strlen($table)) : null;
    }

    /**
     * Qualify the given columns with the model's table.
     *
     * @param array<array-key, Expression|string> $columns
     * @return array<array-key, string>
     */
    public function qualifyColumns(array $columns): array
    {
        $qualified = [];

        foreach ($columns as $key => $column) {
            $qualified[$key] = $this->qualifyColumn($column);
        }

        return $qualified;
    }

    /**
     * Get the name used to qualify columns in relationship queries.
     *
     * @internal
     */
    public function getSourceName(): string
    {
        return $this->getTableAlias() ?? $this->model->getTable();
    }

    /**
     * Get the alias or table name that qualifies the query's source columns.
     */
    protected function getTableAlias(): ?string
    {
        return $this->query->getFromAlias();
    }

    /**
     * Get the given macro by name.
     */
    public function getMacro(string $name): ?Closure
    {
        $macro = $this->localMacros[$name] ?? null;

        return $macro === null ? null : $macro(...);
    }

    /**
     * Checks if a macro is registered.
     */
    public function hasMacro(string $name): bool
    {
        return isset($this->localMacros[$name]);
    }

    /**
     * Get the given global macro by name.
     */
    public static function getGlobalMacro(string $name): ?Closure
    {
        $macro = static::$macros[$name] ?? null;

        return $macro === null ? null : $macro(...);
    }

    /**
     * Checks if a global macro is registered.
     */
    public static function hasGlobalMacro(string $name): bool
    {
        return isset(static::$macros[$name]);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$macros = [];
        static::$defaultModelCreation = [];
        static::$defaultModelHydration = [];
        self::$defaultBuilderHydration = [];
        self::$acceptsArrayRows = [];
    }

    /**
     * Dynamically access builder proxies.
     *
     * @throws Exception
     */
    public function __get(string $key): mixed
    {
        if (in_array($key, ['orWhere', 'whereNot', 'orWhereNot'])) {
            return new HigherOrderBuilderProxy($this, $key);
        }

        if (in_array($key, $this->propertyPassthru)) {
            return $this->toBase()->{$key};
        }

        throw new Exception("Property [{$key}] does not exist on the Eloquent builder instance.");
    }

    /**
     * Dynamically handle calls into the query instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        if ($method === 'macro') {
            self::registerMacro($this->localMacros, ...$parameters);

            return null;
        }

        if ($this->hasMacro($method)) {
            array_unshift($parameters, $this);

            return $this->localMacros[$method](...$parameters);
        }

        if (static::hasGlobalMacro($method)) {
            $callable = static::$macros[$method];

            if ($callable instanceof Closure) {
                // PHP cannot bind static closures to an instance or change the scope of some first-class callables.
                $callable = @$callable->bindTo($this, static::class)
                    ?? @$callable->bindTo(null, static::class)
                    ?? $callable;
            }

            return $callable(...$parameters);
        }

        if ($this->hasNamedScope($method)) {
            return $this->callNamedScope($method, $parameters);
        }

        $name = strtolower($method);
        if (isset(self::FORWARDED_QUERY_MUTATIONS[$name])) {
            $this->ensureWritableConnection();
        }

        if (in_array($name, $this->passthru, true)) {
            return $this->toBase()->{$method}(...$parameters);
        }

        $this->forwardCallTo($this->query, $method, $parameters);

        return $this;
    }

    /**
     * Dynamically handle calls into the query instance.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public static function __callStatic(string $method, array $parameters): mixed
    {
        if ($method === 'macro') {
            self::registerMacro(static::$macros, ...$parameters);

            return null;
        }

        if ($method === 'mixin') {
            // Preserve a named replace: false without changing the protected hook's signature.
            static::registerMixin($parameters[0] ?? $parameters['mixin'], $parameters[1] ?? $parameters['replace'] ?? true);

            return null;
        }

        if (! static::hasGlobalMacro($method)) {
            static::throwBadMethodCallException($method);
        }

        $callable = static::$macros[$method];

        if ($callable instanceof Closure) {
            $callable = @$callable->bindTo(null, static::class) ?? $callable;
        }

        return $callable(...$parameters);
    }

    /**
     * Register a local or global macro.
     *
     * @param array<string, callable> $macros
     */
    private static function registerMacro(array &$macros, string $name, callable $macro): void
    {
        $macros[$name] = $macro;
    }

    /**
     * Register the given mixin with the builder.
     *
     * @throws ReflectionException
     */
    protected static function registerMixin(object $mixin, bool $replace): void
    {
        $methods = (new ReflectionClass($mixin))->getMethods(
            ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED
        );

        foreach ($methods as $method) {
            if ($replace || ! static::hasGlobalMacro($method->name)) {
                static::macro($method->name, $method->invoke($mixin));
            }
        }
    }

    /**
     * Clone the Eloquent query builder.
     */
    public function clone(): static
    {
        return clone $this;
    }

    /**
     * Clone the Eloquent query builder without the given query properties.
     *
     * @param array<int, string> $properties
     */
    public function cloneWithout(array $properties): static
    {
        $clone = $this->clone();

        return $clone->setQuery($clone->getQuery()->cloneWithout($properties));
    }

    /**
     * Clone the Eloquent query builder without the given query bindings.
     *
     * @param array<int, string> $except
     */
    public function cloneWithoutBindings(array $except): static
    {
        $clone = $this->clone();

        // @phpstan-ignore argument.type (the underlying driver query can define additional binding types)
        return $clone->setQuery($clone->getQuery()->cloneWithoutBindings($except));
    }

    /**
     * Register a closure to be invoked on a clone.
     *
     * @return $this
     */
    public function onClone(Closure $callback): static
    {
        $this->onCloneCallbacks[] = $callback;

        return $this;
    }

    /**
     * Force a clone of the underlying query builder when cloning.
     */
    public function __clone(): void
    {
        $this->query = clone $this->query;

        foreach ($this->onCloneCallbacks as $onCloneCallback) {
            $onCloneCallback($this);
        }
    }
}
