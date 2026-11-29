<?php

declare(strict_types=1);

namespace ModelScopeMethods;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Model;

trait FiltersByOwner
{
    /** @param Builder<Model> $query */
    public function scopeOwnedBy(Builder $query, int $ownerId): void
    {
    }

    /** @return Attribute<string, never> */
    public function ownerName(): Attribute
    {
        return Attribute::get(fn (): string => 'owner');
    }
}
