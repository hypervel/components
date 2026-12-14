<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Container\Fixtures;

class Page
{
    /**
     * Create a new page.
     *
     * @param array<int, mixed> $items
     * @param array<string, mixed> $options
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $perPage,
        public int $currentPage,
        public array $options = [],
    ) {
    }
}
