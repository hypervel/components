<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Request;
use Hypervel\Passport\Bridge\ClientRepository as BridgeClientRepository;
use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Http\Controllers\AccessTokenController;
use Hypervel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Routing\Router;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;

use function http_build_query;
use function Hypervel\Coroutine\parallel;
use function in_array;
use function usleep;

class PassportTenantServersTest extends PassportTestCase
{
    /**
     * Resolve tenant paths before Passport chooses its server and signing key.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set([
            'app.force_https' => true,
            'passport.tenancy.servers' => 'tenant',
            'tenancy.urls.origin_role' => null,
            'passport.key_store' => 'database',
            'passport.path' => '{tenant}/oauth',
            'passport.middleware' => ['tenancy.resolve:oauth', 'tenancy.require'],
            'cache.default' => 'file',
            'tenancy.roles.oauth' => [
                'guard' => 'web', 'requires_tenant' => true, 'session' => null,
                'resolver' => 'path', 'port' => null, 'on_unresolved' => 'abort', 'canonical_default' => 'serve',
            ],
            'tenancy.roles.machine' => [
                'guard' => 'passport', 'requires_tenant' => true, 'session' => null,
                'resolver' => 'path', 'port' => null, 'on_unresolved' => 'abort', 'canonical_default' => 'serve',
            ],
        ]);
    }

    public function testEachTenantServerCanApproveTheSameRegistration(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $clients = $this->app->make(ClientRepository::class);
        $bridge = $this->app->make(BridgeClientRepository::class);
        $identifier = $clients->createStatelessAuthorizationCodeGrantClient('Reports', ['https://reports.example.com/callback']);
        $keys = [];

        foreach (['first', 'second'] as $slug) {
            $tenant = $this->tenant($slug);
            $keys[] = $tenancy->forTenant($tenant, function () use ($clients, $bridge, $identifier, $tenant): string {
                $entity = $bridge->persistClientEntity($bridge->getClientEntity($identifier));
                $client = $clients->findActive($identifier);
                $this->assertSame($tenant->id, $client->tenant_id);
                $this->assertSame($client->getKey(), $entity->getIdentifier());

                return $entity->getIdentifier();
            });
        }

        $this->assertNotSame(...$keys);
    }

    public function testTenantEndpointsUseTheirOwnIssuerKeysAndDeviceUrls(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $keys = $this->app->make(SigningKeyRepository::class);
        $clients = $this->app->make(ClientRepository::class);
        $settings = $this->app->make(TenantSettings::class);
        $tokens = [];
        $tenants = [];

        foreach (['first', 'second'] as $slug) {
            $tenant = $this->tenant($slug);
            $tenants[$slug] = $tenant;
            $settings->set($tenant, 'passport', [
                'issuer' => "https://localhost/{$slug}",
                'client_credentials_tokens_expire_in' => 'PT1H',
                'scopes' => ['read' => 'Read resources'],
            ]);
            [$key, $client, $device] = $tenancy->forTenant($tenant->id, fn (): array => [
                $keys->create(2048),
                $clients->createClientCredentialsGrantClient('App'),
                $clients->createDeviceAuthorizationGrantClient('Device'),
            ]);
            $response = $this->post('/' . $slug . '/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $client->id,
                'client_secret' => $client->plainSecret,
                'scope' => 'read',
            ])->assertOk();
            $tokens[$slug] = $response->json('access_token');
            $claims = JWT::decode($tokens[$slug], new Key($key->public_key, 'RS256'));
            $this->assertSame("https://localhost/{$slug}", $claims->iss);
            $this->assertSame(['read'], $claims->scopes);
            $this->assertEqualsWithDelta(3600, $response->json('expires_in'), 1);
            $response = $this->post('/' . $slug . '/oauth/device/code', [
                'client_id' => $device->id, 'client_secret' => $device->plainSecret,
            ])->assertOk();
            $this->assertSame("https://localhost/{$slug}/oauth/device", $response->json('verification_uri'));
        }

        Route::get('/{tenant}/machine', fn (): array => ['tenant' => $tenancy->tenant()?->getTenantIdentifier()])->middleware([
            'tenancy.resolve:machine', 'tenancy.require', EnsureClientIsResourceOwner::class,
        ]);
        $this->withToken($tokens['first'])->getJson('/first/machine')->assertOk()->assertJsonPath('tenant', 'first');
        $this->withToken($tokens['first'])->getJson('/second/machine')->assertUnauthorized();
        $this->withToken($tokens['second'])->getJson('/second/machine')->assertOk()->assertJsonPath('tenant', 'second');
        $replacement = $tenancy->forTenant($tenants['first']->id, fn () => $keys->rotate(2048));
        $this->travelTo($replacement->activates_at->addSecond());
        $this->withToken($tokens['first'])->getJson('/first/machine')->assertOk()->assertJsonPath('tenant', 'first');
        $this->withToken($tokens['first'])->getJson('/second/machine')->assertUnauthorized();
        Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])->middleware('tenancy.require');
        $this->postJson('/oauth/token')->assertNotFound();
        $this->assertNull($tenancy->tenantKey());
    }

    public function testConcurrentTenantsKeepTheirSettingsKeysAndAuthenticatedUsers(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $keys = $this->app->make(SigningKeyRepository::class);
        $servers = $this->app->make(ServerFactory::class);
        $guard = $this->app->make(AuthFactory::class)->guard('passport');
        $tasks = [];
        $expected = [];

        foreach (['first', 'second'] as $slug) {
            $tenant = $this->tenant($slug);
            $issuer = "https://localhost/{$slug}";
            $this->app->make(TenantSettings::class)->set($tenant, 'passport.issuer', $issuer);
            $user = User::create(['name' => $slug, 'email' => "{$slug}@example.test", 'password' => 'unused']);
            $this->app->make(TenantAccessGrantManager::class)->grant($user, $tenant);
            [$key, $token] = $tenancy->forTenant($tenant->id, function () use ($keys, $user): array {
                $key = $keys->create(2048);
                $this->app->make(ClientRepository::class)->createPersonalAccessGrantClient('Personal', 'users');

                return [$key, $user->createToken('API')->accessToken];
            });
            $expected[] = [$user->id, $tenant->id, $issuer, ParsedKey::fromPublicKey($key->public_key)->getKeyId()];
            $tasks[] = static function () use ($tenant, $token, $tenancy, $guard, $servers): array {
                $tenancy->setTenantByKey($tenant->id);
                RequestContext::set(Request::create('/api/user', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));
                $guard->user();
                $servers->entry();
                usleep(5000);

                return [
                    $guard->user()?->getAuthIdentifier(),
                    $guard->token()?->getAttribute('tenant_id'),
                    $servers->entry()->settings->issuer,
                    $servers->entry()->signingKey(CarbonImmutable::now())->getKeyId(),
                ];
            };
        }

        $this->assertSame($expected, parallel($tasks));
        $this->assertNull($tenancy->tenantKey());
    }

    /**
     * Configure an explicit Passport web guard before routes register.
     */
    protected function useExplicitPassportGuard(Application $app): void
    {
        $app->make('config')->set('passport.guard', 'web');
    }

    #[DefineEnvironment('useExplicitPassportGuard')]
    public function testStockWebRoutesAttachSessionGuardAndOptionalAccessExceptAccountSwitch(): void
    {
        $router = $this->app->make(Router::class);
        $routes = $router->getRoutes();

        foreach ([
            'passport.authorizations.authorize',
            'passport.authorizations.resume',
            'passport.device',
            'passport.authorizations.account.switch',
            'passport.token.refresh',
            'passport.authorizations.approve',
            'passport.authorizations.deny',
            'passport.authorizations.account.continue',
            'passport.device.authorizations.authorize',
            'passport.device.authorizations.approve',
            'passport.device.authorizations.deny',
        ] as $name) {
            $middleware = $routes->getByName($name)->gatherMiddleware();
            $this->assertContains('tenancy.session:web', $middleware, "Route [{$name}] must verify the configured guard session.");
            $shouldRequireAccess = ! in_array($name, [
                'passport.authorizations.authorize',
                'passport.authorizations.resume',
                'passport.device',
                'passport.authorizations.account.switch',
            ], true);
            $this->assertSame(
                $shouldRequireAccess,
                in_array('tenancy.access:optional', $middleware, true),
                "Route [{$name}] access middleware mismatch.",
            );
        }
    }

    public function testStockRoutesDenyNonMembersOnAuthenticatedEndpointsButAllowAccountSwitch(): void
    {
        Passport::authorizationView(static fn (array $parameters): array => $parameters);
        Passport::accountSelectionView(static fn (array $parameters): array => $parameters);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $keys = $this->app->make(SigningKeyRepository::class);
        $clients = $this->app->make(ClientRepository::class);

        $secondClient = $tenancy->forTenant($second, static function () use ($keys, $clients) {
            $keys->create(2048);

            return $clients->createAuthorizationCodeGrantClient('Second App', ['https://app.example/callback']);
        });

        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused', 'remember_token' => null]);
        $user->grantTenantAccess($first);
        $this->actingAs($user, 'web');

        // Authenticated endpoints enforce tenant access via tenancy.access:optional.
        $this->post('/second/oauth/token/refresh')->assertNotFound();

        $selection = $this->get('/second/oauth/authorize?' . http_build_query([
            'client_id' => $secondClient->id,
            'redirect_uri' => $secondClient->redirect_uris[0],
            'response_type' => 'code',
            'prompt' => 'select_account',
        ]))->assertOk()->json();

        $this->post('/second/oauth/authorize/account/continue', ['auth_token' => $selection['authToken']])
            ->assertNotFound();

        // Account switch deliberately omits tenancy.access so non-members can sign out cleanly.
        $switch = $this->post('/second/oauth/authorize/account/switch', ['auth_token' => $selection['authToken']])
            ->assertRedirect();
        $this->assertStringContainsString('/second/oauth/authorize/resume/', $switch->headers->get('Location'));
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function testPathServerDiscoveryResolvesEachTenantRejectsUnknownAndKeepsCachedRouteParity(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $keys = $this->app->make(SigningKeyRepository::class);
        $settings = $this->app->make(TenantSettings::class);

        foreach (['first', 'second'] as $slug) {
            $tenant = $this->tenant($slug);
            $settings->set($tenant, 'passport.issuer', "https://localhost/{$slug}");
            $tenancy->forTenant($tenant, fn () => $keys->create(2048));
        }

        $assertDiscovery = function (): void {
            foreach (['first', 'second'] as $slug) {
                $this->getJson("https://localhost/.well-known/oauth-authorization-server/{$slug}")
                    ->assertOk()
                    ->assertHeader('ETag')
                    ->assertJsonPath('issuer', "https://localhost/{$slug}")
                    ->assertJsonPath('authorization_endpoint', "https://localhost/{$slug}/oauth/authorize")
                    ->assertJsonPath('token_endpoint', "https://localhost/{$slug}/oauth/token")
                    ->assertJsonPath('jwks_uri', "https://localhost/{$slug}/oauth/jwks");
            }

            $this->getJson('https://localhost/.well-known/oauth-authorization-server/first/extra')->assertNotFound();
            $this->getJson('https://localhost/.well-known/oauth-authorization-server/unknown')->assertNotFound();
            $this->getJson('https://localhost/.well-known/oauth-authorization-server')->assertNotFound();
        };

        $assertDiscovery();

        // Compile the route collection to verify cached-route parity for path-resolved discovery.
        $router = $this->app->make(Router::class);
        $router->setCompiledRoutes($router->getRoutes()->compile());

        $assertDiscovery();
    }
}
