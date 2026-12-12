<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\Contracts;

class GammaService
{
    public static function create(): static
    {
        return new static;
    }
}
