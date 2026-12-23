<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasOneOrMany;
use Hypervel\Database\Eloquent\Relations\MorphOneOrMany;
use Hypervel\Support\Collection;

use function Hypervel\Support\enum_value;

class Relationship
{
    /**
     * The related factory instance.
     *
     * @var Factory<*>
     */
    protected Factory $factory;

    /**
     * The relationship name.
     */
    protected string $relationship;

    /**
     * Create a new child relationship instance.
     *
     * @param Factory<*> $factory
     */
    public function __construct(Factory $factory, string $relationship)
    {
        $this->factory = $factory;
        $this->relationship = $relationship;
    }

    /**
     * Create the child relationship for the given parent model.
     */
    public function createFor(Model $parent): void
    {
        $relationship = $parent->{$this->relationship}();

        if ($relationship instanceof MorphOneOrMany) {
            $this->factoryFor($relationship, $parent)->state([
                $relationship->getMorphType() => $relationship->getMorphClass(),
                $relationship->getForeignKeyName() => $relationship->getParentKey(),
            ])->prependState($relationship->getQuery()->pendingAttributes)->create([], $parent);
        } elseif ($relationship instanceof HasOneOrMany) {
            $this->factoryFor($relationship, $parent)->state([
                $relationship->getForeignKeyName() => $relationship->getParentKey(),
            ])->prependState($relationship->getQuery()->pendingAttributes)->create([], $parent);
        } elseif ($relationship instanceof BelongsToMany) {
            $relationship->attach(
                $this->factory->prependState($relationship->getQuery()->pendingAttributes)->create([], $parent)
            );
        }
    }

    /**
     * Get the related factory, linking each model back to the parent when the relationship defines an inverse.
     *
     * @param HasOneOrMany<*, *, *> $relationship
     * @return Factory<*>
     */
    protected function factoryFor(HasOneOrMany $relationship, Model $parent): Factory
    {
        $inverse = $relationship->getInverseRelationship();

        if ($inverse === null) {
            return $this->factory;
        }

        return $this->factory
            ->prependAfterMaking(fn (Model $model): Model => $model->setRelation($inverse, $parent))
            ->afterMaking(function (Model $model) use ($relationship, $parent, $inverse): void {
                $foreignKey = enum_value($model->getAttribute($relationship->getForeignKeyName()));
                $parentKey = enum_value($relationship->getParentKey());

                // Unlike upstream, compare as strings: an ID can be an integer on one model and a string on the other, but "0012" and "12" differ.
                $belongsToParent = ($foreignKey === null || $parentKey === null ? $foreignKey === $parentKey : (string) $foreignKey === (string) $parentKey)
                    && (! $relationship instanceof MorphOneOrMany || $model->getAttribute($relationship->getMorphType()) === $relationship->getMorphClass());

                if (! $belongsToParent && $model->relationLoaded($inverse) && $model->getRelation($inverse) === $parent) {
                    $model->unsetRelation($inverse);
                }
            });
    }

    /**
     * Specify the model instances to always use when creating relationships.
     *
     * @param Collection<array-key, mixed> $recycle
     */
    public function recycle(Collection $recycle): static
    {
        $relationship = clone $this;

        $relationship->factory = $this->factory->recycle($recycle);

        return $relationship;
    }
}
