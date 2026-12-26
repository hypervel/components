<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use Closure;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Pagination\CursorPaginator;
use Hypervel\Contracts\Pagination\Paginator;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\LazyCollection;

use function array_map;
use function array_merge;
use function array_replace;
use function count;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_null;
use function is_string;

/**
 * @template TRelatedModel of Model
 * @template TIntermediateModel of Model
 * @template TDeclaringModel of Model
 * @template TResult
 *
 * @extends Relation<TRelatedModel, TIntermediateModel, TResult>
 *
 * @method TQuery getRelationExistenceCountQuery<TQuery of Builder<TRelatedModel>, TParentQuery of Builder<TDeclaringModel>>(TQuery $query, TParentQuery $parentQuery)
 */
abstract class HasOneOrManyThrough extends Relation
{
    use InteractsWithDictionary;

    /** @internal */
    public const string THROUGH_ALIAS = 'hypervel_reserved_through';

    /**
     * The intermediate table needs its own name when it also supplies the related models.
     */
    protected ?string $throughAlias = null;

    /**
     * The "through" parent model instance.
     *
     * @var TIntermediateModel
     */
    protected Model $throughParent;

    /**
     * The far parent model instance.
     *
     * @var TDeclaringModel
     */
    protected Model $farParent;

    /**
     * The near key on the relationship.
     */
    protected string $firstKey;

    /**
     * The far key on the relationship.
     */
    protected string $secondKey;

    /**
     * The local key on the relationship.
     */
    protected string $localKey;

    /**
     * The local key on the intermediary model.
     */
    protected string $secondLocalKey;

    /**
     * Morph identities that also constrain one-of-many subqueries.
     *
     * @var array<string, string>
     */
    protected array $morphConstraints = [];

    /**
     * Create a new has many through relationship instance.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $farParent
     * @param TIntermediateModel $throughParent
     */
    public function __construct(Builder $query, Model $farParent, Model $throughParent, string $firstKey, string $secondKey, string $localKey, string $secondLocalKey)
    {
        $this->localKey = $localKey;
        $this->firstKey = $firstKey;
        $this->secondKey = $secondKey;
        $this->farParent = $farParent;
        $this->throughParent = $throughParent;
        $this->secondLocalKey = $secondLocalKey;

        if ($throughParent->getTable() === $query->getModel()->getTable()) {
            $this->throughAlias = self::THROUGH_ALIAS;
        }

        parent::__construct($query, $throughParent);
    }

    /**
     * Set the base constraints on the relation query.
     */
    public function addConstraints(): void
    {
        $query = $this->getRelationQuery();

        $this->performJoin($query);

        if (static::shouldAddConstraints()) {
            $this->addKeyConstraint(
                $query,
                $this->getQualifiedFirstKeyName(),
                $this->prepareOwnerKey($this->farParent, $this->localKey, $this->farParent[$this->localKey])
            );
        }
    }

    /**
     * Constrain the relationship to records of the given morph class.
     *
     * @return $this
     */
    public function whereMorphClass(string $column, string $morphClass): static
    {
        $this->morphConstraints[$column] = $morphClass;
        $this->query->where($column, $morphClass);

        return $this;
    }

    /**
     * Set the join clause on the query.
     *
     * @param null|Builder<TRelatedModel> $query
     */
    protected function performJoin(?Builder $query = null): void
    {
        $this->joinThroughParent($query ?? $this->query, $this->getQualifiedFarKeyName(), $this->throughAlias);
    }

    /**
     * Join the intermediate table and apply its soft-delete scope.
     *
     * @param Builder<TRelatedModel> $query
     */
    private function joinThroughParent(Builder $query, string $farKey, ?string $alias): void
    {
        $table = $this->throughParent->getTable();
        $parentKey = $alias === null ? $this->getQualifiedParentKeyName() : $alias . '.' . $this->secondLocalKey;

        $query->join($alias === null ? $table : $table . ' as ' . $alias, $parentKey, '=', $farKey);

        if ($this->throughParentSoftDeletes()) {
            $column = $alias === null
                ? $this->throughParent->getQualifiedDeletedAtColumn()
                : $alias . '.' . $this->throughParent->getDeletedAtColumn();

            $query->withGlobalScope('SoftDeletableHasManyThrough', static function ($query) use ($column) {
                $query->whereNull($column);
            });
        }
    }

    /**
     * Qualify a column on the intermediate table.
     *
     * @internal
     */
    public function qualifyThroughColumn(string $column): string
    {
        return $this->throughAlias === null
            ? $this->throughParent->qualifyColumn($column)
            : $this->throughAlias . '.' . $column;
    }

    /**
     * Get the fully-qualified parent key name.
     */
    public function getQualifiedParentKeyName(): string
    {
        return $this->qualifyThroughColumn($this->secondLocalKey);
    }

    /**
     * Determine whether "through" parent of the relation uses Soft Deletes.
     */
    public function throughParentSoftDeletes(): bool
    {
        return $this->throughParent::isSoftDeletable();
    }

    /**
     * Indicate that trashed "through" parents should be included in the query.
     *
     * @return $this
     */
    public function withTrashedParents(): static
    {
        $this->query->withoutGlobalScope('SoftDeletableHasManyThrough');

        return $this;
    }

    /**
     * Set the eager constraints from the declaring models.
     *
     * @param array<array-key, TDeclaringModel> $models
     */
    public function addEagerConstraints(array $models): void
    {
        $whereIn = $this->whereInMethod($this->farParent, $this->localKey);

        $this->whereInEager(
            $whereIn,
            $this->getQualifiedFirstKeyName(),
            $this->getKeysForQuery($models, $this->localKey),
            $this->getRelationQuery(),
        );
    }

    /**
     * Build model dictionary keyed by the relation's foreign key.
     *
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<array<array-key, TRelatedModel>>
     */
    protected function buildDictionary(EloquentCollection $results): array
    {
        $dictionary = [];

        $isAssociative = Arr::isAssoc($results->all());

        // The through key is the database's text, which can differ from the parent's.
        $readDate = $this->farParent->getDateKeyReader($this->localKey);

        // First we will create a dictionary of models keyed by the foreign key of the
        // relationship as this will allow us to quickly access all of the related
        // models without having to do nested looping which will be quite slow.
        foreach ($results as $key => $result) {
            $throughKey = $result->hypervel_through_key; // @phpstan-ignore property.notFound (through key alias the relation's query selects)
            $throughKey = $this->getDictionaryKey($readDate !== null && is_string($throughKey) ? $readDate($throughKey) : $throughKey);

            if ($isAssociative) {
                // @phpstan-ignore offsetAccess.invalidOffset (the join excludes rows without a through key)
                $dictionary[$throughKey][$key] = $result;
            } else {
                // @phpstan-ignore offsetAccess.invalidOffset (the join excludes rows without a through key)
                $dictionary[$throughKey][] = $result;
            }
        }

        return $dictionary;
    }

    /**
     * Find a related model by its primary key or return a new instance of the related model.
     *
     * @param array<int, Expression|string> $columns
     * @return ($id is Model ? TRelatedModel : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? EloquentCollection<int, TRelatedModel> : TRelatedModel))
     */
    public function findOrNew(mixed $id, array $columns = ['*']): EloquentCollection|Model
    {
        if (is_null($instance = $this->find($id, $columns))) {
            $instance = $this->related->newInstance();
        }

        return $instance;
    }

    /**
     * Get the first related model record matching the attributes or instantiate it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TRelatedModel
     */
    public function firstOrNew(array $attributes = [], Closure|array $values = []): Model
    {
        if (! is_null($instance = $this->where($this->qualifyRelatedAttributes($attributes))->first())) {
            return $instance;
        }

        return $this->related->newInstance(array_replace($attributes, value($values)));
    }

    /**
     * Get the first record matching the attributes. If the record is not found, create it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TRelatedModel
     */
    public function firstOrCreate(array $attributes = [], Closure|array $values = []): Model
    {
        $this->getQuery()->ensureCanCreateOrFirst();

        if (! is_null($instance = (clone $this)->where($this->qualifyRelatedAttributes($attributes))->first())) {
            return $instance;
        }

        return $this->createOrFirst($attributes, $values);
    }

    /**
     * Attempt to create the record. If a unique constraint violation occurs, attempt to find the matching record.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TRelatedModel
     *
     * @throws UniqueConstraintViolationException
     */
    public function createOrFirst(array $attributes = [], Closure|array $values = []): Model
    {
        $this->getQuery()->ensureCanCreateOrFirst();

        try {
            return $this->getQuery()->withSavepointIfNeeded(fn () => $this->create(array_replace($attributes, value($values))));
        } catch (UniqueConstraintViolationException $exception) {
            return $this->useWritePdo()->where($this->qualifyRelatedAttributes($attributes))->first() ?? throw $exception;
        }
    }

    /**
     * Get the first record matching the attributes, including trashed records, and restore it. If the record is not found, create it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TRelatedModel
     */
    public function restoreOrCreate(array $attributes = [], Closure|array $values = []): Model
    {
        $this->withTrashed();

        return tap($this->firstOrCreate($attributes, $values), function ($instance) {
            $instance->restore();
        });
    }

    /**
     * Attempt to create the record. If a unique constraint violation occurs, find the matching record, including trashed records, and restore it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TRelatedModel
     *
     * @throws UniqueConstraintViolationException
     */
    public function createOrRestore(array $attributes = [], Closure|array $values = []): Model
    {
        $this->withTrashed();

        return tap($this->createOrFirst($attributes, $values), function ($instance) {
            $instance->restore();
        });
    }

    /**
     * Create or update a related record matching the attributes, and fill it with values.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @return TRelatedModel
     */
    public function updateOrCreate(array $attributes, Closure|array $values = []): Model
    {
        return tap($this->firstOrCreate($attributes, $values), function ($instance) use ($values) {
            if (! $instance->wasRecentlyCreated) {
                $instance->fill(value($values))->save();
            }
        });
    }

    /**
     * Qualify the given attribute keys with the related model's table.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<string, mixed>
     */
    protected function qualifyRelatedAttributes(array $attributes): array
    {
        return (new BaseCollection($attributes))
            ->mapWithKeys(fn (mixed $value, int|string $key): array => [$this->related->qualifyColumn((string) $key) => $value])
            ->all();
    }

    /**
     * Create a related record matching the attributes, or increment the existing record.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $extra
     * @return TRelatedModel
     */
    public function incrementOrCreate(array $attributes, string $column = 'count', float|int $default = 1, float|int $step = 1, array $extra = []): Model
    {
        return tap($this->firstOrCreate($attributes, array_replace($extra, [$column => $default])), function (Model $instance) use ($column, $step, $extra): void {
            if (! $instance->wasRecentlyCreated) {
                $instance->increment($column, $step, $extra);
            }
        });
    }

    /**
     * Add a basic where clause to the query, and return the first result.
     *
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<Builder<TRelatedModel>|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|string $column
     * @return null|TRelatedModel
     */
    public function firstWhere(Closure|string|array $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): ?Model
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->where($column, $operator, $value, $boolean)->first();
    }

    /**
     * Execute the query and get the first related model.
     *
     * @param array<int, Expression|string> $columns
     * @return null|TRelatedModel
     */
    public function first(array $columns = ['*']): ?Model
    {
        $results = $this->limit(1)->get($columns);

        return count($results) > 0 ? $results->first() : null;
    }

    /**
     * Execute the query and get the first result or throw an exception.
     *
     * @param array<int, Expression|string> $columns
     * @return TRelatedModel
     *
     * @throws ModelNotFoundException<TRelatedModel>
     */
    public function firstOrFail(array $columns = ['*']): Model
    {
        if (! is_null($model = $this->first($columns))) {
            return $model;
        }

        throw (new ModelNotFoundException)->setModel($this->related::class);
    }

    /**
     * Execute the query and get the first result or call a callback.
     *
     * @template TValue
     *
     * @param array<int, Expression|string>|(Closure(): TValue) $columns
     * @param null|(Closure(): TValue) $callback
     * @return TRelatedModel|TValue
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
     * Find a related model by its primary key.
     *
     * @param array<int, Expression|string> $columns
     * @return ($id is Model ? null|TRelatedModel : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? EloquentCollection<int, TRelatedModel> : null|TRelatedModel))
     */
    public function find(mixed $id, array $columns = ['*']): EloquentCollection|Model|null
    {
        if (! $id instanceof Model && (is_array($id) || $id instanceof Arrayable)) {
            return $this->findMany($id, $columns);
        }

        return $this->whereKey($id)->first($columns);
    }

    /**
     * Find a sole related model by its primary key.
     *
     * @param array<int, Expression|string> $columns
     * @return TRelatedModel
     *
     * @throws ModelNotFoundException<TRelatedModel>
     * @throws MultipleRecordsFoundException
     */
    public function findSole(mixed $id, array $columns = ['*']): Model
    {
        return $this->whereKey($id)->sole($columns);
    }

    /**
     * Find multiple related models by their primary keys.
     *
     * @param array<mixed>|Arrayable<array<array-key, mixed>> $ids
     * @param array<int, Expression|string> $columns
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function findMany(Arrayable|array $ids, array $columns = ['*']): EloquentCollection
    {
        $ids = $ids instanceof Model ? [$ids] : Arr::from($ids);

        if (empty($ids)) {
            return $this->getRelated()->newCollection();
        }

        return $this->whereKey($ids)->get($columns);
    }

    /**
     * Find a related model by its primary key or throw an exception.
     *
     * @param array<int, Expression|string> $columns
     * @return ($id is Model ? TRelatedModel : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? EloquentCollection<int, TRelatedModel> : TRelatedModel))
     *
     * @throws ModelNotFoundException<TRelatedModel>
     */
    public function findOrFail(mixed $id, array $columns = ['*']): EloquentCollection|Model
    {
        if ($id instanceof LazyCollection) {
            // find() and the comparison below both read the IDs, which a lazy source may only produce once.
            $id = $id->eager();
        }

        $result = $this->find($id, $columns);

        if ($result instanceof EloquentCollection) {
            $id = array_map(enum_value(...), $this->parseFindIds($id));

            if ($result->missingKeys($id, forDatabase: true) === []) {
                return $result;
            }
        } elseif (! is_null($result)) {
            return $result;
        }

        throw (new ModelNotFoundException)->setModel($this->related::class, $id instanceof Model ? $id->getKey() : $id);
    }

    /**
     * Find a related model by its primary key or call a callback.
     *
     * @template TValue
     *
     * @param array<int, Expression|string>|(Closure(): TValue)|string $columns
     * @param null|(Closure(): TValue) $callback
     * @return (
     *     $id is Model ? TRelatedModel|TValue : (
     *         $id is (Arrayable<array<array-key, mixed>>|array<mixed>)
     *         ? EloquentCollection<int, TRelatedModel>|TValue
     *         : TRelatedModel|TValue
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

        // find() requires an array natively, unlike Laravel's untyped version.
        $result = $this->find($id, is_array($columns) ? $columns : [$columns]);

        if ($result instanceof EloquentCollection) {
            if ($result->missingKeys($this->parseFindIds($id), forDatabase: true) === []) {
                return $result;
            }
        } elseif (! is_null($result)) {
            return $result;
        }

        // @phpstan-ignore callable.nonCallable (a call without a callback fails here)
        return $callback();
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array<int, Expression|string> $columns
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function get(array $columns = ['*']): BaseCollection
    {
        $builder = $this->prepareQueryBuilder($columns);

        $models = $builder->getModels();

        // If we actually found models we will also eager load any relationships that
        // have been specified as needing to be eager loaded. This will solve the
        // n + 1 query problem for the developer and also increase performance.
        if (count($models) > 0) {
            $models = $builder->eagerLoadRelations($models);
        }

        return $this->query->applyAfterQueryCallbacks(
            $this->related->newCollection($models)
        );
    }

    /**
     * Get a paginator for the "select" statement.
     *
     * @param null|(Closure(int): ?int)|int $perPage
     * @param array<int, Expression|string> $columns
     * @param null|(Closure(): ?int)|int $total
     * @return LengthAwarePaginator<int, TRelatedModel, EloquentCollection<int, TRelatedModel>>
     */
    public function paginate(Closure|int|null $perPage = null, array $columns = ['*'], string $pageName = 'page', ?int $page = null, Closure|int|null $total = null): mixed
    {
        $this->query->addSelect($this->shouldSelect($columns));

        return $this->query->paginate($perPage, $columns, $pageName, $page, $total);
    }

    /**
     * Paginate the given query into a simple paginator.
     *
     * @param array<int, Expression|string> $columns
     * @return Paginator<int, TRelatedModel>
     */
    public function simplePaginate(?int $perPage = null, array $columns = ['*'], string $pageName = 'page', ?int $page = null): mixed
    {
        $this->query->addSelect($this->shouldSelect($columns));

        return $this->query->simplePaginate($perPage, $columns, $pageName, $page);
    }

    /**
     * Paginate the given query into a cursor paginator.
     *
     * @param array<int, Expression|string> $columns
     * @return CursorPaginator<int, TRelatedModel>
     */
    public function cursorPaginate(
        ?int $perPage = null,
        array $columns = ['*'],
        string $cursorName = 'cursor',
        Cursor|string|null $cursor = null,
    ): mixed {
        $this->query->addSelect($this->shouldSelect($columns));

        return $this->query->cursorPaginate($perPage, $columns, $cursorName, $cursor);
    }

    /**
     * Set the select clause for the relation query.
     *
     * @param array<int, Expression|string> $columns
     * @return array<int, Expression|string>
     */
    protected function shouldSelect(array $columns = ['*']): array
    {
        if ($columns === ['*']) {
            $columns = [$this->related->qualifyColumn('*')];
        }

        return array_merge($columns, [$this->getQualifiedFirstKeyName() . ' as hypervel_through_key']);
    }

    /**
     * Touch all of the related models for the relationship.
     */
    public function touch(): void
    {
        $model = $this->getRelated();

        $columns = $this->getTouchAttributes($model);

        if ($columns === []) {
            return;
        }

        $key = $model->getKeyName();

        // Pluck applies casts; restore binary binding intent for keys selected by the framework.
        $ids = $this->allRelatedIds()->map(fn ($id) => $model->encodeBinaryAttributeForDatabase($key, $id));

        // The selection already applied the relation's scopes, including explicit removals.
        $this->updateRelatedKeys(
            $model->newQueryWithoutRelationships()->withoutGlobalScopes(),
            $model->getQualifiedKeyName(),
            $ids,
            $columns,
        );
    }

    /**
     * Get all of the IDs for the related models.
     *
     * @return BaseCollection<int, int|string>
     */
    public function allRelatedIds(): BaseCollection
    {
        $key = $this->related->getQualifiedKeyName();

        return (clone $this->query)->select($key)->pluck($key);
    }

    /**
     * Chunk the results of the query.
     *
     * @param callable(EloquentCollection<int, TRelatedModel>, int): mixed $callback
     */
    public function chunk(int $count, callable $callback): bool
    {
        return $this->prepareQueryBuilder()->chunk($count, $callback);
    }

    /**
     * Chunk the results of a query by comparing numeric IDs.
     *
     * @param callable(EloquentCollection<int, TRelatedModel>, int): mixed $callback
     */
    public function chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        $column ??= $this->getRelated()->getQualifiedKeyName();

        $alias ??= $this->related->hasPrimaryKey() ? $this->related->getKeyName() : null;

        return $this->prepareQueryBuilder()->chunkById($count, $callback, $column, $alias);
    }

    /**
     * Chunk the results of a query by comparing IDs in descending order.
     *
     * @param callable(EloquentCollection<int, TRelatedModel>, int): mixed $callback
     */
    public function chunkByIdDesc(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        $column ??= $this->getRelated()->getQualifiedKeyName();

        $alias ??= $this->related->hasPrimaryKey() ? $this->related->getKeyName() : null;

        return $this->prepareQueryBuilder()->chunkByIdDesc($count, $callback, $column, $alias);
    }

    /**
     * Execute a callback over each item while chunking by ID.
     *
     * @param callable(TRelatedModel, int): mixed $callback
     */
    public function eachById(callable $callback, int $count = 1000, ?string $column = null, ?string $alias = null): bool
    {
        $column ??= $this->getRelated()->getQualifiedKeyName();

        $alias ??= $this->related->hasPrimaryKey() ? $this->related->getKeyName() : null;

        return $this->prepareQueryBuilder()->eachById($callback, $count, $column, $alias);
    }

    /**
     * Get a generator for the given query.
     *
     * @return LazyCollection<int, TRelatedModel>
     */
    public function cursor(): mixed
    {
        return $this->prepareQueryBuilder()->cursor();
    }

    /**
     * Execute a callback over each item while chunking.
     *
     * @param callable(TRelatedModel, int): mixed $callback
     */
    public function each(callable $callback, int $count = 1000): bool
    {
        return $this->chunk($count, function ($results) use ($callback) {
            foreach ($results as $key => $value) {
                if ($callback($value, $key) === false) {
                    return false;
                }
            }
        });
    }

    /**
     * Run a map over each item while chunking.
     *
     * @template TReturn
     *
     * @param callable(TRelatedModel): TReturn $callback
     * @return BaseCollection<int, TReturn>
     */
    public function chunkMap(callable $callback, int $count = 1000): BaseCollection
    {
        $collection = new BaseCollection;

        $this->chunk($count, function (BaseCollection $items) use ($collection, $callback): void {
            $items->each(function (mixed $item) use ($collection, $callback): void {
                $collection->push($callback($item));
            });
        });

        return $collection;
    }

    /**
     * Query lazily, by chunks of the given size.
     *
     * @return LazyCollection<int, TRelatedModel>
     */
    public function lazy(int $chunkSize = 1000): mixed
    {
        return $this->prepareQueryBuilder()->lazy($chunkSize);
    }

    /**
     * Query lazily, by chunking the results of a query by comparing IDs.
     *
     * @return LazyCollection<int, TRelatedModel>
     */
    public function lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): mixed
    {
        $column ??= $this->getRelated()->getQualifiedKeyName();

        $alias ??= $this->related->hasPrimaryKey() ? $this->related->getKeyName() : null;

        return $this->prepareQueryBuilder()->lazyById($chunkSize, $column, $alias);
    }

    /**
     * Query lazily, by chunking the results of a query by comparing IDs in descending order.
     *
     * @return LazyCollection<int, TRelatedModel>
     */
    public function lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): mixed
    {
        $column ??= $this->getRelated()->getQualifiedKeyName();

        $alias ??= $this->related->hasPrimaryKey() ? $this->related->getKeyName() : null;

        return $this->prepareQueryBuilder()->lazyByIdDesc($chunkSize, $column, $alias);
    }

    /**
     * Prepare the query builder for query execution.
     *
     * @param array<int, Expression|string> $columns
     * @return Builder<TRelatedModel>
     */
    protected function prepareQueryBuilder(array $columns = ['*']): Builder
    {
        $builder = $this->query->applyScopes();

        return $builder->addSelect(
            $this->shouldSelect($builder->getQuery()->columns ? [] : $columns)
        );
    }

    /**
     * Add the constraints for an internal relationship existence query.
     *
     * Unlike Laravel, which inherits Relation's types, the parent query is the declaring model's: Relation's
     * parent here is the intermediate model.
     *
     * @param Builder<TRelatedModel> $query
     * @param Builder<TDeclaringModel> $parentQuery
     * @return Builder<TRelatedModel>
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        $source = $parentQuery->getSourceName();

        if ($source === $query->getSourceName()) {
            return $this->getRelationExistenceQueryForSelfRelation($query, $parentQuery, $columns);
        }

        if ($source === $this->throughParent->getTable()) {
            return $this->getRelationExistenceQueryForThroughSelfRelation($query, $parentQuery, $columns);
        }

        $this->performJoin($query);

        return $query->select($columns)->whereColumn(
            $parentQuery->qualifyColumn($this->getQualifiedLocalKeyName()),
            '=',
            $this->getQualifiedFirstKeyName()
        );
    }

    /**
     * Add the constraints for a relationship query on the same table.
     *
     * @template TQuery of Builder<TRelatedModel>
     *
     * @param TQuery $query
     * @param Builder<TDeclaringModel> $parentQuery
     * @return TQuery
     */
    public function getRelationExistenceQueryForSelfRelation(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        $query->from($query->getModel()->getTable() . ' as ' . $hash = $this->getRelationCountHash());

        $this->joinThroughParent($query, $hash . '.' . $this->secondKey, $this->throughAlias);

        $query->getModel()->setTable($hash);

        return $query->select($columns)->whereColumn(
            $parentQuery->qualifyColumn($this->localKey),
            '=',
            $this->getQualifiedFirstKeyName()
        );
    }

    /**
     * Add the constraints for a relationship query on the same table as the through parent.
     *
     * @template TQuery of Builder<TRelatedModel>
     *
     * @param TQuery $query
     * @param Builder<TDeclaringModel> $parentQuery
     * @return TQuery
     */
    public function getRelationExistenceQueryForThroughSelfRelation(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        $this->joinThroughParent($query, $this->getQualifiedFarKeyName(), self::THROUGH_ALIAS);

        return $query->select($columns)->whereColumn(
            $parentQuery->qualifyColumn($this->localKey),
            '=',
            self::THROUGH_ALIAS . '.' . $this->firstKey
        );
    }

    /**
     * Alias to set the "limit" value of the query.
     *
     * @return $this
     */
    public function take(int $value): static
    {
        return $this->limit($value);
    }

    /**
     * Set the "limit" value of the query.
     *
     * @return $this
     */
    public function limit(int $value): static
    {
        if ($this->farParent->exists) {
            $this->query->limit($value);
        } else {
            $column = $this->getQualifiedFirstKeyName();

            $grammar = $this->query->getQuery()->getGrammar();

            if ($grammar instanceof MySqlGrammar && $grammar->useLegacyGroupLimit($this->query->getQuery())) {
                $column = 'hypervel_through_key';
            }

            $this->query->groupLimit($value, $column);
        }

        return $this;
    }

    /**
     * Get the qualified foreign key on the related model.
     */
    public function getQualifiedFarKeyName(): string
    {
        return $this->getQualifiedForeignKeyName();
    }

    /**
     * Get the foreign key on the "through" model.
     */
    public function getFirstKeyName(): string
    {
        return $this->firstKey;
    }

    /**
     * Get the qualified foreign key on the "through" model.
     */
    public function getQualifiedFirstKeyName(): string
    {
        return $this->qualifyThroughColumn($this->firstKey);
    }

    /**
     * Get the foreign key on the related model.
     */
    public function getForeignKeyName(): string
    {
        return $this->secondKey;
    }

    /**
     * Get the qualified foreign key on the related model.
     */
    public function getQualifiedForeignKeyName(): string
    {
        return $this->related->qualifyColumn($this->secondKey);
    }

    /**
     * Get the local key on the far parent model.
     */
    public function getLocalKeyName(): string
    {
        return $this->localKey;
    }

    /**
     * Get the qualified local key on the far parent model.
     */
    public function getQualifiedLocalKeyName(): string
    {
        return $this->farParent->qualifyColumn($this->localKey);
    }

    /**
     * Get the local key on the intermediary model.
     */
    public function getSecondLocalKeyName(): string
    {
        return $this->secondLocalKey;
    }
}
