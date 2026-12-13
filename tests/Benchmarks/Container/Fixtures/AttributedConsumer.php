<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Container\Fixtures;

use Hypervel\Container\Attributes\Give;
use Hypervel\Container\Attributes\Singleton;

#[Singleton]
class AttributedConsumer
{
    /**
     * Create a new consumer.
     */
    public function __construct(
        #[Give(Service::class)]
        public ServiceContract $service,
    ) {
    }
}
