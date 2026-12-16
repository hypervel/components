<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Http\Middleware\HandleTenantCors;
use Hypervel\Tenancy\Http\TenantCorsPolicy;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

class HandleTenantCorsTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert the middleware requires completed tenant resolution.
     */
    public function testRequiresResolvedTenant(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('resolution')
            ->returns(null);
        $tenancy->expects('currentRole')
            ->returns(null);

        $middleware = new HandleTenantCors(
            Double::for(TenantCorsPolicy::class, override: true)->strict()->instance(),
            $tenancy,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Place [tenancy.resolve] before [tenancy.cors]',
        );

        $middleware->handle(
            Request::create('https://api.example.test', 'GET'),
            fn (): Response => new Response,
        );
    }

    public function testRequiresResolvedTenantWhenRoleRequiresTenant(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('resolution')->returns(null);
        $tenancy->expects('currentRole')->returns($this->outcome()->role);

        $middleware = new HandleTenantCors(
            Double::for(TenantCorsPolicy::class, override: true)->strict()->instance(),
            $tenancy,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Place [tenancy.resolve] before [tenancy.cors]');

        $middleware->handle(
            Request::create('https://api.example.test', 'GET'),
            fn (): Response => new Response,
        );
    }

    public function testPassesThroughWithoutCorsHeadersForOptionalRoleWithoutTenant(): void
    {
        $optionalRole = new DomainRole(
            name: 'optional_path',
            guard: 'web',
            requiresTenant: false,
            session: null,
            resolver: 'path',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        );
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('resolution')->returns(null);
        $tenancy->expects('currentRole')->returns($optionalRole);

        $middleware = new HandleTenantCors(
            Double::for(TenantCorsPolicy::class, override: true)->strict()->instance(),
            $tenancy,
        );

        $request = Request::create('https://api.example.test/resource', 'GET');
        $request->headers->set('Origin', 'https://app.example.test');

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('ok', 200),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotContains('Origin', $response->getVary());
    }

    /**
     * Assert preflight responses use the resolved tenant policy.
     */
    public function testHandlesPreflightWithoutCallingTheRoute(): void
    {
        $outcome = $this->outcome();
        $request = Request::create(
            'https://api.example.test/resource',
            'OPTIONS',
        );
        $request->headers->set('Origin', 'https://app.example.test');
        $request->headers->set(
            'Access-Control-Request-Method',
            'GET',
        );
        $routeCalled = false;

        $response = $this->middleware($request, $outcome)->handle(
            $request,
            function () use (&$routeCalled): Response {
                $routeCalled = true;

                return new Response;
            },
        );

        $this->assertFalse($routeCalled);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertContains('Origin', $response->getVary());
        $this->assertSame(
            'https://app.example.test',
            $response->headers->get('Access-Control-Allow-Origin'),
        );
        $this->assertStringContainsString(
            'Access-Control-Request-Method',
            (string) $response->headers->get('Vary'),
        );
    }

    /**
     * Assert actual responses receive the resolved tenant policy headers.
     */
    public function testAddsHeadersToActualResponses(): void
    {
        $outcome = $this->outcome();
        $request = Request::create(
            'https://api.example.test/resource',
            'GET',
        );
        $request->headers->set('Origin', 'https://app.example.test');

        $response = $this->middleware($request, $outcome)->handle(
            $request,
            fn (): Response => new Response('response', 202),
        );

        $this->assertSame(202, $response->getStatusCode());
        $this->assertContains('Origin', $response->getVary());
        $this->assertSame(
            'https://app.example.test',
            $response->headers->get('Access-Control-Allow-Origin'),
        );
        $this->assertSame(
            'true',
            $response->headers->get('Access-Control-Allow-Credentials'),
        );
    }

    /**
     * Assert non-preflight OPTIONS responses vary by requested method.
     */
    public function testVariesNonPreflightOptionsResponses(): void
    {
        $outcome = $this->outcome();
        $request = Request::create(
            'https://api.example.test/resource',
            'OPTIONS',
        );

        $response = $this->middleware($request, $outcome)->handle(
            $request,
            fn (): Response => new Response('', 200),
        );

        $this->assertContains('Access-Control-Request-Method', $response->getVary());
        $this->assertContains('Origin', $response->getVary());
    }

    /**
     * Create the tenant CORS middleware for a request.
     */
    protected function middleware(
        Request $request,
        ResolutionOutcome $outcome,
    ): HandleTenantCors {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('resolution')
            ->returns($outcome);

        $policy = Double::for(TenantCorsPolicy::class, override: true)->strict();
        $policy->expects('forResolvedRequest')
            ->with(Argument::same($request), Argument::same($outcome))
            ->returns([
                'paths' => ['*'],
                'allowed_methods' => ['GET'],
                'allowed_origins' => ['https://app.example.test'],
                'allowed_origins_patterns' => [],
                'allowed_headers' => ['*'],
                'exposed_headers' => [],
                'max_age' => 0,
                'supports_credentials' => true,
            ]);

        return new HandleTenantCors($policy->instance(), $tenancy);
    }

    /**
     * Create a completed resolution outcome.
     */
    protected function outcome(): ResolutionOutcome
    {
        $tenant = new Tenant;
        $tenant->setRawAttributes([
            'id' => '018f89b4-8c37-7af8-a207-cc7ca9781390',
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active->value,
            'settings' => '{}',
        ], true);

        return new ResolutionOutcome(
            $tenant,
            'path',
            new DomainRole(
                name: 'api',
                guard: 'web',
                requiresTenant: true,
                session: null,
                resolver: 'path',
                port: null,
                onUnresolved: 'abort',
                canonicalDefault: DomainCanonicalBehavior::Serve,
            ),
        );
    }
}
