<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use Closure;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Database\Eloquent\Builder as BuilderContract;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\ArrayReader;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Enumerable;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Macroable;
use Stringable;

use function array_chunk;
use function array_combine;
use function array_first;
use function array_is_list;
use function array_map;
use function array_search;
use function asort;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function spl_object_id;
use function strrpos;
use function substr;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TResult
 *
 * @mixin Builder<TRelatedModel>
 */
abstract class Relation implements BuilderContract
{
    use ForwardsCalls, Macroable {
        Macroable::__call as macroCall;
    }

    /**
     * The Eloquent query builder instance.
     *
     * @var Builder<TRelatedModel>
     */
    protected Builder $query;

    /**
     * The parent model instance.
     *
     * @var TDeclaringModel
     */
    protected Model $parent;

    /**
     * The related model instance.
     *
     * @var TRelatedModel
     */
    protected Model $related;

    /**
     * Indicates whether the eagerly loaded relation should implicitly return an empty collection.
     */
    protected bool $eagerKeysWereEmpty = false;

    /**
     * The parent models whose keys were read for the eager constraints, held until they are matched.
     *
     * @var null|array<array-key, Model>
     */
    protected ?array $eagerModels = null;

    /**
     * The name of the key that was read from the eager models.
     */
    protected ?string $eagerKeyName = null;

    /**
     * The key read from each eager model, under the model's own array key.
     *
     * @var array<array-key, mixed>
     */
    protected array $eagerKeys = [];

    /**
     * The context key for storing whether constraints are enabled.
     */
    protected const string CONSTRAINTS_CONTEXT_KEY = '__database.relation.constraints';

    /**
     * The context key for enabling constraints on nested relation attributes.
     */
    protected const string NESTED_CONSTRAINTS_CONTEXT_KEY = '__database.relation.nested_constraints';

    /**
     * An array to map morph names to their class names in the database.
     *
     * @var array<int|string, class-string<Model>>
     */
    public static array $morphMap = [];

    /**
     * Prevents morph relationships without a morph map.
     */
    protected static bool $requireMorphMap = false;

    /**
     * The count of self joins.
     */
    protected static int $selfJoinCount = 0;

    /**
     * Create a new relation instance.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     */
    public function __construct(Builder $query, Model $parent)
    {
        $this->query = $query;
        $this->parent = $parent;
        $this->related = $query->getModel();

        $this->addConstraints();
    }

    /**
     * Run a callback with constraints disabled on the relation.
     *
     * @template TReturn of mixed
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public static function noConstraints(Closure $callback): mixed
    {
        return static::withoutConstraints($callback, false);
    }

    /**
     * Run a callback without constraints while preserving them for nested relation attributes.
     *
     * @template TReturn of mixed
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public static function noConstraintsForRelation(Closure $callback): mixed
    {
        return static::withoutConstraints($callback, true);
    }

    /**
     * Run a callback with the configured relation constraints.
     *
     * @template TReturn of mixed
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    protected static function withoutConstraints(Closure $callback, bool $constraintsForNestedRelations): mixed
    {
        $previous = CoroutineContext::get(static::CONSTRAINTS_CONTEXT_KEY, true);
        $previousConstraintsForNestedRelations = CoroutineContext::get(static::NESTED_CONSTRAINTS_CONTEXT_KEY, false);

        CoroutineContext::set(static::CONSTRAINTS_CONTEXT_KEY, false);
        CoroutineContext::set(static::NESTED_CONSTRAINTS_CONTEXT_KEY, $constraintsForNestedRelations);

        // When resetting the relation where clause, we want to shift the first element
        // off of the bindings, leaving only the constraints that the developers put
        // as "extra" on the relationships, and not original relation constraints.
        try {
            return $callback();
        } finally {
            CoroutineContext::set(static::CONSTRAINTS_CONTEXT_KEY, $previous);
            CoroutineContext::set(static::NESTED_CONSTRAINTS_CONTEXT_KEY, $previousConstraintsForNestedRelations);
        }
    }

    /**
     * Run a callback with constraints enabled on the relation.
     *
     * @template TReturn of mixed
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public static function withConstraints(Closure $callback): mixed
    {
        $previous = CoroutineContext::get(static::CONSTRAINTS_CONTEXT_KEY, true);

        CoroutineContext::set(static::CONSTRAINTS_CONTEXT_KEY, true);

        try {
            return $callback();
        } finally {
            CoroutineContext::set(static::CONSTRAINTS_CONTEXT_KEY, $previous);
        }
    }

    /**
     * Run a callback with constraints when resolving a nested relation attribute.
     *
     * @template TReturn of mixed
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public static function withConstraintsForNestedRelation(Closure $callback): mixed
    {
        return CoroutineContext::get(static::NESTED_CONSTRAINTS_CONTEXT_KEY, false)
            ? static::withConstraints($callback)
            : $callback();
    }

    /**
     * Determine if constraints should be added to the relation query.
     */
    public static function shouldAddConstraints(): bool
    {
        return CoroutineContext::get(static::CONSTRAINTS_CONTEXT_KEY, true);
    }

    /**
     * Set the base constraints on the relation query.
     */
    abstract public function addConstraints(): void;

    /**
     * Constrain a relation by key without matching unrelated rows with a null foreign key.
     *
     * @param Builder<*>|QueryBuilder<*, *, *> $query
     */
    protected function addKeyConstraint(Builder|QueryBuilder $query, string $column, mixed $key): void
    {
        if ($key === null) {
            $query->whereRaw('0 = 1');
        } else {
            $query->where($column, '=', $key);
        }
    }

    /**
     * Prepare a key that links two models for a query.
     */
    protected function prepareOwnerKey(Model $owner, string $name, mixed $key): mixed
    {
        if ($key instanceof DateTimeInterface) {
            return $owner->ensureDateKeyIsExact($key);
        }

        return $key === null || is_string($key) || ! $owner->shouldBindKeyAsString($name)
            ? $key
            : Model::normalizeKeyValue($key, 'string');
    }

    /**
     * Set the constraints for an eager load of the relation.
     *
     * @param array<array-key, TDeclaringModel> $models
     */
    abstract public function addEagerConstraints(array $models): void;

    /**
     * Initialize the relation on a set of models.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TDeclaringModel> $models
     * @return array<TKey, TDeclaringModel>
     */
    abstract public function initRelation(array $models, string $relation): array;

    /**
     * Match the eagerly loaded results to their parents.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TDeclaringModel> $models
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<TKey, TDeclaringModel>
     */
    abstract public function match(array $models, EloquentCollection $results, string $relation): array;

    /**
     * Get the results of the relationship.
     *
     * @return TResult
     */
    abstract public function getResults();

    /**
     * Get the relationship for eager loading.
     *
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function getEager(): EloquentCollection
    {
        return $this->eagerKeysWereEmpty
            ? $this->related->newCollection()
            : $this->get();
    }

    /**
     * Execute the query and get the first result if it's the sole matching record.
     *
     * @param array<int, ExpressionContract|string>|string $columns
     * @return TRelatedModel
     *
     * @throws ModelNotFoundException<TRelatedModel>
     * @throws MultipleRecordsFoundException
     */
    public function sole(array|string $columns = ['*']): Model
    {
        $results = $this->limit(2)->get(is_array($columns) ? $columns : [$columns])->all();

        $count = count($results);

        if ($count === 0) {
            throw (new ModelNotFoundException)->setModel($this->related::class);
        }

        if ($count > 1) {
            throw new MultipleRecordsFoundException($count);
        }

        return array_first($results);
    }

    /**
     * Read arrays through this relationship, including its pivot or through keys.
     */
    public function asArray(): ArrayReader
    {
        return new ArrayReader(clone $this);
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array<int, ExpressionContract|string> $columns
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function get(array $columns = ['*']): BaseCollection
    {
        return $this->query->get($columns);
    }

    /**
     * Touch all of the related models for the relationship.
     */
    public function touch(): void
    {
        $columns = $this->getTouchAttributes($this->getRelated());

        if ($columns !== []) {
            $this->rawUpdate($columns);
        }
    }

    /**
     * Get the timestamp to write when touching the related model.
     *
     * @return array<array-key, string>
     */
    protected function getTouchAttributes(Model $model): array
    {
        if ($model::isIgnoringTouch()) {
            return [];
        }

        $column = $model->getUpdatedAtColumn();

        return $column === null || $column === '' ? [] : [$column => $model->freshTimestampString()];
    }

    /**
     * Update related keys, splitting unbounded queries at the statement binding limit.
     *
     * @param Builder<TRelatedModel> $query
     * @param BaseCollection<array-key, mixed> $keys
     * @param array<array-key, mixed> $values
     */
    protected function updateRelatedKeys(Builder $query, string $column, BaseCollection $keys, array $values): void
    {
        if ($keys->isEmpty()) {
            return;
        }

        // Prepare scopes once so counting bindings and splitting the update do not replay them.
        $query = $query->applyScopes()->withoutGlobalScopes();
        $connection = $query->getConnection();
        $base = $query->getQuery();

        // Limits and offsets select across the whole list and must not be reapplied per chunk.
        $size = $connection instanceof PdoConnection && $base->limit === null && $base->offset === null
            ? $connection->maxBindings() - count($values) - count($base->getBindings())
            : $keys->count();

        // @phpstan-ignore argument.type (each chunk needs room for a key and PHP rejects an exhausted binding limit)
        foreach (array_chunk($keys->all(), $size) as $chunk) {
            (clone $query)->whereIn($column, $chunk)->update($values);
        }
    }

    /**
     * Run a raw update against the base query.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function rawUpdate(array $attributes = []): int
    {
        return $this->query->withoutGlobalScopes()->update($attributes);
    }

    /**
     * Add the constraints for a relationship count query.
     *
     * @param Builder<TRelatedModel> $query
     * @param Builder<TDeclaringModel> $parentQuery
     * @return Builder<TRelatedModel>
     */
    public function getRelationExistenceCountQuery(Builder $query, Builder $parentQuery): Builder
    {
        return $this->getRelationExistenceQuery(
            $query,
            $parentQuery,
            new Expression('count(*)')
        )->setBindings([], 'select');
    }

    /**
     * Add the constraints for an internal relationship existence query.
     *
     * Essentially, these queries compare on column names like whereColumn.
     *
     * @param Builder<TRelatedModel> $query
     * @param Builder<TDeclaringModel> $parentQuery
     * @return Builder<TRelatedModel>
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        return $query->select($columns)->whereColumn(
            $parentQuery->qualifyColumn($this->getQualifiedParentKeyName()),
            '=',
            $this->getExistenceCompareKey() // @phpstan-ignore method.notFound (defined in subclasses)
        );
    }

    /**
     * Get a relationship join table hash.
     */
    public function getRelationCountHash(bool $incrementJoinCount = true): string
    {
        return 'hypervel_reserved_' . ($incrementJoinCount ? static::$selfJoinCount++ : static::$selfJoinCount);
    }

    /**
     * Get all of the primary keys for an array of models.
     *
     * @param array<array-key, Model> $models
     * @return array<int, mixed>
     */
    protected function getKeys(array $models, ?string $key = null): array
    {
        $keys = $integers = $strings = $objects = $others = $values = [];
        $position = 0;

        // Array lookups avoid a quadratic scan and preserve the first occurrence of each key.
        foreach ($models as $index => $model) {
            $value = $values[$index] = $key !== null ? $model->getAttribute($key) : $model->getKey();

            if (is_int($value)) {
                if (! isset($integers[$value])) {
                    $integers[$value] = true;
                    $keys[$position] = $value;
                }
            } elseif (is_string($value)) {
                if (! isset($strings[$value])) {
                    $strings[$value] = true;
                    $keys[$position] = $value;
                }
            } elseif (is_object($value)) {
                if (! isset($objects[$id = spl_object_id($value)])) {
                    $objects[$id] = true;
                    $keys[$position] = $value;
                }
            } elseif (! in_array($value, $others, true)) {
                $others[] = $value;
                $keys[$position] = $value;
            }

            ++$position;
        }

        asort($keys, SORT_REGULAR);

        $this->rememberEagerKeys($models, $key, $values);

        return $keys;
    }

    /**
     * Get the keys of an array of models as they are bound in a query.
     *
     * @param array<array-key, Model> $models
     * @return array<int, mixed>
     */
    protected function getKeysForQuery(array $models, string $key): array
    {
        $keys = $this->getKeys($models, $key);

        return $models === [] ? $keys : array_first($models)->prepareKeysForQuery($key, $keys);
    }

    /**
     * Remember the key read from each of the given models for the eager constraints.
     *
     * @param array<array-key, Model> $models
     * @param array<array-key, mixed> $keys
     */
    protected function rememberEagerKeys(array $models, ?string $name, array $keys): void
    {
        $this->eagerModels = $models;
        $this->eagerKeyName = $name;
        $this->eagerKeys = $keys;
    }

    /**
     * Take the keys remembered for the given models, so matching does not read each one again.
     *
     * Match using the keys that constrained the query, even if a key has since changed.
     *
     * @param array<array-key, Model> $models
     * @return null|array<array-key, mixed> null unless these models' keys were read under the given name
     */
    protected function takeEagerKeys(array $models, ?string $name): ?array
    {
        $keys = $name === $this->eagerKeyName && $models === $this->eagerModels ? $this->eagerKeys : null;

        $this->eagerModels = $this->eagerKeyName = null;
        $this->eagerKeys = [];

        return $keys;
    }

    /**
     * Normalize primary keys for related-model lookups.
     */
    protected function parseFindIds(mixed $ids): mixed
    {
        if ($ids instanceof Model) {
            return $ids->getKeyForDatabase();
        }

        if ($ids instanceof Arrayable) {
            // Preserve model objects instead of converting their attributes into candidate IDs.
            $ids = $ids instanceof Enumerable ? $ids->all() : $ids->toArray();
        }

        return is_array($ids)
            ? array_map(static fn (mixed $id): mixed => $id instanceof Model ? $id->getKeyForDatabase() : $id, $ids)
            : $ids;
    }

    /**
     * Get the query builder that will contain the relationship constraints.
     *
     * @return Builder<TRelatedModel>
     */
    protected function getRelationQuery(): Builder
    {
        return $this->query;
    }

    /**
     * Get the underlying query for the relation.
     *
     * @return Builder<TRelatedModel>
     */
    public function getQuery(): Builder
    {
        return $this->query;
    }

    /**
     * Get the base query builder driving the Eloquent builder.
     */
    public function getBaseQuery(): QueryBuilder
    {
        return $this->query->getQuery();
    }

    /**
     * A fresh query on an unbound model would pick up a later scoped default.
     *
     * @return TRelatedModel
     */
    protected function relatedOnQueryConnection(): Model
    {
        if (! in_array($this->related->getConnectionName(), [null, ''], true)) {
            return $this->related;
        }

        return (clone $this->related)->setConnection($this->getBaseQuery()->getConnection()->getNameWithReadWriteType());
    }

    /** @param TRelatedModel $model */
    protected function prepareRelatedSave(Model $model): void
    {
        $connection = $this->getBaseQuery()->getConnection();
        ConnectionName::requireWritable($connection->getNameWithReadWriteType());

        if (in_array($model->getConnectionName(), [null, ''], true)) {
            $model->setConnection($connection->getWritableName());
        }
    }

    /**
     * Get a base query builder instance.
     */
    public function toBase(): QueryBuilder
    {
        return $this->query->toBase();
    }

    /**
     * Get the parent model of the relation.
     *
     * @return TDeclaringModel
     */
    public function getParent(): Model
    {
        return $this->parent;
    }

    /**
     * Get the fully-qualified parent key name.
     */
    public function getQualifiedParentKeyName(): string
    {
        return $this->parent->getQualifiedKeyName();
    }

    /**
     * Get the related model of the relation.
     *
     * @return TRelatedModel
     */
    public function getRelated(): Model
    {
        return $this->related;
    }

    /**
     * Get the class name of the related model.
     *
     * @return class-string<TRelatedModel>
     */
    public function getRelatedClass(): string
    {
        return $this->related::class;
    }

    /**
     * Get the name of the "created at" column.
     */
    public function createdAt(): ?string
    {
        return $this->parent->getCreatedAtColumn();
    }

    /**
     * Get the name of the "updated at" column.
     */
    public function updatedAt(): ?string
    {
        return $this->parent->getUpdatedAtColumn();
    }

    /**
     * Get the name of the related model's "updated at" column.
     */
    public function relatedUpdatedAt(): ?string
    {
        return $this->related->getUpdatedAtColumn();
    }

    /**
     * Add a whereIn eager constraint for the given set of model keys to be loaded.
     *
     * @param array<int, mixed> $modelKeys
     * @param null|Builder<TRelatedModel> $query
     */
    protected function whereInEager(string $whereIn, string $key, array $modelKeys, ?Builder $query = null): void
    {
        ($query ?? $this->query)->{$whereIn}($key, $modelKeys);

        if ($modelKeys === []) {
            $this->eagerKeysWereEmpty = true;
        }
    }

    /**
     * Get the name of the "where in" method for eager loading.
     */
    protected function whereInMethod(Model $model, string $key): string
    {
        return $model->hasPrimaryKey()
            && $model->getKeyName() === $this->unqualifyColumn($key)
            && in_array($model->getKeyType(), ['int', 'integer'], true)
                ? 'whereIntegerInRaw'
                : 'whereIn';
    }

    /**
     * Get the column name without its table or schema.
     */
    protected function unqualifyColumn(string $column): string
    {
        $dot = strrpos($column, '.');

        return $dot === false ? $column : substr($column, $dot + 1);
    }

    /**
     * Prevent polymorphic relationships from being used without model mappings.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every polymorphic resolution across all coroutines.
     */
    #[BootOnly]
    public static function requireMorphMap(bool $requireMorphMap = true): void
    {
        static::$requireMorphMap = $requireMorphMap;
    }

    /**
     * Determine if polymorphic relationships require explicit model mapping.
     */
    public static function requiresMorphMap(): bool
    {
        return static::$requireMorphMap;
    }

    /**
     * Define the morph map for polymorphic relations and require all morphed models to be explicitly mapped.
     *
     * Sets both worker-wide morph state (requireMorphMap + morphMap) shared by
     * every coroutine.
     *
     * @param array<int|string, class-string<Model>> $map
     * @return array<int|string, class-string<Model>>
     */
    #[BootOnly]
    public static function enforceMorphMap(array $map, bool $merge = true): array
    {
        static::requireMorphMap();

        return static::morphMap($map, $merge);
    }

    /**
     * Set or get the morph map for polymorphic relations.
     *
     * A given map persists in a static property for the worker lifetime and
     * applies to every polymorphic resolution across all coroutines.
     *
     * @param null|array<int|string, class-string<Model>> $map
     * @return array<int|string, class-string<Model>>
     */
    #[BootOnly(whenNotDefault: 'map')]
    public static function morphMap(?array $map = null, bool $merge = true): array
    {
        $map = static::buildMorphMapFromModels($map);

        if (is_array($map)) {
            static::$morphMap = $merge && static::$morphMap
                ? $map + static::$morphMap
                : $map;
        }

        return static::$morphMap;
    }

    /**
     * Build a table-keyed array from model class names.
     *
     * @param null|array<int|string, class-string<Model>> $models
     * @return null|array<int|string, class-string<Model>>
     */
    protected static function buildMorphMapFromModels(?array $models = null): ?array
    {
        if (is_null($models) || ! array_is_list($models)) {
            return $models;
        }

        return array_combine(array_map(function ($model) {
            return (new $model)->getTable();
        }, $models), $models);
    }

    /**
     * Get the model associated with a custom polymorphic type.
     *
     * @return null|class-string<Model>
     */
    public static function getMorphedModel(int|string|null $alias): ?string
    {
        if (is_null($alias)) {
            return null;
        }

        return static::$morphMap[$alias] ?? null;
    }

    /**
     * Get the morph alias for a class or return the supplied name unchanged.
     */
    public static function getMorphAlias(string $className): int|string
    {
        $alias = array_search($className, static::$morphMap, strict: true);

        return $alias !== false ? $alias : $className;
    }

    /**
     * Apply query-time casts to the relationship.
     *
     * @param array<array-key, list{string, ...<int|string>}|string|Stringable> $casts
     * @return $this
     */
    public function withCasts(array $casts): static
    {
        $this->query->withCasts($casts);

        // Creation helpers use this model, so follow the query's isolated cast changes.
        $this->related = $this->query->getModel();

        return $this;
    }

    /**
     * Clone the relationship.
     */
    public function clone(): static
    {
        return clone $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$morphMap = [];
        static::$requireMorphMap = false;
        static::$selfJoinCount = 0;
        static::flushMacros();
    }

    /**
     * Handle dynamic method calls to the relationship.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return $this->forwardDecoratedCallTo($this->query, $method, $parameters);
    }

    /**
     * Force a clone of the underlying query builder when cloning.
     */
    public function __clone(): void
    {
        $this->query = clone $this->query;
    }
}
