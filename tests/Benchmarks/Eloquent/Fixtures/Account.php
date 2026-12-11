<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Model;
use UnitEnum;

class Account extends Model
{
    protected UnitEnum|string|null $connection = 'benchmark';

    protected array $hidden = ['password'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_admin' => 'bool',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
        ];
    }

    /**
     * Get the name the account shows, which is not stored.
     */
    protected function displayName(): Attribute
    {
        return Attribute::make(get: fn (): string => $this->attributes['name'] ?? $this->attributes['email']);
    }
}
