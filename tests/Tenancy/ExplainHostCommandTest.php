<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Tenancy\Contracts\UnresolvedTenantHandler;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\TenancyManager;

use function ucfirst;

class ExplainHostCommandTest extends TestCase
{
    use DatabaseTruncation;

    /**
     * Define the tenant-host explanation environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.surfaces.central' => ['central.test'],
            'tenancy.roles.api' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.optional' => [
                'guard' => 'web',
                'requires_tenant' => false,
                'session' => null,
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.handled' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => ExplainHostUnresolvedHandler::class,
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.unresolved-redirect' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'redirect:https://central.test/login',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    /**
     * Assert real domain resolution reports the production outcome.
     */
    public function testExplainsResolvedAndRedirectedDomains(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain($tenant, 'primary.test', primary: true);
        $this->servingDomain($tenant, 'alternate.test');

        $this->artisan('tenancy:explain-host', [
            'host' => 'primary.test',
        ])
            ->expectsOutputToContain('resolved')
            ->expectsOutputToContain($tenant->id)
            ->expectsOutputToContain('domain')
            ->assertSuccessful();

        $this->artisan('tenancy:explain-host', [
            'host' => 'alternate.test',
        ])
            ->expectsOutputToContain('redirect')
            ->expectsOutputToContain($tenant->id)
            ->expectsOutputToContain('https://primary.test/')
            ->expectsOutputToContain('301')
            ->assertSuccessful();
    }

    /**
     * Assert every tenantless continuation is reported distinctly.
     */
    public function testExplainsTenantlessResolutionOutcomes(): void
    {
        $this->artisan('tenancy:explain-host', [
            'host' => 'central.test',
        ])
            ->expectsOutputToContain('optional tenantless continuation')
            ->assertSuccessful();

        $this->artisan('tenancy:explain-host', [
            'host' => 'central.test',
            '--role' => 'api',
        ])
            ->expectsOutputToContain('token deferral')
            ->assertSuccessful();

        $this->artisan('tenancy:explain-host', [
            'host' => 'central.test',
            '--role' => 'optional',
        ])
            ->expectsOutputToContain('resolver not applicable')
            ->assertSuccessful();
    }

    /**
     * Assert unresolved redirects, handlers, and failures use the real path.
     */
    public function testExplainsUnresolvedProductionOutcomes(): void
    {
        $this->artisan('tenancy:explain-host', [
            'host' => 'missing.test',
            '--role' => 'unresolved-redirect',
        ])
            ->expectsOutputToContain('redirect')
            ->expectsOutputToContain('https://central.test/login')
            ->assertSuccessful();

        $this->artisan('tenancy:explain-host', [
            'host' => 'missing.test',
            '--role' => 'handled',
        ])
            ->expectsOutputToContain('handled unresolved request')
            ->expectsOutputToContain(Response::class)
            ->expectsOutputToContain('418')
            ->assertSuccessful();

        $this->artisan('tenancy:explain-host', [
            'host' => 'missing.test',
        ])
            ->expectsOutputToContain('not found')
            ->assertFailed();
    }

    /**
     * Assert role and configuration failures remain distinct.
     */
    public function testExplainsExpectedConfigurationFailures(): void
    {
        $tenant = $this->tenant('acme');
        $this->servingDomain($tenant, 'acme.test', primary: true);

        $this->artisan('tenancy:explain-host', [
            'host' => 'acme.test',
            '--role' => 'central',
        ])
            ->expectsOutputToContain('role mismatch')
            ->assertFailed();

        $this->app->make('config')->set('tenancy.roles.broken', [
            'guard' => 'web',
        ]);

        $this->artisan('tenancy:explain-host', [
            'host' => 'acme.test',
            '--role' => 'broken',
        ])
            ->expectsOutputToContain('misconfiguration')
            ->assertFailed();
    }

    /**
     * Assert the child coroutine cannot replace the caller's ambient state.
     */
    public function testContainsEveryResolutionWriteInTheChildCoroutine(): void
    {
        $ambient = $this->tenant('ambient');
        $parentRequest = Request::create('http://parent.test/original');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->setTenant($ambient);
        RequestContext::set($parentRequest);

        $tenancy->withoutTenantScope(function () use (
            $ambient,
            $parentRequest,
            $tenancy,
        ): void {
            $this->artisan('tenancy:explain-host', [
                'host' => 'central.test',
            ])
                ->expectsOutputToContain(
                    'optional tenantless continuation',
                )
                ->assertSuccessful();

            $this->assertSame($ambient->id, $tenancy->tenantKey());
            $this->assertTrue($tenancy->isBypassed());
            $this->assertSame($parentRequest, RequestContext::get());
        });

        $this->assertSame($ambient->id, $tenancy->tenantKey());
        $this->assertFalse($tenancy->isBypassed());
        $this->assertSame($parentRequest, RequestContext::get());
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
        bool $primary = false,
    ): TenantDomain {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            static function () use (
                $hostname,
                $primary,
            ): TenantDomain {
                $factory = TenantDomain::factory()
                    ->verified()
                    ->validated()
                    ->activated();

                if ($primary) {
                    $factory = $factory->primary();
                }

                return $factory->create(['domain' => $hostname]);
            },
        );
    }
}

class ExplainHostUnresolvedHandler implements UnresolvedTenantHandler
{
    /**
     * Handle an unresolved tenant request.
     */
    public function handle(Request $request, ?DomainRole $role): Response
    {
        return new Response('handled', 418);
    }
}
