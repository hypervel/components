<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use Hypervel\Contracts\Database\Eloquent\SupportsPartialRelations;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Concerns\CanBeOneOfMany;
use Hypervel\Database\Eloquent\Relations\Concerns\ComparesRelatedModels;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;
use Hypervel\Database\Eloquent\Relations\Concerns\SupportsDefaultModels;
use Hypervel\Database\Query\JoinClause;

use function is_null;
use function reset;

/**
 * @template TRelatedModel of Model
 * @template TIntermediateModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasOneOrManyThrough<TRelatedModel, TIntermediateModel, TDeclaringModel, ?TRelatedModel>
 */
class HasOneThrough extends HasOneOrManyThrough implements SupportsPartialRelations
{
    use ComparesRelatedModels;
    use CanBeOneOfMany;
    use InteractsWithDictionary;

    /** @use SupportsDefaultModels<TRelatedModel, TDeclaringModel> */
    use SupportsDefaultModels;

    public function getResults()
    {
        if (is_null($this->getParentKey())) {
            return $this->getDefaultFor($this->farParent);
        }

        return $this->first() ?: $this->getDefaultFor($this->farParent);
    }

    /**
     * Initialize the relation on the declaring models.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TDeclaringModel> $models
     * @return array<TKey, TDeclaringModel>
     */
    public function initRelation(array $models, string $relation): array
    {
        return $this->initializeDefaultRelation($models, $relation);
    }

    /**
     * Match the eager results to the declaring models.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, TDeclaringModel> $models
     * @param EloquentCollection<int, TRelatedModel> $results
     * @return array<TKey, TDeclaringModel>
     */
    public function match(array $models, EloquentCollection $results, string $relation): array
    {
        $dictionary = $this->buildDictionary($results);

        $localKeys = $this->takeEagerKeys($models, $this->localKey);

        // Once we have the dictionary we can simply spin through the parent models to
        // link them up with their children using the keyed dictionary to make the
        // matching very convenient and easy work. Then we'll just return them.
        foreach ($models as $index => $model) {
            $key = $this->getDictionaryKey($localKeys !== null ? $localKeys[$index] : $model->getAttribute($this->localKey));

            if ($key !== null && isset($dictionary[$key])) {
                $value = $dictionary[$key];

                $model->setRelation(
                    $relation,
                    reset($value)
                );
            }
        }

        return $models;
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        $query = parent::getRelationExistenceQuery($query, $parentQuery, $columns);

        if ($this->isOneOfMany()) {
            $this->mergeOneOfManyJoinsTo($query);

            $source = $parentQuery->getSourceName();

            if ($this->throughAlias === null && $source === $this->throughParent->getTable()) {
                $this->qualifyOneOfManyJoinWithThroughParentAlias($query);
            }
        }

        return $query;
    }

    /**
     * Point the one-of-many join at the aliased intermediate table of a self-referencing existence query.
     *
     * @param Builder<TRelatedModel> $query
     */
    protected function qualifyOneOfManyJoinWithThroughParentAlias(Builder $query): void
    {
        $firstKey = $this->qualifySubSelectColumn($this->firstKey);

        // @phpstan-ignore foreach.nonIterable (the one-of-many joins were just merged into the query)
        foreach ($query->getQuery()->joins as $join) {
            foreach ($join->wheres as $key => $where) {
                if (($where['first'] ?? null) === $firstKey && ($where['second'] ?? null) === $this->getQualifiedFirstKeyName()) {
                    $join->wheres[$key]['second'] = self::THROUGH_ALIAS . '.' . $this->firstKey;

                    return;
                }
            }
        }
    }

    /**
     * Add constraints for inner join subselect for one of many relationships.
     *
     * @param Builder<TRelatedModel> $query
     */
    public function addOneOfManySubQueryConstraints(Builder $query, ?string $column = null, ?string $aggregate = null): void
    {
        $query->addSelect([$this->getQualifiedFirstKeyName()]);

        foreach ($this->morphConstraints as $morphColumn => $morphClass) {
            $query->where($morphColumn, $morphClass);
        }

        // We need to join subqueries that aren't the inner-most subquery which is joined in the CanBeOneOfMany::ofMany method...
        if ($this->getOneOfManySubQuery() !== null) {
            $this->performJoin($query);
        }
    }

    /**
     * Get the columns that should be selected by the one of many subquery.
     *
     * @return array<int, string>|string
     */
    public function getOneOfManySubQuerySelectColumns(): array|string
    {
        return [$this->getQualifiedFirstKeyName()];
    }

    public function addOneOfManyJoinSubQueryConstraints(JoinClause $join): void
    {
        $join->on($this->qualifySubSelectColumn($this->firstKey), '=', $this->getQualifiedFirstKeyName());
    }

    /**
     * Make a new related instance for the given model.
     *
     * @param TDeclaringModel $parent
     * @return TRelatedModel
     */
    public function newRelatedInstanceFor(Model $parent): Model
    {
        return $this->related->newInstance();
    }

    /**
     * Determine if the model is the related instance of the relationship.
     */
    public function is(?Model $model): bool
    {
        return ! is_null($model)
            && ! is_null($this->getParentKey())
            && $this->related->getTable() === $model->getTable()
            && ConnectionName::withoutWriteType($this->related->getConnectionName()) === ConnectionName::withoutWriteType($model->getConnectionName())
            && (clone $this->query)->whereKey($model)->exists();
    }

    protected function getRelatedKeyFrom(Model $model): mixed
    {
        return $model->getAttribute($this->getForeignKeyName());
    }

    public function getParentKey(): mixed
    {
        return $this->farParent->getAttribute($this->localKey);
    }
}
