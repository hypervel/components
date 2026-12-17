<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantHttpRoutesAndGroupsTest;

use Closure;
use Hypervel\Auth\Authenticatable;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\CompiledRouteCollection;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Actions\EnterMaintenance;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Facades\Tenancy;
use Hypervel\Tenancy\Http\Middleware\CheckTenantMaintenance;
use Hypervel\Tenancy\Models\SessionHandoffToken;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantImpersonation;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\TenantSessionHandoff;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function base64_encode;
use function basename;
use function parse_url;
use function str_repeat;
use function strtolower;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
class TenantHttpRoutesAndGroupsTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'cache.default' => 'array',
            'auth.providers.users.model' => User::class,
            'auth.guards.portal' => [
                'driver' => 'session',
                'provider' => 'users',
            ],
            'auth.guards.landlord' => [
                'driver' => 'session',
                'provider' => 'users',
            ],
            'tenancy.resolvers.header.trust' => TrustedHeader::class,
            'tenancy.cors.allowed_role_pairs' => [
                ['origin' => 'app', 'target' => 'members'],
            ],
            'tenancy.surfaces.central' => ['central.test'],
            'tenancy.surfaces.landlord' => ['admin.platform.test'],
            'tenancy.roles.app' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'platform',
                'resolver' => 'domain',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.portal' => [
                'guard' => 'portal',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'domain',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.members' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.optional_path' => [
                'guard' => 'web',
                'requires_tenant' => false,
                'session' => null,
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.internal' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'header',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.api' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.central' => [
                'guard' => 'web',
                'requires_tenant' => false,
                'session' => 'platform',
                'resolver' => 'domain',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.landlord' => [
                'guard' => 'landlord',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'domain',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    protected function setUpInCoroutine(): void
    {
        Schema::create('http_group_test_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->timestamps();
        });
    }

    protected function defineRoutes(Router $router): void
    {
        $router->middleware(['web', 'tenant.app'])->group(function () use ($router): void {
            $router->get('/guest', InspectTenancyController::class);
            $router->post('/login', LoginUserController::class);
            $router->get('/dashboard', InspectTenancyController::class)->middleware('auth');
            $router->get('/status', InspectTenancyController::class)
                ->withoutMiddleware(CheckTenantMaintenance::class);
        });

        $router->middleware(['web', 'tenant.portal'])->group(function () use ($router): void {
            $router->get('/portal-guest', InspectTenancyController::class);
        });

        $router->middleware(['web', 'tenant.central'])->group(function () use ($router): void {
            $router->get('/central-home', InspectTenancyController::class);
        });

        $router->middleware(['web', 'tenant.landlord'])->group(function () use ($router): void {
            $router->get('/landlord-panel', InspectTenancyController::class);
        });

        $router->prefix('{tenant}')
            ->middleware(['web', 'tenant.members'])
            ->group(function () use ($router): void {
                Tenancy::corsRoutes();
                $router->post('/members-cors', InspectTenancyController::class);
            });

        $router->middleware('tenant.optional_path')
            ->get('/optional-path/{tenant?}', InspectTenancyController::class);

        $router->middleware('tenant.internal')
            ->get('/internal-rpc', InspectTenancyController::class);

        $router->middleware(['tenant.api', FakeTokenAuthMiddleware::class])
            ->get('/token-api', InspectTenancyController::class);

        $router->middleware(['web', 'tenancy.resolve:central', 'tenancy.access'])
            ->get('/direct-strict-access', InspectTenancyController::class);
    }

    public function testRegistersOneMiddlewareGroupPerConfiguredRole(): void
    {
        $groups = $this->app->make(Router::class)->getMiddlewareGroups();

        $this->assertSame([
            'tenancy.resolve:app',
            'tenancy.session',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.app']);

        $this->assertSame([
            'tenancy.resolve:members',
            'tenancy.cors',
            'tenancy.session',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.members']);

        $this->assertSame([
            'tenancy.resolve:internal',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.internal']);

        $this->assertSame([
            'tenancy.resolve:api',
            'tenancy.resolve-token',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.api']);

        $this->assertSame([
            'tenancy.resolve:central',
            'tenancy.session',
            'tenancy.access:optional',
            'tenancy.maintenance',
        ], $groups['tenant.central']);

        $this->assertSame([
            'tenancy.resolve:landlord',
            'tenancy.session',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.landlord']);
    }

    #[DefineEnvironment('configurePathLandlordRole')]
    public function testLandlordGroupOmitsPathCorsMiddleware(): void
    {
        $groups = $this->app->make(Router::class)->getMiddlewareGroups();

        $this->assertSame([
            'tenancy.resolve:landlord',
            'tenancy.session',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.landlord']);
    }

    #[DefineEnvironment('configureSharedSessionMode')]
    public function testSharedSessionModeOmitsSessionMiddlewareFromPlatformRoles(): void
    {
        $groups = $this->app->make(Router::class)->getMiddlewareGroups();

        $this->assertSame([
            'tenancy.resolve:app',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.app']);

        $this->assertSame([
            'tenancy.resolve:portal',
            'tenancy.session',
            'tenancy.require',
            'tenancy.access',
            'tenancy.maintenance',
        ], $groups['tenant.portal']);
    }

    #[DefineEnvironment('configureSharedSessionMode')]
    public function testXsrfCookieMatchesSessionCookieDomainAcrossSharedIsolatedAndCentralHosts(): void
    {
        $this->app->bind(PreventRequestForgery::class, EmittingPreventRequestForgery::class);

        $acme = $this->tenant('acme');
        $this->servingDomain($acme, 'acme.example.test', 'app', primary: true);
        $this->servingDomain($acme, 'portal.acme.test', 'portal', primary: true);

        $sessionCookieName = $this->app->make('config')->string('session.cookie');

        // Shared platform tenant host gets the shared platform cookie domain on both session and XSRF cookies.
        $sharedResponse = $this->get('http://acme.example.test/guest')->assertOk();
        $sharedSessionCookie = $sharedResponse->getCookie($sessionCookieName, decrypt: false);
        $sharedXsrfCookie = $sharedResponse->getCookie('XSRF-TOKEN', decrypt: false);
        $this->assertNotNull($sharedSessionCookie);
        $this->assertNotNull($sharedXsrfCookie);
        $this->assertSame('.example.test', $sharedSessionCookie->getDomain());
        $this->assertSame('.example.test', $sharedXsrfCookie->getDomain());
        $this->assertFalse($sharedXsrfCookie->isHttpOnly());

        // Isolated tenant host gets a host-only cookie (no Domain attribute) on both session and XSRF cookies.
        $isolatedResponse = $this->get('http://portal.acme.test/portal-guest')->assertOk();
        $isolatedSessionCookie = $isolatedResponse->getCookie($sessionCookieName, decrypt: false);
        $isolatedXsrfCookie = $isolatedResponse->getCookie('XSRF-TOKEN', decrypt: false);
        $this->assertNotNull($isolatedSessionCookie);
        $this->assertNotNull($isolatedXsrfCookie);
        $this->assertSame('', $isolatedSessionCookie->getDomain());
        $this->assertSame('', $isolatedXsrfCookie->getDomain());
        $this->assertStringNotContainsString('domain=', strtolower((string) $isolatedXsrfCookie));
        $this->assertFalse($isolatedXsrfCookie->isHttpOnly());

        // Central surface under shared platform session also matches the session cookie domain.
        $centralResponse = $this->get('http://central.test/central-home')->assertOk();
        $centralSessionCookie = $centralResponse->getCookie($sessionCookieName, decrypt: false);
        $centralXsrfCookie = $centralResponse->getCookie('XSRF-TOKEN', decrypt: false);
        $this->assertNotNull($centralSessionCookie);
        $this->assertNotNull($centralXsrfCookie);
        $this->assertSame('.example.test', $centralSessionCookie->getDomain());
        $this->assertSame('.example.test', $centralXsrfCookie->getDomain());
        $this->assertFalse($centralXsrfCookie->isHttpOnly());
    }

    protected function configureSharedSessionMode(Application $app): void
    {
        $app->make('config')->set([
            'tenancy.session.mode' => 'shared',
            'tenancy.session.platform_cookie_domain' => '.example.test',
        ]);
    }

    public function testDomainRoleGroupEnforcesGuestAccessMembershipSessionAndMaintenance(): void
    {
        $acme = $this->tenant('acme');
        $beta = $this->tenant('beta');
        $this->servingDomain($acme, 'acme.example.test', 'app', primary: true);
        $this->servingDomain($beta, 'beta.example.test', 'app', primary: true);

        $member = User::create(['email' => 'member@example.test']);
        $member->grantTenantAccess($acme);
        $outsider = User::create(['email' => 'outsider@example.test']);

        // Guest passes through guest route without auth.
        $this->getJson('http://acme.example.test/guest')
            ->assertOk()
            ->assertJson([
                'tenant_key' => $acme->id,
                'role' => 'app',
                'guard' => 'web',
            ]);

        // Guest login binds strict session to the resolved tenant.
        $this->postJson('http://acme.example.test/login', ['user_id' => $member->id])
            ->assertOk()
            ->assertJson(['tenant_key' => $acme->id, 'user_id' => $member->id]);

        // Authenticated member accesses protected route.
        $this->getJson('http://acme.example.test/dashboard')
            ->assertOk()
            ->assertJson(['tenant_key' => $acme->id, 'user_id' => $member->id]);

        // Stale cross-tenant session is rejected on another tenant host.
        $this->withoutExceptionHandling();

        try {
            $this->getJson('http://beta.example.test/guest');
            $this->fail('Expected stale cross-tenant session to fail.');
        } catch (TenantMismatchException) {
            $this->addToAssertionCount(1);
        } finally {
            $this->withExceptionHandling();
        }

        // Authenticated nonmember is denied.
        $this->actingAs($outsider)
            ->getJson('http://acme.example.test/dashboard')
            ->assertNotFound();

        // Maintenance returns 503 on ordinary routes, while excluded routes still respond.
        $this->app->make(EnterMaintenance::class)->handle($acme);

        $this->actingAs($member)
            ->getJson('http://acme.example.test/dashboard')
            ->assertStatus(503);

        $this->actingAs($member)
            ->getJson('http://acme.example.test/status')
            ->assertOk()
            ->assertJson(['tenant_key' => $acme->id]);
    }

    public function testOptionalCentralLandlordHeaderAndTokenRoleGroups(): void
    {
        $acme = $this->tenant('acme');
        $this->servingDomain($acme, 'acme.example.test', 'app', primary: true);
        $member = User::create(['email' => 'member@example.test']);
        $member->grantTenantAccess($acme);
        $landlord = $this->app->make(TenancyManager::class)->landlord();
        $member->grantTenantAccess($landlord);

        // Optional central role works with no tenant on its configured surface.
        $this->getJson('http://central.test/central-home')
            ->assertOk()
            ->assertJson(['tenant_key' => null, 'role' => 'central']);

        // Optional domain role still rejects an unlisted host rather than treating it as optional miss.
        $this->getJson('http://unknown.example.test/central-home')
            ->assertNotFound();

        // Direct tenancy.access stays strict without a tenant.
        $this->getJson('http://central.test/direct-strict-access')
            ->assertNotFound();

        // Landlord role resolves on its configured host and rejects other hosts.
        $this->actingAs($member, 'landlord')
            ->getJson('http://admin.platform.test/landlord-panel')
            ->assertOk()
            ->assertJson([
                'tenant_key' => Tenant::LANDLORD_KEY,
                'role' => 'landlord',
                'guard' => 'landlord',
            ]);

        $this->getJson('http://acme.example.test/landlord-panel')
            ->assertNotFound();

        // Header role group resolves statelessly.
        $this->withHeaders(['X-Tenant' => $acme->id])
            ->getJson('http://central.test/internal-rpc')
            ->assertOk()
            ->assertJson(['tenant_key' => $acme->id, 'role' => 'internal']);

        // Token role group authenticates first and resolves credential tenant.
        $this->app->instance(TokenTenantSource::class, new FixedTokenTenantSource($acme->id));
        FakeTokenAuthMiddleware::$user = $member;

        try {
            $this->getJson('http://central.test/token-api')
                ->assertOk()
                ->assertJson(['tenant_key' => $acme->id, 'role' => 'api', 'user_id' => $member->id]);
        } finally {
            FakeTokenAuthMiddleware::$user = null;
        }
    }

    #[DefineEnvironment('configureOptionalPathSurface')]
    public function testOptionalSurfaceRoleWithPathResolverStillRunsPathResolver(): void
    {
        $acme = $this->tenant('acme');

        // Without path parameter, optional path role passes with no tenant.
        $this->getJson('http://paths.test/optional-path')
            ->assertOk()
            ->assertJson(['tenant_key' => null, 'role' => 'optional_path']);

        // With valid path parameter on the configured surface, PathResolver still runs.
        $this->getJson('http://paths.test/optional-path/acme')
            ->assertOk()
            ->assertJson(['tenant_key' => $acme->id, 'role' => 'optional_path']);

        // With invalid path parameter, it rejects rather than turning into an optional miss.
        $this->getJson('http://paths.test/optional-path/missing-tenant')
            ->assertNotFound();
    }

    protected function configureOptionalPathSurface(Application $app): void
    {
        $app->make('config')->set('tenancy.surfaces.optional_path', ['paths.test']);
    }

    #[DataProvider('routeCachingModes')]
    public function testAutomaticCredentialRoutesWorkAcrossTwoServingHostsIncludingOptionalSurface(bool $cached): void
    {
        $acme = $this->tenant('acme');
        $this->servingDomain($acme, 'acme.example.test', 'app', primary: true);
        $this->servingDomain($acme, 'portal.acme.test', 'portal', primary: true);
        // Optional central surface also configured alongside serving tenant domain.
        $this->servingDomain($acme, 'central.test', 'app', primary: false);

        $member = User::create(['email' => 'member@example.test']);
        $member->grantTenantAccess($acme);
        $landlord = $this->app->make(TenancyManager::class)->landlord();
        $admin = User::create(['email' => 'admin@example.test']);
        $admin->grantTenantAccess($landlord);

        if ($cached) {
            $router = $this->app->make(Router::class);
            $router->setCompiledRoutes($router->getRoutes()->compile());
            $this->assertInstanceOf(CompiledRouteCollection::class, $router->getRoutes());
        }

        // Issue handoff from acme.example.test to central.test (which is also listed as an optional surface!).
        $this->actingAs($member, 'web');
        $tenancy = $this->app->make(TenancyManager::class);
        $handoff = $this->app->make(TenantSessionHandoff::class);
        $tenancy->establish(new ResolutionOutcome(
            $acme,
            'domain',
            $this->app->make(DomainRoleRegistry::class)->get('app'),
            $this->app->make(TenantRepository::class)->findByHostname('acme.example.test'),
        ));
        $handoffUrl = $handoff->issue('central.test', '/dashboard');
        $tenancy->forgetTenant();
        Auth::guard('web')->logout();

        $this->get($handoffUrl)
            ->assertRedirect('/dashboard');
        $this->assertSame($member->id, Auth::guard('web')->id());

        // Issue impersonation targeting second serving host on a different role & guard ('portal').
        $this->actingAs($admin, 'landlord');
        $tenancy->establish(new ResolutionOutcome(
            $landlord,
            'surface',
            $this->app->make(DomainRoleRegistry::class)->get('landlord'),
        ));
        $impersonation = $this->app->make(TenantImpersonation::class);
        $request = Request::create('https://admin.platform.test');
        $session = $this->app->make('session.store');
        $session->start();
        $request->setHypervelSession($session);
        RequestContext::set($request);
        $impersonationUrl = $impersonation->issue('portal.acme.test', $member, '/portal-home');
        RequestContext::forget();
        $tenancy->forgetTenant();
        Auth::guard('landlord')->logout();

        $this->get($impersonationUrl)
            ->assertRedirect('/');
        $this->assertSame($member->id, Auth::guard('portal')->id());
    }

    /**
     * Provide uncached and compiled route modes.
     *
     * @return iterable<string, array{bool}>
     */
    public static function routeCachingModes(): iterable
    {
        yield 'uncached' => [false];
        yield 'cached' => [true];
    }

    public function testAutomaticCredentialRoutesRejectUnknownAndSuspendedHostsWithoutClaimingToken(): void
    {
        $acme = $this->tenant('acme');
        $this->servingDomain($acme, 'acme.example.test', 'app', primary: true);
        $suspended = $this->tenant('suspended');
        $this->servingDomain($suspended, 'suspended.example.test', 'app', primary: true);
        $this->app->make(SuspendTenant::class)->handle($suspended);

        $member = User::create(['email' => 'member@example.test']);
        $member->grantTenantAccess($acme);
        $this->actingAs($member, 'web');

        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->establish(new ResolutionOutcome(
            $acme,
            'domain',
            $this->app->make(DomainRoleRegistry::class)->get('app'),
            $this->app->make(TenantRepository::class)->findByHostname('acme.example.test'),
        ));
        $url = $this->app->make(TenantSessionHandoff::class)->issue('acme.example.test', '/dashboard');
        $tenancy->forgetTenant();
        Auth::guard('web')->logout();

        $token = basename((string) parse_url($url, PHP_URL_PATH));

        $this->get("http://unknown.example.test/_tenancy/handoff/{$token}")
            ->assertNotFound();
        $this->get("http://central.test/_tenancy/handoff/{$token}")
            ->assertNotFound();
        $this->get("http://suspended.example.test/_tenancy/handoff/{$token}")
            ->assertNotFound();
        $this->get("http://admin.platform.test/_tenancy/handoff/{$token}")
            ->assertNotFound();

        $this->assertNull(SessionHandoffToken::query()->firstOrFail()->consumed_at);
    }

    public function testCorsRoutesSupportPreflightAndActualRequestsWithCachedRoutes(): void
    {
        $acme = $this->tenant('acme');
        $this->servingDomain($acme, 'acme.example.test', 'app', primary: true);

        $router = $this->app->make(Router::class);
        $router->setCompiledRoutes($router->getRoutes()->compile());
        $this->assertInstanceOf(CompiledRouteCollection::class, $router->getRoutes());

        $preflight = $this->call(
            'OPTIONS',
            'http://central.test/acme/members-cors',
            server: [
                'HTTP_ORIGIN' => 'http://acme.example.test',
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            ],
        );

        $preflight->assertNoContent();
        $this->assertSame(
            'http://acme.example.test',
            $preflight->headers->get('Access-Control-Allow-Origin'),
        );

        $actual = $this->call(
            'POST',
            'http://central.test/acme/members-cors',
            server: [
                'HTTP_ORIGIN' => 'http://acme.example.test',
            ],
        );

        $actual->assertOk();
        $this->assertSame(
            'http://acme.example.test',
            $actual->headers->get('Access-Control-Allow-Origin'),
        );
    }

    #[DefineEnvironment('disableAutomaticRoutes')]
    public function testIgnoreRoutesDisablesAutomaticRegistrationAndAllowsManualMounting(): void
    {
        $routes = $this->app->make(Router::class)->getRoutes();
        $routes->refreshNameLookups();

        $this->assertNull($routes->getByName(TenantSessionHandoff::ROUTE_NAME));
        $this->assertNull($routes->getByName(TenantImpersonation::ROUTE_NAME));

        Tenancy::routes([
            'prefix' => 'auth',
            'middleware' => ['web', 'tenancy.resolve-domain', 'tenancy.session'],
        ]);

        $routes->refreshNameLookups();
        $handoffRoute = $routes->getByName(TenantSessionHandoff::ROUTE_NAME);
        $impersonationRoute = $routes->getByName(TenantImpersonation::ROUTE_NAME);

        $this->assertNotNull($handoffRoute);
        $this->assertSame('auth/_tenancy/handoff/{token}', $handoffRoute->uri());
        $this->assertNotNull($impersonationRoute);
        $this->assertSame('auth/_tenancy/impersonation/{token}', $impersonationRoute->uri());
    }

    protected function configurePathLandlordRole(Application $app): void
    {
        $app->make('config')->set('tenancy.roles.landlord.resolver', 'path');
    }

    protected function disableAutomaticRoutes(Application $app): void
    {
        Tenancy::ignoreRoutes();
    }

    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    protected function servingDomain(
        Tenant $tenant,
        string $hostname,
        string $role,
        bool $primary = false,
    ): TenantDomain {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            function () use ($hostname, $role, $primary): TenantDomain {
                $factory = TenantDomain::factory()
                    ->verified()
                    ->validated()
                    ->activated()
                    ->type($role);

                if ($primary) {
                    $factory = $factory->primary();
                }

                return $factory->create(['domain' => $hostname]);
            },
        );
    }
}

class User extends Model implements AuthenticatableContract, HasTenantAccess
{
    use Authenticatable;
    use HasTenantAccessGrants;

    protected ?string $table = 'http_group_test_users';

    protected array $guarded = [];
}

class InspectTenancyController
{
    public function __invoke(Request $request, TenancyManager $tenancy): JsonResponse
    {
        return new JsonResponse([
            'tenant_key' => $tenancy->tenantKey(),
            'role' => $tenancy->currentRole()?->name,
            'guard' => Auth::getDefaultDriver(),
            'user_id' => $request->user()?->getAuthIdentifier(),
        ]);
    }
}

class LoginUserController
{
    public function __invoke(Request $request, TenancyManager $tenancy): JsonResponse
    {
        $user = User::query()->findOrFail($request->input('user_id'));
        Auth::guard('web')->login($user);

        return new JsonResponse([
            'tenant_key' => $tenancy->tenantKey(),
            'user_id' => $user->id,
        ]);
    }
}

class TrustedHeader implements TenantHeaderTrust
{
    public function trusts(Request $request, string $tenantKey): bool
    {
        return true;
    }
}

class FixedTokenTenantSource implements TokenTenantSource
{
    public function __construct(
        protected ?string $tenantKey,
    ) {
    }

    public function tenantKeyFromRequest(Request $request): ?string
    {
        return $this->tenantKey;
    }
}

class FakeTokenAuthMiddleware implements AuthenticatesRequests
{
    public static ?User $user = null;

    public function handle(Request $request, Closure $next): mixed
    {
        if (self::$user !== null) {
            Auth::guard('web')->setUser(self::$user);
        }

        return $next($request);
    }
}

class EmittingPreventRequestForgery extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
