<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Tenancy\TenancyServiceProvider;

class PermissionIntegrationProviderOrderTest extends TestCase
{
    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        // The reversed registration order is the behavior this test exercises.
        return [
            DomainParserServiceProvider::class,
            PermissionServiceProvider::class,
            TenancyServiceProvider::class,
        ];
    }

    /**
     * Define the reverse-order provider environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('app.force_https', true);
    }

    /**
     * Assert Permission may register before tenancy.
     */
    public function testPermissionMayRegisterBeforeTenancy(): void
    {
        $this->assertTrue(PermissionRegistrar::partitioningEnabled());
        $this->assertSame(
            'tenant_id',
            PermissionRegistrar::partitionColumn(),
        );
    }
}
