<?php

declare(strict_types=1);

namespace ModelPropertyDependency\Models;

use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\HasBuilder;

#[UseEloquentBuilder(UserBuilder::class)]
class User extends BaseModel
{
    /** @use HasBuilder<UserBuilder<static>> */
    use HasBuilder;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'name' => 'string',
        ];
    }
}
