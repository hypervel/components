<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Support\Collection;

class BelongsToRelationship
{
    /**
     * The related factory instance.
     *
     * @var Factory<*>|Model
     */
    protected Factory|Model $factory;

    /**
     * The relationship name.
     */
    protected string $relationship;

    /**
     * The cached, resolved parent instance ID.
     */
    protected int|string|null $resolved = null;

    /**
     * Create a new "belongs to" relationship definition.
     *
     * @param Factory<*>|Model $factory
     */
    public function __construct(Factory|Model $factory, string $relationship)
    {
        $this->factory = $factory;
        $this->relationship = $relationship;
    }

    /**
     * Get the parent model attributes and resolvers for the given child model.
     *
     * @return array<string, Closure|string>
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
            if (! $this->resolved) {
                $instance = $this->factory instanceof Factory
                    ? ($this->factory->getRandomRecycledModel($this->factory->modelName()) ?? $this->factory->create())
                    : $this->factory;

                return $this->resolved = $key ? $instance->{$key} : $instance->getKey();
            }

            return $this->resolved;
        };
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
        }

        return $relationship;
    }
}
