<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Console\Application as Artisan;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Testbench\TestCase;

use function Hypervel\Coroutine\run;

class KernelNonCoroutineTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testACoroutineCannotRebuildArtisanWhileItsSynchronousOwnerWaitsForIt(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $starts = 0;
        $error = null;

        Artisan::starting(static function () use ($kernel, &$starts, &$error) {
            if (++$starts === 1) {
                run(static function () use ($kernel, &$error) {
                    try {
                        $kernel->getArtisan();
                    } catch (BindingResolutionException $exception) {
                        $error = $exception;
                    }
                });
            }
        });

        $kernel->getArtisan();
        $this->assertSame(1, $starts);
        $this->assertInstanceOf(BindingResolutionException::class, $error);
    }
}
