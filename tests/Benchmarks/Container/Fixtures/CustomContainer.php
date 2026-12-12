<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Container\Fixtures;

use Hypervel\Container\Container;

class CustomContainer extends Container
{
    /**
     * Determine if the given concrete is buildable.
     */
    protected function isBuildable(mixed $concrete, string $abstract): bool
    {
        return parent::isBuildable($concrete, $abstract);
    }
}
