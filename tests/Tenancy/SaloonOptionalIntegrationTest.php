<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Saloon\OAuthAccount as BaseOAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;

class SaloonOptionalIntegrationTest extends TestCase
{
    public function testUnloadedSaloonDoesNotRegisterStorageOrPublishMigrations(): void
    {
        $this->assertFalse($this->app->providerIsLoaded(SaloonServiceProvider::class));
        $this->assertSame(BaseOAuthAccount::class, OAuthAccounts::accountModel());
        $this->assertNull($this->app->make(OAuthAccounts::class)->partition());
        $this->assertArrayNotHasKey('oauth_accounts', $this->app->make(TenantTablePolicyRegistrar::class)->policies());
        $this->assertSame([], ServiceProvider::pathsToPublish(group: 'tenancy-saloon-migrations'));
    }
}
