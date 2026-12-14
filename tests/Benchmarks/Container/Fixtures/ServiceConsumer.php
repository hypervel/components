<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Container\Fixtures;

class ServiceConsumer
{
    /**
     * Create a new consumer.
     */
    public function __construct(
        public Service $service,
        public Page $page,
        public PageWithService $pageWithService,
    ) {
    }
}
