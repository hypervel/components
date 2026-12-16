<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Passport\Http\Controllers\ClientRegistrationController;
use Hypervel\Passport\Integrations\Tenancy\Http\Middleware\AllowCredentialTenant;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tests\Passport\Tenancy\Fixtures\TenantUser;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\TestWith;

class PassportCentralEndpointsTest extends PassportTestCase
{
    /**
     * Exercise shared registration with a Passport default guard.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set([
            'auth.defaults.guard' => 'passport',
            'auth.guards.passport' => ['driver' => 'passport', 'provider' => 'users'],
            'passport.tenancy.clients' => 'shared',
            'tenancy.urls.origin_role' => null,
        ]);

        if ($this->providedData()[0] ?? false) {
            $app->make('config')->set(['auth.providers.users.model' => TenantUser::class, 'auth.passwords' => []]);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSharedRegistrationChecksTheProvisioningProviderBeforeLoadingItsUser(bool $tenantOwned): void
    {
        Passport::tokensCan([Passport::REGISTRATION_SCOPE => 'Register clients']);
        Route::post('/register-client', [ClientRegistrationController::class, 'store'])
            ->middleware(['throttle:passport-central', AllowCredentialTenant::class]);
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);

        if ($tenantOwned) {
            Schema::table('users', static fn (Blueprint $table) => $table->tenantUuid());
        }

        $class = $tenantOwned ? TenantUser::class : User::class;
        $user = $class::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $grants = $this->app->make(TenantAccessGrantManager::class);

        if (! $tenantOwned) {
            $grants->grant($user, $tenant);
        }

        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createPersonalAccessGrantClient('Provisioning', 'users');
        $client->grantTenantAccess($tenant);
        $token = $user->createToken('Provisioning', [Passport::REGISTRATION_SCOPE])->accessToken;
        $tenancy->forgetTenant();
        $response = $this->withToken($token)->postJson('/register-client', ['redirect_uris' => ['https://app.example/callback']]);

        if ($tenantOwned) {
            $response->assertBadRequest()->assertJsonPath('error', 'invalid_client_metadata')
                ->assertJsonPath('error_description', 'Register with this user through a tenant-resolved endpoint.');
            $this->assertSame(1, SharedClient::count());
        } else {
            $response->assertCreated();
            $this->assertSame($user->id, SharedClient::findOrFail($response->json('client_id'))->owner_id);
        }

        $this->assertNull($tenancy->tenantKey());
    }

    public function testReplacingTheRequestCannotReuseCentralCredentialPermission(): void
    {
        $tenant = $this->tenant('owner');
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Machine');
        $client->grantTenantAccess($tenant);
        $token = $this->app->make(TenancyManager::class)->forTenant($tenant, fn () => $this->post('/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->id, 'client_secret' => $client->plainSecret,
        ])->assertOk()->json('access_token'));
        $servers = $this->app->make(ServerFactory::class);
        /** @var TokenGuard $guard */
        $guard = $this->app->make(AuthFactory::class)->guard('passport');
        $request = Request::create('/shared', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        RequestContext::set($request);

        // An earlier rejection before AllowCredentialTenant runs must not poison the request cache.
        $this->assertNull($guard->client());
        $this->assertThrows(
            static fn () => $servers->validateAuthenticatedRequest($request),
            OAuthServerException::class,
        );

        $this->app->make(AllowCredentialTenant::class)->handle($request, function (Request $request) use ($servers, $guard, $client): void {
            $this->assertSame($client->id, $servers->validateAuthenticatedRequest($request)->getAttribute('oauth_client_id'));
            $this->assertSame($client->id, $guard->client()?->id);
        });

        $replacement = Request::create('/ordinary', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        RequestContext::set($replacement);
        $this->expectException(OAuthServerException::class);
        $servers->validateAuthenticatedRequest($replacement);
    }
}
