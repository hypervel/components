<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;

use function call_user_func;
use function is_callable;

class BelongsToManyRelationship
{
    /**
     * The pivot attributes / attribute resolver.
     *
     * @var array<array-key, mixed>|callable
     */
    protected mixed $pivot;

    /**
     * Create a new attached relationship definition.
     *
     * @param array<array-key, mixed>|Collection<array-key, mixed>|Factory<*>|Model $factory
     * @param array<array-key, mixed>|callable $pivot
     */
    public function __construct(
        protected Factory|Collection|Model|array $factory,
        callable|array $pivot,
        protected string $relationship,
    ) {
        $this->pivot = $pivot;
    }

    /**
     * Create the attached relationship for the given model.
     */
    public function createFor(Model $model): void
    {
        $factoryInstance = $this->factory instanceof Factory;

        if ($factoryInstance) {
            $relationship = $model->{$this->relationship}();
        }

        Collection::wrap($factoryInstance ? $this->factory->prependState($relationship->getQuery()->pendingAttributes)->create([], $model) : $this->factory)->each(function ($attachable) use ($model) {
            $model->{$this->relationship}()->attach(
                $attachable,
                is_callable($this->pivot) ? call_user_func($this->pivot, $model) : $this->pivot
            );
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

        if ($this->factory instanceof Factory) {
            $relationship->factory = $this->factory->recycle($recycle);
        }

        return $relationship;
    }
}
