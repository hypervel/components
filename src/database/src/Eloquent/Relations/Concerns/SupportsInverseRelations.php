<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations\Concerns;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\RelationNotFoundException;
use Hypervel\Support\Arr;
use Hypervel\Support\Str;

use function array_filter;
use function array_unique;
use function get_class;

trait SupportsInverseRelations
{
    /**
     * The name of the inverse relationship.
     */
    protected ?string $inverseRelationship = null;

    /**
     * Instruct Eloquent to link the related models back to the parent after the relationship query has run.
     *
     * Alias of "chaperone".
     *
     * @return $this
     */
    public function inverse(?string $relation = null): static
    {
        return $this->chaperone($relation);
    }

    /**
     * Instruct Eloquent to link the related models back to the parent after the relationship query has run.
     *
     * @return $this
     */
    public function chaperone(?string $relation = null): static
    {
        $relation ??= $this->guessInverseRelation();

        if (! $relation || ! $this->getModel()->isRelation($relation)) {
            throw RelationNotFoundException::make($this->getModel(), $relation ?: 'null');
        }

        if ($this->inverseRelationship === null) {
            $this->query->afterQuery(function (iterable $result): iterable {
                return $this->inverseRelationship
                    ? $this->applyInverseRelationToCollection($result, $this->getParent())
                    : $result;
            });
        }

        $this->inverseRelationship = $relation;

        return $this;
    }

    /**
     * Guess the name of the inverse relationship.
     */
    protected function guessInverseRelation(): ?string
    {
        return Arr::first(
            $this->getPossibleInverseRelations(),
            fn ($relation) => $relation && $this->getModel()->isRelation($relation)
        );
    }

    /**
     * Get the possible inverse relations for the parent model.
     *
     * @return array<string>
     */
    protected function getPossibleInverseRelations(): array
    {
        $parent = $this->getParent();
        $hasPrimaryKey = $parent->hasPrimaryKey();

        return array_filter(array_unique([
            Str::camel($hasPrimaryKey ? Str::beforeLast($this->getForeignKeyName(), $parent->getKeyName()) : $this->getForeignKeyName()),
            $hasPrimaryKey ? Str::camel(Str::beforeLast($parent->getForeignKey(), $parent->getKeyName())) : null,
            Str::camel(class_basename($parent)),
            'owner',
            get_class($parent) === get_class($this->getModel()) ? 'parent' : null,
        ]));
    }

    /**
     * Set the inverse relation on all models in a collection.
     *
     * @template TModels of iterable<mixed, mixed>
     *
     * @param TModels $models
     * @return TModels
     */
    protected function applyInverseRelationToCollection(iterable $models, ?Model $parent = null): iterable
    {
        $parent ??= $this->getParent();

        foreach ($models as $model) {
            $model instanceof Model && $this->applyInverseRelationToModel($model, $parent);
        }

        // @phpstan-ignore return.type (@TODO: Remove once PHPStan preserves iterable templates after foreach.)
        return $models;
    }

    /**
     * Set the inverse relation on a model.
     *
     * @template TModel of Model
     *
     * @param TModel $model
     * @return TModel
     */
    protected function applyInverseRelationToModel(Model $model, ?Model $parent = null): Model
    {
        if ($inverse = $this->getInverseRelationship()) {
            $parent ??= $this->getParent();

            $model->setRelation($inverse, $parent);
        }

        return $model;
    }

    /**
     * Get the name of the inverse relationship.
     */
    public function getInverseRelationship(): ?string
    {
        return $this->inverseRelationship;
    }

    /**
     * Remove the chaperone / inverse relationship for this query.
     *
     * Alias of "withoutChaperone".
     *
     * @return $this
     */
    public function withoutInverse(): static
    {
        return $this->withoutChaperone();
    }

    /**
     * Remove the chaperone / inverse relationship for this query.
     *
     * @return $this
     */
    public function withoutChaperone(): static
    {
        $this->inverseRelationship = null;

        return $this;
    }
}
