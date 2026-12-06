<?php

declare(strict_types=1);

namespace Hypervel\Data\Mappers;

use Hypervel\Support\Str;

use function is_int;

class KebabCaseMapper implements NameMapper
{
    /**
     * Map the given property name.
     */
    public function map(int|string $name): string|int
    {
        return is_int($name) ? $name : Str::kebab($name);
    }
}
