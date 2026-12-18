<?php

declare(strict_types=1);

namespace Hypervel\Tests\Head\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadServiceProvider;
use Hypervel\Head\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Head\Tags\Canonical;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

class CanonicalTenancyIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    private bool $registerHeadFirst = false;

    protected function getPackageProviders(Application $app): array
    {
        return $this->registerHeadFirst
            ? [
                HeadServiceProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ]
            : [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                HeadServiceProvider::class,
            ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.url' => 'http://central.example.test',
            'tenancy.cache.store' => 'array',
            'tenancy.surfaces.central' => ['central.example.test', 'localhost', '127.0.0.1'],
            'tenancy.surfaces.landlord' => ['control.landlord.test'],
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
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'platform',
                'resolver' => 'domain',
                'port' => 8443,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.path_app' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'platform',
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.landlord.port' => 9443,
        ]);
    }

    public function testPrimaryDomainReusesResolutionWithoutPrimaryHostnameLookup(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('primaryHostname')->never();
        $this->rebindRepository($repository);

        $tenant = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1', 'acme');
        $role = $this->app->make(DomainRoleRegistry::class)->get('app');
        $this->app->make(TenancyManager::class)->establish(new ResolutionOutcome(
            $tenant,
            'domain',
            $role,
            new DomainRecord(
                'acme.example.test',
                $tenant->getTenantKey(),
                'app',
                true,
                DomainCanonicalBehavior::Serve,
            ),
        ));

        $request = Request::create('http://acme.example.test/docs/?utm_source=email');

        $this->assertSame('https://acme.example.test/docs', Canonical::make()->render($request));
        $this->assertSame('http://acme.example.test/docs/', Canonical::make(forceHttps: false, trailingSlash: true)->render($request));
        $this->assertSame('https://acme.example.test/pricing?plan=pro#annual', Canonical::make('/pricing?plan=pro#annual')->render($request));
    }

    public function testServedAliasResolvesPrimaryDomainPerTenantAndRoleLazily(): void
    {
        $acme = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1', 'acme');
        $beta = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d2', 'beta');
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('primaryHostname')
            ->times(1)
            ->with($acme->getTenantKey(), 'app')
            ->returns('acme.example.test');
        $repository->expects('primaryHostname')
            ->times(1)
            ->with($acme->getTenantKey(), 'portal')
            ->returns('portal.acme.example.test');
        $repository->expects('primaryHostname')
            ->times(1)
            ->with($beta->getTenantKey(), 'app')
            ->returns('beta.example.test');
        $this->rebindRepository($repository);

        $tenancy = $this->app->make(TenancyManager::class);
        $roles = $this->app->make(DomainRoleRegistry::class);

        $tenancy->establish(new ResolutionOutcome(
            $acme,
            'domain',
            $roles->get('app'),
            new DomainRecord('alias.acme.test', $acme->getTenantKey(), 'app', false, DomainCanonicalBehavior::Serve),
        ));

        // Pages without a canonical tag or with an explicit absolute URL do not look up the primary domain.
        $this->assertStringNotContainsString('rel="canonical"', Head::toHtml());
        $this->assertSame(
            'https://external.example.test/post',
            Canonical::make('https://external.example.test/post/')->render(Request::create('https://alias.acme.test/post')),
        );
        $this->assertSame(
            'https://acme.example.test/reports',
            Canonical::make()->render(Request::create('http://alias.acme.test/reports?ref=1')),
        );

        // Switching to the tenant's portal role uses that role's primary domain and port.
        $tenancy->establish(new ResolutionOutcome(
            $acme,
            'domain',
            $roles->get('portal'),
            new DomainRecord('alias-portal.acme.test', $acme->getTenantKey(), 'portal', false, DomainCanonicalBehavior::Serve),
        ));
        $this->assertSame(
            'https://portal.acme.example.test:8443/invoices?status=open',
            Canonical::make('/invoices?status=open')->render(Request::create('http://alias-portal.acme.test:8443/invoices')),
        );

        // A second tenant resolves its own primary domain.
        $tenancy->establish(new ResolutionOutcome(
            $beta,
            'domain',
            $roles->get('app'),
            new DomainRecord('alias.beta.test', $beta->getTenantKey(), 'app', false, DomainCanonicalBehavior::Serve),
        ));
        $this->assertSame(
            'https://beta.example.test/reports',
            Canonical::make()->render(Request::create('http://alias.beta.test/reports')),
        );
    }

    public function testAppOriginResolverOverridesAndReturningNullPreservesRequestOrigin(): void
    {
        $acme = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1', 'acme');
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('primaryHostname')
            ->times(1)
            ->with($acme->getTenantKey(), 'app')
            ->returns('acme.example.test');
        $this->rebindRepository($repository);

        $roles = $this->app->make(DomainRoleRegistry::class);
        $this->app->make(TenancyManager::class)->establish(new ResolutionOutcome(
            $acme,
            'domain',
            $roles->get('app'),
            new DomainRecord('alias.acme.test', $acme->getTenantKey(), 'app', false, DomainCanonicalBehavior::Serve),
        ));
        $request = Request::create('http://alias.acme.test/about');

        Head::resolveCanonicalOriginUsing(static fn (): string => 'https://custom.example.test');
        $this->assertSame('https://custom.example.test/about', Canonical::make()->render($request));

        // Returning null explicitly keeps Head's ordinary request-origin semantics instead of falling back to tenancy.
        Head::resolveCanonicalOriginUsing(static fn (): ?string => null);
        $this->assertSame('https://alias.acme.test/about', Canonical::make()->render($request));

        // Removing the application resolver restores the tenancy default.
        Head::resolveCanonicalOriginUsing(null);
        $this->assertSame('https://acme.example.test/about', Canonical::make()->render($request));
    }

    public function testPathTenantsCentralPagesNonHttpContextAndLandlordSurface(): void
    {
        $acme = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1', 'acme');
        $landlord = $this->makeTenant(Tenant::LANDLORD_KEY, Tenant::LANDLORD_SLUG);
        $tenancy = $this->app->make(TenancyManager::class);
        $roles = $this->app->make(DomainRoleRegistry::class);

        // Central page with no resolved tenant keeps ordinary request origin.
        $this->assertSame(
            'https://central.example.test/pricing',
            Canonical::make()->render(Request::create('http://central.example.test/pricing')),
        );

        // Path-resolved tenant keeps ordinary request origin.
        $tenancy->establish(new ResolutionOutcome($acme, 'path', $roles->get('path_app')));
        $this->assertSame(
            'https://central.example.test/t/acme/dashboard',
            Canonical::make()->render(Request::create('http://central.example.test/t/acme/dashboard')),
        );

        // Non-HTTP forTenant() context does not substitute a domain origin.
        $nonHttpCanonical = $tenancy->forTenant($acme, static function (): ?string {
            Head::flush();
            Head::canonical('/digest');

            return Head::toArray()['canonical'];
        });
        $this->assertSame('https://central.example.test/digest', $nonHttpCanonical);

        // Landlord surface honors its configured hostname and role port.
        $tenancy->establish(new ResolutionOutcome($landlord, 'surface', $roles->get('landlord')));
        $this->assertSame(
            'https://control.landlord.test:9443/tenants',
            Canonical::make()->render(Request::create('http://control.landlord.test/tenants')),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanonicalDefaultWorksInBothProviderOrders(bool $headFirst): void
    {
        $this->registerHeadFirst = $headFirst;
        $this->refreshApplication();

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $this->app->make(TenancyManager::class)->forTenant($acme, static function () use ($acme): void {
            TenantDomain::factory()
                ->for($acme)
                ->verified()
                ->validated()
                ->activated()
                ->primary()
                ->create([
                    'domain' => 'portal.acme.example.test',
                    'type' => 'portal',
                    'canonical_behavior' => DomainCanonicalBehavior::Serve,
                ]);
            TenantDomain::factory()
                ->for($acme)
                ->verified()
                ->validated()
                ->activated()
                ->create([
                    'domain' => 'alias-portal.acme.example.test',
                    'type' => 'portal',
                    'is_primary' => false,
                    'canonical_behavior' => DomainCanonicalBehavior::Serve,
                ]);
        });

        Route::middleware(['web', 'tenant.portal'])->get('/page', static fn (): string => Head::canonical()->toHtml());

        $this->get('http://alias-portal.acme.example.test/page')
            ->assertOk()
            ->assertSee('<link rel="canonical" href="https://portal.acme.example.test:8443/page">', false);
    }

    private function rebindRepository(TenantRepository $repository): void
    {
        $this->app->instance(TenantRepository::class, $repository);
        $this->app->forgetInstance(TenancyIntegration::class);
        $this->app->make(TenancyIntegration::class)->boot();
    }

    private function makeTenant(string $id, string $slug): Tenant
    {
        return (new Tenant)->forceFill([
            'id' => $id,
            'slug' => $slug,
            'status' => TenantStatus::Active,
        ]);
    }
}
