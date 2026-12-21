<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Container\Fixtures;

class PageSize
{
    /**
     * Create a new page size.
     */
    public function __construct(
        public int $limit = 50,
    ) {
    }
}
