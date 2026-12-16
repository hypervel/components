<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Oidc\Integrations\Tenancy\TenantOidcSettingsResolver;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

use function str_repeat;

class OidcSettingsTest extends TestCase
{
    use VerifiesDoubles;

    public function testSharedPolicyStaysGlobalWhileTenantServersUseTheirSnapshot(): void
    {
        $config = new Repository([
            'passport' => ['tenancy' => ['servers' => 'shared']],
            'oidc' => ['id_token_lifetime' => 300, 'scope_claims' => ['email' => ['email']], 'pairwise_secret' => str_repeat('s', 32)],
        ]);
        $tenant = new Tenant(['settings' => ['oidc' => ['id_token_lifetime' => 60, 'scope_claims' => ['profile' => ['name']]]]]);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenantOrFail')->times(2)->returns($tenant);
        $resolver = new TenantOidcSettingsResolver($config, $tenancy);
        $this->assertSame(300, $resolver->resolve()->idTokenLifetime);

        $config->set('passport.tenancy.servers', 'tenant');
        $settings = $resolver->resolve();
        $this->assertSame(60, $settings->idTokenLifetime);
        $this->assertSame(['profile' => ['name']], $settings->scopeClaims);
        $this->assertSame(str_repeat('s', 32), $settings->pairwiseSecret);

        $tenant->settings = ['oidc' => ['pairwise_secret' => null]];
        $settings = $resolver->resolve();
        $this->assertSame(str_repeat('s', 32), $settings->pairwiseSecret);
        $this->assertSame(300, $settings->idTokenLifetime);
    }

    #[TestWith(['0'])]
    #[TestWith(['123'])]
    public function testNumericScopeNamesRemainUsable(string $scope): void
    {
        $config = new Repository([
            'passport' => ['tenancy' => ['servers' => 'tenant']],
            'oidc' => ['id_token_lifetime' => 300, 'scope_claims' => [], 'pairwise_secret' => null],
        ]);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenantOrFail')->returns(new Tenant(['settings' => ['oidc' => ['scope_claims' => [$scope => ['name']]]]]));
        $settings = (new TenantOidcSettingsResolver($config, $tenancy))->resolve();

        $this->assertSame(['name'], $settings->claimsForScopes([$scope]));
    }

    #[TestWith(['invalid'])]
    #[TestWith([[600]])]
    #[TestWith([['id_token_lifetime' => '60']])]
    public function testInvalidTenantSettingsFailAtTheirConfigurationBoundary(mixed $settings): void
    {
        $config = new Repository([
            'passport' => ['tenancy' => ['servers' => 'tenant']],
            'oidc' => ['id_token_lifetime' => 300, 'scope_claims' => [], 'pairwise_secret' => null],
        ]);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenantOrFail')->returns(new Tenant(['settings' => ['oidc' => $settings]]));
        $this->expectException(MisconfigurationException::class);
        (new TenantOidcSettingsResolver($config, $tenancy))->resolve();
    }
}
