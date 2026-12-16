<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantPushedAuthorizationRequest;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantSigningKey;
use Hypervel\Passport\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Passport\Passport;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;

class PassportConfigurationTest extends PassportTestCase
{
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationNamesTheRequiredCorrection(array $configuration, string $message): void
    {
        config($configuration);

        if (config()->enum('passport.tenancy.servers', TenancyMode::class) === TenancyMode::Tenant) {
            Passport::useSigningKeyModel(TenantSigningKey::class);
            Passport::usePushedAuthorizationRequestModel(TenantPushedAuthorizationRequest::class);
        }

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    /**
     * Cover the supported deployment boundaries without booting invalid database services.
     */
    public static function invalidConfigurations(): array
    {
        return [
            'separate credential database' => [['passport.connection' => 'other'], 'database.default'],
            'tenant server with files' => [['passport.tenancy.servers' => 'tenant'], 'passport.key_store=database'],
            'activation before snapshots expire' => [[
                'passport.tenancy.servers' => 'tenant', 'passport.key_store' => 'database',
                'passport.key_activation_delay' => 60, 'tenancy.cache.ttl' => 60,
            ], 'must exceed tenancy.cache.ttl'],
            'explicit tenant credential cache' => [[
                'passport.cache.store' => 'tenant-credentials',
                'cache.stores.tenant-credentials' => ['driver' => 'tenant', 'store' => 'file'],
            ], 'select a shared cache store'],
            'default tenant credential cache' => [[
                'passport.cache.store' => null, 'cache.default' => 'tenant-credentials',
                'cache.stores.tenant-credentials' => ['driver' => 'tenant', 'store' => 'file'],
            ], 'select a shared cache store'],
            'token-derived separate server' => [[
                'passport.tenancy.servers' => 'tenant', 'passport.key_store' => 'database',
                'tenancy.roles.machine' => [
                    'guard' => 'passport', 'requires_tenant' => true, 'session' => null,
                    'resolver' => 'token', 'port' => null, 'on_unresolved' => 'abort', 'canonical_default' => 'serve',
                ],
            ], 'must resolve its tenant before token validation'],
        ];
    }

    public function testStoreOnlyCredentialCacheIsAccepted(): void
    {
        config([
            'passport.cache' => ['store' => 'tenant-credentials'],
            'cache.stores.tenant-credentials' => ['driver' => 'tenant', 'store' => 'array'],
        ]);
        $policies = new TenantTablePolicyRegistrar($this->app->make('config'));

        $this->app->make(TenancyIntegration::class, ['tablePolicies' => $policies])->initialize();

        $this->assertArrayHasKey(Passport::token()->getTable(), $policies->policies());
    }

    public function testCredentialWithoutOwnershipConcernIsRejected(): void
    {
        Passport::useTokenModel(Token::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Passport model [' . Token::class . '] must implement');
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    public function testTenantServerRequiresTenantBoundSigningKeys(): void
    {
        config(['passport.tenancy.servers' => 'tenant', 'passport.key_store' => 'database']);
        Passport::usePushedAuthorizationRequestModel(TenantPushedAuthorizationRequest::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('TenantBoundPassportSigningKey');
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    public function testSharedServerRejectsTenantBoundSigningKeys(): void
    {
        Passport::useSigningKeyModel(TenantSigningKey::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Shared Passport servers require a server-owned signing key model without tenant scoping.');
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    public function testTenantClientsConfigRejectsSharedClientModel(): void
    {
        config(['passport.tenancy.clients' => 'tenant']);
        Passport::useClientModel(SharedClient::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('TenantBoundPassportClient');
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    public function testSharedClientsConfigRejectsTenantBoundClientModel(): void
    {
        config(['passport.tenancy.clients' => 'shared']);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('SharedPassportClient');
        $this->app->make(TenancyIntegration::class)->initialize();
    }
}
