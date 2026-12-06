<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Ssh\SshServiceProvider;
use Hypervel\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            SshServiceProvider::class,
        ];
    }
}
