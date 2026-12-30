<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Attributes;

use Attribute;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Testbench\Contracts\Attributes\AfterEach;
use Hypervel\Testbench\Contracts\Attributes\BeforeEach;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class WithCachedViews implements AfterEach, BeforeEach
{
    /**
     * Handle the attribute.
     */
    public function beforeEach(ApplicationContract $app): void
    {
        // BeforeEach attributes run after the parallel setUpTestCase callbacks, which
        // have already selected the worker's own compiled view path.
        $this->runCommand($app, 'view:cache');

        if ($app->bound('view')) {
            $app->make('view')->flushFinderCache();
        }
    }

    /**
     * Handle the attribute.
     */
    public function afterEach(ApplicationContract $app): void
    {
        $this->runCommand($app, 'view:clear');
    }

    private function runCommand(ApplicationContract $app, string $command): void
    {
        $output = new BufferedOutput;
        $exitCode = $app->make(Kernel::class)->call($command, [], $output);

        if ($exitCode !== 0) {
            throw new RuntimeException("Setup command [{$command}] exited with code {$exitCode}.\n{$output->fetch()}");
        }
    }
}
