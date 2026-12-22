<?php

declare(strict_types=1);

namespace ModelPropertyDependency\Models;

use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\HasBuilder;
use Hypervel\Database\Eloquent\Relations\HasMany;

#[UseEloquentBuilder(UserBuilder::class)]
class Group extends BaseModel
{
    /** @use HasBuilder<UserBuilder<static>> */
    use HasBuilder;

    /**
     * Get the group's subgroups.
     *
     * @return HasMany<Group, $this>
     */
    public function subgroups(): HasMany
    {
        return $this->hasMany(Group::class, 'parent_id');
    }
}
