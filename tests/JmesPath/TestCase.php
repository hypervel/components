<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\JmesPath\JmesPathServiceProvider;
use Hypervel\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Get the package providers.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [JmesPathServiceProvider::class];
    }
}
