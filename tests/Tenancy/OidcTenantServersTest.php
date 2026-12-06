<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Middleware\FrameGuard;
use Hypervel\Http\Middleware\SetCacheHeaders;
use Hypervel\Oidc\Http\Controllers\DiscoveryController;
use Hypervel\Oidc\Http\Controllers\LogoutController;
use Hypervel\Oidc\Http\Controllers\UserInfoController;
use Hypervel\Oidc\Oidc;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Passport;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\User;
use Hypervel\Tests\Tenancy\Fixtures\Passport\PushedAuthorizationRequest;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SigningKey;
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

    /**
     * Keep identity settings and signing keys with each resolved tenant server.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        Passport::useSigningKeyModel(SigningKey::class);
        Passport::usePushedAuthorizationRequestModel(PushedAuthorizationRequest::class);
        $app->make('config')->set([
            'app.force_https' => true,
            'tenancy.passport.servers' => 'tenant',
            'passport.key_store' => 'database',
            'cache.default' => 'file',
            'passport.middleware' => ['tenancy.resolve:oauth', 'tenancy.require'],
            'oidc.middleware' => ['tenancy.resolve:oauth', 'tenancy.require'],
            'tenancy.roles.oauth' => [
                'guard' => 'web', 'requires_tenant' => true, 'session' => null,
                'resolver' => $this->providedData()[0] ? 'path' : 'domain', 'port' => null,
                'on_unresolved' => 'abort', 'canonical_default' => 'serve',
            ],
        ]);

        if ($this->providedData()[0]) {
            Oidc::ignoreRoutes();
            $app->make('config')->set([
                'passport.path' => '{tenant}/oauth',
            ]);
        }
    }

    /**
     * Mount the documented path-based provider routes outside the automatic web group.
     */
    protected function defineRoutes(Router $router): void
    {
        if (! $this->providedData()[0]) {
            return;
        }

        Route::prefix('{tenant}')->middleware(['tenancy.resolve:oauth', 'tenancy.require'])->group(function (): void {
            Route::get('/.well-known/openid-configuration', DiscoveryController::class)
                ->middleware(SetCacheHeaders::using('etag'))->name('oidc.discovery.path');

            Route::prefix('oidc')->name('oidc.')->group(function (): void {
                Route::match(['GET', 'POST'], '/userinfo', UserInfoController::class)->name('userinfo');
                Route::post('/logout', [LogoutController::class, 'store'])->name('logout.store');

                Route::middleware(['web', FrameGuard::class])->group(function (): void {
                    Route::get('/logout', [LogoutController::class, 'show'])->block()->name('logout');
                    Route::post('/logout/confirm', [LogoutController::class, 'confirm'])->block()->name('logout.confirm');
                });
            });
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
}
