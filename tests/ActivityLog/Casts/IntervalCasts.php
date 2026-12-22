<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Casts;

use Carbon\CarbonInterval;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Database\Eloquent\Model;

use function is_string;

/** @implements CastsAttributes<string, CarbonInterval|string> */
class IntervalCasts implements CastsAttributes
{
    /**
     * Transform an interval from its stored value.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) CarbonInterval::create($value);
    }

    /**
     * Transform an interval to its stored value.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = is_string($value) ? CarbonInterval::create($value) : $value;

        return CarbonInterval::getDateIntervalSpec($value);
    }
}
