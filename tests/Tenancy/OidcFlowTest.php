<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Integrations\Oidc\Jobs\SendBackChannelLogout;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\ClientSession;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\TenantUser;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\User;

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
        $app->make('config')->set('oidc.middleware', ['tenancy.credential-tenant']);
    }

    public function testSharedClientRetainsParticipationInBothTenantsAndEndsOnlyItsBrowser(): void
    {
        Bus::fake();
        $tenancy = $this->app->make(TenancyManager::class);
        $grants = $this->app->make(TenantAccessGrantManager::class);
        $tenants = [$this->tenant('first'), $this->tenant('second')];
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('Shared', ['https://rp.example/callback']);
        $client->forceFill(['backchannel_logout_uri' => 'https://rp.example/logout'])->save();
        $this->actingAs($user, 'web');
        $codes = [];

        foreach ($tenants as $tenant) {
            $grants->grant($user, $tenant);
            $grants->grant($client, $tenant);
            $tenancy->setTenant($tenant);
            $codes[] = $this->authorize($client);
        }

        $tenancy->forgetTenant();
        $sessions = ClientSession::all();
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
        $unrelated = ClientSession::factory()->create(['client_id' => $client->id, 'user_id' => $user->id]);
        $this->post('/oidc/logout/confirm')->assertOk();
        $this->assertSame($tenants[0]->id, $tenancy->tenantKey());
        $tenancy->forgetTenant();
        $this->assertSame([$unrelated->id], ClientSession::pluck('id')->all());
        Bus::assertDispatchedTimes(SendBackChannelLogout::class, 2);
    }

    public function testTenantlessExchangeAndUserInfoResolveATenantOwnedUserThroughItsRecordedProvider(): void
    {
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
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('Shared', ['https://rp.example/callback']);
        $this->app->make(TenantAccessGrantManager::class)->grant($client, $owner);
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
