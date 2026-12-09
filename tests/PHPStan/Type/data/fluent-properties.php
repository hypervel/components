<?php

declare(strict_types=1);

namespace FluentProperties;

use Hypervel\Database\Schema\ColumnDefinition;
use Hypervel\Support\Fluent;

use function PHPStan\Testing\assertType;

/** @param Fluent<string, int> $fluent */
function test(Fluent $fluent, ColumnDefinition $column): void
{
    assertType('int|null', $fluent->count);
    assertType('mixed', $column->nullable);
}
