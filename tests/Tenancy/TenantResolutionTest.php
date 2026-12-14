<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Core\Events\BeforeMainServerStart;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Middleware\TrustProxies;
use Hypervel\Http\Request;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\UntrustedTenantHeaderAttempt;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use stdClass;
use Swoole\Server as SwooleServer;

use function array_any;
use function array_keys;
use function dirname;
use function str_contains;
use function strstr;
use function strtoupper;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
class TenantResolutionTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    private bool $landlordMismatchRouteRan = false;

    /**
     * Define the tenancy test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.resolvers.header.trust' => InspectableTenantHeaderTrust::class,
            'tenancy.cors.allowed_role_pairs' => [
                ['origin' => 'app', 'target' => 'members'],
            ],
            'tenancy.surfaces.central' => [
                'central.test',
                'MÜNCHEN.test',
                '2001:0DB8:0000:0000:0000:0000:0000:0001',
            ],
            'tenancy.surfaces.landlord' => ['admin.test'],
            'tenancy.roles.members' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'path',
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.internal' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'header',
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.api' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.redirect' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'domain',
                'port' => 8443,
                'on_unresolved' => 'abort',
                'canonical_default' => 'redirect',
            ],
        ]);
    }

    /**
     * Add path-binding fixture columns.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('vanity_code')->nullable()->unique();
            $table->string('route_payload')->nullable()->unique();
        });
    }

    /**
     * Define tenancy resolution routes.
     */
    protected function defineRoutes(Router $router): void
    {
        $router->middleware([
            'tenancy.resolve',
            'tenancy.require',
        ])->get('/tenant', fn () => $this->state());

        $router->middleware([
            TrustProxies::class,
            'tenancy.resolve',
            'tenancy.require',
        ])->get('/proxy-host', fn () => $this->state());

        $router->middleware([
            'tenancy.resolve',
            'tenancy.require',
        ])->match(
            ['GET', 'HEAD', 'POST'],
            '/canonical',
            fn () => $this->state(),
        );

        $router->middleware('tenancy.resolve')
            ->get('/central', fn () => $this->state());

        $router->middleware([
            'tenancy.resolve',
            'tenancy.require',
        ])->get('/landlord', fn () => $this->state());

        $router->middleware('tenancy.resolve:landlord')
            ->get('/landlord-only', fn () => $this->state());

        $router->middleware('tenancy.resolve:app')
            ->get('/app-only', function (): array {
                $this->landlordMismatchRouteRan = true;

                return $this->state();
            });

        $router->middleware('tenancy.resolve:not-a-role')
            ->get('/unknown-role', fn () => $this->state());

        $router->prefix('{tenant}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.require',
            ])
            ->get('/path', fn () => [
                ...$this->state(),
                'url' => route('tenant.path.default'),
            ])
            ->name('tenant.path.default');

        $router->prefix('{tenant:id}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.require',
            ])
            ->get('/id', fn () => [
                ...$this->state(),
                'url' => route('tenant.path.id'),
            ])
            ->name('tenant.path.id');

        $router->prefix('{tenant:short_key}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.require',
            ])
            ->get('/short-key', fn () => [
                ...$this->state(),
                'url' => route('tenant.path.short-key'),
            ])
            ->name('tenant.path.short-key');

        $router->prefix('{tenant:vanity_code}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.require',
            ])
            ->get('/vanity', fn () => [
                ...$this->state(),
                'url' => route('tenant.path.vanity'),
            ])
            ->name('tenant.path.vanity');

        $router->prefix('{tenant:forbidden}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.require',
            ])
            ->get('/forbidden', fn () => $this->state());

        $router->prefix('{tenant:route_payload}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.require',
            ])
            ->get('/payload', fn () => $this->state());

        $router->prefix('{tenant:id}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.require',
            ])
            ->get(
                '/different-spelling',
                fn () => route('tenant.path.vanity'),
            );

        $router->middleware([
            'tenancy.resolve:internal',
            'tenancy.require',
        ])->get('/header', fn () => $this->state());

        $router->middleware('tenancy.resolve:api')
            ->get('/token', fn () => $this->state());

        $router->middleware([
            'tenancy.resolve-token',
            TestTokenAuthenticationMiddleware::class,
            'tenancy.resolve:api',
        ])->get('/token-resolved', fn () => $this->state());

        $router->prefix('{tenant}')
            ->middleware([
                'tenancy.resolve:members',
                'tenancy.cors',
            ])
            ->group(function () use ($router): void {
                require dirname(__DIR__, 2)
                    . '/src/tenancy/routes/tenant-cors.php';

                $router->post('/cors', fn () => 'tenant response');
            });
    }

    /**
     * Assert a serving domain establishes its tenant and row role.
     */
    public function testResolvesServingDomain(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'acme.example.test',
            'app',
            primary: true,
        );

        $this->getJson('http://acme.example.test/tenant')
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'role' => 'app',
                'resolver' => 'domain',
            ]);
    }

    /**
     * Assert a central surface carries a role without inventing a tenant.
     */
    public function testCentralSurfaceEstablishesTenantlessRole(): void
    {
        $this->getJson('http://central.test/central')
            ->assertOk()
            ->assertJson([
                'tenant_key' => null,
                'role' => 'central',
                'resolver' => null,
            ]);
    }

    /**
     * Assert configured IDN surfaces match their canonical request hostname.
     */
    public function testIdnSurfaceMatchesCanonicalAsciiHostname(): void
    {
        $this->getJson('http://xn--mnchen-3ya.test/central')
            ->assertOk()
            ->assertJson([
                'tenant_key' => null,
                'role' => 'central',
                'resolver' => null,
            ]);
    }

    /**
     * Assert configured IPv6 surfaces match canonical request hosts.
     */
    public function testIpv6SurfaceMatchesCanonicalRequestHost(): void
    {
        $this->getJson('http://[2001:db8::1]/central')
            ->assertOk()
            ->assertJson([
                'tenant_key' => null,
                'role' => 'central',
                'resolver' => null,
            ]);
    }

    /**
     * Assert the landlord surface establishes only the landlord tenant.
     */
    public function testLandlordSurfaceEstablishesLandlordTenant(): void
    {
        $connection = DB::connection();
        $connection->enableQueryLog();

        $this->getJson('http://admin.test/landlord')
            ->assertOk()
            ->assertJson([
                'tenant_key' => Tenant::LANDLORD_KEY,
                'role' => 'landlord',
                'resolver' => 'surface',
            ]);
        $this->assertFalse(array_any(
            $connection->getQueryLog(),
            static fn (array $entry): bool => str_contains($entry['query'], 'tenant_domains'),
        ));
    }

    /**
     * Assert forwarded hosts affect resolution only from a trusted proxy.
     */
    #[Group('tenancy-security-invariant-trusted-request-host')]
    public function testForwardedHostRequiresTrustedProxy(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'acme.example.test',
            'app',
            primary: true,
        );
        TrustProxies::at(['10.0.0.1']);

        $this->call(
            'GET',
            'http://acme.example.test/proxy-host',
            server: [
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_HOST' => 'admin.test',
            ],
        )->assertOk()->assertJson([
            'tenant_key' => Tenant::LANDLORD_KEY,
            'role' => 'landlord',
            'resolver' => 'surface',
        ]);

        $this->call(
            'GET',
            'http://acme.example.test/proxy-host',
            server: [
                'REMOTE_ADDR' => '203.0.113.10',
                'HTTP_X_FORWARDED_HOST' => 'admin.test',
            ],
        )->assertOk()->assertJson([
            'tenant_key' => $tenant->id,
            'role' => 'app',
            'resolver' => 'domain',
        ]);
    }

    /**
     * Assert landlord role mismatches use ordinary 404 negotiation.
     */
    public function testLandlordRoleMismatchMatchesTenantNotFoundResponse(): void
    {
        config()->set('app.debug', false);

        $notFound = $this->getJson('http://central.test/tenant');
        $mismatch = $this->getJson(
            'http://central.test/landlord-only',
        );

        $notFound->assertNotFound();
        $mismatch->assertNotFound();
        $this->assertSame(
            $notFound->headers->get('Content-Type'),
            $mismatch->headers->get('Content-Type'),
        );
        $this->assertSame(
            $notFound->getContent(),
            $mismatch->getContent(),
        );
    }

    /**
     * Assert a non-landlord route cannot execute on the landlord surface.
     */
    #[Group('tenancy-security-invariant-landlord-surface-isolation')]
    public function testNonLandlordRoleOnLandlordSurfaceMatchesTenantNotFoundResponse(): void
    {
        config()->set('app.debug', false);
        $this->insertLandlordBoundaryDomain($this->tenant('collision'));

        $notFound = $this->getJson('http://central.test/tenant');
        $mismatch = $this->getJson('http://admin.test/app-only');

        $notFound->assertNotFound();
        $mismatch->assertNotFound();
        $this->assertSame(
            $notFound->headers->get('Content-Type'),
            $mismatch->headers->get('Content-Type'),
        );
        $this->assertSame(
            $notFound->getContent(),
            $mismatch->getContent(),
        );
        $this->assertFalse($this->landlordMismatchRouteRan);
    }

    /**
     * Assert unknown route roles fail consistently on the landlord surface.
     */
    public function testUnknownRoleOnLandlordSurfaceReportsMisconfiguration(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'tenant role [not-a-role] is absent from [tenancy.roles]',
        );

        $this->get('http://admin.test/unknown-role');
    }

    /**
     * Assert canonical redirects use the shared origin policy and preserve the request URI.
     */
    public function testCanonicalRedirectUsesPrimaryOrigin(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'primary.example.test',
            'redirect',
            primary: true,
        );
        $this->servingDomain(
            $tenant,
            'alternate.example.test',
            'redirect',
        );

        $this->get('http://alternate.example.test/canonical?tab=one')
            ->assertRedirect(
                'https://primary.example.test:8443/canonical?tab=one',
            )
            ->assertStatus(301);
    }

    /**
     * Assert HEAD requests receive the same canonical redirect.
     */
    public function testCanonicalRedirectSupportsHeadRequests(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'primary.example.test',
            'redirect',
            primary: true,
        );
        $this->servingDomain(
            $tenant,
            'alternate.example.test',
            'redirect',
        );

        $this->call(
            'HEAD',
            'http://alternate.example.test/canonical?tab=one',
        )
            ->assertRedirect(
                'https://primary.example.test:8443/canonical?tab=one',
            )
            ->assertStatus(301);
    }

    /**
     * Assert canonicalization never redirects a mutation.
     */
    public function testCanonicalRedirectRejectsMutations(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'primary.example.test',
            'redirect',
            primary: true,
        );
        $this->servingDomain(
            $tenant,
            'alternate.example.test',
            'redirect',
        );

        $this->post('http://alternate.example.test/canonical')
            ->assertNotFound();
    }

    /**
     * Assert a redirecting domain without a serving primary fails closed.
     */
    public function testCanonicalRedirectRequiresServingPrimary(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'alternate.example.test',
            'redirect',
        );

        $this->get('http://alternate.example.test/canonical')
            ->assertNotFound();
    }

    #[Group('tenancy-security-invariant-landlord-surface-isolation')]
    public function testServerStartupRejectsTenantDomainCollision(): void
    {
        $event = new BeforeMainServerStart(Double::for(SwooleServer::class)->strict(), []);
        $events = $this->app->make('events');
        $events->dispatch($event);

        $this->insertLandlordBoundaryDomain($this->tenant('acme'));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('landlord surface registrable domain must not be used by any tenant_domains row');

        $events->dispatch($event);
    }

    /**
     * Assert tenant resolution denies a row under the landlord boundary.
     */
    #[Group('tenancy-security-invariant-landlord-surface-isolation')]
    public function testTenantDomainUnderLandlordBoundaryReturnsNotFound(): void
    {
        $tenant = $this->tenant('acme');
        $this->insertLandlordBoundaryDomain($tenant);

        $this->getJson('http://customer.admin.test/tenant')
            ->assertNotFound();
    }

    /**
     * Assert path resolution canonicalizes slugs and removes the route parameter.
     */
    public function testResolvesLowercasePathTenant(): void
    {
        $tenant = $this->tenant('acme');

        $this->getJson('http://central.test/ACME/path')
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'role' => 'members',
                'resolver' => 'path',
            ]);
    }

    /**
     * Assert a route binding field wins over the configured default.
     */
    public function testRouteBindingFieldOverridesConfiguredDefault(): void
    {
        $tenant = $this->tenant('acme');

        $this->getJson("http://central.test/{$tenant->id}/id")
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'role' => 'members',
                'resolver' => 'path',
                'url' => "https://central.test/{$tenant->id}/id",
            ]);
    }

    /**
     * Assert compact keys resolve through the canonical tenant-key path.
     */
    #[Group('tenancy-security-invariant-canonical-binding-spelling')]
    public function testResolvesCanonicalShortKey(): void
    {
        $tenant = $this->tenant('acme');
        $shortKey = $tenant->shortKey();

        $this->getJson(
            "http://central.test/{$shortKey}/short-key",
        )
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'role' => 'members',
                'resolver' => 'path',
                'url' => "https://central.test/{$shortKey}/short-key",
            ]);
    }

    /**
     * Assert alternate compact-key spellings and the landlord key are denied.
     */
    #[Group('tenancy-security-invariant-landlord-surface-isolation')]
    #[Group('tenancy-security-invariant-canonical-binding-spelling')]
    public function testRejectsInvalidAndLandlordShortKeys(): void
    {
        $tenant = $this->tenant('acme');

        foreach ([
            strtoupper($tenant->shortKey()),
            '0' . $tenant->shortKey(),
            '0',
        ] as $shortKey) {
            $this->getJson(
                "http://central.test/{$shortKey}/short-key",
            )->assertNotFound();
        }
    }

    /**
     * Assert alternate primary-key spellings are denied.
     */
    #[Group('tenancy-security-invariant-canonical-binding-spelling')]
    public function testRejectsNonCanonicalPrimaryKey(): void
    {
        $tenant = $this->tenant('acme');

        $this->getJson(
            'http://central.test/'
            . strtoupper($tenant->id)
            . '/id',
        )->assertNotFound();
    }

    /**
     * Assert a custom binding field resolves and fills its exact placeholder.
     */
    public function testResolvesAllowedCustomBindingField(): void
    {
        $tenant = $this->tenant('acme');
        $tenant->setAttribute('vanity_code', 'acme-code')->save();
        $this->app->make('config')->set(
            'tenancy.resolvers.path.allowed_binding_fields',
            ['id', 'slug', 'vanity_code'],
        );

        $this->getJson('http://central.test/acme-code/vanity')
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'url' => 'https://central.test/acme-code/vanity',
            ]);
    }

    /**
     * Assert the configured default fills a plain placeholder with its value.
     */
    public function testConfiguredBindingFieldFillsPlainPlaceholder(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make('config')->set(
            'tenancy.resolvers.path.binding_field',
            'id',
        );

        $this->getJson("http://central.test/{$tenant->id}/path")
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'url' => "https://central.test/{$tenant->id}/path",
            ]);
    }

    /**
     * Assert an unapproved route binding field fails before querying.
     */
    public function testRejectsUnapprovedRouteBindingField(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Tenancy is misconfigured: tenant path binding field [forbidden] is not listed in [tenancy.resolvers.path.allowed_binding_fields]. Add it to that list, or use one of [id, slug, short_key].',
        );

        $this->get('http://central.test/acme/forbidden');
    }

    /**
     * Assert a different placeholder spelling is not filled implicitly.
     */
    public function testDoesNotFillAnotherBindingRepresentation(): void
    {
        $tenant = $this->tenant('acme');

        $response = $this->get(
            "http://central.test/{$tenant->id}/different-spelling",
        );

        $response->assertServerError();
        $this->assertStringContainsString(
            'Missing required parameter',
            $response->exception?->getMessage() ?? '',
        );
    }

    /**
     * Assert non-serializable route-key attributes fail with remediation.
     */
    public function testRejectsNonSerializableRouteBindingAttribute(): void
    {
        $tenant = NonSerializableRouteTenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
        DB::table('tenants')->where('id', $tenant->id)->update([
            'route_payload' => 'opaque',
        ]);
        $this->app->make('config')->set([
            'tenancy.tenant_model' => NonSerializableRouteTenant::class,
            'tenancy.resolvers.path.allowed_binding_fields' => [
                'id',
                'slug',
                'route_payload',
            ],
        ]);

        $this->withoutExceptionHandling();
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'tenant path binding field [route_payload] for [{tenant:route_payload}]',
        );

        $this->get('http://central.test/opaque/payload');
    }

    /**
     * Assert custom binding fields cannot resolve the landlord tenant.
     */
    #[Group('tenancy-security-invariant-landlord-surface-isolation')]
    public function testCustomBindingFieldRefusesLandlordTenant(): void
    {
        DB::table('tenants')->where('id', Tenant::LANDLORD_KEY)->update([
            'vanity_code' => 'platform-owner',
        ]);
        $this->app->make('config')->set(
            'tenancy.resolvers.path.allowed_binding_fields',
            ['id', 'slug', 'vanity_code'],
        );

        $this->getJson('http://central.test/platform-owner/vanity')
            ->assertNotFound();
    }

    /**
     * Assert header resolution denies an untrusted request.
     */
    #[Group('tenancy-security-invariant-header-trust-required')]
    public function testHeaderResolutionRejectsUntrustedRequest(): void
    {
        $tenant = $this->tenant('acme');
        $trust = $this->app->make(TenantHeaderTrust::class);

        $this->assertInstanceOf(InspectableTenantHeaderTrust::class, $trust);
        $trust->trusted = false;

        $this->withHeader('X-Tenant', $tenant->id)
            ->getJson('http://central.test/header')
            ->assertNotFound();
    }

    /**
     * Assert a trusted tenant UUID header establishes an eligible tenant.
     */
    public function testResolvesTrustedTenantHeader(): void
    {
        $tenant = $this->tenant('acme');
        $trust = $this->app->make(TenantHeaderTrust::class);

        $this->assertInstanceOf(InspectableTenantHeaderTrust::class, $trust);
        $trust->trusted = true;

        $this->withHeader('X-Tenant', $tenant->id)
            ->getJson('http://central.test/header')
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'role' => 'internal',
                'resolver' => 'header',
            ]);
    }

    /**
     * Assert non-canonical header keys stop before provenance checks.
     */
    #[Group('tenancy-security-invariant-canonical-binding-spelling')]
    public function testRejectsNonCanonicalHeaderBeforeTrust(): void
    {
        $tenant = $this->tenant('acme');
        $trust = $this->app->make(TenantHeaderTrust::class);
        $eventCount = 0;

        $this->assertInstanceOf(InspectableTenantHeaderTrust::class, $trust);
        $trust->trusted = false;
        $this->app->make('events')->listen(
            UntrustedTenantHeaderAttempt::class,
            static function () use (&$eventCount): void {
                ++$eventCount;
            },
        );

        foreach ([
            strtoupper($tenant->id),
            '76d3407e-e090-48c3-a6e7-3ab814e09535',
        ] as $tenantKey) {
            $this->withHeader('X-Tenant', $tenantKey)
                ->getJson('http://central.test/header')
                ->assertNotFound();
        }

        $this->assertSame(0, $trust->calls);
        $this->assertSame(0, $eventCount);
    }

    /**
     * Assert token roles stop after the tenantless pre-auth phase.
     */
    public function testTokenRoleDefersTenantResolution(): void
    {
        $this->getJson('http://central.test/token')
            ->assertOk()
            ->assertJson([
                'tenant_key' => null,
                'role' => 'api',
                'resolver' => null,
            ]);
    }

    /**
     * Assert kernel priority restores the pre-auth, auth, post-auth phases.
     */
    public function testTokenResolutionRunsAfterAuthentication(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->instance(
            TokenTenantSource::class,
            new TestTokenTenantSource($tenant->id),
        );

        $this->getJson('http://central.test/token-resolved')
            ->assertOk()
            ->assertJson([
                'tenant_key' => $tenant->id,
                'role' => 'api',
                'resolver' => 'token',
            ]);
    }

    /**
     * Assert unknown tenant hosts fail closed.
     */
    public function testUnknownTenantHostReturnsNotFound(): void
    {
        $this->getJson('http://unknown.example.test/tenant')
            ->assertNotFound();
    }

    /**
     * Assert every serving-eligibility gate denies resolution.
     */
    #[Group('tenancy-security-invariant-domain-serving-eligibility')]
    public function testDomainResolutionRejectsEveryIneligibleServingState(): void
    {
        $fixtures = [
            'unverified.example.test' => fn (): TenantDomain => TenantDomain::factory()
                ->validated()
                ->activated()
                ->create(['domain' => 'unverified.example.test']),
            'unvalidated.example.test' => fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->activated()
                ->create(['domain' => 'unvalidated.example.test']),
            'unactivated.example.test' => fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->validated()
                ->create(['domain' => 'unactivated.example.test']),
            'disabled.example.test' => fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->validated()
                ->activated()
                ->create([
                    'domain' => 'disabled.example.test',
                    'disabled_at' => now(),
                ]),
        ];
        $tenancy = $this->app->make(TenancyManager::class);

        foreach ($fixtures as $hostname => $createDomain) {
            $tenant = $this->tenant(strstr($hostname, '.', true));
            $tenancy->forTenant($tenant, $createDomain);
        }

        $eligible = $this->tenant('eligible');
        $this->servingDomain(
            $eligible,
            'eligible.example.test',
            'app',
            primary: true,
        );

        $suspended = $this->tenant('suspended');
        $this->servingDomain(
            $suspended,
            'suspended.example.test',
            'app',
        );
        $this->app->make(SuspendTenant::class)->handle($suspended);

        foreach ([...array_keys($fixtures), 'suspended.example.test'] as $hostname) {
            $this->getJson("http://{$hostname}/tenant")
                ->assertNotFound();
        }

        $this->getJson('http://eligible.example.test/tenant')
            ->assertOk();
    }

    /**
     * Assert path-tenanted preflight runs CORS after tenant resolution.
     */
    #[Group('tenancy-security-invariant-cors-origin-policy')]
    public function testPathTenantCorsHandlesPreflightAfterResolution(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'app.acme.test',
            'app',
            primary: true,
        );

        $response = $this->call(
            'OPTIONS',
            'http://central.test/acme/cors',
            server: [
                'HTTP_ORIGIN' => 'https://app.acme.test',
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            ],
        );

        $response->assertNoContent();
        $this->assertSame(
            'https://app.acme.test',
            $response->headers->get('Access-Control-Allow-Origin'),
        );
    }

    /**
     * Assert path-tenanted actual responses use the same CORS policy.
     */
    #[Group('tenancy-security-invariant-cors-origin-policy')]
    public function testPathTenantCorsAddsActualResponseHeaders(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain(
            $tenant,
            'app.acme.test',
            'app',
            primary: true,
        );

        $response = $this->call(
            'POST',
            'http://central.test/acme/cors',
            server: [
                'HTTP_ORIGIN' => 'https://app.acme.test',
            ],
        );

        $response->assertOk();
        $response->assertSeeText('tenant response');
        $this->assertSame(
            'https://app.acme.test',
            $response->headers->get('Access-Control-Allow-Origin'),
        );
    }

    /**
     * Create an active customer tenant.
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
     * Create a serving custom domain.
     */
    protected function servingDomain(
        Tenant $tenant,
        string $hostname,
        string $type,
        bool $primary = false,
    ): TenantDomain {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            function () use (
                $hostname,
                $type,
                $primary,
            ): TenantDomain {
                $factory = TenantDomain::factory()
                    ->verified()
                    ->validated()
                    ->activated()
                    ->type($type);

                if ($primary) {
                    $factory = $factory->primary();
                }

                return $factory->create(['domain' => $hostname]);
            },
        );
    }

    /**
     * Insert a live row that violates the landlord boundary.
     */
    protected function insertLandlordBoundaryDomain(Tenant $tenant): void
    {
        $id = (string) Str::uuid7();
        $now = now();

        DB::table('tenant_domains')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'domain' => 'customer.admin.test',
            'registrable_domain' => 'admin.test',
            'type' => 'app',
            'is_primary' => false,
            'primary_slot' => "domain:{$id}",
            'canonical_behavior' => 'serve',
            'is_verified' => true,
            'verified_at' => $now,
            'is_validated' => true,
            'validated_at' => $now,
            'activated_at' => $now,
            'verification_failures' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Return the ambient resolution state.
     *
     * @return array{tenant_key: ?string, role: ?string, resolver: ?string}
     */
    protected function state(): array
    {
        $tenancy = $this->app->make(TenancyManager::class);

        return [
            'tenant_key' => $tenancy->tenantKey(),
            'role' => $tenancy->currentRole()?->name,
            'resolver' => $tenancy->resolution()?->resolver,
        ];
    }
}

class InspectableTenantHeaderTrust implements TenantHeaderTrust
{
    public bool $trusted = true;

    public int $calls = 0;

    /**
     * Return the configured provenance decision.
     */
    public function trusts(Request $request, string $tenantKey): bool
    {
        ++$this->calls;

        return $this->trusted;
    }
}

class NonSerializableRouteTenant extends Tenant
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'tenants';

    /**
     * Return a deliberately non-serializable route-key value.
     */
    protected function routePayload(): Attribute
    {
        return Attribute::get(
            static fn (): stdClass => new stdClass,
        );
    }
}

class TestTokenAuthenticationMiddleware implements AuthenticatesRequests
{
    /**
     * Mark the request as authenticated before token resolution.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $request->attributes->set('token_authenticated', true);

        return $next($request);
    }
}

class TestTokenTenantSource implements TokenTenantSource
{
    /**
     * Create the test token source.
     */
    public function __construct(protected string $tenantKey)
    {
    }

    /**
     * Return the tenant key after the authentication phase.
     */
    public function tenantKeyFromRequest(Request $request): ?string
    {
        if ($request->attributes->get('token_authenticated') !== true) {
            throw new LogicException(
                'Token tenancy was resolved before authentication.',
            );
        }

        return $this->tenantKey;
    }
}
