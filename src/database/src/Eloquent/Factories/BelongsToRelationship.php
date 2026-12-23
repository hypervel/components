<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Support\Collection;

use function Hypervel\Support\enum_value;

class BelongsToRelationship
{
    /**
     * The cached, resolved parent instance ID.
     */
    protected mixed $resolved = null;

    /**
     * The cached, resolved parent instance.
     */
    protected ?Model $resolvedInstance = null;

    /**
     * Create a new "belongs to" relationship definition.
     *
     * @param Factory<*>|Model $factory
     */
    public function __construct(
        protected Factory|Model $factory,
        protected string $relationship,
    ) {
    }

    /**
     * Get the parent model attributes and resolvers for the given child model.
     *
     * @return array<array-key, Closure|string>
     */
    public function attributesFor(Model $model): array
    {
        $relationship = $model->{$this->relationship}();

        return $relationship instanceof MorphTo ? [
            $relationship->getMorphType() => $this->factory instanceof Factory ? $this->factory->newModel()->getMorphClass() : $this->factory->getMorphClass(),
            $relationship->getForeignKeyName() => $this->resolver($relationship->getDeclaredOwnerKeyName()),
        ] : [
            $relationship->getForeignKeyName() => $this->resolver($relationship->getOwnerKeyName()),
        ];
    }

    /**
     * Get the deferred resolver for this relationship's parent ID.
     */
    protected function resolver(?string $key): Closure
    {
        return function () use ($key) {
            if ($this->resolved === null) {
                $instance = $this->factory instanceof Factory
                    ? ($this->factory->getRandomRecycledModel($this->factory->modelName()) ?? $this->factory->create())
                    : $this->factory;

                $this->resolvedInstance = $instance;

                return $this->resolved = $key !== null ? $instance->{$key} : $instance->getKey();
            }

            return $this->resolved;
        };
    }

    /**
     * Set the resolved parent as the relationship on the given child model.
     */
    public function associate(Model $model): void
    {
        if ($this->resolvedInstance !== null && $this->belongsToResolvedInstance($model)) {
            $model->setRelation($this->relationship, $this->resolvedInstance);
        }
    }

    /**
     * Unset the resolved parent from the given child model if the child no longer belongs to it.
     */
    public function dissociateIfChanged(Model $model): void
    {
        if ($this->resolvedInstance !== null
            && $model->relationLoaded($this->relationship)
            && $model->getRelation($this->relationship) === $this->resolvedInstance
            && ! $this->belongsToResolvedInstance($model)) {
            $model->unsetRelation($this->relationship);
        }
    }

    /**
     * Determine if the given child model's keys point to the resolved parent.
     */
    protected function belongsToResolvedInstance(Model $model): bool
    {
        $relationship = $model->{$this->relationship}();

        if ($relationship instanceof MorphTo
            && $model->getAttribute($relationship->getMorphType()) !== $this->resolvedInstance->getMorphClass()) {
            return false;
        }

        $key = $relationship->getOwnerKeyName() ?? $this->resolvedInstance->getKeyName();

        $foreignKey = $relationship->getParentKey();
        $ownerKey = enum_value($this->resolvedInstance->{$key});

        if ($foreignKey === null || $ownerKey === null) {
            return $foreignKey === $ownerKey;
        }

        // The same ID can be an integer on one model and a string on the other, but string keys such as "0012" and "12" differ.
        return (string) $foreignKey === (string) $ownerKey;
    }

    /**
     * Specify the model instances to always use when creating relationships.
     *
     * @param Collection<array-key, mixed> $recycle
     */
    public function recycle(Collection $recycle): static
    {
        $relationship = clone $this;

        if ($this->factory instanceof Factory) {
            $relationship->factory = $this->factory->recycle($recycle);
            $relationship->resolved = null;
            $relationship->resolvedInstance = null;
        }

        return $relationship;
    }
}
