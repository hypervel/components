<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts;

class PublicService
{
    public static function create(): static
    {
        return new static;
    }
}
