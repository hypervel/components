<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use Closure;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;
use Hypervel\Database\Eloquent\Relations\Concerns\SupportsInverseRelations;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Support\Arr;

use function array_first;
use function array_key_exists;
use function array_replace;
use function in_array;
use function is_array;
use function is_null;
use function reset;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TResult
 *
 * @extends Relation<TRelatedModel, TDeclaringModel, TResult>
 */
abstract class HasOneOrMany extends Relation
{
    use InteractsWithDictionary;
    use SupportsInverseRelations;

    /**
     * The foreign key of the parent model.
     */
    protected string $foreignKey;

    /**
     * The local key of the parent model.
     */
    protected string $localKey;

    /**
     * Create a new has one or many relationship instance.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     */
    public function __construct(Builder $query, Model $parent, string $foreignKey, string $localKey)
    {
        $this->localKey = $localKey;
        $this->foreignKey = $foreignKey;

        parent::__construct($query, $parent);
    }

    /**
     * Create and return an un-saved instance of the related model.
     *
     * @param array<array-key, mixed> $attributes
     * @return TRelatedModel
     */
    public function make(array $attributes = []): Model
    {
        return tap($this->relatedOnQueryConnection()->newInstance($attributes), function ($instance) {
            $this->setForeignAttributesForCreate($instance);
            $this->applyInverseRelationToModel($instance);
        });
    }

    /**
     * Create and return an un-saved instance of the related models.
     *
     * @param iterable<mixed, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function makeMany(iterable $records): EloquentCollection
    {
        $instances = $this->related->newCollection();

        foreach ($records as $record) {
            $instances->push($this->make($record));
        }

        return $instances;
    }

    /**
     * Set the base constraints on the relation query.
     */
    public function addConstraints(): void
    {
        if (static::shouldAddConstraints()) {
            $query = $this->getRelationQuery();

            $query->where($this->foreignKey, '=', $this->prepareOwnerKey($this->parent, $this->localKey, $this->getParentKey()));

            $query->whereNotNull($this->foreignKey);
        }
    }

    public function addEagerConstraints(array $models): void
    {
        $whereIn = $this->whereInMethod($this->parent, $this->localKey);

        $this->whereInEager(
            $whereIn,
            $this->foreignKey,
            $this->getKeysForQuery($models, $this->localKey),
            $this->getRelationQuery()
        );
    }

    /**
     * Match the eagerly loaded results to their single parents.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TDeclaringModel> $models
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<TKey, TDeclaringModel>
     */
    public function matchOne(array $models, EloquentCollection $results, string $relation): array
    {
        return $this->matchOneOrMany($models, $results, $relation, 'one');
    }

    /**
     * Match the eagerly loaded results to their many parents.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TDeclaringModel> $models
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<TKey, TDeclaringModel>
     */
    public function matchMany(array $models, EloquentCollection $results, string $relation): array
    {
        return $this->matchOneOrMany($models, $results, $relation, 'many');
    }

    /**
     * Match the eagerly loaded results to their many parents.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TDeclaringModel> $models
     * @param EloquentCollection<int, TRelatedModel> $results
     * @param 'many'|'one' $type
     * @return array<TKey, TDeclaringModel>
     */
    protected function matchOneOrMany(array $models, EloquentCollection $results, string $relation, string $type): array
    {
        $dictionary = $this->buildDictionary($results);

        $localKeys = $this->takeEagerKeys($models, $this->localKey);

        $builtIn = in_array(static::class, [HasMany::class, MorphMany::class], true);

        // Once we have the dictionary we can simply spin through the parent models to
        // link them up with their children using the keyed dictionary to make the
        // matching very convenient and easy work. Then we'll just return them.
        foreach ($models as $index => $model) {
            $key = $this->getDictionaryKey($localKeys !== null ? $localKeys[$index] : $model->getAttribute($this->localKey));

            if ($key !== null && isset($dictionary[$key])) {
                // Set the relation, applying the inverse relation if we have one...
                if ($type === 'one') {
                    $related = $this->getRelationValue($dictionary, $key, 'one');
                    $model->setRelation($relation, $related);
                    $this->applyInverseRelationToModel($related, $model);
                } else {
                    $related = $this->getRelationValue($dictionary, $key, 'many');
                    $model->setRelation($relation, $related);

                    // Only built-in relations can skip the walk without bypassing a custom inverse hook.
                    if (! $builtIn || $this->inverseRelationship !== null) {
                        $this->applyInverseRelationToCollection($related, $model);
                    }
                }
            }
        }

        return $models;
    }

    /**
     * Get the value of a relationship by one or many type.
     *
     * @param array<array-key, non-empty-array<array-key, TRelatedModel>> $dictionary
     * @param 'many'|'one' $type
     * @return ($type is 'one' ? TRelatedModel : EloquentCollection<int, TRelatedModel>)
     */
    protected function getRelationValue(array $dictionary, int|string $key, string $type): mixed
    {
        $value = $dictionary[$key];

        return $type === 'one' ? reset($value) : $this->related->newCollection($value);
    }

    /**
     * Build model dictionary keyed by the relation's foreign key.
     *
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<array-key, non-empty-array<array-key, TRelatedModel>>
     */
    protected function buildDictionary(EloquentCollection $results): array
    {
        $foreign = $this->getForeignKeyName();

        $dictionary = [];

        $isAssociative = Arr::isAssoc($results->all());

        foreach ($results as $key => $item) {
            $pairKey = $this->getDictionaryKey($item->{$foreign});

            if ($pairKey === null) {
                continue;
            }

            if ($isAssociative) {
                $dictionary[$pairKey][$key] = $item;
            } else {
                $dictionary[$pairKey][] = $item;
            }
        }

        return $dictionary;
    }

    /**
     * Find a model by its primary key or return a new instance of the related model.
     *
     * @param array<int, Expression|string> $columns
     * @return ($id is Model ? TRelatedModel : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? EloquentCollection<int, TRelatedModel> : TRelatedModel))
     */
    public function findOrNew(mixed $id, array $columns = ['*']): EloquentCollection|Model
    {
        if (is_null($instance = $this->find($id, $columns))) {
            $instance = $this->relatedOnQueryConnection()->newInstance();

            $this->setForeignAttributesForCreate($instance);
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
        if (is_null($instance = $this->where($attributes)->first())) {
            $instance = $this->relatedOnQueryConnection()->newInstance(array_replace($attributes, value($values)));

            $this->setForeignAttributesForCreate($instance);
        }

        return $instance;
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

        if (is_null($instance = (clone $this)->useWritePdo()->where($attributes)->first())) {
            $instance = $this->createOrFirst($attributes, $values);
        }

        return $instance;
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
        } catch (UniqueConstraintViolationException $e) {
            return (clone $this)->useWritePdo()->where($attributes)->first() ?? throw $e;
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
     * @return TRelatedModel
     *
     * @throws UniqueConstraintViolationException
     */
    public function createOrRestore(array $attributes = [], Closure|array $values = []): Model
    {
        $this->withTrashed();

        return tap($this->createOrFirst($attributes, $values), function ($instance) {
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
     * @return TRelatedModel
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
     * Insert new records or update the existing ones.
     *
     * @param array<array-key, mixed> $values
     * @param non-empty-array<int, non-empty-string>|non-empty-string $uniqueBy
     * @param null|array<array-key, mixed> $update
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        if (! empty($values) && ! is_array(array_first($values))) {
            $values = [$values];
        }

        foreach ($values as $key => $value) {
            $values[$key][$this->getForeignKeyName()] = $this->getParentKey();
        }

        return $this->getQuery()->upsert($values, $uniqueBy, $update);
    }

    /**
     * Attach a model instance to the parent model.
     *
     * @param TRelatedModel $model
     * @return false|TRelatedModel
     */
    public function save(Model $model): Model|false
    {
        $this->prepareRelatedSave($model);
        $this->setForeignAttributesForCreate($model);

        return $model->save() ? $model : false;
    }

    /**
     * Attach a model instance without raising any events to the parent model.
     *
     * @param TRelatedModel $model
     * @return false|TRelatedModel
     */
    public function saveQuietly(Model $model): Model|false
    {
        return Model::withoutEvents(function () use ($model) {
            return $this->save($model);
        });
    }

    /**
     * Attach a collection of models to the parent instance.
     *
     * @template TContainer of iterable<array-key, TRelatedModel>
     *
     * @param TContainer $models
     * @return TContainer
     */
    public function saveMany(iterable $models): iterable
    {
        foreach ($models as $model) {
            $this->save($model);
        }

        // @phpstan-ignore return.type (@TODO: Remove once PHPStan preserves iterable templates after foreach.)
        return $models;
    }

    /**
     * Attach a collection of models to the parent instance without raising any events to the parent model.
     *
     * @template TContainer of iterable<array-key, TRelatedModel>
     *
     * @param TContainer $models
     * @return TContainer
     */
    public function saveManyQuietly(iterable $models): iterable
    {
        return Model::withoutEvents(function () use ($models) {
            return $this->saveMany($models);
        });
    }

    /**
     * Create a new instance of the related model.
     *
     * @param array<array-key, mixed> $attributes
     * @return TRelatedModel
     */
    public function create(array $attributes = []): Model
    {
        $instance = $this->relatedOnQueryConnection()->newInstance($attributes);
        $this->save($instance);

        return $instance;
    }

    /**
     * Create a new instance of the related model without raising any events to the parent model.
     *
     * @param array<array-key, mixed> $attributes
     * @return TRelatedModel
     */
    public function createQuietly(array $attributes = []): Model
    {
        return Model::withoutEvents(fn () => $this->create($attributes));
    }

    /**
     * Create a new instance of the related model. Allow mass-assignment.
     *
     * @param array<array-key, mixed> $attributes
     * @return TRelatedModel
     */
    public function forceCreate(array $attributes = []): Model
    {
        // Pending-attribute mutators may read the relationship key.
        $attributes = [$this->getForeignKeyName() => $this->getParentKey()]
            + array_replace($this->getQuery()->pendingAttributes, $attributes);

        return $this->applyInverseRelationToModel($this->relatedOnQueryConnection()->forceCreate($attributes));
    }

    /**
     * Create a new instance of the related model with mass assignment without raising model events.
     *
     * @param array<array-key, mixed> $attributes
     * @return TRelatedModel
     */
    public function forceCreateQuietly(array $attributes = []): Model
    {
        return Model::withoutEvents(fn () => $this->forceCreate($attributes));
    }

    /**
     * Create a Collection of new instances of the related model.
     *
     * @param iterable<mixed, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function createMany(iterable $records): EloquentCollection
    {
        $instances = $this->related->newCollection();

        foreach ($records as $record) {
            $instances->push($this->create($record));
        }

        return $instances;
    }

    /**
     * Create a Collection of new instances of the related model without raising any events to the parent model.
     *
     * @param iterable<mixed, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function createManyQuietly(iterable $records): EloquentCollection
    {
        return Model::withoutEvents(fn () => $this->createMany($records));
    }

    /**
     * Create a Collection of new instances of the related model, allowing mass-assignment.
     *
     * @param iterable<mixed, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function forceCreateMany(iterable $records): EloquentCollection
    {
        $instances = $this->related->newCollection();

        foreach ($records as $record) {
            $instances->push($this->forceCreate($record));
        }

        return $instances;
    }

    /**
     * Create a Collection of new instances of the related model, allowing mass-assignment and without raising any events to the parent model.
     *
     * @param iterable<mixed, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TRelatedModel>
     */
    public function forceCreateManyQuietly(iterable $records): EloquentCollection
    {
        return Model::withoutEvents(fn () => $this->forceCreateMany($records));
    }

    /**
     * Set the foreign ID for creating a related model.
     *
     * @param TRelatedModel $model
     */
    protected function setForeignAttributesForCreate(Model $model): void
    {
        $model->setAttribute($this->getForeignKeyName(), $this->getParentKey());

        foreach ($this->getQuery()->pendingAttributes as $key => $value) {
            $attributes ??= $model->getAttributes();

            if (! array_key_exists($key, $attributes)) {
                $model->setAttribute($key, $value);
            }
        }

        $this->applyInverseRelationToModel($model);
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        if ($query->getSourceName() === $parentQuery->getSourceName()) {
            return $this->getRelationExistenceQueryForSelfRelation($query, $parentQuery, $columns);
        }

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
    public function getRelationExistenceQueryForSelfRelation(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        $query->from($query->getModel()->getTable() . ' as ' . $hash = $this->getRelationCountHash());

        $query->getModel()->setTable($hash);

        return $query->select($columns)->whereColumn(
            $parentQuery->qualifyColumn($this->getQualifiedParentKeyName()),
            '=',
            $hash . '.' . $this->getForeignKeyName()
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
        return $this->getQualifiedForeignKeyName();
    }

    /**
     * Get the key value of the parent's local key.
     */
    public function getParentKey(): mixed
    {
        return $this->parent->getAttribute($this->localKey);
    }

    /**
     * Get the fully-qualified parent key name.
     */
    public function getQualifiedParentKeyName(): string
    {
        return $this->parent->qualifyColumn($this->localKey);
    }

    /**
     * Get the plain foreign key.
     */
    public function getForeignKeyName(): string
    {
        return $this->unqualifyColumn($this->getQualifiedForeignKeyName());
    }

    /**
     * Get the foreign key for the relationship.
     */
    public function getQualifiedForeignKeyName(): string
    {
        return $this->foreignKey;
    }

    /**
     * Get the local key for the relationship.
     */
    public function getLocalKeyName(): string
    {
        return $this->localKey;
    }
}
