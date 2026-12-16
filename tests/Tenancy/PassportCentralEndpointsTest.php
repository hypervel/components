<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Http\Controllers\ClientRegistrationController;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Integrations\Passport\Http\Middleware\AllowCredentialTenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SharedClient;
use Hypervel\Tests\Tenancy\Fixtures\Passport\TenantUser;
use Hypervel\Tests\Tenancy\Fixtures\Passport\User;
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
        Passport::useClientModel(SharedClient::class);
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
        $request = Request::create('/shared', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        RequestContext::set($request);
        $this->app->make(AllowCredentialTenant::class)->handle($request, function (Request $request) use ($servers, $client): void {
            $this->assertSame($client->id, $servers->validateAuthenticatedRequest($request)->getAttribute('oauth_client_id'));
        });

        $replacement = Request::create('/ordinary', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        RequestContext::set($replacement);
        $this->expectException(OAuthServerException::class);
        $servers->validateAuthenticatedRequest($replacement);
    }
}
