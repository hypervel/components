<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Http;

use Hypervel\Contracts\Auth\Access\Gate as GateContract;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Telescope\Telescope;
use Hypervel\Tests\Telescope\FeatureTestCase;

class AuthorizationTest extends FeatureTestCase
{
    public function testCleanTelescopeInstallationDeniesAccessByDefault(): void
    {
        $this->post('/telescope/telescope-api/requests')
            ->assertStatus(403);
    }

    public function testCleanTelescopeInstallationDeniesAccessByDefaultForAnyAuthUser(): void
    {
        $this->actingAs(new Authenticated);

        $this->post('/telescope/telescope-api/requests')
            ->assertStatus(403);
    }

    public function testLocalAccessDoesNotRequireACallback(): void
    {
        $this->app->instance('env', 'local');
        $this->post('/telescope/telescope-api/requests')->assertSuccessful();
    }

    public function testGateDeniesGuests(): void
    {
        Telescope::auth(fn (): bool => $this->app->make(GateContract::class)->check('viewTelescope'));

        $this->app->make(GateContract::class)
            ->define('viewTelescope', function ($user) {
                return false;
            });

        $this->post('/telescope/telescope-api/requests')
            ->assertStatus(403);
    }

    public function testAuthenticatedUserGetsAuthorizedByGate(): void
    {
        $this->actingAs(new Authenticated);

        Telescope::auth(fn (): bool => $this->app->make(GateContract::class)->check('viewTelescope'));

        $this->app->make(GateContract::class)
            ->define('viewTelescope', function (Authenticatable $user) {
                return $user->getAuthIdentifier() === 'telescope-test';
            });

        $this->post('/telescope/telescope-api/requests')
            ->assertStatus(200);
    }

    public function testGuestsCanBeAuthorized(): void
    {
        Telescope::auth(fn (): bool => $this->app->make(GateContract::class)->check('viewTelescope'));

        $this->app->make(GateContract::class)
            ->define('viewTelescope', function (?Authenticatable $user) {
                return true;
            });

        $this->post('/telescope/telescope-api/requests')
            ->assertStatus(200);
    }

    public function testUnauthorizedRequests(): void
    {
        Telescope::auth(function () {
            return false;
        });

        $this->get('/telescope/telescope-api/requests')
            ->assertStatus(403);
    }

    public function testAuthorizedRequests(): void
    {
        Telescope::auth(function () {
            return true;
        });

        $this->post('/telescope/telescope-api/requests')
            ->assertSuccessful();
    }
}

class Authenticated implements Authenticatable
{
    public function getAuthIdentifierName(): string
    {
        return 'Telescope Test';
    }

    public function getAuthIdentifier(): string
    {
        return 'telescope-test';
    }

    public function getAuthPassword(): string
    {
        return 'secret';
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    /**
     * Set the remember token.
     */
    public function setRememberToken(?string $value): void
    {
    }

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}
