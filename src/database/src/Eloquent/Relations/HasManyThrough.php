<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;

use function is_null;

/**
 * @template TRelatedModel of Model
 * @template TIntermediateModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasOneOrManyThrough<TRelatedModel, TIntermediateModel, TDeclaringModel, EloquentCollection<int, TRelatedModel>>
 */
class HasManyThrough extends HasOneOrManyThrough
{
    use InteractsWithDictionary;

    /**
     * Convert the relationship to a "has one through" relationship.
     *
     * @return HasOneThrough<TRelatedModel, TIntermediateModel, TDeclaringModel>
     */
    public function one(): HasOneThrough
    {
        $relation = HasOneThrough::noConstraints(fn () => new HasOneThrough(
            $this->related->newModelQuery(),
            $this->farParent,
            $this->throughParent,
            $this->getFirstKeyName(),
            $this->getForeignKeyName(),
            $this->getLocalKeyName(),
            $this->getSecondLocalKeyName(),
        ));

        // The original query already has the intermediate join and any caller-selected scopes.
        $relation->query = $this->query;
        $relation->morphConstraints = $this->morphConstraints;

        return $relation;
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
        foreach ($models as $model) {
            $model->setRelation($relation, $this->related->newCollection());
        }

        return $models;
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
                $model->setRelation(
                    $relation,
                    $this->related->newCollection($dictionary[$key])
                );
            }
        }

        return $models;
    }

    public function getResults()
    {
        return ! is_null($this->farParent->{$this->localKey})
            ? $this->get()
            : $this->related->newCollection();
    }
}
