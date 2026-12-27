<?php

declare(strict_types=1);

namespace ArrayableIntegration;

use Hypervel\Contracts\Support\Arrayable;

/** @param Arrayable<array<string, int>> $value */
function integers(Arrayable $value): void
{
}

/** @param Arrayable<array<string, string>> $value */
function incompatible(Arrayable $value): void
{
    integers($value);
}
