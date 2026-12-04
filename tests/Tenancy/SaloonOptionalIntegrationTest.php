<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Integrations\Saloon\SaloonIntegration;

class SaloonOptionalIntegrationTest extends TestCase
{
    public function testUnloadedSaloonDoesNotRegisterStorageOrPublishMigrations(): void
    {
        $this->assertFalse($this->app->providerIsLoaded(SaloonServiceProvider::class));
        $this->app->make(SaloonIntegration::class)->initialize();
        $this->assertArrayNotHasKey('oauth_accounts', $this->app->make(TenantTablePolicyRegistrar::class)->policies());
        $this->assertSame([], ServiceProvider::pathsToPublish(group: 'tenancy-saloon-migrations'));
    }
}
