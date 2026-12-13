<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\Contracts;

class DeltaService
{
    public static function create(): static
    {
        return new static;
    }
}
