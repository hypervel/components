<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Request;
use Hypervel\Passport\ApiTokenCookieFactory;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Passport\Http\Controllers\TransientTokenController;
use Hypervel\Passport\Http\Middleware\CreateFreshApiToken;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\TokenResolver;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\TestWith;

class PassportAuthenticationTest extends PassportTestCase
{
    /**
     * Enable independent user and credential caches and a token-selected user role.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        if (($this->providedData()[0] ?? null) === 'application callback') {
            Passport::authenticateAccessTokensUsing(static fn (): bool => false);
        }
        $app->make('config')->set([
            'tenancy.cache.store' => 'file',
            'tenancy.urls.origin_role' => null,
            'auth.providers.users.cache.enabled' => true,
            'auth.providers.users.cache.store' => 'file',
            'session.domain' => '.example.test',
            'tenancy.roles.token-user' => [
                'guard' => 'passport', 'requires_tenant' => true, 'session' => null,
                'resolver' => 'token', 'port' => null, 'on_unresolved' => 'abort', 'canonical_default' => 'serve',
            ],
        ]);
    }

    /**
     * Register authenticated user endpoints with both tenant-resolution orders.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();
        $tenancy = $this->app->make(TenancyManager::class);
        $user = static fn (Request $request): array => [
            'user' => $request->user()->getAuthIdentifier(), 'tenant' => $tenancy->tenantKey(),
        ];
        Route::get('/user', $user)->middleware(['auth:passport', 'tenancy.access']);
        Route::get('/token-user', $user)->middleware([
            'tenancy.resolve:token-user', 'auth:passport', 'tenancy.resolve-token', 'tenancy.access',
        ]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPersonalTokensAuthenticateOnlyTheirOwnerWithAndWithoutCaching(bool $cached): void
    {
        config(['passport.cache.enabled' => $cached]);
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($owner);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $grants = $this->app->make(TenantAccessGrantManager::class);
        $grants->grant($user, $owner);
        $grants->grant($user, $other);
        $this->app->make(ClientRepository::class)->createPersonalAccessGrantClient('Personal', 'users');
        $token = $user->createToken('API');
        $this->withToken($token->accessToken)->getJson('/user')->assertOk()->assertJsonPath('tenant', $owner->id);
        $events = [];
        Event::listen(CrossTenantTokenAttempt::class, function (CrossTenantTokenAttempt $event) use (&$events): void {
            $events[] = $event;
        });
        $tenancy->setTenant($other);
        $this->withToken($token->accessToken)->getJson('/user')->assertUnauthorized();
        $this->assertCount(1, $events);
        $this->assertSame($owner->id, $events[0]->tokenTenantKey);
        $tenancy->forgetTenant();
        $this->withToken($token->accessToken)->getJson('/token-user')->assertOk()
            ->assertJsonPath('user', $user->id)->assertJsonPath('tenant', $owner->id);

        if ($cached) {
            $queries = 0;
            DB::listen(static function () use (&$queries): void {
                ++$queries;
            });
            $this->withToken($token->accessToken)->getJson('/token-user')->assertOk();
            $this->assertSame(0, $queries);
        }

        $grants->revoke($user, $owner);
        $this->withToken($token->accessToken)->getJson('/token-user')->assertNotFound();
        $grants->grant($user, $owner);
        $this->withToken($token->accessToken)->getJson('/token-user')->assertOk();

        $tenancy->forTenant($owner, fn () => $token->token->revoke());
        $this->withToken($token->accessToken)->getJson('/token-user')->assertUnauthorized();
    }

    public function testFactoryCookiesCannotCrossTenantsOrResolveATenantFromTheCookie(): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($owner);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $grants = $this->app->make(TenantAccessGrantManager::class);
        $grants->grant($user, $owner);
        $grants->grant($user, $other);
        $cookie = $this->app->make(ApiTokenCookieFactory::class)->make($user->id, 'csrf', 'web');
        $this->withCredentials()->withCookie(Passport::cookie(), $cookie->getValue())->withHeader('X-CSRF-TOKEN', 'csrf');
        $this->getJson('/user')->assertOk()->assertJsonPath('user', $user->id);
        $tenancy->setTenant($other);
        $this->getJson('/user')->assertUnauthorized();
        $tenancy->setTenant($owner);
        Route::get('/cookie-source', fn (Request $request): array => [
            'tenant' => $this->app->make(TokenResolver::class)->resolve($request)->tenant?->getKey(),
        ])->middleware('auth:passport');
        $this->getJson('/cookie-source')->assertOk()->assertExactJson(['tenant' => null]);
    }

    #[TestWith(['landlord'])]
    #[TestWith(['suspended'])]
    #[TestWith(['application callback'])]
    public function testTokenResolutionRejectsTenantsAndCredentialsThatCannotSelectTheRequest(string $reason): void
    {
        $owner = $reason === 'landlord' ? Tenant::findOrFail(Tenant::LANDLORD_KEY) : $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($owner);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $this->app->make(TenantAccessGrantManager::class)->grant($user, $owner);
        $this->app->make(ClientRepository::class)->createPersonalAccessGrantClient('Personal', 'users');
        $token = $user->createToken('API');
        if ($reason === 'suspended') {
            $this->app->make(SuspendTenant::class)->handle($owner);
        }
        $tenancy->forgetTenant();
        $events = [];
        Event::listen(CrossTenantTokenAttempt::class, static function (CrossTenantTokenAttempt $event) use (&$events): void {
            $events[] = $event;
        });
        $this->withToken($token->accessToken)->getJson('/token-user')->assertUnauthorized();
        $this->assertNull($tenancy->tenantKey());
        $this->assertCount($reason === 'landlord' ? 1 : 0, $events);
    }

    public function testMidRequestScopeSwitchesInvalidateBearerUserAndClientCaches(): void
    {
        config(['passport.cache.enabled' => false]);
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($owner);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $user->grantTenantAccess($owner);
        $user->grantTenantAccess($other);
        $client = $this->app->make(ClientRepository::class)->createPersonalAccessGrantClient('Personal', 'users');
        $token = $user->createToken('API')->accessToken;

        /** @var TokenGuard $guard */
        $guard = $this->app->make(AuthFactory::class)->guard('passport');
        $servers = $this->app->make(ServerFactory::class);
        $request = Request::create('/user', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        RequestContext::set($request);

        $this->assertSame($user->id, $guard->user()?->getAuthIdentifier());
        $this->assertTrue($guard->hasUser());
        $this->assertSame($client->id, $guard->client()?->id);
        $this->assertSame($client->id, $servers->validateAuthenticatedRequest($request)->getAttribute('oauth_client_id'));
        $this->assertNull($servers->authenticationError($request));

        // Switching to another tenant on the same request must invalidate all three caches.
        $tenancy->setTenant($other);
        $this->assertFalse($guard->hasUser());
        $this->assertNull($guard->user());
        $this->assertNull($guard->client());
        $this->assertThrows(
            static fn () => $servers->validateAuthenticatedRequest($request),
            OAuthServerException::class,
        );
        $this->assertInstanceOf(OAuthServerException::class, $servers->authenticationError($request));

        // Switching back to the owning tenant ignores the other tenant's cached failure and re-authenticates.
        $tenancy->setTenant($owner);
        $this->assertNull($servers->authenticationError($request));
        $this->assertSame($user->id, $guard->user()?->getAuthIdentifier());
        $this->assertSame($client->id, $guard->client()?->id);

        // Clearing tenant context outside a token role must also fail closed on the same request.
        $tenancy->forgetTenant();
        $this->assertFalse($guard->hasUser());
        $this->assertNull($guard->user());
        $this->assertNull($guard->client());
        $this->assertThrows(
            static fn () => $servers->validateAuthenticatedRequest($request),
            OAuthServerException::class,
        );

        // Token-role discovery seeds ownerScope so transitioning into the owning tenant hits cache with zero queries.
        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('token-user'));
        $this->assertSame($user->id, $guard->user()?->getAuthIdentifier());
        $this->assertSame($client->id, $guard->client()?->id);

        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            ++$queries;
        });
        $tenancy->setTenant($owner);
        $this->assertTrue($guard->hasUser());
        $this->assertSame($user->id, $guard->user()?->getAuthIdentifier());
        $this->assertSame($client->id, $guard->client()?->id);
        $this->assertSame($client->id, $servers->validateAuthenticatedRequest($request)->getAttribute('oauth_client_id'));
        $this->assertSame(0, $queries);
    }

    public function testCreateFreshApiTokenAndTransientRefreshRejectNonMembers(): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $user->grantTenantAccess($owner);

        Route::get('/fresh-cookie', static fn (): string => 'ok')
            ->middleware(['web', CreateFreshApiToken::class . ':web']);
        Route::post('/direct-token-refresh', [TransientTokenController::class, 'refresh'])
            ->middleware(['web', 'auth:web']);

        $this->actingAs($user, 'web');

        $tenancy->setTenant($owner);
        $this->get('/fresh-cookie')->assertOk()->assertCookie(Passport::cookie());
        $this->post('/direct-token-refresh')->assertOk()->assertCookie(Passport::cookie());

        $tenancy->setTenant($other);
        $this->get('/fresh-cookie')->assertOk()->assertCookieMissing(Passport::cookie());
        $this->post('/direct-token-refresh')->assertForbidden()->assertCookieMissing(Passport::cookie());
    }
}
