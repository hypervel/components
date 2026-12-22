<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Database\Eloquent;

use Closure;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Relations\Relation;

/** @phpstan-require-extends Relation<*, *, *> */
interface SupportsPartialRelations
{
    /**
     * Indicate that the relation is a single result of a larger one-to-many relationship.
     *
     * @param null|array<string, string>|string $column
     * @param null|(Closure(Builder<*>): mixed)|string $aggregate
     * @return $this
     */
    public function ofMany(array|string|null $column = 'id', string|Closure|null $aggregate = 'MAX', ?string $relation = null): static;

    /**
     * Determine whether the relationship is a one-of-many relationship.
     */
    public function isOneOfMany(): bool;

    /**
     * Get the one of many inner join subselect query builder instance.
     *
     * @return null|Builder<*>
     */
    public function getOneOfManySubQuery(): ?Builder;
}
