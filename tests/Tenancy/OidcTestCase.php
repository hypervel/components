<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\Oidc;
use Hypervel\Oidc\OidcServiceProvider;
use Hypervel\Passport\Passport;
use Hypervel\Tests\Passport\Tenancy\PassportTestCase;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\AuthCode;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\Client;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\ClientSession;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\DeviceCode;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\RefreshToken;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\RefreshTokenFamily;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\SharedClient;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\Token;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\User;

use function dirname;

abstract class OidcTestCase extends PassportTestCase
{
    protected bool $sharedClients = true;

    /**
     * Add the real identity provider to the existing Passport tenancy application.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), OidcServiceProvider::class];
    }

    /**
     * Compose application-owned models with identity metadata and credential context.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set([
            'auth.providers.users.model' => User::class,
            'passport.issuer' => 'https://issuer.example',
            'passport.tenancy.clients' => $this->sharedClients ? 'shared' : 'tenant',
            'tenancy.urls.origin_role' => null,
        ]);
        Passport::useClientModel($this->sharedClients ? SharedClient::class : Client::class);
        Passport::useAuthCodeModel(AuthCode::class);
        Passport::useDeviceCodeModel(DeviceCode::class);
        Passport::useTokenModel(Token::class);
        Passport::useRefreshTokenModel(RefreshToken::class);
        Passport::useRefreshTokenFamilyModel(RefreshTokenFamily::class);
        Oidc::useClientSessionModel(ClientSession::class);
        Passport::authorizationView(static fn (array $parameters): array => $parameters);
        Oidc::logoutView(static fn (): string => 'Confirm logout');
    }

    /**
     * Load OIDC's conditional migrations after Passport's migrations.
     */
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname(__DIR__, 2) . '/src/oidc/database/migrations');
    }
}
