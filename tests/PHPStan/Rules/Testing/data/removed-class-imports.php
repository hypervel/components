<?php

declare(strict_types=1);

namespace RemovedClassConsumer;

use Hypervel\Doctor\Facades\Doctor;
use Hypervel\JmesPath\Factory;
use Hypervel\JmesPath\JmesPath;

use function count;

final readonly class Report
{
    public function __construct(
        private Factory $factory,
        private JmesPath $jmespath,
    ) {
    }

    public function run(?Factory $override = null): int
    {
        Doctor::run();

        return count([$this->factory, $this->jmespath, $override]);
    }
}
