<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testbench\TestCase as BaseTestCase;

#[ResetRefreshDatabaseState]
abstract class TestCase extends BaseTestCase
{
    /**
     * Define the tenancy test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set(
            'tenancy.cache.store',
            'array',
        );
    }

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
        ];
    }
}
