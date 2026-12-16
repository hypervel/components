<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\Oidc;
use Hypervel\Oidc\OidcServiceProvider;
use Hypervel\Passport\Passport;
use Hypervel\Tests\Oidc\Tenancy\Fixtures\User;
use Hypervel\Tests\Passport\Tenancy\PassportTestCase;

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
     * Configure OIDC tenancy defaults and test views.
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
        Passport::authorizationView(static fn (array $parameters): array => $parameters);
        Oidc::logoutView(static fn (): string => 'Confirm logout');
    }

    /**
     * Load OIDC's conditional migrations after Passport's migrations.
     */
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname(__DIR__, 3) . '/src/oidc/database/migrations');
    }
}
