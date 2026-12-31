<?php

declare(strict_types=1);

namespace Hypervel\Testing\Concerns;

use Hypervel\Testing\ParallelTesting;

trait TestViews
{
    /**
     * Boot test views for parallel testing.
     */
    protected function bootTestViews(): void
    {
        $testing = $this->app->make(ParallelTesting::class);
        $testing->setUpProcess(function () use ($testing): void {
            if ($path = $testing->compiledViewPath()) {
                $this->app->make('files')->ensureDirectoryExists($path);
            }
        });

        $testing->tearDownProcess(function () use ($testing): void {
            if ($path = $testing->compiledViewPath()) {
                $this->app->make('files')->deleteDirectory($path);
            }
        });
    }
}
