<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Passport\Passport;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PassportServers;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;
use Hypervel\Tests\Tenancy\Fixtures\Passport\PushedAuthorizationRequest;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SigningKey;
use PHPUnit\Framework\Attributes\DataProvider;

class PassportConfigurationTest extends PassportTestCase
{
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationNamesTheRequiredCorrection(array $configuration, string $message): void
    {
        config($configuration);
        Passport::useSigningKeyModel(SigningKey::class);

        if (config()->enum('tenancy.passport.servers', PassportServers::class) === PassportServers::Tenant) {
            Passport::usePushedAuthorizationRequestModel(PushedAuthorizationRequest::class);
        }

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->app->make(PassportIntegration::class)->initialize();
    }

    /**
     * Cover the supported deployment boundaries without booting invalid database services.
     */
    public static function invalidConfigurations(): array
    {
        return [
            'separate credential database' => [['passport.connection' => 'other'], 'database.default'],
            'tenant server with files' => [['tenancy.passport.servers' => 'tenant'], 'passport.key_store=database'],
            'activation before snapshots expire' => [[
                'tenancy.passport.servers' => 'tenant', 'passport.key_store' => 'database',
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
                'tenancy.passport.servers' => 'tenant', 'passport.key_store' => 'database',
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

        $this->app->make(PassportIntegration::class, ['tablePolicies' => $policies])->initialize();

        $this->assertArrayHasKey(Passport::token()->getTable(), $policies->policies());
    }

    public function testCredentialWithoutOwnershipConcernIsRejected(): void
    {
        Passport::useTokenModel(Token::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Passport model [' . Token::class . '] must implement');
        $this->app->make(PassportIntegration::class)->initialize();
    }

    public function testTenantServerRequiresTenantBoundSigningKeys(): void
    {
        config(['tenancy.passport.servers' => 'tenant', 'passport.key_store' => 'database']);
        Passport::usePushedAuthorizationRequestModel(PushedAuthorizationRequest::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('TenantBoundPassportSigningKey');
        $this->app->make(PassportIntegration::class)->initialize();
    }
}
