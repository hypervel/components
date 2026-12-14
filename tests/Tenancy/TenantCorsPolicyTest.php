<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Http\TenantCorsPolicy;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;

use function ucfirst;

class TenantCorsPolicyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Define the tenancy test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'cors.allowed_origins' => ['*'],
            'cors.allowed_origins_patterns' => ['#^https://.*$#'],
            'cors.supports_credentials' => true,
            'tenancy.cors.allowed_role_pairs' => [
                ['origin' => 'app', 'target' => 'api-domain'],
            ],
            'tenancy.surfaces.central' => ['central.test'],
            'tenancy.surfaces.landlord' => ['admin.test'],
            'tenancy.roles.api-domain' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'domain',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    /**
     * Configure a non-default application-role port.
     */
    protected function withNonDefaultAppPort(Application $app): void
    {
        $app->make('config')->set('tenancy.roles.app.port', 8443);
    }

    /**
     * Assert an exact declared same-tenant role pair is allowed.
     */
    public function testAllowsDeclaredSameTenantRolePair(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test', 'app');
        $this->domain($tenant, 'api.acme.test', 'api-domain');

        $config = $this->policy()->forHostRequest(
            $this->request('api.acme.test', 'https://app.acme.test'),
        );

        $this->assertSame(
            ['https://app.acme.test'],
            $config['allowed_origins'],
        );
        $this->assertSame([], $config['allowed_origins_patterns']);
        $this->assertTrue($config['supports_credentials']);
    }

    /**
     * Assert a cross-tenant origin is denied despite permissive static CORS.
     */
    public function testDeniesCrossTenantOriginWithoutStaticFallback(): void
    {
        $acme = $this->tenant('acme');
        $beta = $this->tenant('beta');
        $this->domain($acme, 'api.acme.test', 'api-domain');
        $this->domain($beta, 'app.beta.test', 'app');

        $config = $this->policy()->forHostRequest(
            $this->request('api.acme.test', 'https://app.beta.test'),
        );

        $this->assertSame([], $config['allowed_origins']);
        $this->assertSame([], $config['allowed_origins_patterns']);
    }

    /**
     * Assert an undeclared role pair is denied.
     */
    public function testDeniesUndeclaredRolePair(): void
    {
        $this->app->make('config')->set(
            'tenancy.cors.allowed_role_pairs',
            [],
        );

        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test', 'app');
        $this->domain($tenant, 'api.acme.test', 'api-domain');

        $config = $this->policy()->forHostRequest(
            $this->request('api.acme.test', 'https://app.acme.test'),
        );

        $this->assertSame([], $config['allowed_origins']);
        $this->assertSame([], $config['allowed_origins_patterns']);
    }

    /**
     * Assert non-canonical origin spellings are denied by one equality gate.
     */
    public function testDeniesNonCanonicalOrigins(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test', 'app');
        $this->domain($tenant, 'api.acme.test', 'api-domain');

        foreach ([
            'http://app.acme.test',
            'https://app.acme.test:443',
            'https://APP.acme.test',
            'https://app.acme.test/',
            'https://user:pass@app.acme.test',
            'https://app.acme.test?query=1',
            'https://app.acme.test#fragment',
            'https://app.acme.test:invalid',
            'null',
        ] as $origin) {
            $config = $this->policy()->forHostRequest(
                $this->request('api.acme.test', $origin),
            );

            $this->assertSame([], $config['allowed_origins'], $origin);
            $this->assertSame(
                [],
                $config['allowed_origins_patterns'],
                $origin,
            );
        }
    }

    /**
     * Assert resolved tenant and landlord requests use their owning policies.
     */
    public function testResolvesCorsPolicyFromTheEstablishedOutcome(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test', 'app');
        $roles = $this->app->make(DomainRoleRegistry::class);
        $policy = $this->policy();

        $tenantConfig = $policy->forResolvedRequest(
            $this->request('central.test', 'https://app.acme.test'),
            new ResolutionOutcome(
                $tenant,
                'path',
                $roles->get('api-domain'),
            ),
        );

        $this->assertSame(
            ['https://app.acme.test'],
            $tenantConfig['allowed_origins'],
        );

        $this->app->make('config')->set(
            'tenancy.cors.landlord_origins',
            ['https://control.example.test'],
        );
        $landlordConfig = $policy->forResolvedRequest(
            $this->request(
                'admin.test',
                'https://control.example.test',
            ),
            new ResolutionOutcome(
                $this->app->make(TenancyManager::class)->landlord(),
                'surface',
                $roles->get('landlord'),
            ),
        );

        $this->assertSame(
            ['https://control.example.test'],
            $landlordConfig['allowed_origins'],
        );
    }

    /**
     * Assert a configured non-default role port is required and allowed.
     */
    #[DefineEnvironment('withNonDefaultAppPort')]
    public function testAllowsConfiguredNonDefaultOriginPort(): void
    {
        $tenant = $this->tenant('acme');
        $this->domain($tenant, 'app.acme.test', 'app');
        $this->domain($tenant, 'api.acme.test', 'api-domain');

        $config = $this->policy()->forHostRequest(
            $this->request(
                'api.acme.test',
                'https://app.acme.test:8443',
            ),
        );

        $this->assertSame(
            ['https://app.acme.test:8443'],
            $config['allowed_origins'],
        );
    }

    /**
     * Assert landlord CORS denies by default and accepts only an exact origin.
     */
    public function testLandlordUsesDedicatedExactAllowlist(): void
    {
        $denied = $this->policy()->forHostRequest(
            $this->request('admin.test', 'https://control.example.test'),
        );

        $this->assertSame([], $denied['allowed_origins']);
        $this->assertSame([], $denied['allowed_origins_patterns']);

        $this->app->make('config')->set(
            'tenancy.cors.landlord_origins',
            ['https://control.example.test'],
        );

        $allowed = $this->policy()->forHostRequest(
            $this->request('admin.test', 'https://control.example.test'),
        );

        $this->assertSame(
            ['https://control.example.test'],
            $allowed['allowed_origins'],
        );
    }

    /**
     * Assert central surfaces retain the application's ordinary CORS config.
     */
    public function testCentralSurfaceRetainsApplicationCorsConfig(): void
    {
        $config = $this->policy()->forHostRequest(
            $this->request('central.test', 'https://frontend.test'),
        );

        $this->assertSame(['*'], $config['allowed_origins']);
        $this->assertSame(
            ['#^https://.*$#'],
            $config['allowed_origins_patterns'],
        );
    }

    /**
     * Return the tenant CORS policy.
     */
    protected function policy(): TenantCorsPolicy
    {
        return $this->app->make(TenantCorsPolicy::class);
    }

    /**
     * Create a request with an Origin header.
     */
    protected function request(string $host, string $origin): Request
    {
        $request = Request::create(
            "https://{$host}/resource",
            'GET',
        );
        $request->headers->set('Origin', $origin);

        return $request;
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
     * Create a serving primary custom domain.
     */
    protected function domain(
        Tenant $tenant,
        string $hostname,
        string $role,
    ): TenantDomain {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->validated()
                ->activated()
                ->type($role)
                ->primary()
                ->create(['domain' => $hostname]),
        );
    }
}
