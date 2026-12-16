<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Auth\SessionGuard;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Cookie\QueueingFactory;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Session\Session;
use Hypervel\Http\Request;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\CrossTenantSessionAttempt;
use Hypervel\Tenancy\Events\TenantResolved;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Http\Middleware\BypassTenancy;
use Hypervel\Tenancy\Http\Middleware\CheckTenantMaintenance;
use Hypervel\Tenancy\Http\Middleware\RequireTenant;
use Hypervel\Tenancy\Http\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\Http\Middleware\RestrictToDomainRoles;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantAccess;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantSession;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionFailureHandler;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\ResolverResult;
use Hypervel\Tenancy\Resolution\TokenResolver;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function json_encode;

class TenantHttpMiddlewareTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert bypass middleware transparently scopes its downstream handler.
     */
    public function testBypassMiddlewareScopesItsDownstreamHandler(): void
    {
        $request = Request::create('/bypass');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->never();
        Container::getInstance()->instance(Dispatcher::class, $events);
        $tenancy = new TenancyManager(
            Double::for(TenantRepository::class)->strict(),
            Double::for(Repository::class)->strict(),
            Container::getInstance(),
        );
        $expected = new stdClass;

        $this->assertFalse($tenancy->isBypassed());

        $result = (new BypassTenancy($tenancy))->handle(
            $request,
            function (Request $downstream) use (
                $request,
                $tenancy,
                $expected,
            ): stdClass {
                $this->assertSame($request, $downstream);
                $this->assertTrue($tenancy->isBypassed());

                return $expected;
            },
        );

        $this->assertSame($expected, $result);
        $this->assertFalse($tenancy->isBypassed());
    }

    /**
     * Assert the first authenticated request binds its guard to the tenant.
     */
    public function testSessionBindsAuthenticatedGuardToCurrentTenant(): void
    {
        $request = $this->requestWithSession();
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->returns(true);
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $guard,
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
        $this->assertSame(
            'tenant-a',
            $request->session()->get('_tenancy.binding.v1.web'),
        );
    }

    /**
     * Assert shared platform sessions deliberately skip tenant binding.
     */
    public function testSharedPlatformSessionSkipsBinding(): void
    {
        $request = $this->requestWithSession();
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->never();
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $guard,
            sessionMode: 'shared',
        );

        $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertFalse(
            $request->session()->has('_tenancy.binding.v1.web'),
        );
    }

    /**
     * Assert a tenantless request has no session binding to verify.
     */
    public function testTenantlessSessionRequestPassesWithoutBinding(): void
    {
        $request = $this->requestWithSession();
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenantKey')->returns(null);
        $tenancy->expects('currentRole')
            ->returns($this->role());
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('guard')->never();
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')->never();
        $middleware = new VerifyTenantSession(
            $tenancy,
            $auth,
            new DomainRoleRegistry($config),
            Double::for(Dispatcher::class)->strict(),
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
        $this->assertFalse(
            $request->session()->has('_tenancy.binding.v1.web'),
        );
    }

    /**
     * Assert session verification requires the framework session middleware.
     */
    public function testSessionRejectsRequestWithoutStartedSession(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenantKey')->returns('tenant-a');
        $tenancy->expects('currentRole')
            ->returns($this->role());
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('guard')->never();
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->with('tenancy.session.mode')
            ->returns('strict');
        $middleware = new VerifyTenantSession(
            $tenancy,
            $auth,
            new DomainRoleRegistry($config),
            Double::for(Dispatcher::class)->strict(),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'requires StartSession to run first',
        );

        $middleware->handle(
            Request::create('/'),
            fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
        );
    }

    /**
     * Assert session policy requires a stateful guard.
     */
    public function testSessionRejectsStatelessGuard(): void
    {
        $request = $this->requestWithSession();
        $guard = Double::for(Guard::class)->strict();
        $guard->expects('check')->never();
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $guard,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('guard [web] is not stateful');

        $middleware->handle(
            $request,
            fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
        );
    }

    /**
     * Assert an unauthenticated request neither fails nor binds its session.
     */
    public function testSessionAllowsGuestWithoutBinding(): void
    {
        $request = $this->requestWithSession();
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->times(2)->returns(false);
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $guard,
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
        $this->assertFalse(
            $request->session()->has('_tenancy.binding.v1.web'),
        );
    }

    /**
     * Assert a path-host login binds the regenerated session on the login request.
     */
    #[Group('tenancy-security-invariant-session-tenant-binding')]
    public function testSessionBindsLoginBeforeAnotherTenantPathCanClaimIt(): void
    {
        $request = $this->requestWithSession();
        $container = new Container;
        $container->instance('request', $request);
        $provider = Double::for(UserProvider::class)->strict();
        $guard = new SessionGuard(
            'web',
            $provider,
            $request->session(),
            $container,
        );
        $cookies = Double::for(QueueingFactory::class)->strict();
        $cookies->expects('unqueue');
        $guard->setCookieJar($cookies);
        $user = Double::for(Authenticatable::class)->strict();
        $user->expects('getAuthIdentifier')
            ->returns('user-a');
        $user->expects('getAuthPassword')
            ->returns('password-hash');
        $user->expects('getRememberToken')->never();
        $sessionId = $request->session()->getId();
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $guard,
        );

        $middleware->handle(
            $request,
            function () use ($guard, $user): Response {
                $guard->login($user);

                return new Response('logged-in');
            },
        );

        $this->assertNotSame($sessionId, $request->session()->getId());
        $this->assertSame(
            'tenant-a',
            $request->session()->get('_tenancy.binding.v1.web'),
        );

        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')
            ->with(Argument::type(CrossTenantSessionAttempt::class));

        $this->expectException(TenantMismatchException::class);

        $this->sessionMiddleware(
            tenantKey: 'tenant-b',
            guard: $guard,
            events: $events,
        )->handle(
            $request,
            fn (): never => throw new RuntimeException(
                'A different tenant path received the authenticated session.',
            ),
        );
    }

    /**
     * Assert a path-host login remains bound when downstream work throws past this middleware.
     */
    #[Group('tenancy-security-invariant-session-tenant-binding')]
    public function testSessionBindsLoginWhenDownstreamWorkThrowsPastMiddleware(): void
    {
        $request = $this->requestWithSession();
        $container = new Container;
        $container->instance('request', $request);
        $provider = Double::for(UserProvider::class)->strict();
        $guard = new SessionGuard(
            'web',
            $provider,
            $request->session(),
            $container,
        );
        $user = Double::for(Authenticatable::class)->strict();
        $user->expects('getAuthIdentifier')
            ->returns('user-a');
        $user->expects('getAuthPassword')
            ->returns('password-hash');
        $sessionId = $request->session()->getId();
        $failure = new RuntimeException('Downstream exception handling failed.');
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $guard,
        );

        try {
            $middleware->handle(
                $request,
                function () use ($guard, $user, $failure): never {
                    $guard->login($user);

                    throw $failure;
                },
            );
            $this->fail('Expected downstream work to throw past the middleware.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNotSame($sessionId, $request->session()->getId());
        $this->assertSame(
            'tenant-a',
            $request->session()->get('_tenancy.binding.v1.web'),
        );
    }

    /**
     * Assert an existing binding for the current tenant remains valid.
     */
    public function testSessionAllowsMatchingTenantBinding(): void
    {
        $request = $this->requestWithSession();
        $request->session()->put(
            '_tenancy.binding.v1.web',
            'tenant-a',
        );
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->returns(true);
        $guard->expects('logout')->never();
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $guard,
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
        $this->assertSame(
            'tenant-a',
            $request->session()->get('_tenancy.binding.v1.web'),
        );
    }

    /**
     * Assert a cross-tenant session is destroyed before its security event.
     */
    #[Group('tenancy-security-invariant-session-tenant-binding')]
    public function testSessionMismatchCleansUpBeforeDispatchingSecurityEvent(): void
    {
        $request = $this->requestWithSession();
        $request->session()->put('_tenancy.binding.v1.web', 'tenant-a');
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->returns(true);
        $guard->expects('logoutCurrentDevice');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')
            ->with(Argument::satisfies(static fn (CrossTenantSessionAttempt $event): bool => ! $request->session()->has('_tenancy.binding.v1.web')
                && $event->boundTenantKey === 'tenant-a'
                && $event->currentTenantKey === 'tenant-b'));
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-b',
            guard: $guard,
            events: $events,
        );

        $this->expectException(TenantMismatchException::class);

        $middleware->handle(
            $request,
            fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
        );
    }

    /**
     * Assert a guard failure cannot prevent mismatch cleanup or reporting.
     */
    public function testSessionMismatchCleansUpAndReportsWhenLogoutFails(): void
    {
        $request = $this->requestWithSession();
        $request->session()->put('_tenancy.binding.v1.web', 'tenant-a');
        $request->session()->regenerateToken();
        $sessionId = $request->session()->getId();
        $csrfToken = $request->session()->token();
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->returns(true);
        $guard->expects('logoutCurrentDevice')
            ->throws(new RuntimeException('logout failed'));
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')
            ->with(Argument::satisfies(static fn (CrossTenantSessionAttempt $event): bool => ! $request->session()->has('_tenancy.binding.v1.web')
                && $event->boundTenantKey === 'tenant-a'
                && $event->currentTenantKey === 'tenant-b'));
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-b',
            guard: $guard,
            events: $events,
        );

        try {
            $middleware->handle(
                $request,
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected guard logout to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('logout failed', $exception->getMessage());
        }

        $this->assertNotSame($sessionId, $request->session()->getId());
        $this->assertNotSame($csrfToken, $request->session()->token());
    }

    /**
     * Assert session invalidation failure cannot prevent token regeneration or reporting.
     */
    public function testSessionMismatchRegeneratesTokenAndReportsWhenInvalidationFails(): void
    {
        $request = Request::create('/');
        $session = Double::for(Session::class)->strict();
        $session->expects('get')
            ->with('_tenancy.binding.v1.web')
            ->returns('tenant-a');
        $session->expects('invalidate')
            ->throws(new RuntimeException('invalidation failed'));
        $session->expects('regenerateToken');
        $request->setHypervelSession($session);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->returns(true);
        $guard->expects('logoutCurrentDevice');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')
            ->with(Argument::satisfies(
                static fn (CrossTenantSessionAttempt $event): bool => $event->boundTenantKey === 'tenant-a'
                    && $event->currentTenantKey === 'tenant-b',
            ));
        $middleware = $this->sessionMiddleware(
            tenantKey: 'tenant-b',
            guard: $guard,
            events: $events,
        );

        try {
            $middleware->handle(
                $request,
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected session invalidation to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'invalidation failed',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert simultaneous guards keep independent tenant bindings.
     */
    public function testSessionBindingsAreIndependentPerGuard(): void
    {
        $request = $this->requestWithSession();
        $webGuard = Double::for(StatefulGuard::class)->strict();
        $webGuard->expects('check')->returns(true);
        $membersGuard = Double::for(StatefulGuard::class)->strict();
        $membersGuard->expects('check')->returns(true);
        $membersRole = new DomainRole(
            name: 'members',
            guard: 'members',
            requiresTenant: true,
            session: 'isolated',
            resolver: 'path',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        );

        $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $webGuard,
        )->handle($request, fn (): Response => new Response('web'));
        $this->sessionMiddleware(
            tenantKey: 'tenant-b',
            guard: $membersGuard,
            role: $membersRole,
        )->handle($request, fn (): Response => new Response('members'));

        $this->assertSame(
            'tenant-a',
            $request->session()->get('_tenancy.binding.v1.web'),
        );
        $this->assertSame(
            'tenant-b',
            $request->session()->get('_tenancy.binding.v1.members'),
        );
    }

    public function testExplicitGuardParameterBindsAndRejectsThatGuardAcrossTenants(): void
    {
        $request = $this->requestWithSession();
        $adminGuard = Double::for(StatefulGuard::class)->strict();
        $adminGuard->expects('check')->times(2)->returns(false, true);

        $this->sessionMiddleware(
            tenantKey: 'tenant-a',
            guard: $adminGuard,
            guardName: 'admin',
        )->handle($request, static fn (): Response => new Response('logged-in'), 'admin');

        $this->assertSame('tenant-a', $request->session()->get('_tenancy.binding.v1.admin'));
        $this->assertFalse($request->session()->has('_tenancy.binding.v1.web'));

        $mismatchGuard = Double::for(StatefulGuard::class)->strict();
        $mismatchGuard->expects('check')->returns(true);
        $mismatchGuard->expects('logoutCurrentDevice');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')
            ->with(Argument::satisfies(static fn (CrossTenantSessionAttempt $event): bool => $event->guard === 'admin'
                && $event->boundTenantKey === 'tenant-a'
                && $event->currentTenantKey === 'tenant-b'));

        try {
            $this->sessionMiddleware(
                tenantKey: 'tenant-b',
                guard: $mismatchGuard,
                events: $events,
                guardName: 'admin',
            )->handle($request, static fn (): Response => new Response('never'), 'admin');
            $this->fail('Expected cross-tenant session rejection for explicit guard.');
        } catch (TenantMismatchException) {
            // Expected.
        }
    }

    /**
     * Assert access verification fails closed without tenant context.
     */
    #[Group('tenancy-security-invariant-access-check-fail-closed')]
    public function testAccessFailsClosedWithoutTenantContext(): void
    {
        $request = Request::create('/');
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns(null);
        $config = Double::for(Repository::class)->strict();
        $config->expects('integer')
            ->with('tenancy.access_denial_status')
            ->returns(404);
        $middleware = new VerifyTenantAccess($tenancy, $config);

        try {
            $middleware->handle(
                $request,
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected tenant access verification to deny the request.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    /**
     * Assert an unauthenticated tenant request may continue.
     */
    #[Group('tenancy-security-invariant-access-check-fail-closed')]
    public function testAccessAllowsOptionalAuthentication(): void
    {
        $tenant = $this->tenant('tenant-a');
        $request = Request::create('/');
        $request->setUserResolver(static fn (): null => null);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $middleware = new VerifyTenantAccess(
            $tenancy,
            Double::for(Repository::class)->strict(),
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert authenticated subjects must belong to the current tenant.
     */
    public function testAccessChecksAuthenticatedSubject(): void
    {
        $tenant = $this->tenant('tenant-a');
        $subject = Double::for(HasTenantAccess::class)->strict();
        $subject->expects('belongsToTenant')
            ->with(Argument::same($tenant))
            ->returns(true);
        $request = Request::create('/');
        $request->setUserResolver(static fn (): HasTenantAccess => $subject);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $middleware = new VerifyTenantAccess(
            $tenancy,
            Double::for(Repository::class)->strict(),
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert an unrelated authenticated subject is denied as forbidden when configured.
     */
    public function testAccessRejectsSubjectWithoutContractUsingConfiguredStatus(): void
    {
        $tenant = $this->tenant('tenant-a');
        $request = Request::create('/');
        $request->setUserResolver(static fn (): stdClass => new stdClass);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $config = Double::for(Repository::class)->strict();
        $config->expects('integer')
            ->with('tenancy.access_denial_status')
            ->returns(403);
        $middleware = new VerifyTenantAccess($tenancy, $config);

        try {
            $middleware->handle(
                $request,
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected tenant access verification to deny the request.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    /**
     * Assert a tenant-access subject is denied when it lacks the current grant.
     */
    public function testAccessRejectsSubjectWithoutTenantAccess(): void
    {
        $tenant = $this->tenant('tenant-a');
        $subject = Double::for(HasTenantAccess::class)->strict();
        $subject->expects('belongsToTenant')
            ->with(Argument::same($tenant))
            ->returns(false);
        $request = Request::create('/');
        $request->setUserResolver(static fn (): HasTenantAccess => $subject);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $config = Double::for(Repository::class)->strict();
        $config->expects('integer')
            ->with('tenancy.access_denial_status')
            ->returns(404);
        $middleware = new VerifyTenantAccess($tenancy, $config);

        try {
            $middleware->handle(
                $request,
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected tenant access verification to deny the request.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function testOptionalAccessCheckPassesWithoutTenantContext(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns(null);
        $config = Double::for(Repository::class)->strict();
        $middleware = new VerifyTenantAccess($tenancy, $config);

        $response = $middleware->handle(
            Request::create('/'),
            fn (): Response => new Response('next'),
            'optional',
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert tenant-required routes deny a request without tenant context.
     */
    public function testRequireTenantRejectsAbsentTenant(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('hasTenant')->returns(false);
        $middleware = new RequireTenant($tenancy);

        try {
            $middleware->handle(
                Request::create('/'),
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected the tenant requirement to deny the request.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    /**
     * Assert tenant-required routes continue with established context.
     */
    public function testRequireTenantAllowsEstablishedTenant(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('hasTenant')->returns(true);
        $middleware = new RequireTenant($tenancy);

        $response = $middleware->handle(
            Request::create('/'),
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert role-restricted routes hide tenantless role state.
     */
    public function testRoleRestrictionRejectsAbsentRole(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns(null);
        $middleware = new RestrictToDomainRoles($tenancy);

        $this->expectException(NotFoundHttpException::class);

        $middleware->handle(
            Request::create('/'),
            fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            'app',
        );
    }

    /**
     * Assert role-restricted routes hide disallowed roles.
     */
    public function testRoleRestrictionRejectsDisallowedRole(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')
            ->returns($this->role());
        $middleware = new RestrictToDomainRoles($tenancy);

        $this->expectException(NotFoundHttpException::class);

        $middleware->handle(
            Request::create('/'),
            fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            'admin',
        );
    }

    /**
     * Assert role-restricted routes accept any listed role.
     */
    public function testRoleRestrictionAllowsLaterListedRole(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')
            ->returns($this->role());
        $middleware = new RestrictToDomainRoles($tenancy);

        $response = $middleware->handle(
            Request::create('/'),
            fn (): Response => new Response('next'),
            'admin',
            'app',
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert post-auth token resolution establishes the resolved tenant.
     */
    public function testTokenResolutionEstablishesTenantAndDispatchesEvent(): void
    {
        $request = Request::create('/');
        $tenant = $this->tenant('tenant-a');
        $role = $this->role(resolver: 'token');
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->with(Argument::same($request))
            ->returns(ResolverResult::resolved($tenant));
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $tenancy->expects('establish')
            ->with(Argument::satisfies(
                static fn (ResolutionOutcome $outcome): bool => $outcome->tenant === $tenant
                    && $outcome->role === $role
                    && $outcome->resolver === 'token',
            ));
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->with('web');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')
            ->with(TenantResolved::class)
            ->returns(true);
        $events->expects('dispatch')
            ->with(Argument::type(TenantResolved::class));
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            Double::for(ResolutionFailureHandler::class)->strict(),
            $auth,
            $events,
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert invalid token tenancy uses the shared failure path.
     */
    public function testInvalidTokenResolutionUsesFailureHandler(): void
    {
        $request = Request::create('/');
        $role = $this->role(resolver: 'token');
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->with(Argument::same($request))
            ->returns(ResolverResult::invalid());
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $failure = new Response('failed', 404);
        $failures = Double::for(ResolutionFailureHandler::class)->strict();
        $failures->expects('handle')
            ->with(Argument::same($request), Argument::same($role), 'token')
            ->returns($failure);
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            $failures,
            Double::for(AuthFactory::class)->strict(),
            Double::for(Dispatcher::class)->strict(),
        );

        $this->assertSame(
            $failure,
            $middleware->handle(
                $request,
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            ),
        );
    }

    /**
     * Assert a required token role treats a missing credential tenant as unresolved.
     */
    public function testRequiredTokenResolutionRejectsNotApplicableResult(): void
    {
        $request = Request::create('/');
        $role = $this->role(resolver: 'token');
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->returns(ResolverResult::notApplicable());
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $failure = new Response('failed', 404);
        $failures = Double::for(ResolutionFailureHandler::class)->strict();
        $failures->expects('handle')
            ->with(Argument::same($request), Argument::same($role), 'token')
            ->returns($failure);
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            $failures,
            Double::for(AuthFactory::class)->strict(),
            Double::for(Dispatcher::class)->strict(),
        );

        $this->assertSame(
            $failure,
            $middleware->handle(
                $request,
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            ),
        );
    }

    /**
     * Assert an optional token role may continue without credential tenancy.
     */
    public function testOptionalTokenResolutionAllowsNotApplicableResult(): void
    {
        $request = Request::create('/');
        $role = $this->role(
            resolver: 'token',
            requiresTenant: false,
        );
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->returns(ResolverResult::notApplicable());
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $failures = Double::for(ResolutionFailureHandler::class)->strict();
        $failures->expects('handle')->never();
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            $failures,
            Double::for(AuthFactory::class)->strict(),
            Double::for(Dispatcher::class)->strict(),
        );

        $response = $middleware->handle(
            $request,
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert token middleware refuses routes without a token role.
     */
    public function testTokenResolutionRejectsRoleMisuse(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')
            ->returns($this->role());
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')->never();
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            Double::for(ResolutionFailureHandler::class)->strict(),
            Double::for(AuthFactory::class)->strict(),
            Double::for(Dispatcher::class)->strict(),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'tenancy.resolve-token must run only after tenancy.resolve selected a token-resolver role',
        );

        $middleware->handle(
            Request::create('/'),
            fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
        );
    }

    /**
     * Assert maintenance requests use the framework's ordinary 503 response.
     */
    public function testMaintenanceThrowsWithConfiguredRetryAfter(): void
    {
        $tenant = $this->tenant(
            'tenant-a',
            TenantStatus::Maintenance,
            ['maintenance' => ['retry_after' => 120]],
        );
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $middleware = new CheckTenantMaintenance($tenancy);

        try {
            $middleware->handle(
                Request::create('/'),
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected tenant maintenance to reject the request.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertSame(120, $exception->getHeaders()['Retry-After']);
        }
    }

    /**
     * Assert ordinary tenant requests bypass maintenance handling.
     */
    public function testMaintenanceAllowsActiveTenant(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')
            ->returns($this->tenant('tenant-a'));
        $middleware = new CheckTenantMaintenance($tenancy);

        $response = $middleware->handle(
            Request::create('/'),
            fn (): Response => new Response('next'),
        );

        $this->assertSame('next', $response->getContent());
    }

    /**
     * Assert invalid maintenance metadata does not emit a Retry-After header.
     */
    public function testMaintenanceOmitsInvalidRetryAfter(): void
    {
        $tenant = $this->tenant(
            'tenant-a',
            TenantStatus::Maintenance,
            ['maintenance' => ['retry_after' => 'soon']],
        );
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $middleware = new CheckTenantMaintenance($tenancy);

        try {
            $middleware->handle(
                Request::create('/'),
                fn (): never => throw new RuntimeException('Denied middleware invoked the next handler.'),
            );
            $this->fail('Expected tenant maintenance to reject the request.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertArrayNotHasKey(
                'Retry-After',
                $exception->getHeaders(),
            );
        }
    }

    /**
     * Create tenant session middleware with its collaborators.
     */
    protected function sessionMiddleware(
        string $tenantKey,
        Guard $guard,
        string $sessionMode = 'strict',
        ?Dispatcher $events = null,
        ?DomainRole $role = null,
        ?string $guardName = null,
    ): VerifyTenantSession {
        $role ??= $this->role();
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenantKey')->returns($tenantKey);
        $tenancy->expects('currentRole')
            ->returns($role);
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('guard')
            ->with($guardName ?? $role->guard)
            ->returns($guard);
        $config = Double::for(Repository::class)->strict();

        if ($role->session === 'platform') {
            $config->expects('string')
                ->with('tenancy.session.mode')
                ->returns($sessionMode);
        }

        return new VerifyTenantSession(
            $tenancy,
            $auth,
            new DomainRoleRegistry($config),
            $events ?? Double::for(Dispatcher::class)->strict(),
        );
    }

    /**
     * Create an isolated tenant role.
     */
    protected function role(
        string $resolver = 'domain',
        bool $requiresTenant = true,
    ): DomainRole {
        return new DomainRole(
            name: 'app',
            guard: 'web',
            requiresTenant: $requiresTenant,
            session: 'platform',
            resolver: $resolver,
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        );
    }

    /**
     * Create a request carrying a started session.
     */
    protected function requestWithSession(): Request
    {
        $request = Request::create('/');
        $session = new Store('tenancy', new ArraySessionHandler(60));
        $session->start();
        $request->setHypervelSession($session);

        return $request;
    }

    /**
     * Create an in-memory tenant model.
     */
    protected function tenant(
        string $key,
        TenantStatus $status = TenantStatus::Active,
        array $settings = [],
    ): Tenant {
        $tenant = new Tenant;
        $tenant->setRawAttributes([
            'id' => $key,
            'name' => 'Tenant',
            'slug' => $key,
            'status' => $status->value,
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
        ], true);

        return $tenant;
    }
}
