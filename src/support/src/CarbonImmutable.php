<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Support\Traits\DateHelpers;

class CarbonImmutable extends BaseCarbonImmutable implements Transient
{
    use DateHelpers;

    /**
     * Convert the instance to a mutable date.
     */
    public function toMutable(): Carbon
    {
        return $this->cast(Carbon::class);
    }

    /**
     * Convert the instance to an immutable date.
     */
    public function toImmutable(): static
    {
        return $this;
    }
}
