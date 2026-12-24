<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Middleware\TrustHosts;
use Hypervel\Http\Request;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantUrlUnavailableException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantUrlGenerator;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;

use function ucfirst;

class TenantUrlGeneratorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Define the tenant URL test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.surfaces.central' => [
                'central.test',
                '2001:0DB8:0000:0000:0000:0000:0000:0001',
            ],
            'tenancy.roles.landlord.port' => 8443,
            'tenancy.roles.path_app' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.path_port' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'path',
                'port' => 8443,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    /**
     * Define tenant URL fixtures.
     */
    protected function defineRoutes(Router $router): void
    {
        $router->get('/restricted', fn () => '')->port(8443)->name('restricted');
        $router->get('/billing/{invoice}', fn () => '')
            ->name('billing.show');
        $router->get('/{tenant}/dashboard', fn () => '')
            ->name('tenant.dashboard');
        $router->get('/{tenant:id}/settings', fn () => '')
            ->name('tenant.settings');
        $router->get('/{tenant}/domains/{domain:domain}', fn () => '')
            ->name('tenant.domains.show');
        $router->get('/{tenant:forbidden}/forbidden', fn () => '')
            ->name('tenant.forbidden');
        $router->domain('app.acme.test')
            ->get('/domain-route', fn () => '')
            ->name('tenant.domain');
        $router->domain('other.test')
            ->get('/wrong-domain', fn () => '')
            ->name('tenant.wrong-domain');
        $router->domain('app.example.test')
            ->get('/{tenant}/path-domain', fn () => '')
            ->name('tenant.path-domain');
        $router->domain('wrong.example.test')
            ->get('/{tenant}/path-wrong-domain', fn () => '')
            ->name('tenant.path-wrong-domain');
        $router->domain('{tenant}.example.test')
            ->get('/domain-placeholder', fn () => '')
            ->name('tenant.domain-placeholder');
    }

    /**
     * Assert explicit tenant URLs use the role's serving primary domain.
     */
    public function testGeneratesExplicitTenantUrls(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');
        $this->app->make(TenancyManager::class)->setTenant($this->tenant('no-domain'));
        $generator = $this->app->make(TenantUrlGenerator::class);

        $this->assertSame(
            'https://app.acme.test/dashboard?tab=activity',
            $generator->url(
                $tenant,
                'app',
                '/dashboard?tab=activity',
            ),
        );
        $this->assertSame(
            'https://app.acme.test/billing/42',
            $generator->route(
                $tenant,
                'app',
                'billing.show',
                ['invoice' => 42],
            ),
        );
        $this->assertSame(
            '/billing/42',
            $generator->route(
                $tenant,
                'app',
                'billing.show',
                ['invoice' => 42],
                absolute: false,
            ),
        );
    }

    public function testExplicitUrlsSeeNewTenantsAndServingDomainsAfterCachedMisses(): void
    {
        $key = (string) Str::uuid7();
        $repository = $this->app->make(TenantRepository::class);
        $this->assertNull($repository->findByKey($key));
        $this->assertNull($repository->primaryHostname($key, 'app'));

        // Simulate creation on another server without clearing the local misses.
        config(['tenancy.cache.store' => 'worker-array']);
        $tenant = Tenant::factory()->create(['id' => $key]);
        $this->domain($tenant, 'app.acme.test');
        config(['tenancy.cache.store' => 'array']);

        $this->assertSame('https://app.acme.test/dashboard', tenant_url($key, 'app', '/dashboard'));
    }

    /**
     * Assert explicit tenant routes preserve native route parameter binding.
     */
    public function testAcceptsRouteNameEnumsAndSingleRoutableParameters(): void
    {
        $tenant = $this->tenant('acme');
        $domain = $this->domain($tenant, 'app.acme.test');

        $this->assertSame(
            'https://app.acme.test/acme/domains/app.acme.test',
            tenant_route(
                $tenant,
                'app',
                TenantRouteName::Domain,
                $domain,
            ),
        );
    }

    /**
     * Assert int-backed enums fail at the same boundary as native routes.
     */
    public function testRejectsIntegerBackedRouteNameEnum(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Attribute [name] expects a string backed enum.',
        );

        tenant_route(
            $tenant,
            'app',
            IntegerTenantRouteName::Domain,
        );
    }

    /**
     * Assert relative tenant routes still require the named serving surface.
     */
    #[Group('tenancy-security-invariant-url-origin-policy')]
    public function testRelativeTenantRoutesRequireServingSurface(): void
    {
        $tenant = $this->tenant('acme');

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage(
            "Tenant [{$tenant->id}] has no serving domain for role [app]",
        );

        $this->app->make(TenantUrlGenerator::class)->route(
            $tenant,
            'app',
            'billing.show',
            ['invoice' => 42],
            absolute: false,
        );
    }

    /**
     * Assert ambient routes resolve the current tenant at generation time.
     */
    public function testGeneratesAmbientTenantRoutesOutsideHttp(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertSame(
            'https://app.acme.test/billing/42',
            URL::route('billing.show', ['invoice' => 42]),
        );
    }

    /**
     * Assert ambient path tenancy fills the configured tenant parameter.
     */
    public function testGeneratesAmbientPathTenantRoutesOutsideHttp(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make('config')->set(
            'tenancy.urls.origin_role',
            null,
        );
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertStringEndsWith(
            "/{$tenant->slug}/dashboard",
            URL::route('tenant.dashboard'),
        );
        $this->assertStringEndsWith("/{$tenant->id}/settings", URL::route('tenant.settings'));
    }

    public function testExplicitRouteHonorsDomainlessPortAndRestoresTheOrigin(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');
        URL::useOrigin('https://original.test');
        try {
            $this->expectException(TenantUrlUnavailableException::class);
            $this->app->make(TenantUrlGenerator::class)->route($tenant, 'app', 'restricted');
        } finally {
            $this->assertSame('https://original.test', URL::getForcedOrigin());
            URL::useOrigin(null);
        }
    }

    /**
     * Assert ambient path routes support the virtual short-key binding.
     */
    public function testGeneratesAmbientShortKeyRoutesOutsideHttp(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make('config')->set([
            'tenancy.urls.origin_role' => null,
            'tenancy.resolvers.path.binding_field' => 'short_key',
        ]);
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertStringEndsWith(
            "/{$tenant->shortKey()}/dashboard",
            URL::route('tenant.dashboard'),
        );
    }

    /**
     * Assert an explicit coroutine origin wins over tenant policy.
     */
    public function testExplicitOriginOverridesAmbientTenantPolicy(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        URL::useOrigin('https://explicit.test');

        try {
            $this->assertSame(
                'https://explicit.test/billing/42',
                URL::route('billing.show', ['invoice' => 42]),
            );
        } finally {
            URL::useOrigin(null);
        }
    }

    /**
     * Assert path tenant parameters use the route's binding representation.
     */
    public function testFillsPathTenantParametersFromTheTargetTenant(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');
        $generator = $this->app->make(TenantUrlGenerator::class);

        $this->assertSame(
            "https://app.acme.test/{$tenant->slug}/dashboard",
            $generator->route(
                $tenant,
                'app',
                'tenant.dashboard',
            ),
        );
        $this->assertSame(
            "https://app.acme.test/{$tenant->id}/settings",
            $generator->route(
                $tenant,
                'app',
                'tenant.settings',
            ),
        );
    }

    public function testBuildsTenantRouteParametersWithoutAServingDomain(): void
    {
        $tenant = $this->tenant('acme');
        $generator = $this->app->make(TenantUrlGenerator::class);

        $parameters = $generator->routeParameters($tenant, 'tenant.settings', ['tab' => 'security']);

        $this->assertSame(['tab' => 'security', 'tenant' => $tenant->id], $parameters);
        $this->assertSame(
            "https://localhost/{$tenant->id}/settings?tab=security",
            URL::route('tenant.settings', $parameters),
        );
        $this->assertSame(
            ['tenant' => $tenant->slug],
            $generator->routeParameters($tenant, 'tenant.dashboard'),
        );
    }

    public function testGeneratesPathRoleNamedRoutesWithoutServingDomain(): void
    {
        $this->app->make('config')->set('app.url', 'https://app.example.test');
        $acme = $this->tenant('acme');
        $other = $this->tenant('other');

        // Central context (no current tenant): absolute and relative links.
        $this->assertSame(
            'https://app.example.test/acme/dashboard',
            tenant_route($acme, 'path_app', 'tenant.dashboard'),
        );
        $this->assertSame(
            '/acme/dashboard',
            tenant_route($acme, 'path_app', 'tenant.dashboard', absolute: false),
        );
        $this->assertSame(
            "https://app.example.test/{$acme->id}/settings?tab=billing",
            tenant_route($acme, 'path_app', 'tenant.settings', ['tab' => 'billing']),
        );

        // Background / different-tenant context still targets the explicit tenant.
        $this->app->make(TenancyManager::class)->setTenant($other);
        $this->assertSame(
            'https://app.example.test/acme/dashboard',
            tenant_route($acme, 'path_app', 'tenant.dashboard'),
        );
        $this->assertSame(
            'https://app.example.test:8443/acme/dashboard',
            tenant_route($acme, 'path_port', 'tenant.dashboard'),
        );

        // App URL non-default port is preserved when role port is unset.
        $this->app->make('config')->set('app.url', 'https://app.example.test:9443');
        $this->assertSame(
            'https://app.example.test:9443/acme/dashboard',
            tenant_route($acme, 'path_app', 'tenant.dashboard'),
        );

        // Explicit matching tenant parameter is accepted and normalized.
        $this->assertSame(
            'https://app.example.test:9443/acme/dashboard',
            tenant_route($acme, 'path_app', 'tenant.dashboard', ['tenant' => $acme]),
        );
        $this->assertSame(
            'https://app.example.test:9443/acme/dashboard',
            tenant_route($acme, 'path_app', 'tenant.dashboard', ['tenant' => 'acme']),
        );

        // Declared domain matching app.url host succeeds.
        $this->app->make('config')->set('app.url', 'https://app.example.test');
        $this->assertSame(
            'https://app.example.test/acme/path-domain',
            tenant_route($acme, 'path_app', 'tenant.path-domain'),
        );
    }

    public function testPathRoleRejectsRouteMissingTenantPlaceholder(): void
    {
        $acme = $this->tenant('acme');

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage('does not declare tenant path parameter [{tenant}]');

        tenant_route($acme, 'path_app', 'billing.show', ['invoice' => 42]);
    }

    public function testPathRoleRejectsConflictingExplicitTenantParameter(): void
    {
        $acme = $this->tenant('acme');
        $other = $this->tenant('other');

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage("Explicit route parameter [tenant] on route [tenant.dashboard] does not match target tenant [{$acme->id}]");

        tenant_route($acme, 'path_app', 'tenant.dashboard', ['tenant' => $other]);
    }

    public function testPathRoleRejectsConflictingExplicitTenantSlugAndInvalidAppOrigin(): void
    {
        $this->app->make('config')->set('app.url', 'https://app.example.test');
        $acme = $this->tenant('acme');
        $generator = $this->app->make(TenantUrlGenerator::class);

        $this->assertThrows(
            static fn () => $generator->routeParameters($acme, 'tenant.dashboard', ['tenant' => 'other']),
            TenantUrlUnavailableException::class,
            'Explicit route parameter [tenant]',
        );

        $this->assertThrows(
            static fn () => tenant_route($acme, 'path_app', 'tenant.path-wrong-domain'),
            TenantUrlUnavailableException::class,
            'declares origin',
        );

        $this->app->make('config')->set('app.url', 'not-a-valid-origin');

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage('The application URL has no valid hostname');

        tenant_route($acme, 'path_app', 'tenant.dashboard');
    }

    public function testDomainRoleStillFailsWithoutServingDomainEvenOnPathRoute(): void
    {
        $acme = $this->tenant('acme');

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage("Tenant [{$acme->id}] has no serving domain for role [app]");

        tenant_route($acme, 'app', 'tenant.dashboard');
    }

    public function testDomainOnlyTenantPlaceholderIsRejectedForPathRolesAndPreservedForDomainRoles(): void
    {
        $this->app->make('config')->set('app.url', 'https://acme.example.test');
        $acme = $this->tenant('acme');
        $this->domain($acme, 'shop.example.test');

        $this->assertThrows(
            static fn () => tenant_route($acme, 'path_app', 'tenant.domain-placeholder'),
            TenantUrlUnavailableException::class,
            'does not declare tenant path parameter [{tenant}]',
        );

        $this->assertSame(
            'https://shop.example.test/domain-placeholder',
            tenant_route($acme, 'app', 'tenant.domain-placeholder', ['tenant' => 'shop']),
        );
    }

    /**
     * Assert an unapproved route binding field explains the safe remedies.
     */
    public function testRejectsUnapprovedRouteBindingField(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Tenancy is misconfigured: tenant path binding field [forbidden] is not listed in [tenancy.resolvers.path.allowed_binding_fields]. Add it to that list, or use one of [id, slug, short_key].',
        );

        $this->app->make(TenantUrlGenerator::class)->route(
            $tenant,
            'app',
            'tenant.forbidden',
        );
    }

    /**
     * Assert matching declared domains are preserved as route contracts.
     */
    public function testAcceptsMatchingDeclaredRouteDomains(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');

        $this->assertSame(
            'https://app.acme.test/domain-route',
            $this->app->make(TenantUrlGenerator::class)->route(
                $tenant,
                'app',
                'tenant.domain',
            ),
        );
    }

    /**
     * Assert a declared domain cannot be rewritten to another tenant surface.
     */
    #[Group('tenancy-security-invariant-url-origin-policy')]
    public function testRejectsDeclaredRouteDomainMismatch(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage('Route [tenant.wrong-domain] declares origin');

        $this->app->make(TenantUrlGenerator::class)->route(
            $tenant,
            'app',
            'tenant.wrong-domain',
        );
    }

    /**
     * Assert the configured landlord surface is the canonical outbound hostname.
     */
    #[DefineEnvironment('withLandlordSurface')]
    #[Group('tenancy-security-invariant-url-origin-policy')]
    public function testUsesConfiguredLandlordSurfaceAsCanonicalOrigin(): void
    {
        $landlord = $this->app->make(TenancyManager::class)->landlord();

        $this->assertSame(
            'https://admin.test:8443/audit',
            $this->app->make(TenantUrlGenerator::class)->url(
                $landlord,
                'landlord',
                '/audit',
            ),
        );
    }

    /**
     * Assert ambient landlord routes use the same canonical origin.
     */
    #[DefineEnvironment('withLandlordSurface')]
    public function testGeneratesAmbientLandlordRoutesOutsideHttp(): void
    {
        $this->app->make(TenancyManager::class)->actAsLandlord();

        $this->assertSame(
            'https://admin.test:8443/billing/42',
            URL::route('billing.show', ['invoice' => 42]),
        );
    }

    /**
     * Assert landlord URL generation uses canonical IDNA spelling.
     */
    #[DefineEnvironment('withIdnLandlordSurface')]
    public function testNormalizesLandlordSurfaceForUrlGeneration(): void
    {
        $landlord = $this->app->make(TenancyManager::class)->landlord();

        $this->assertSame(
            'https://admin.xn--mnchen-3ya.de:8443/audit',
            $this->app->make(TenantUrlGenerator::class)->url(
                $landlord,
                'landlord',
                '/audit',
            ),
        );
    }

    /**
     * Assert landlord URL generation explains missing surface configuration.
     */
    public function testRejectsMissingLandlordSurfaceAtGenerationTime(): void
    {
        $landlord = $this->app->make(TenancyManager::class)->landlord();

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage('TENANCY_LANDLORD_HOSTNAMES');

        $this->app->make(TenantUrlGenerator::class)->url(
            $landlord,
            'landlord',
        );
    }

    /**
     * Assert landlord and customer roles cannot be mixed.
     */
    public function testRejectsTenantAndRoleSurfaceMismatch(): void
    {
        $tenant = $this->tenant('acme');

        $this->expectException(TenantUrlUnavailableException::class);
        $this->expectExceptionMessage(
            'Use the landlord role only with the landlord tenant',
        );

        $this->app->make(TenantUrlGenerator::class)->url(
            $tenant,
            'landlord',
        );
    }

    /**
     * Assert trusted hosts include only fixed or serving tenant surfaces.
     */
    public function testResolvesExactTrustedHostPatterns(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test');
        $hosts = $this->app->make(InspectableTrustHosts::class);

        $this->assertSame(
            ['^app\.acme\.test\.$'],
            $hosts->patterns(Request::create('https://app.acme.test.')),
        );

        $this->assertSame(
            ['^central\.test$'],
            $hosts->patterns(Request::create('https://central.test')),
        );
        $this->assertSame(
            ['^app\.acme\.test$'],
            $hosts->patterns(Request::create('https://app.acme.test')),
        );
        $this->assertSame(
            ['^\[2001\:db8\:\:1\]$'],
            $hosts->patterns(
                Request::create('https://[2001:db8::1]'),
            ),
        );
        $this->assertSame(
            ['^\[2001\:0db8\:0000\:0000\:0000\:0000\:0000\:0001\]$'],
            $hosts->patterns(
                Request::create(
                    'https://[2001:0db8:0000:0000:0000:0000:0000:0001]',
                ),
            ),
        );
        $this->assertSame(
            ['(?!)'],
            $hosts->patterns(Request::create('https://unknown.test')),
        );
    }

    /**
     * Configure the landlord surface.
     */
    protected function withLandlordSurface(Application $app): void
    {
        $app->make('config')->set(
            'tenancy.surfaces.landlord',
            ['admin.test'],
        );
    }

    /**
     * Configure an internationalized landlord surface.
     */
    protected function withIdnLandlordSurface(Application $app): void
    {
        $app->make('config')->set(
            'tenancy.surfaces.landlord',
            ['Admin.MÜNCHEN.DE.'],
        );
    }

    /**
     * Create an active tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Create a serving primary custom domain.
     */
    protected function domain(
        Tenant $tenant,
        string $hostname,
    ): TenantDomain {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->validated()
                ->activated()
                ->type('app')
                ->primary()
                ->create(['domain' => $hostname]),
        );
    }
}

class InspectableTrustHosts extends TrustHosts
{
    /**
     * Resolve trusted host patterns for inspection.
     *
     * @return list<string>
     */
    public function patterns(Request $request): array
    {
        return $this->resolveTrustedHostPatterns($request);
    }
}

enum TenantRouteName: string
{
    case Domain = 'tenant.domains.show';
}

enum IntegerTenantRouteName: int
{
    case Domain = 1;
}
