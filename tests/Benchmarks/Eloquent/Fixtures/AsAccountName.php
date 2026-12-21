<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<string, string>
 */
class AsAccountName implements CastsAttributes
{
    /**
     * Read a virtual name from the account's stored name or email.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): string
    {
        return $attributes['name'] ?? $attributes['email'];
    }

    /**
     * Store the account's name.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return ['name' => $value];
    }
}
