<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Container\Fixtures;

class CallTarget
{
    /**
     * Run without dependencies.
     */
    public function run(): void
    {
    }

    /**
     * Receive three resolved services.
     */
    public function handle(Service $service, Page $page, PageWithService $pageWithService): void
    {
    }
}
