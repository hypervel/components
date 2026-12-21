<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Oidc\BackChannelLogoutDispatcher;
use Hypervel\Oidc\Bridge\IdTokenResponse;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Oidc\Integrations\Tenancy\Jobs\SendBackChannelLogout;
use Hypervel\Oidc\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantClientSession;
use Hypervel\Oidc\Integrations\Tenancy\TenantBackChannelLogoutDispatcher;
use Hypervel\Oidc\Integrations\Tenancy\TenantClientSessionRepository;
use Hypervel\Oidc\Integrations\Tenancy\TenantUserResolver;
use Hypervel\Oidc\UserResolver;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Passport;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Oidc\Tenancy\Fixtures\TenantUser;
use Hypervel\Tests\Oidc\Tenancy\Fixtures\User;
use PHPUnit\Framework\Attributes\TestWith;

use function array_key_exists;
use function array_map;
use function http_build_query;
use function parse_str;
use function parse_url;

class OidcFlowTest extends OidcTestCase
{
    /**
     * Use the documented shared-server middleware on the stock identity routes.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $config = $app->make('config');
        $config->set('oidc.middleware', ['tenancy.credential-tenant']);

        if (array_key_exists(0, $this->providedData())) {
            $config->set('passport.guard', $this->providedData()[0]);
        }
    }

    #[TestWith([null, 'tenancy.session'])]
    #[TestWith(['web', 'tenancy.session:web'])]
    public function testStockLogoutRoutesAttachConfiguredGuardSessionWithoutTenantAccess(?string $guard, string $expectedSessionMiddleware): void
    {
        $routes = $this->app->make(Router::class)->getRoutes();

        foreach (['oidc.logout', 'oidc.logout.confirm'] as $name) {
            $middleware = $routes->getByName($name)->gatherMiddleware();
            $this->assertContains($expectedSessionMiddleware, $middleware, "Route [{$name}] must verify the configured guard session.");
            $this->assertNotContains('tenancy.access', $middleware);
            $this->assertNotContains('tenancy.access:optional', $middleware);
            $this->assertNotContains('tenancy.maintenance', $middleware);
        }

        foreach (['oidc.userinfo', 'oidc.logout.store', 'oidc.discovery', 'oidc.discovery.path'] as $name) {
            $middleware = $routes->getByName($name)->gatherMiddleware();
            $this->assertNotContains($expectedSessionMiddleware, $middleware);
            $this->assertNotContains('tenancy.session', $middleware);
        }
    }

    public function testSharedClientRetainsParticipationInBothTenantsAndEndsOnlyItsBrowser(): void
    {
        Bus::fake();
        $tenancy = $this->app->make(TenancyManager::class);
        $tenants = [$this->tenant('first'), $this->tenant('second')];
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused', 'remember_token' => null]);
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('Shared', ['https://rp.example/callback']);
        $client->forceFill(['backchannel_logout_uri' => 'https://rp.example/logout'])->save();
        $this->actingAs($user, 'web');
        $codes = [];

        foreach ($tenants as $tenant) {
            $user->grantTenantAccess($tenant);
            $client->grantTenantAccess($tenant);
            $tenancy->setTenant($tenant);
            $codes[] = $this->authorize($client);
        }

        $tenancy->forgetTenant();
        $sessions = TenantClientSession::all();
        $this->assertCount(2, $sessions);
        $this->assertCount(1, $sessions->pluck('sid')->unique());
        $this->assertEqualsCanonicalizing(array_map(fn (Tenant $tenant): string => $tenant->id, $tenants), $sessions->pluck('tenant_id')->all());

        foreach ($codes as $code) {
            $tokens = $this->post('/oauth/token', [
                'grant_type' => 'authorization_code', 'client_id' => $client->id,
                'client_secret' => $client->plainSecret, 'redirect_uri' => 'https://rp.example/callback', 'code' => $code,
            ])->assertOk()->json();
            $this->assertNotEmpty($tokens['id_token']);
            $this->withToken($tokens['access_token'])->getJson(route('oidc.userinfo'))->assertOk()
                ->assertJsonPath('sub', $user->getOidcSubject('users'))->assertJsonPath('email', $user->email);
            $this->assertNull($tenancy->tenant());
            $this->flushHeaders();
        }

        $tenancy->setTenant($tenants[0]);
        $unrelated = TenantClientSession::factory()->create(['client_id' => $client->id, 'user_id' => $user->id]);
        $this->post('/oidc/logout/confirm')->assertOk();
        $this->assertSame($tenants[0]->id, $tenancy->tenantKey());
        $tenancy->forgetTenant();
        $this->assertSame([$unrelated->id], TenantClientSession::pluck('id')->all());
        Bus::assertDispatchedTimes(SendBackChannelLogout::class, 2);
    }

    /**
     * Resolve a custom ID-token response and browser session before providers boot.
     */
    protected function useEarlyCustomIdTokenResponse(Application $app): void
    {
        Passport::useAuthorizationServerResponseType($app->make(EarlyCustomIdTokenResponse::class));
        $app->make(BrowserSession::class);
    }

    #[DefineEnvironment('useEarlyCustomIdTokenResponse')]
    public function testTenantlessExchangeAndUserInfoResolveATenantOwnedUserThroughItsRecordedProvider(): void
    {
        $this->assertInstanceOf(EarlyCustomIdTokenResponse::class, Passport::$authorizationServerResponseType);
        $this->assertInstanceOf(TenantUserResolver::class, $this->app->make(UserResolver::class));
        $this->assertInstanceOf(TenantClientSessionRepository::class, $this->app->make(ClientSessionRepository::class));
        $this->assertInstanceOf(TenantBackChannelLogoutDispatcher::class, $this->app->make(BackChannelLogoutDispatcher::class));

        Schema::table('users', static function (Blueprint $table): void {
            $table->tenantUuid();
        });
        config([
            'auth.providers.staff' => ['driver' => 'eloquent', 'model' => TenantUser::class],
            'auth.guards.web.provider' => 'staff',
        ]);
        $tenancy = $this->app->make(TenancyManager::class);
        $owner = $this->tenant('owner');
        $tenancy->setTenant($owner);
        $user = TenantUser::create(['name' => 'Taylor', 'email' => 'staff@example.com', 'password' => 'unused']);
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('Shared', ['https://rp.example/callback']);
        $client->grantTenantAccess($owner);
        $this->actingAs($user, 'web');
        $code = $this->authorize($client);
        $tenancy->forgetTenant();

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'redirect_uri' => 'https://rp.example/callback', 'code' => $code,
        ])->assertOk()->json();
        $this->assertNotEmpty($tokens['id_token']);
        $this->withToken($tokens['access_token'])->getJson(route('oidc.userinfo'))->assertOk()
            ->assertJsonPath('sub', $user->getOidcSubject('staff'))->assertJsonPath('email', $user->email);
        $this->assertNull($tenancy->tenant());
    }

    /**
     * Preserve the encrypted continuity cookie between tenant authorization requests.
     */
    protected function authorize(Client $client): string
    {
        $pending = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client->id, 'redirect_uri' => 'https://rp.example/callback',
            'response_type' => 'code', 'scope' => 'openid email',
        ]))->assertOk()->json('authToken');
        $approval = $this->post('/oauth/authorize/consent', ['auth_token' => $pending])->assertRedirect();
        $name = $this->app->make(BrowserSession::class)->cookieName('web');

        if (($cookie = $approval->getCookie($name, decrypt: false)) !== null) {
            $this->withUnencryptedCookie($name, $cookie->getValue());
        }

        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $parameters);

        return $parameters['code'];
    }
}

class EarlyCustomIdTokenResponse extends IdTokenResponse
{
}
