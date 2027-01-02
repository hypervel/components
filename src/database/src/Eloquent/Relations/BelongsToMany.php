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
use Hypervel\Database\Eloquent\Relations\Concerns\AsPivot;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithPivotTable;
use Hypervel\Database\Eloquent\Relations\Concerns\SupportsPivotInverseRelations;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\StrCache;
use InvalidArgumentException;
use SortDirection;

use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace;
use function array_slice;
use function array_unique;
use function class_exists;
use function count;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_null;
use function is_string;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TPivotModel of Pivot = Pivot
 * @template TAccessor of string = 'pivot'
 *
 * @extends Relation<TRelatedModel, TDeclaringModel, EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>>
 */
class BelongsToMany extends Relation
{
    use InteractsWithDictionary;

    /** @use InteractsWithPivotTable<TPivotModel> */
    use InteractsWithPivotTable;

    use SupportsPivotInverseRelations;

    /**
     * The intermediate table for the relation.
     */
    protected string $table;

    /**
     * The foreign key of the parent model.
     */
    protected string $foreignPivotKey;

    /**
     * The associated key of the relation.
     */
    protected string $relatedPivotKey;

    /**
     * The key name of the parent model.
     */
    protected string $parentKey;

    /**
     * The key name of the related model.
     */
    protected string $relatedKey;

    /**
     * The "name" of the relationship.
     */
    protected ?string $relationName;

    /**
     * The pivot table columns to retrieve.
     *
     * @var array<string>
     */
    protected array $pivotColumns = [];

    /** @var null|list<array-key> */
    private ?array $pivotSourceColumns = null;

    /** @var array<string, string> */
    private array $pivotAliases = [];

    /**
     * The pivot table restrictions in their original order.
     *
     * @var list<array{string, array<int, mixed>}>
     */
    protected array $pivotConstraints = [];

    /**
     * The default values for the pivot columns.
     *
     * @var array<array-key, mixed>
     */
    protected array $pivotValues = [];

    /**
     * Indicates if timestamps are available on the pivot table.
     */
    public bool $withTimestamps = false;

    /**
     * The custom pivot table column for the created_at timestamp.
     */
    protected ?string $pivotCreatedAt = null;

    /**
     * The custom pivot table column for the updated_at timestamp.
     */
    protected ?string $pivotUpdatedAt = null;

    /**
     * The columns selected by withTimestamps(), with null for a disabled column.
     *
     * @var null|array{?string, ?string}
     */
    protected ?array $pivotTimestamps = null;

    /**
     * The class name of the custom pivot model to use for the relationship.
     *
     * @var null|class-string<TPivotModel>
     */
    protected ?string $using = null;

    /**
     * The name of the accessor to use for the "pivot" relationship.
     *
     * @var TAccessor
     */
    protected string $accessor = 'pivot';

    /**
     * Create a new belongs to many relationship instance.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @param class-string<Model>|string $table
     */
    public function __construct(
        Builder $query,
        Model $parent,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey,
        string $relatedKey,
        ?string $relationName = null,
    ) {
        $this->parentKey = $parentKey;
        $this->relatedKey = $relatedKey;
        $this->relationName = $relationName;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->table = $this->resolveTableName($table);

        parent::__construct($query, $parent);
    }

    /**
     * Attempt to resolve the intermediate table name from the given string.
     */
    protected function resolveTableName(string $table): string
    {
        if (! str_contains($table, '\\') || ! class_exists($table)) {
            return $table;
        }

        $model = new $table;

        if (! $model instanceof Model) {
            return $table;
        }

        if (isset(class_uses_recursive($model)[AsPivot::class])) {
            // @phpstan-ignore argument.type (models using AsPivot provide the pivot API without extending Pivot)
            $this->using($table);
        }

        return $model->getTable();
    }

    /**
     * Set the base constraints on the relation query.
     */
    public function addConstraints(): void
    {
        $this->performJoin();

        if (static::shouldAddConstraints()) {
            $this->addWhereConstraints();
        }
    }

    /**
     * Set the join clause for the relation query.
     *
     * @param null|Builder<TRelatedModel> $query
     * @return $this
     */
    protected function performJoin(?Builder $query = null): static
    {
        $query = $query ?: $this->query;

        // We need to join to the intermediate table on the related model's primary
        // key column with the intermediate table's foreign key for the related
        // model instance. Then we can set the "where" for the parent models.
        $query->join(
            $this->table,
            $this->getQualifiedRelatedKeyName(),
            '=',
            $this->getQualifiedRelatedPivotKeyName()
        );

        return $this;
    }

    /**
     * Set the where clause for the relation query.
     *
     * @return $this
     */
    protected function addWhereConstraints(): static
    {
        $this->addKeyConstraint(
            $this->query,
            $this->getQualifiedForeignPivotKeyName(),
            $this->prepareOwnerKey($this->parent, $this->parentKey, $this->parent->{$this->parentKey})
        );

        return $this;
    }

    public function addEagerConstraints(array $models): void
    {
        $whereIn = $this->whereInMethod($this->parent, $this->parentKey);

        $this->whereInEager(
            $whereIn,
            $this->getQualifiedForeignPivotKeyName(),
            $this->getKeysForQuery($models, $this->parentKey)
        );
    }

    public function initRelation(array $models, string $relation): array
    {
        foreach ($models as $model) {
            $model->setRelation($relation, $this->related->newCollection());
        }

        return $models;
    }

    public function match(array $models, EloquentCollection $results, string $relation): array
    {
        $dictionary = $this->buildDictionary($results);

        $parentKeys = $this->takeEagerKeys($models, $this->parentKey);

        // Once we have an array dictionary of child objects we can easily match the
        // children back to their parent using the dictionary and the keys on the
        // parent models. Then we should return these hydrated models back out.
        foreach ($models as $index => $model) {
            $key = $this->getDictionaryKey($parentKeys !== null ? $parentKeys[$index] : $model->{$this->parentKey});

            if ($key !== null && isset($dictionary[$key])) {
                $items = $dictionary[$key];

                // Correct $this->parent to the actual parent for each group of results...
                if ($this->declaringInverseRelationship) {
                    foreach ($items as $item) {
                        $item->{$this->accessor}?->setRelation(
                            $this->declaringInverseRelationship,
                            $model
                        );
                    }
                }

                $model->setRelation(
                    $relation,
                    $this->related->newCollection($items)
                );
            }
        }

        return $models;
    }

    /**
     * Build model dictionary keyed by the relation's foreign key.
     *
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<array<array-key, TRelatedModel>>
     */
    protected function buildDictionary(EloquentCollection $results): array
    {
        // First we'll build a dictionary of child models keyed by the foreign key
        // of the relation so that we will easily and quickly match them to the
        // parents without having a possibly slow inner loop for every model.
        $dictionary = [];

        $isAssociative = Arr::isAssoc($results->all());

        // Default pivots return the database's text, which can differ from the parent's.
        $readDate = $this->parent->getDateKeyReader($this->parentKey);

        foreach ($results as $key => $result) {
            $value = $result->{$this->accessor}->{$this->foreignPivotKey};
            $value = $this->getDictionaryKey($readDate !== null && is_string($value) ? $readDate($value) : $value);

            if ($value === null) {
                continue;
            }

            if ($isAssociative) {
                $dictionary[$value][$key] = $result;
            } else {
                $dictionary[$value][] = $result;
            }
        }

        return $dictionary;
    }

    /**
     * Get the class being used for pivot models.
     *
     * A stock morph relation hydrates MorphPivot but uses Pivot for filters.
     *
     * @return ($this is BelongsToMany<*, *, MorphPivot, *> ? class-string<Pivot> : class-string<TPivotModel>)
     */
    public function getPivotClass(): string
    {
        return $this->using ?? Pivot::class;
    }

    /**
     * Specify the custom pivot model to use for the relationship.
     *
     * @template TNewPivotModel of Pivot
     *
     * @param ($this is MorphToMany<*, *, *, *> ? class-string<TNewPivotModel&MorphPivot> : class-string<TNewPivotModel>) $class
     * @return $this
     *
     * @phpstan-this-out static<TRelatedModel, TDeclaringModel, TNewPivotModel, TAccessor>
     */
    public function using(string $class): static
    {
        // @phpstan-ignore assign.propertyType (the new pivot type takes effect after the call)
        $this->using = $class;

        return $this;
    }

    /**
     * Specify the custom pivot accessor to use for the relationship.
     *
     * @template TNewAccessor of string
     *
     * @param TNewAccessor $accessor
     * @return $this
     *
     * @phpstan-this-out static<TRelatedModel, TDeclaringModel, TPivotModel, TNewAccessor>
     */
    public function as(string $accessor): static
    {
        // @phpstan-ignore assign.propertyType (the new accessor type takes effect after the call)
        $this->accessor = $accessor;

        return $this;
    }

    /**
     * Set a where clause for a pivot table column.
     *
     * @param (Closure(Builder<($this is BelongsToMany<*, *, MorphPivot, *> ? Pivot : TPivotModel)>): mixed)|Expression|string $column
     * @return $this
     */
    public function wherePivot(Closure|Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if ($column instanceof Closure) {
            $pivotQuery = (new ($this->getPivotClass()))
                // Reuse the relation's held connection, including its read/write alias.
                ->setConnection($this->getPivotConnection()->getNameWithReadWriteType())
                ->setTable($this->table)
                ->newQueryWithoutRelationships();

            $column($pivotQuery);

            $this->qualifyPivotWheres($pivotQuery->getQuery());

            return $this->addCompiledPivotConstraint(
                $this->newPivotStatement()->addNestedWhereQuery($pivotQuery->getQuery(), $boolean)
            );
        }

        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->addPivotConstraint('where', [$column, $operator, $value, $boolean]);
    }

    /**
     * Apply and record a pivot restriction for subsequent pivot writes.
     *
     * @param array<int, mixed> $arguments
     * @return $this
     */
    protected function addPivotConstraint(string $method, array $arguments): static
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof Closure || $argument instanceof QueryBuilder
                || $argument instanceof Builder || $argument instanceof Relation) {
                $arguments[0] = $this->qualifyPivotColumn($arguments[0]);

                return $this->addCompiledPivotConstraint($this->newPivotStatement()->{$method}(...$arguments));
            }
        }

        $this->pivotConstraints[] = [$method, $arguments];
        $arguments[0] = $this->qualifyPivotColumn($arguments[0]);

        $this->query->{$method}(...$arguments);

        return $this;
    }

    /**
     * Apply and record an already-built pivot predicate.
     *
     * @return $this
     */
    protected function addCompiledPivotConstraint(QueryBuilder $query): static
    {
        if ($query->wheres === []) {
            return $this;
        }

        // Share the evaluated predicate without retaining closures or connections on hydrated pivots.
        $arguments = [
            substr($query->getGrammar()->compileWheres($query), strlen('where ')),
            $query->getRawBindings()['where'],
            $query->wheres[0]['boolean'],
        ];

        $this->pivotConstraints[] = ['whereRaw', $arguments];
        $this->query->whereRaw(...$arguments);

        return $this;
    }

    /**
     * Set a "where between" clause for a pivot table column.
     *
     * @param array<int, mixed> $values
     * @return $this
     */
    public function wherePivotBetween(Expression|string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->addPivotConstraint('whereBetween', [$column, $values, $boolean, $not]);
    }

    /**
     * Set a "or where between" clause for a pivot table column.
     *
     * @param array<int, mixed> $values
     * @return $this
     */
    public function orWherePivotBetween(Expression|string $column, array $values): static
    {
        return $this->wherePivotBetween($column, $values, 'or');
    }

    /**
     * Set a "where pivot not between" clause for a pivot table column.
     *
     * @param array<int, mixed> $values
     * @return $this
     */
    public function wherePivotNotBetween(Expression|string $column, array $values, string $boolean = 'and'): static
    {
        return $this->wherePivotBetween($column, $values, $boolean, true);
    }

    /**
     * Set a "or where not between" clause for a pivot table column.
     *
     * @param array<int, mixed> $values
     * @return $this
     */
    public function orWherePivotNotBetween(Expression|string $column, array $values): static
    {
        return $this->wherePivotBetween($column, $values, 'or', true);
    }

    /**
     * Set a "where in" clause for a pivot table column.
     *
     * @return $this
     */
    public function wherePivotIn(Expression|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        return $this->addPivotConstraint('whereIn', [$column, $values, $boolean, $not]);
    }

    /**
     * Set an "or where" clause for a pivot table column.
     *
     * @param (Closure(Builder<($this is BelongsToMany<*, *, MorphPivot, *> ? Pivot : TPivotModel)>): mixed)|Expression|string $column
     * @return $this
     */
    public function orWherePivot(Closure|Expression|string $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->wherePivot($column, $operator, $value, 'or');
    }

    /**
     * Set a where clause for a pivot table column.
     *
     * New pivot records receive this value for named pivot columns. Expressions only filter rows.
     *
     * @param array<array-key, mixed>|Expression|string $column
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function withPivotValue(array|Expression|string $column, mixed $value = null): static
    {
        if (is_array($column)) {
            foreach ($column as $name => $value) {
                $this->withPivotValue((string) $name, $value);
            }

            return $this;
        }

        if (is_null($value)) {
            throw new InvalidArgumentException('The provided value may not be null.');
        }

        if (is_string($column)) {
            $name = str_starts_with($column, $this->table . '.') ? substr($column, strlen($this->table) + 1) : $column;

            if (! str_contains($name, '.')) {
                $this->pivotValues[$name] = $value;
            }
        }

        return $this->wherePivot($column, '=', $value);
    }

    /**
     * Set an "or where in" clause for a pivot table column.
     *
     * @return $this
     */
    public function orWherePivotIn(Expression|string $column, mixed $values): static
    {
        return $this->wherePivotIn($column, $values, 'or');
    }

    /**
     * Set a "where not in" clause for a pivot table column.
     *
     * @return $this
     */
    public function wherePivotNotIn(Expression|string $column, mixed $values, string $boolean = 'and'): static
    {
        return $this->wherePivotIn($column, $values, $boolean, true);
    }

    /**
     * Set an "or where not in" clause for a pivot table column.
     *
     * @return $this
     */
    public function orWherePivotNotIn(Expression|string $column, mixed $values): static
    {
        return $this->wherePivotNotIn($column, $values, 'or');
    }

    /**
     * Set a "where null" clause for a pivot table column.
     *
     * @return $this
     */
    public function wherePivotNull(Expression|string $column, string $boolean = 'and', bool $not = false): static
    {
        return $this->addPivotConstraint('whereNull', [$column, $boolean, $not]);
    }

    /**
     * Set a "where not null" clause for a pivot table column.
     *
     * @return $this
     */
    public function wherePivotNotNull(Expression|string $column, string $boolean = 'and'): static
    {
        return $this->wherePivotNull($column, $boolean, true);
    }

    /**
     * Set a "or where null" clause for a pivot table column.
     *
     * @return $this
     */
    public function orWherePivotNull(Expression|string $column, bool $not = false): static
    {
        return $this->wherePivotNull($column, 'or', $not);
    }

    /**
     * Set a "or where not null" clause for a pivot table column.
     *
     * @return $this
     */
    public function orWherePivotNotNull(Expression|string $column): static
    {
        return $this->orWherePivotNull($column, true);
    }

    /**
     * Add an "order by" clause for a pivot table column.
     *
     * @param 'asc'|'desc'|SortDirection $direction
     * @return $this
     */
    public function orderByPivot(Expression|string $column, SortDirection|string $direction = SortDirection::Ascending): static
    {
        return $this->orderBy($this->qualifyPivotColumn($column), $direction);
    }

    /**
     * Add an "order by desc" clause for a pivot table column.
     *
     * @return $this
     */
    public function orderByPivotDesc(Expression|string $column): static
    {
        return $this->orderBy($this->qualifyPivotColumn($column), SortDirection::Descending);
    }

    /**
     * Find a related model by its primary key or return a new instance of the related model.
     *
     * @param array<int, Expression|string> $columns
     * @return (
     *     $id is Model ? TRelatedModel : (
     *         $id is (Arrayable<array<array-key, mixed>>|array<mixed>)
     *         ? EloquentCollection<int, TRelatedModel&object{TAccessor: TPivotModel}>
     *         : TRelatedModel
     *     )
     * )
     */
    public function findOrNew(mixed $id, array $columns = ['*']): EloquentCollection|Model
    {
        if (is_null($instance = $this->find($id, $columns))) {
            $instance = $this->relatedOnQueryConnection()->newInstance();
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
        $related = $this->relatedOnQueryConnection();
        if (is_null($instance = $related->where($attributes)->first())) {
            $instance = $related->newInstance(array_replace($attributes, value($values)));
        }

        return $instance;
    }

    /**
     * Get the first record matching the attributes. If the record is not found, create it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     */
    public function firstOrCreate(array $attributes = [], Closure|array $values = [], array $joining = [], bool $touch = true): Model
    {
        $this->getQuery()->ensureCanCreateOrFirst();

        if (is_null($instance = (clone $this)->useWritePdo()->where($attributes)->first())) {
            if (is_null($instance = $this->relatedOnQueryConnection()->newQuery()->withoutGlobalScopes($this->query->removedScopes())->useWritePdo()->where($attributes)->first())) {
                $instance = $this->createOrFirst($attributes, $values, $joining, $touch);
            } else {
                try {
                    $this->getQuery()->withSavepointIfNeeded(fn () => $this->attach($instance, $joining, $touch));
                } catch (UniqueConstraintViolationException $exception) {
                    if (! $this->hasAttachedPivot($instance)) {
                        throw $exception;
                    }
                }
            }
        }

        return $instance;
    }

    /**
     * Attempt to create the record. If a unique constraint violation occurs, attempt to find the matching record.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     *
     * @throws UniqueConstraintViolationException
     */
    public function createOrFirst(array $attributes = [], Closure|array $values = [], array $joining = [], bool $touch = true): Model
    {
        $this->getQuery()->ensureCanCreateOrFirst();

        try {
            return $this->getQuery()->withSavepointIfNeeded(fn () => $this->create(array_replace($attributes, value($values)), $joining, $touch));
        } catch (UniqueConstraintViolationException $exception) {
            // ...
        }

        $instance = $this->relatedOnQueryConnection()->newQuery()->withoutGlobalScopes($this->query->removedScopes())
            ->where($attributes)->useWritePdo()->first() ?? throw $exception;

        // The recovered model may already be linked even without a unique constraint on the pivot table.
        if ($this->hasAttachedPivot($instance)) {
            return $instance;
        }

        try {
            $this->getQuery()->withSavepointIfNeeded(fn () => $this->attach($instance, $joining, $touch));
        } catch (UniqueConstraintViolationException $attachException) {
            if (! $this->hasAttachedPivot($instance)) {
                throw $attachException;
            }
        }

        return $instance;
    }

    /**
     * Determine if the related model is attached through the current pivot constraints.
     */
    protected function hasAttachedPivot(Model $instance): bool
    {
        return $this->newPivotStatementForId($instance)
            ->useWritePdo()
            ->exists();
    }

    /**
     * Get the first record matching the attributes, including trashed records, and restore it. If the record is not found, create it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     */
    public function restoreOrCreate(array $attributes = [], Closure|array $values = [], array $joining = [], bool $touch = true): Model
    {
        $this->withTrashed();

        return tap($this->firstOrCreate($attributes, $values, $joining, $touch), function ($instance) {
            if ($instance->exists) {
                $instance->restore();
            }
        });
    }

    /**
     * Attempt to create the record. If a unique constraint violation occurs, find the matching record, including trashed records, and restore it.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     *
     * @throws UniqueConstraintViolationException
     */
    public function createOrRestore(array $attributes = [], Closure|array $values = [], array $joining = [], bool $touch = true): Model
    {
        $this->withTrashed();

        return tap($this->createOrFirst($attributes, $values, $joining, $touch), function ($instance) {
            if ($instance->exists) {
                $instance->restore();
            }
        });
    }

    /**
     * Create or update a related record matching the attributes, and fill it with values.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|(Closure(): array<array-key, mixed>) $values
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     */
    public function updateOrCreate(array $attributes, Closure|array $values = [], array $joining = [], bool $touch = true): Model
    {
        return tap($this->firstOrCreate($attributes, $values, $joining, $touch), function ($instance) use ($values) {
            if ($instance->exists && ! $instance->wasRecentlyCreated) {
                $instance->fill(value($values));

                $instance->save(['touch' => false]);
            }
        });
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
            if ($instance->exists && ! $instance->wasRecentlyCreated) {
                $instance->increment($column, $step, $extra);
            }
        });
    }

    /**
     * Find a related model by its primary key.
     *
     * @param array<int, Expression|string> $columns
     * @return (
     *     $id is Model ? (TRelatedModel&object{TAccessor: TPivotModel})|null : (
     *         $id is (Arrayable<array<array-key, mixed>>|array<mixed>)
     *         ? EloquentCollection<int, TRelatedModel&object{TAccessor: TPivotModel}>
     *         : (TRelatedModel&object{TAccessor: TPivotModel})|null
     *     )
     * )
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
     * @return object{TAccessor: TPivotModel}&TRelatedModel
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
     * @return EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>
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
     * @return (
     *     $id is Model ? TRelatedModel&object{TAccessor: TPivotModel} : (
     *         $id is (Arrayable<array<array-key, mixed>>|array<mixed>)
     *         ? EloquentCollection<int, TRelatedModel&object{TAccessor: TPivotModel}>
     *         : TRelatedModel&object{TAccessor: TPivotModel}
     *     )
     * )
     *
     * @throws ModelNotFoundException<TRelatedModel>
     */
    public function findOrFail(mixed $id, array $columns = ['*']): EloquentCollection|Model
    {
        $ids = $this->parseFindIds($id);
        $result = $this->find($ids, $columns);

        if ($result instanceof EloquentCollection) {
            $ids = array_map(enum_value(...), $ids);

            if ($result->missingKeys($ids, forDatabase: true) === []) {
                return $result;
            }
        } elseif (! is_null($result)) {
            return $result;
        }

        throw (new ModelNotFoundException)->setModel($this->related::class, $id instanceof Model ? $id->getKey() : $ids);
    }

    /**
     * Find a related model by its primary key or call a callback.
     *
     * @template TValue
     *
     * @param array<int, Expression|string>|(Closure(): TValue)|string $columns
     * @param null|(Closure(): TValue) $callback
     * @return (
     *     $id is Model ? (TRelatedModel&object{TAccessor: TPivotModel})|TValue : (
     *         $id is (Arrayable<array<array-key, mixed>>|array<mixed>)
     *         ? EloquentCollection<int, TRelatedModel&object{TAccessor: TPivotModel}>|TValue
     *         : (TRelatedModel&object{TAccessor: TPivotModel})|TValue
     *     )
     * )
     */
    public function findOr(mixed $id, Closure|array|string $columns = ['*'], ?Closure $callback = null): mixed
    {
        if ($columns instanceof Closure) {
            $callback = $columns;

            $columns = ['*'];
        }

        $id = $this->parseFindIds($id);

        $result = $this->find($id, is_array($columns) ? $columns : [$columns]);

        if ($result instanceof EloquentCollection) {
            if ($result->missingKeys($id, forDatabase: true) === []) {
                return $result;
            }
        } elseif (! is_null($result)) {
            return $result;
        }

        // @phpstan-ignore callable.nonCallable (a call without a callback fails here)
        return $callback();
    }

    /**
     * Add a basic where clause to the query, and return the first result.
     *
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<Builder<TRelatedModel>|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|string $column
     * @return null|(object{TAccessor: TPivotModel}&TRelatedModel)
     */
    public function firstWhere(Closure|string|array $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): ?Model
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->where($column, $operator, $value, $boolean)->first();
    }

    /**
     * Execute the query and get the first result.
     *
     * @param array<int, Expression|string> $columns
     * @return null|(object{TAccessor: TPivotModel}&TRelatedModel)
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
     * @return object{TAccessor: TPivotModel}&TRelatedModel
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
     * @return (object{TAccessor: TPivotModel}&TRelatedModel)|TValue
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
     * Get the results of the relationship.
     *
     * @return EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function getResults(): BaseCollection
    {
        return ! is_null($this->parent->{$this->parentKey})
            ? $this->get()
            : $this->related->newCollection();
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array<int, Expression|string> $columns
     * @return EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function get(array $columns = ['*']): BaseCollection
    {
        // First we'll add the proper select columns onto the query so it is run with
        // the proper columns. Then, we will get the results and hydrate our pivot
        // models with the result of those columns as a separate model relation.
        $builder = $this->query->applyScopes();

        $columns = $builder->getQuery()->columns ? [] : $columns;

        $models = $builder->addSelect(
            $this->shouldSelect($columns)
        )->getModels();

        $this->hydratePivotRelation($models);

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
     * Get the select columns for the relation query.
     *
     * @param array<int, Expression|string> $columns
     * @return array<array-key, Expression|string>
     */
    protected function shouldSelect(array $columns = ['*']): array
    {
        if ($columns === ['*']) {
            $columns = [$this->related->qualifyColumn('*')];
        }

        return array_merge($columns, $this->aliasedPivotColumns());
    }

    /**
     * Get the pivot columns for the relation.
     *
     * "pivot_" is prefixed at each column for easy removal later.
     *
     * @return array<array-key, string>
     */
    protected function aliasedPivotColumns(): array
    {
        return $this->aliasPivotColumns([
            $this->foreignPivotKey,
            $this->relatedPivotKey,
            ...$this->pivotColumns,
        ]);
    }

    /**
     * Qualify the pivot columns and alias them for hydration.
     *
     * @param array<array-key, string> $columns
     * @return array<array-key, string>
     */
    protected function aliasPivotColumns(array $columns): array
    {
        $aliases = [];

        foreach ($columns as $key => $column) {
            $aliases[$key] = $this->qualifyPivotColumn($column) . ' as pivot_' . $column;
        }

        return array_unique($aliases);
    }

    /**
     * Get a paginator for the "select" statement.
     *
     * @param null|(Closure(int): ?int)|int $perPage
     * @param array<int, Expression|string> $columns
     * @param null|(Closure(): ?int)|int $total
     * @return LengthAwarePaginator<int, object{TAccessor: TPivotModel}&TRelatedModel, EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>>
     */
    public function paginate(Closure|int|null $perPage = null, array $columns = ['*'], string $pageName = 'page', ?int $page = null, Closure|int|null $total = null): mixed
    {
        $this->query->addSelect($this->shouldSelect($columns));

        return tap($this->query->paginate($perPage, $columns, $pageName, $page, $total), function ($paginator) {
            $this->hydratePivotRelation($paginator->items());
        });
    }

    /**
     * Paginate the given query into a simple paginator.
     *
     * @param array<int, Expression|string> $columns
     * @return Paginator<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function simplePaginate(?int $perPage = null, array $columns = ['*'], string $pageName = 'page', ?int $page = null): mixed
    {
        $this->query->addSelect($this->shouldSelect($columns));

        return tap($this->query->simplePaginate($perPage, $columns, $pageName, $page), function ($paginator) {
            $this->hydratePivotRelation($paginator->items());
        });
    }

    /**
     * Paginate the given query into a cursor paginator.
     *
     * @param array<int, Expression|string> $columns
     * @return CursorPaginator<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function cursorPaginate(
        ?int $perPage = null,
        array $columns = ['*'],
        string $cursorName = 'cursor',
        Cursor|string|null $cursor = null,
    ): mixed {
        $casts = [];

        // Cursor parameters from the pivot must be encoded with the pivot's casts, not the related model's.
        foreach ($this->newPivot()->getCasts() as $key => $cast) {
            $casts[$this->qualifyPivotColumn((string) $key)] = $cast;
        }

        $perPage = $perPage ?: $this->related->getPerPage();

        // The paginator fixes its cursors when it is built, so the pivots they are read from must exist
        // by then. The callback goes on a copy, after the caller's own, so the relation does not keep it
        // and hydrates the rows the page keeps, not the extra one fetched to detect another page.
        return $this->query->clone()
            ->addSelect($this->shouldSelect($columns))
            ->withCasts($casts)
            ->afterQuery(function (BaseCollection $models) use ($perPage): void {
                $this->hydratePivotRelation(array_slice($models->all(), 0, $perPage));
            })
            ->cursorPaginate($perPage, $columns, $cursorName, $cursor);
    }

    /**
     * Chunk the results of the query.
     *
     * @param callable(EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>, int): mixed $callback
     */
    public function chunk(int $count, callable $callback): bool
    {
        return $this->prepareQueryBuilder()->chunk($count, function ($results, $page) use ($callback) {
            $this->hydratePivotRelation($results->all());

            return $callback($results, $page);
        });
    }

    /**
     * Chunk the results of a query by comparing numeric IDs.
     *
     * @param callable(EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>, int): mixed $callback
     */
    public function chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return $this->orderedChunkById($count, $callback, $column, $alias);
    }

    /**
     * Chunk the results of a query by comparing IDs in descending order.
     *
     * @param callable(EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>, int): mixed $callback
     */
    public function chunkByIdDesc(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return $this->orderedChunkById($count, $callback, $column, $alias, descending: SortDirection::Descending);
    }

    /**
     * Execute a callback over each item while chunking by ID.
     *
     * @param callable(object{TAccessor: TPivotModel}&TRelatedModel, int): mixed $callback
     */
    public function eachById(callable $callback, int $count = 1000, ?string $column = null, ?string $alias = null): bool
    {
        return $this->chunkById($count, function ($results, $page) use ($callback, $count) {
            foreach ($results as $key => $value) {
                if ($callback($value, (($page - 1) * $count) + $key) === false) {
                    return false;
                }
            }
        }, $column, $alias);
    }

    /**
     * Chunk the results of a query by comparing IDs in a given order.
     *
     * @param callable(EloquentCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>, int): mixed $callback
     */
    public function orderedChunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null, SortDirection|bool $descending = false): bool
    {
        $column ??= $this->getRelated()->qualifyColumn(
            $this->getRelatedKeyName()
        );

        $alias ??= $this->getRelatedKeyName();

        return $this->prepareQueryBuilder()->orderedChunkById($count, function ($results, $page) use ($callback) {
            $this->hydratePivotRelation($results->all());

            return $callback($results, $page);
        }, $column, $alias, $descending);
    }

    /**
     * Execute a callback over each item while chunking.
     *
     * @param callable(object{TAccessor: TPivotModel}&TRelatedModel, int): mixed $callback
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
     * @param callable(object{TAccessor: TPivotModel}&TRelatedModel): TReturn $callback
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
     * @return LazyCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function lazy(int $chunkSize = 1000): mixed
    {
        return $this->prepareQueryBuilder()->lazy($chunkSize)->map(function ($model) {
            $this->hydratePivotRelation([$model]);

            return $model;
        });
    }

    /**
     * Query lazily, by chunking the results of a query by comparing IDs.
     *
     * @return LazyCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): mixed
    {
        $column ??= $this->getRelated()->qualifyColumn(
            $this->getRelatedKeyName()
        );

        $alias ??= $this->getRelatedKeyName();

        return $this->prepareQueryBuilder()->lazyById($chunkSize, $column, $alias)->map(function ($model) {
            $this->hydratePivotRelation([$model]);

            return $model;
        });
    }

    /**
     * Query lazily, by chunking the results of a query by comparing IDs in descending order.
     *
     * @return LazyCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): mixed
    {
        $column ??= $this->getRelated()->qualifyColumn(
            $this->getRelatedKeyName()
        );

        $alias ??= $this->getRelatedKeyName();

        return $this->prepareQueryBuilder()->lazyByIdDesc($chunkSize, $column, $alias)->map(function ($model) {
            $this->hydratePivotRelation([$model]);

            return $model;
        });
    }

    /**
     * Get a lazy collection for the given query.
     *
     * @return LazyCollection<int, object{TAccessor: TPivotModel}&TRelatedModel>
     */
    public function cursor(): mixed
    {
        return $this->prepareQueryBuilder()->cursor()->map(function ($model) {
            $this->hydratePivotRelation([$model]);

            return $model;
        });
    }

    /**
     * Prepare the query builder for query execution.
     *
     * @return Builder<TRelatedModel>
     */
    protected function prepareQueryBuilder(): Builder
    {
        return $this->query->addSelect($this->shouldSelect());
    }

    /**
     * Hydrate the pivot table relationship on the models.
     *
     * @param array<int, TRelatedModel> $models
     */
    protected function hydratePivotRelation(array $models): void
    {
        // To hydrate the pivot relationship, we will just gather the pivot attributes
        // and create a new Pivot model, which is basically a dynamic model that we
        // will set the attributes, table, and connections on it so it will work.
        $prototype = $prototypeAttributes = $prototypeKeys = null;
        $canCopyPivot = count($models) > 1 && $this->createsDefaultPivots() && $this->buildsPivotsWithDefaultFactories();

        foreach ($models as $model) {
            $attributes = $this->migratePivotAttributes($model);

            // Reuse pivot setup only for rows with the same columns as the prototype.
            if ($prototype !== null && array_keys($attributes) === $prototypeKeys) {
                if ($prototypeAttributes !== null) {
                    $attributes = array_replace($prototypeAttributes, $attributes);
                }

                $pivot = (clone $prototype)->setRawAttributes($attributes, true);
            } else {
                $pivot = $this->newExistingPivot($attributes);
            }

            if ($canCopyPivot && $prototype === null) {
                $prototype = clone $pivot;

                // Only merge when the factory supplied extra values or changed the column order.
                $defaults = $pivot->getAttributes();
                $prototypeAttributes = $defaults === $attributes ? null : $defaults;
                $prototypeKeys = array_keys($attributes);
            }

            $this->applyChaperonesToPivot($pivot, $this->parent, $model);

            $model->setRelation($this->accessor, $pivot);
        }
    }

    /**
     * Get the pivot attributes from a model.
     *
     * @param TRelatedModel $model
     * @return array<array-key, mixed>
     */
    protected function migratePivotAttributes(Model $model): array
    {
        $row = $model->getAttributes();
        $columns = array_keys($row);

        // A retrieved listener can change the selected columns or their order between rows.
        if ($columns !== $this->pivotSourceColumns) {
            $aliases = [];

            foreach ($columns as $column) {
                if (is_string($column) && str_starts_with($column, 'pivot_')) {
                    $aliases[$column] = substr($column, 6);
                }
            }

            $this->pivotSourceColumns = $columns;
            $this->pivotAliases = $aliases;
        }

        $values = [];

        foreach ($this->pivotAliases as $key => $name) {
            $values[$name] = $row[$key];
            unset($model->{$key});
        }

        return $values;
    }

    /**
     * If we're touching the parent model, touch.
     */
    public function touchIfTouching(): void
    {
        if ($this->touchingParent()) {
            $this->getParent()->touch();
        }

        if ($this->relationName !== null && $this->getParent()->touches($this->relationName)) {
            $this->touch();
        }
    }

    /**
     * Determine if we should touch the parent on sync.
     */
    protected function touchingParent(): bool
    {
        return $this->getRelated()->touches($this->guessInverseRelation());
    }

    /**
     * Attempt to guess the name of the inverse of the relation.
     */
    protected function guessInverseRelation(): string
    {
        return StrCache::camel(StrCache::pluralStudly(class_basename($this->getParent())));
    }

    /**
     * Touch all of the related models for the relationship.
     *
     * E.g.: Touch all roles associated with this user.
     */
    public function touch(): void
    {
        $columns = $this->getTouchAttributes($this->related);

        if ($columns === []) {
            return;
        }

        // Pivot queries return raw keys; retain their binary binding intent without decoding them.
        $key = $this->relatedKey;
        $ids = $this->newPivotQuery()->requireWriter()->pluck($this->relatedPivotKey)
            ->map(fn ($id) => $this->related->prepareBinaryAttributesForDatabase([$key => $id])[$key]);

        // Pivot selection does not apply related-model scopes, but explicit removals still apply.
        $this->updateRelatedKeys(
            $this->relatedOnQueryConnection()->newQueryWithoutRelationships()->withoutGlobalScopes($this->query->removedScopes()),
            $this->getQualifiedRelatedKeyName(),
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
        return $this->newPivotQuery()->pluck($this->relatedPivotKey);
    }

    /**
     * Save a new model and attach it to the parent model.
     *
     * @param TRelatedModel $model
     * @param array<array-key, mixed> $pivotAttributes
     * @return false|TRelatedModel
     */
    public function save(Model $model, array $pivotAttributes = [], bool $touch = true): Model|false
    {
        $this->prepareRelatedSave($model);

        if (! $model->save(['touch' => false])) {
            return false;
        }

        $this->attach($model, $pivotAttributes, $touch);

        return $model;
    }

    /**
     * Save a new model without raising any events and attach it to the parent model.
     *
     * @param TRelatedModel $model
     * @param array<array-key, mixed> $pivotAttributes
     * @return false|TRelatedModel
     */
    public function saveQuietly(Model $model, array $pivotAttributes = [], bool $touch = true): Model|false
    {
        return Model::withoutEvents(function () use ($model, $pivotAttributes, $touch) {
            return $this->save($model, $pivotAttributes, $touch);
        });
    }

    /**
     * Save an array of new models and attach them to the parent model.
     *
     * @template TContainer of iterable<array-key, TRelatedModel>
     *
     * @param TContainer $models
     * @param array<array-key, array<array-key, mixed>> $pivotAttributes
     * @return TContainer
     */
    public function saveMany(iterable $models, array $pivotAttributes = []): iterable
    {
        $attached = false;

        foreach ($models as $key => $model) {
            if ($this->save($model, $pivotAttributes[$key] ?? [], false) !== false) {
                $attached = true;
            }
        }

        if ($attached) {
            $this->touchIfTouching();
        }

        // @phpstan-ignore return.type (@TODO: Remove once PHPStan preserves iterable templates after foreach.)
        return $models;
    }

    /**
     * Save an array of new models without raising any events and attach them to the parent model.
     *
     * @template TContainer of iterable<array-key, TRelatedModel>
     *
     * @param TContainer $models
     * @param array<array-key, array<array-key, mixed>> $pivotAttributes
     * @return TContainer
     */
    public function saveManyQuietly(iterable $models, array $pivotAttributes = []): iterable
    {
        return Model::withoutEvents(function () use ($models, $pivotAttributes) {
            return $this->saveMany($models, $pivotAttributes);
        });
    }

    /**
     * Create a new instance of the related model.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     */
    public function create(array $attributes = [], array $joining = [], bool $touch = true): Model
    {
        $instance = $this->query->newModelInstance($attributes);
        $this->save($instance, $joining, $touch);

        return $instance;
    }

    /**
     * Create an array of new instances of the related models.
     *
     * @param iterable<array-key, array<array-key, mixed>> $records
     * @param array<array-key, array<array-key, mixed>> $joinings
     * @return array<int, TRelatedModel>
     */
    public function createMany(iterable $records, array $joinings = []): array
    {
        $instances = [];
        $attached = false;

        foreach ($records as $key => $record) {
            $instance = $this->create($record, $joinings[$key] ?? [], false);
            $instances[] = $instance;
            $attached = $attached || $instance->exists;
        }

        if ($attached) {
            $this->touchIfTouching();
        }

        return $instances;
    }

    /**
     * Create a new instance of the related model without raising any events and attach it to the parent model.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     */
    public function createQuietly(array $attributes = [], array $joining = [], bool $touch = true): Model
    {
        return Model::withoutEvents(fn (): Model => $this->create($attributes, $joining, $touch));
    }

    /**
     * Create an array of new instances of the related models without raising any events and attach them to the parent model.
     *
     * @param iterable<array-key, array<array-key, mixed>> $records
     * @param array<array-key, array<array-key, mixed>> $joinings
     * @return array<int, TRelatedModel>
     */
    public function createManyQuietly(iterable $records, array $joinings = []): array
    {
        return Model::withoutEvents(fn (): array => $this->createMany($records, $joinings));
    }

    /**
     * Create a new instance of the related model and attach it to the parent model. Allow mass-assignment.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     */
    public function forceCreate(array $attributes = [], array $joining = [], bool $touch = true): Model
    {
        $attributes = array_replace($this->getQuery()->pendingAttributes, $attributes);

        $instance = $this->relatedOnQueryConnection()->newInstance()->forceFill($attributes);
        $this->save($instance, $joining, $touch);

        return $instance;
    }

    /**
     * Create a new instance of the related model with mass assignment without raising any events and attach it to the parent model.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $joining
     * @return TRelatedModel
     */
    public function forceCreateQuietly(array $attributes = [], array $joining = [], bool $touch = true): Model
    {
        return Model::withoutEvents(fn (): Model => $this->forceCreate($attributes, $joining, $touch));
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        if ($parentQuery->getSourceName() === $query->getSourceName()) {
            return $this->getRelationExistenceQueryForSelfJoin($query, $parentQuery, $columns);
        }

        $this->performJoin($query);

        return parent::getRelationExistenceQuery($query, $parentQuery, $columns);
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
    public function getRelationExistenceQueryForSelfJoin(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        $query->select($columns);

        $query->from($this->related->getTable() . ' as ' . $hash = $this->getRelationCountHash());

        $this->related->setTable($hash);

        $this->performJoin($query);

        return parent::getRelationExistenceQuery($query, $parentQuery, $columns);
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
        if ($this->parent->exists) {
            $this->query->limit($value);
        } else {
            $this->query->groupLimit($value, $this->getExistenceCompareKey());
        }

        return $this;
    }

    /**
     * Get the key for comparing against the parent key in "has" query.
     */
    public function getExistenceCompareKey(): string
    {
        return $this->getQualifiedForeignPivotKeyName();
    }

    /**
     * Specify that the pivot table has creation and update timestamps.
     *
     * @return $this
     */
    public function withTimestamps(string|false|null $createdAt = null, string|false|null $updatedAt = null): static
    {
        $this->pivotCreatedAt = $createdAt !== false ? $createdAt : null;
        $this->pivotUpdatedAt = $updatedAt !== false ? $updatedAt : null;

        $created = $createdAt !== false ? $this->createdAt() : null;
        $updated = $updatedAt !== false ? $this->updatedAt() : null;

        // A disabled timestamp may still be selected as an ordinary column via withPivot().
        $this->pivotTimestamps = [$created === '' ? null : $created, $updated === '' ? null : $updated];
        $pivots = array_filter($this->pivotTimestamps, 'is_string');

        $this->withTimestamps = ! empty($pivots);

        return $this->withTimestamps ? $this->withPivot($pivots) : $this;
    }

    /**
     * Get the name of the "created at" column.
     */
    public function createdAt(): string
    {
        return $this->pivotCreatedAt ?? $this->parent->getCreatedAtColumn() ?? Model::CREATED_AT;
    }

    /**
     * Get the name of the "updated at" column.
     */
    public function updatedAt(): string
    {
        return $this->pivotUpdatedAt ?? $this->parent->getUpdatedAtColumn() ?? Model::UPDATED_AT;
    }

    /**
     * Get the creation timestamp column to write on attachment.
     */
    protected function getPivotCreatedAtColumn(): ?string
    {
        if ($this->pivotTimestamps !== null) {
            return $this->pivotTimestamps[0];
        }

        return $this->hasPivotColumn($column = $this->createdAt()) ? $column : null;
    }

    /**
     * Get the update timestamp column to write on pivot changes.
     *
     * @internal
     */
    public function getPivotUpdatedAtColumn(): ?string
    {
        if ($this->pivotTimestamps !== null) {
            return $this->pivotTimestamps[1];
        }

        return $this->hasPivotColumn($column = $this->updatedAt()) ? $column : null;
    }

    /**
     * Get the foreign key for the relation.
     */
    public function getForeignPivotKeyName(): string
    {
        return $this->foreignPivotKey;
    }

    /**
     * Get the fully-qualified foreign key for the relation.
     */
    public function getQualifiedForeignPivotKeyName(): string
    {
        return $this->qualifyPivotColumn($this->foreignPivotKey);
    }

    /**
     * Get the "related key" for the relation.
     */
    public function getRelatedPivotKeyName(): string
    {
        return $this->relatedPivotKey;
    }

    /**
     * Get the fully-qualified "related key" for the relation.
     */
    public function getQualifiedRelatedPivotKeyName(): string
    {
        return $this->qualifyPivotColumn($this->relatedPivotKey);
    }

    /**
     * Get the parent key for the relationship.
     */
    public function getParentKeyName(): string
    {
        return $this->parentKey;
    }

    /**
     * Get the fully-qualified parent key name for the relation.
     */
    public function getQualifiedParentKeyName(): string
    {
        return $this->parent->qualifyColumn($this->parentKey);
    }

    /**
     * Get the related key for the relationship.
     */
    public function getRelatedKeyName(): string
    {
        return $this->relatedKey;
    }

    /**
     * Get the fully-qualified related key name for the relation.
     */
    public function getQualifiedRelatedKeyName(): string
    {
        return $this->related->qualifyColumn($this->relatedKey);
    }

    /**
     * Get the intermediate table for the relationship.
     */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * Get the relationship name for the relationship.
     */
    public function getRelationName(): ?string
    {
        return $this->relationName;
    }

    /**
     * Get the name of the pivot accessor for this relationship.
     *
     * @return TAccessor
     */
    public function getPivotAccessor(): string
    {
        return $this->accessor;
    }

    /**
     * Get the pivot columns for this relationship.
     *
     * @return array<string>
     */
    public function getPivotColumns(): array
    {
        return $this->pivotColumns;
    }

    /**
     * Qualify the column names in the given query's where clauses by the pivot table.
     */
    protected function qualifyPivotWheres(QueryBuilder $query): void
    {
        foreach ($query->wheres as &$where) {
            if ($where['type'] === 'Nested') {
                $this->qualifyPivotWheres($where['query']);

                continue;
            }

            foreach (['column', 'first', 'second'] as $key) {
                if (isset($where[$key]) && is_string($where[$key])) {
                    $where[$key] = $this->qualifyPivotColumn($where[$key]);
                }
            }

            // Only betweenColumns stores column names in "values"; other forms store comparison values.
            $key = $where['type'] === 'betweenColumns' ? 'values' : 'columns';

            foreach ($where[$key] ?? [] as $index => $column) {
                if (is_string($column)) {
                    $where[$key][$index] = $this->qualifyPivotColumn($column);
                }
            }
        }
    }

    /**
     * Qualify the given column name by the pivot table.
     *
     * @return ($column is string ? string : Expression)
     */
    public function qualifyPivotColumn(Expression|string $column): Expression|string
    {
        if ($this->query->getQuery()->getGrammar()->isExpression($column)) {
            return $column;
        }

        return str_contains($column, '.')
            ? $column
            : $this->table . '.' . $column;
    }
}
