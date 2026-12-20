<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Mcp\Client\Methods\Tools\ListTools;
use Hypervel\Mcp\Client\ResponseCache;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Facades\Mcp;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Routing\Router;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Mcp\Fixtures\Client\FakeTransport;
use Hypervel\Tests\Mcp\Fixtures\ExampleServer;
use Hypervel\Tests\Mcp\TestCase;

use function Hypervel\Tests\Mcp\Fixtures\listToolsMessage;
use function Hypervel\Tests\Mcp\Fixtures\mcpHeaders;
use function ucfirst;

#[ResetRefreshDatabaseState]
#[WithConfig('database.default', 'testing')]
class TenancyIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders(Application $app): array
    {
        $providers = parent::getPackageProviders($app);

        if ($this->name() === 'testMcpBeforeTenancyProviderOrderStillRunsTenantResolutionBeforeValidateOrigin') {
            return [
                ...$providers,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ];
        }

        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
            ...$providers,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.url' => 'https://central.example.test',
            'app.force_https' => true,
            'tenancy.cache.store' => 'array',
            'tenancy.surfaces.central' => ['central.example.test'],
            'tenancy.surfaces.landlord' => ['admin.platform.test'],
            'tenancy.roles.app' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'domain',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.portal' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'domain',
                'port' => 8443,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.members' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.landlord' => [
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

    protected function defineRoutes(Router $router): void
    {
        Mcp::web('tenant-mcp', ExampleServer::class)->middleware('tenant.app');
        Mcp::web('portal-mcp', ExampleServer::class)->middleware('tenant.portal');
        Mcp::web('landlord-mcp', ExampleServer::class)->middleware('tenant.landlord');

        $router->prefix('{tenant}')
            ->middleware('tenant.members')
            ->group(static function (): void {
                Mcp::web('path-mcp', ExampleServer::class);
            });
    }

    public function testValidateOriginAcceptsProvedServingTenantAndLandlordOriginsAndRejectsForeignOrMalformedOrigins(): void
    {
        $acme = $this->tenant('acme');
        $beta = $this->tenant('beta');
        $this->servingDomain($acme, 'acme.example.test', 'app');
        $this->servingDomain($beta, 'beta.example.test', 'app');
        $this->servingDomain($acme, 'portal.acme.test', 'portal');

        $message = listToolsMessage();

        // Proved tenant serving origin is accepted without wildcards.
        $this->postJson(
            'https://acme.example.test/tenant-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://acme.example.test'],
        )->assertOk();

        // Proved tenant serving origin with non-default role port matches exact port only.
        $this->postJson(
            'https://portal.acme.test:8443/portal-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://portal.acme.test:8443'],
        )->assertOk();

        $this->postJson(
            'https://portal.acme.test:8443/portal-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://portal.acme.test'],
        )->assertForbidden();

        // Foreign tenant origin, scheme mismatch, and malformed origins are rejected.
        foreach ([
            'https://beta.example.test',
            'http://acme.example.test',
            'https://acme.example.test/path',
            'https://acme.example.test:9443',
            'https://evil.example',
        ] as $rejectedOrigin) {
            $this->postJson(
                'https://acme.example.test/tenant-mcp',
                $message,
                [...mcpHeaders($message), 'Origin' => $rejectedOrigin],
            )->assertForbidden();
        }

        // Configured app.url and mcp.allowed_origins remain honored alongside serving origin.
        config(['mcp.allowed_origins' => ['https://inspector.example.test']]);
        $this->postJson(
            'https://acme.example.test/tenant-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://inspector.example.test'],
        )->assertOk();

        // Proved landlord surface origin is accepted on landlord route; customer origin is rejected.
        $this->postJson(
            'https://admin.platform.test/landlord-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://admin.platform.test'],
        )->assertOk();

        $this->postJson(
            'https://admin.platform.test/landlord-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://acme.example.test'],
        )->assertForbidden();

        // Path-resolved MCP route trusts configured app.url, never an arbitrary request Host header.
        $this->postJson(
            'https://central.example.test/acme/path-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://central.example.test'],
        )->assertOk();

        $this->postJson(
            'https://evil.example/acme/path-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://evil.example'],
        )->assertForbidden();
    }

    public function testMcpBeforeTenancyProviderOrderStillRunsTenantResolutionBeforeValidateOrigin(): void
    {
        $acme = $this->tenant('acme');
        $this->servingDomain($acme, 'acme.example.test', 'app');

        $message = listToolsMessage();

        $this->postJson(
            'https://acme.example.test/tenant-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://acme.example.test'],
        )->assertOk();

        $this->postJson(
            'https://acme.example.test/tenant-mcp',
            $message,
            [...mcpHeaders($message), 'Origin' => 'https://evil.example'],
        )->assertForbidden();
    }

    public function testPrivateResponseCacheIsScopedByTenantWhilePublicEntriesRemainShared(): void
    {
        $acme = $this->tenant('acme');
        $beta = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $cache = new ResponseCache(for: 'user-1');
        $method = new ListTools;
        $transport = new FakeTransport;

        // Private entries are isolated across tenant A, tenant B, and central (no tenant).
        $fetches = 0;
        $fetchPrivate = static function (string $label) use (&$fetches): array {
            ++$fetches;

            return [
                'resultType' => 'complete',
                'ttlMs' => 300_000,
                'cacheScope' => 'private',
                'tools' => [['name' => $label]],
            ];
        };

        $acmeFirst = $tenancy->forTenant($acme, static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('acme-tool')));
        $betaFirst = $tenancy->forTenant($beta, static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('beta-tool')));
        $centralFirst = $tenancy->withoutTenant(static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('central-tool')));

        $this->assertSame('acme-tool', $acmeFirst['tools'][0]['name']);
        $this->assertSame('beta-tool', $betaFirst['tools'][0]['name']);
        $this->assertSame('central-tool', $centralFirst['tools'][0]['name']);
        $this->assertSame(3, $fetches);

        // Second reads hit each scope's own cache entry.
        $this->assertSame(
            'acme-tool',
            $tenancy->forTenant($acme, static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('unexpected')))['tools'][0]['name'],
        );
        $this->assertSame(
            'beta-tool',
            $tenancy->forTenant($beta, static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('unexpected')))['tools'][0]['name'],
        );
        $this->assertSame(
            'central-tool',
            $tenancy->withoutTenant(static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('unexpected')))['tools'][0]['name'],
        );
        $this->assertSame(3, $fetches);

        // Forgetting in tenant A evicts only tenant A's private entry, leaving tenant B and central intact.
        $tenancy->forTenant($acme, static fn () => $cache->forget($method, $transport));

        $this->assertSame(
            'acme-refetched',
            $tenancy->forTenant($acme, static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('acme-refetched')))['tools'][0]['name'],
        );
        $this->assertSame(4, $fetches);

        $this->assertSame(
            'beta-tool',
            $tenancy->forTenant($beta, static fn (): array => $cache->remember($method, $transport, static fn (): array => $fetchPrivate('unexpected')))['tools'][0]['name'],
        );
        $this->assertSame(4, $fetches);

        // Public entries remain shared across tenants.
        $publicCache = new ResponseCache(for: 'public-check');
        $publicFetches = 0;
        $fetchPublic = static function () use (&$publicFetches): array {
            ++$publicFetches;

            return [
                'resultType' => 'complete',
                'ttlMs' => 300_000,
                'cacheScope' => 'public',
                'tools' => [['name' => 'shared-tool']],
            ];
        };

        $this->assertSame(
            'shared-tool',
            $tenancy->forTenant($acme, static fn (): array => $publicCache->remember($method, $transport, $fetchPublic))['tools'][0]['name'],
        );
        $this->assertSame(
            'shared-tool',
            $tenancy->forTenant($beta, static fn (): array => $publicCache->remember($method, $transport, $fetchPublic))['tools'][0]['name'],
        );
        $this->assertSame(1, $publicFetches);
    }

    public function testRequestStateIsScopedByTenant(): void
    {
        $acme = $this->tenant('acme');
        $beta = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $params = ['name' => 'example-tool'];

        $issued = $tenancy->forTenant(
            $acme,
            static fn (): string => (new JsonRpcRequest(id: 1, method: 'tools/call', params: $params))
                ->forServer(ExampleServer::class)
                ->encodeRequestState([], ['step' => 1]),
        );

        $replay = static fn (): array => JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [...$params, 'requestState' => $issued],
        ])->forServer(ExampleServer::class)->toRequest()->state();

        $this->assertSame(['step' => 1], $tenancy->forTenant($acme, $replay));

        foreach ([
            static fn (): array => $tenancy->forTenant($beta, $replay),
            static fn (): array => $tenancy->withoutTenant($replay),
        ] as $wrongScope) {
            try {
                $wrongScope();
                $this->fail('Expected requestState issued for another tenant scope to be rejected.');
            } catch (JsonRpcException $exception) {
                $this->assertStringContainsString('issued for a different request', $exception->getMessage());
            }
        }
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

    protected function servingDomain(Tenant $tenant, string $hostname, string $role): TenantDomain
    {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            static fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->validated()
                ->activated()
                ->primary()
                ->type($role)
                ->create(['domain' => $hostname]),
        );
    }
}
