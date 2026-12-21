<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\Oidc;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\Events\CrossTenantSessionAttempt;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Oidc\Tenancy\Fixtures\User;
use PHPUnit\Framework\Attributes\TestWith;

use function base64_decode;
use function explode;
use function http_build_query;
use function json_decode;
use function openssl_verify;
use function parse_str;
use function parse_url;
use function strtr;

class OidcTenantServersTest extends OidcTestCase
{
    protected bool $sharedClients = false;

    protected bool $mountPathOidcRoutes = false;

    /**
     * Keep identity settings and signing keys with each resolved tenant server.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $pathBased = $this->mountPathOidcRoutes || ($this->providedData()[0] ?? false) === true;

        $config = $app->make('config');
        $config->set([
            'app.force_https' => true,
            'passport.tenancy.servers' => 'tenant',
            'passport.key_store' => 'database',
            'cache.default' => 'file',
            'passport.middleware' => ['tenancy.resolve:oauth', 'tenancy.require'],
            'oidc.middleware' => $pathBased ? [] : ['tenancy.resolve:oauth', 'tenancy.require'],
            'tenancy.roles.oauth' => [
                'guard' => 'web', 'requires_tenant' => true,
                'session' => $config->nullableString('tenancy.roles.oauth.session', null),
                'resolver' => $pathBased ? 'path' : 'domain', 'port' => null,
                'on_unresolved' => 'abort', 'canonical_default' => 'serve',
            ],
        ]);

        if ($pathBased) {
            Oidc::ignoreRoutes();
            $config->set([
                'passport.path' => '{tenant}/oauth',
            ]);
        }
    }

    /**
     * Enable isolated tenant sessions on the OAuth role for logout verification tests.
     */
    protected function useIsolatedOauthSessions(Application $app): void
    {
        $app->make('config')->set([
            'passport.guard' => 'web',
            'tenancy.roles.oauth.session' => 'isolated',
        ]);
    }

    /**
     * Mount path-based OIDC routes with a distinct approving guard and isolated sessions.
     */
    protected function usePathOidcWithDistinctApprovingGuard(Application $app): void
    {
        $this->mountPathOidcRoutes = true;
        $app->make('config')->set([
            'auth.guards.staff' => ['driver' => 'session', 'provider' => 'users'],
            'passport.guard' => 'staff',
            'tenancy.roles.oauth.session' => 'isolated',
        ]);
    }

    /**
     * Mount OIDC's package-owned routes under the path-resolved tenant prefix.
     */
    protected function defineRoutes(Router $router): void
    {
        if (! $this->mountPathOidcRoutes && ($this->providedData()[0] ?? false) !== true) {
            return;
        }

        Route::prefix('{tenant}')
            ->middleware(['tenancy.resolve:oauth', 'tenancy.require'])
            ->group(static function (): void {
                Oidc::routes();
            });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDiscoveryAndIdentityIssuanceUseTheSelectedServersPolicyAndKeys(bool $pathBased): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $settings = $this->app->make(TenantSettings::class);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $this->actingAs($user, 'web');

        foreach (['first' => 60, 'second' => 90] as $slug => $lifetime) {
            $tenant = $this->tenant($slug);
            $issuer = $pathBased ? 'https://localhost/' . $slug : 'https://' . $slug . '.example';
            $settings->set($tenant, 'passport.issuer', $issuer);
            $settings->set($tenant, 'oidc', ['id_token_lifetime' => $lifetime, 'scope_claims' => ['email' => ['email']]]);
            $tenancy->setTenantByKey($tenant->id);
            $this->app->make(TenantAccessGrantManager::class)->grant($user, $tenant);
            $key = $this->app->make(SigningKeyRepository::class)->create(2048);
            $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://rp.example/callback']);

            if (! $pathBased) {
                TenantDomain::factory()->verified()->validated()->activated()->type('oauth')
                    ->create(['domain' => $slug . '.example']);
            }

            $tenancy->forgetTenant();

            $this->getJson($issuer . '/.well-known/openid-configuration')->assertOk()
                ->assertJsonPath('issuer', $issuer)
                ->assertJsonPath('userinfo_endpoint', $issuer . '/oidc/userinfo')
                ->assertJsonPath('end_session_endpoint', $issuer . '/oidc/logout');
            $pending = $this->get($issuer . '/oauth/authorize?' . http_build_query([
                'client_id' => $client->id, 'redirect_uri' => 'https://rp.example/callback', 'response_type' => 'code', 'scope' => 'openid email',
            ]))->assertOk()->json('authToken');
            $approval = $this->post($issuer . '/oauth/authorize/consent', ['auth_token' => $pending])->assertRedirect();
            parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $parameters);
            $tokens = $this->post($issuer . '/oauth/token', [
                'grant_type' => 'authorization_code', 'client_id' => $client->id, 'client_secret' => $client->plainSecret,
                'redirect_uri' => 'https://rp.example/callback', 'code' => $parameters['code'],
            ])->assertOk()->json();
            [$header, $payload, $signature] = explode('.', $tokens['id_token']);
            $decode = static fn (string $value): string => base64_decode(strtr($value, '-_', '+/'), true);
            $this->assertSame(1, openssl_verify($header . '.' . $payload, $decode($signature), $key->public_key, OPENSSL_ALGO_SHA256));
            $claims = json_decode($decode($payload), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($issuer, $claims['iss']);
            $this->assertSame($client->id, $claims['aud']);
            $this->assertSame($lifetime, $claims['exp'] - $claims['iat']);
            $this->getJson($issuer . '/oidc/userinfo', ['Authorization' => 'Bearer ' . $tokens['access_token']])
                ->assertOk()->assertJsonPath('sub', $claims['sub'])->assertJsonPath('email', $user->email);
            $tenancy->forgetTenant();
        }
    }

    #[DefineEnvironment('useIsolatedOauthSessions')]
    public function testTenantServerLogoutAllowsNonMemberSignOutAndInvalidatesCrossTenantSession(): void
    {
        Event::fake([CrossTenantSessionAttempt::class]);
        $tenancy = $this->app->make(TenancyManager::class);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused', 'remember_token' => null]);
        $user->grantTenantAccess($first);

        foreach (['first' => $first, 'second' => $second] as $slug => $tenant) {
            $tenancy->forTenant($tenant, static function () use ($slug): void {
                TenantDomain::factory()->verified()->validated()->activated()->type('oauth')
                    ->create(['domain' => $slug . '.example']);
            });
        }

        // Bind the authenticated session to the first tenant, then replay that binding on the second tenant.
        $this->actingAs($user, 'web')
            ->get('https://first.example/oidc/logout')
            ->assertOk()
            ->assertSee('Confirm logout')
            ->assertSessionHas('_tenancy.binding.v1.web', $first->id);

        $mismatch = $this->actingAs($user, 'web')
            ->withSession(['_tenancy.binding.v1.web' => $first->id])
            ->get('https://second.example/oidc/logout')
            ->assertStatus(500);

        $this->assertInstanceOf(TenantMismatchException::class, $mismatch->exception);
        Event::assertDispatched(CrossTenantSessionAttempt::class, static fn (CrossTenantSessionAttempt $event): bool => $event->guard === 'web'
            && $event->boundTenantKey === $first->id
            && $event->currentTenantKey === $second->id);
        $this->assertTrue(Auth::guard('web')->guest());

        // A user whose membership was revoked on the second tenant can still complete logout there.
        $this->actingAs($user, 'web')
            ->withSession(['_tenancy.binding.v1.web' => $second->id])
            ->post('https://second.example/oidc/logout/confirm')
            ->assertOk();
        $this->assertTrue(Auth::guard('web')->guest());
    }

    #[DefineEnvironment('usePathOidcWithDistinctApprovingGuard')]
    public function testMountedPathOidcRoutesVerifyApprovingGuardSessionAndKeepCachedRouteParity(): void
    {
        Event::fake([CrossTenantSessionAttempt::class]);
        $router = $this->app->make(Router::class);
        $routes = $router->getRoutes();

        foreach (['oidc.logout', 'oidc.logout.confirm'] as $name) {
            $middleware = $routes->getByName($name)->gatherMiddleware();
            $this->assertContains('tenancy.session:staff', $middleware);
            $this->assertNotContains('tenancy.session', $middleware);
        }

        // Compile routes to verify cached-route parity on path-mounted OIDC endpoints.
        $router->setCompiledRoutes($routes->compile());

        $tenancy = $this->app->make(TenancyManager::class);
        $settings = $this->app->make(TenantSettings::class);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $settings->set($first, 'passport.issuer', 'https://localhost/first');
        $tenancy->forTenant($first, fn () => $this->app->make(SigningKeyRepository::class)->create(2048));
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused', 'remember_token' => null]);
        $user->grantTenantAccess($first);

        $this->getJson('https://localhost/first/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://localhost/first')
            ->assertJsonPath('end_session_endpoint', 'https://localhost/first/oidc/logout');

        // Keep the role's web guard unauthenticated while verifying the separate staff approving guard.
        $this->assertTrue(Auth::guard('web')->guest());
        $this->actingAs($user, 'staff')
            ->get('https://localhost/first/oidc/logout')
            ->assertOk()
            ->assertSee('Confirm logout')
            ->assertSessionHas('_tenancy.binding.v1.staff', $first->id);

        $mismatch = $this->actingAs($user, 'staff')
            ->withSession(['_tenancy.binding.v1.staff' => $first->id])
            ->get('https://localhost/second/oidc/logout')
            ->assertStatus(500);

        $this->assertInstanceOf(TenantMismatchException::class, $mismatch->exception);
        Event::assertDispatched(CrossTenantSessionAttempt::class, static fn (CrossTenantSessionAttempt $event): bool => $event->guard === 'staff'
            && $event->boundTenantKey === $first->id
            && $event->currentTenantKey === $second->id);
        $this->assertTrue(Auth::guard('staff')->guest());

        // Non-member on the second tenant can still complete logout on the staff guard.
        $this->actingAs($user, 'staff')
            ->withSession(['_tenancy.binding.v1.staff' => $second->id])
            ->post('https://localhost/second/oidc/logout/confirm')
            ->assertOk();
        $this->assertTrue(Auth::guard('staff')->guest());
    }
}
