<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Fixtures;

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\Application;

class ParallelRunnerConfiguredBootstrapper
{
    /**
     * Bootstrap the application.
     */
    public function bootstrap(Application $application): void
    {
        $application->make(Kernel::class)->addCommandRoutePaths([TESTBENCH_WORKING_PATH . '/console.php']);
    }
}
