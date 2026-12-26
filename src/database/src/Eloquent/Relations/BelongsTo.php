<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use DateTimeInterface;
use Hypervel\Database\Eloquent\ArrayBatch;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Concerns\ComparesRelatedModels;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;
use Hypervel\Database\Eloquent\Relations\Concerns\SupportsDefaultModels;
use Hypervel\Database\Eloquent\SerializationPlan;
use Hypervel\Support\Number;
use UnitEnum;

use function array_key_exists;
use function array_unique;
use function array_values;
use function Hypervel\Support\enum_value;
use function is_float;
use function is_int;
use function is_null;
use function is_string;
use function sort;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends Relation<TRelatedModel, TDeclaringModel, ?TRelatedModel>
 */
class BelongsTo extends Relation
{
    use ComparesRelatedModels;
    use InteractsWithDictionary;

    /** @use SupportsDefaultModels<TRelatedModel, TDeclaringModel> */
    use SupportsDefaultModels;

    /**
     * The child model instance of the relation.
     *
     * @var TDeclaringModel
     */
    protected Model $child;

    /**
     * The foreign key of the parent model.
     */
    protected string $foreignKey;

    /**
     * The associated key on the parent model.
     */
    protected ?string $ownerKey;

    /**
     * The name of the relationship.
     */
    protected string $relationName;

    /**
     * Create a new belongs to relationship instance.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $child
     */
    public function __construct(Builder $query, Model $child, string $foreignKey, ?string $ownerKey, string $relationName)
    {
        $this->ownerKey = $ownerKey;
        $this->relationName = $relationName;
        $this->foreignKey = $foreignKey;

        // In the underlying base relationship class, this variable is referred to as
        // the "parent" since most relationships are not inversed. But, since this
        // one is we will create a "child" variable for much better readability.
        $this->child = $child;

        parent::__construct($query, $child);
    }

    public function getResults()
    {
        if (is_null($this->getForeignKeyFrom($this->child))) {
            return $this->getDefaultFor($this->parent);
        }

        return $this->query->first() ?: $this->getDefaultFor($this->parent);
    }

    /**
     * Set the base constraints on the relation query.
     */
    public function addConstraints(): void
    {
        if (static::shouldAddConstraints()) {
            // For belongs to relationships, which are essentially the inverse of has one
            // or has many relationships, we need to actually query on the primary key
            // of the related models matching on the foreign key that's on a parent.
            $key = $this->getQualifiedOwnerKeyName();
            // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
            $foreignKey = $this->prepareOwnerKey($this->related, $this->ownerKey, $this->getForeignKeyFrom($this->child));

            $this->addKeyConstraint($this->query, $key, $foreignKey);
        }
    }

    public function addEagerConstraints(array $models): void
    {
        // We'll grab the primary key name of the related models since it could be set to
        // a non-standard name and not "id". We will then construct the constraint for
        // our eagerly loading query so it returns the proper models from execution.
        $key = $this->getQualifiedOwnerKeyName();

        // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
        $whereIn = $this->whereInMethod($this->related, $this->ownerKey);

        // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
        $this->whereInEager($whereIn, $key, $this->related->prepareKeysForQuery($this->ownerKey, $this->getEagerModelKeys($models)));
    }

    /**
     * Constrain an eager load from stored rows and keep their keys for matching.
     *
     * @internal
     *
     * @return null|array<int, null|int|string>
     */
    public function constrainArrayBatch(ArrayBatch $batch): ?array
    {
        $key = $this->foreignKey;
        $cast = $batch->plan->scalars[$key] ?? null;

        if ($this->withDefault || $cast === SerializationPlan::BOOLEAN || array_key_exists($key, $batch->plan->dates)
            || ! $batch->prototype->canReadArrayKey($key)) {
            return null;
        }

        $keys = $values = [];
        $integers = null;

        foreach ($batch->rows as $index => $row) {
            $value = $row[$key] ?? null;

            if ($value === null) {
                if (! array_key_exists($key, $row)) {
                    return null;
                }
            } else {
                if ($cast === SerializationPlan::INTEGER) {
                    $value = (int) $value;
                } elseif ($cast === SerializationPlan::STRING) {
                    $value = (string) $value;
                }

                // Mixed keys need the full comparison rules in getEagerModelKeys().
                $integers ??= is_int($value);

                if ($integers ? ! is_int($value) : ! is_string($value)) {
                    return null;
                }

                $keys[$value] = $value;
            }

            $values[$index] = $value;
        }

        sort($keys);
        $this->whereInEager(
            // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
            $this->whereInMethod($this->related, $this->ownerKey),
            $this->getQualifiedOwnerKeyName(),
            // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
            $this->related->prepareKeysForQuery($this->ownerKey, $keys)
        );

        return $values;
    }

    /**
     * Match owners unless the eager load constraint requested a default model for each parent.
     *
     * @internal
     *
     * @param array<int, null|int|string> $keys
     * @return null|array<int, ?TRelatedModel>
     */
    public function matchArrayKeys(array $keys): ?array
    {
        if ($this->withDefault) {
            return null;
        }

        $dictionary = $this->ownerDictionary($this->getEager());
        $matches = [];

        foreach ($keys as $index => $key) {
            $matches[$index] = $key === null ? null : ($dictionary[$key] ?? null);
        }

        return $matches;
    }

    /**
     * Gather the keys from an array of related models.
     *
     * @param array<array-key, TDeclaringModel> $models
     * @return list<mixed>
     */
    protected function getEagerModelKeys(array $models): array
    {
        $keys = $dates = $values = [];
        $integers = $strings = true;

        // Inline getForeignKeyFrom() for the base relation, preserving public properties and magic reads.
        $foreignKey = static::class === self::class ? $this->foreignKey : null;

        // First we need to gather all of the keys from the parent models so we know what
        // to query for via the eager loading query. We will add them to an array then
        // execute a "where in" statement to gather up all of those related records.
        foreach ($models as $index => $model) {
            if ($foreignKey === null) {
                $value = $this->getForeignKeyFrom($model);
            } else {
                $value = $model->{$foreignKey};

                if ($value instanceof UnitEnum) {
                    $value = enum_value($value);
                }
            }

            $values[$index] = $value;

            if ($value === null) {
                continue;
            }

            // Unlike Laravel, keys that are all integers or all strings are deduplicated as they are
            // gathered, so only the distinct keys are sorted. Any other mix takes Laravel's steps.
            // The keys are the same; their order can differ only for strings PHP cannot order
            // consistently, such as '9', '10' and '5a', where Laravel's order follows the models.
            if ($integers && is_int($value)) {
                $strings = false;
                $keys[$value] = $value;
            } elseif ($strings && is_string($value)) {
                $integers = false;
                $keys[$value] = $value;
            } elseif ($value instanceof DateTimeInterface) {
                $dates[$this->getDictionaryKey($value)] = $value;
            } else {
                if ($integers || $strings) {
                    $keys = array_values($keys);
                    $integers = $strings = false;
                }

                // Comparing floats as text below would round them.
                $keys[] = is_float($value) ? Number::toString($value) : $value;
            }
        }

        $this->rememberEagerKeys($models, $this->foreignKey, $values);

        sort($keys);

        if (! $integers && ! $strings) {
            $keys = array_values(array_unique($keys));
        }

        return $dates === [] ? $keys : [...$keys, ...array_values($dates)];
    }

    public function initRelation(array $models, string $relation): array
    {
        return $this->initializeDefaultRelation($models, $relation);
    }

    public function match(array $models, EloquentCollection $results, string $relation): array
    {
        $dictionary = $this->ownerDictionary($results);
        $foreignKeys = $this->takeEagerKeys($models, $this->foreignKey);

        // Once we have the dictionary constructed, we can loop through all the parents
        // and match back onto their children using these keys of the dictionary and
        // the primary key of the children to map them onto the correct instances.
        foreach ($models as $index => $model) {
            $attribute = $this->getDictionaryKey($foreignKeys !== null ? $foreignKeys[$index] : $this->getForeignKeyFrom($model));

            if ($attribute !== null && isset($dictionary[$attribute])) {
                $model->setRelation($relation, $dictionary[$attribute]);
            }
        }

        return $models;
    }

    /**
     * Index related models by their owner keys.
     *
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<array-key, TRelatedModel>
     */
    private function ownerDictionary(EloquentCollection $results): array
    {
        $dictionary = [];

        foreach ($results as $result) {
            $attribute = $this->getDictionaryKey($this->getRelatedKeyFrom($result));

            if ($attribute !== null) {
                $dictionary[$attribute] = $result;
            }
        }

        return $dictionary;
    }

    /**
     * Associate the model instance to the given parent.
     *
     * @param null|int|string|TRelatedModel $model
     * @return TDeclaringModel
     */
    public function associate(Model|int|string|null $model): Model
    {
        // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
        $ownerKey = $model instanceof Model ? $model->getAttribute($this->ownerKey) : $model;

        if ($ownerKey instanceof DateTimeInterface) {
            $this->related->ensureDateKeyIsExact($ownerKey);
        }

        $this->child->setAttribute($this->foreignKey, $ownerKey);

        if ($model instanceof Model) {
            $this->child->setRelation($this->relationName, $model);
        } else {
            $this->child->unsetRelation($this->relationName);
        }

        return $this->child;
    }

    /**
     * Dissociate previously associated model from the given parent.
     *
     * @return TDeclaringModel
     */
    public function dissociate(): Model
    {
        $this->child->setAttribute($this->foreignKey, null);

        return $this->child->setRelation($this->relationName, null);
    }

    /**
     * Alias of "dissociate" method.
     *
     * @return TDeclaringModel
     */
    public function disassociate(): Model
    {
        return $this->dissociate();
    }

    /**
     * Touch all of the related models for the relationship.
     */
    public function touch(): void
    {
        if (! is_null($this->getParentKey())) {
            parent::touch();
        }
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        if ($parentQuery->getSourceName() === $query->getSourceName()) {
            return $this->getRelationExistenceQueryForSelfRelation($query, $parentQuery, $columns);
        }

        return $query->select($columns)->whereColumn(
            $parentQuery->qualifyColumn($this->getQualifiedForeignKeyName()),
            '=',
            // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
            $query->qualifyColumn($this->ownerKey)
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
        $query->select($columns)->from(
            $query->getModel()->getTable() . ' as ' . $hash = $this->getRelationCountHash()
        );

        $query->getModel()->setTable($hash);

        return $query->whereColumn(
            $hash . '.' . $this->ownerKey,
            '=',
            $parentQuery->qualifyColumn($this->getQualifiedForeignKeyName())
        );
    }

    /**
     * Make a new related instance for the given model.
     *
     * @param TDeclaringModel $parent
     * @return TRelatedModel
     */
    protected function newRelatedInstanceFor(Model $parent): Model
    {
        return $this->related->newInstance();
    }

    /**
     * Get the child of the relationship.
     *
     * @return TDeclaringModel
     */
    public function getChild(): Model
    {
        return $this->child;
    }

    /**
     * Get the foreign key of the relationship.
     */
    public function getForeignKeyName(): string
    {
        return $this->foreignKey;
    }

    /**
     * Get the fully-qualified foreign key of the relationship.
     */
    public function getQualifiedForeignKeyName(): string
    {
        return $this->child->qualifyColumn($this->foreignKey);
    }

    /**
     * Get the key value of the child's foreign key.
     */
    public function getParentKey(): mixed
    {
        return $this->getForeignKeyFrom($this->child);
    }

    /**
     * Get the associated key of the relationship.
     */
    public function getOwnerKeyName(): ?string
    {
        return $this->ownerKey;
    }

    /**
     * Get the fully-qualified associated key of the relationship.
     */
    public function getQualifiedOwnerKeyName(): string
    {
        // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
        return $this->related->qualifyColumn($this->ownerKey);
    }

    /**
     * Get the value of the model's foreign key.
     */
    protected function getRelatedKeyFrom(Model $model): mixed
    {
        return $model->{$this->ownerKey};
    }

    /**
     * Get the value of the model's foreign key.
     *
     * @param TDeclaringModel $model
     */
    protected function getForeignKeyFrom(Model $model): mixed
    {
        $foreignKey = $model->{$this->foreignKey};

        return $foreignKey instanceof UnitEnum ? enum_value($foreignKey) : $foreignKey;
    }

    /**
     * Get the name of the relationship.
     */
    public function getRelationName(): string
    {
        return $this->relationName;
    }
}
