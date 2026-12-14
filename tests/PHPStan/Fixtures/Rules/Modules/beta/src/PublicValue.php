<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta;

/**
 * @api
 */
class PublicValue
{
    public static function make(): static
    {
        return new static;
    }
}
