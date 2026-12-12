<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Container\Fixtures;

class PageWithService
{
    /**
     * Create a new page that needs a service.
     */
    public function __construct(
        public Service $service,
        public int $perPage,
    ) {
    }
}
