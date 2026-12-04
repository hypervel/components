<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Tenancy\Contracts\UnresolvedTenantHandler;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Events\TenantResolutionFailed;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionFailureHandler;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ResolutionFailureHandlerTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert failures dispatch their optional fact before aborting.
     */
    public function testReportsFailureBeforeAborting(): void
    {
        $request = Request::create('/');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')
            ->with(TenantResolutionFailed::class)
            ->returns(true);
        $events->expects('dispatch')
            ->with(Argument::satisfies(
                static fn (TenantResolutionFailed $event): bool => $event->request === $request
                    && $event->resolver === 'domain',
            ));
        $handler = new ResolutionFailureHandler(
            $events,
            Double::for(Redirector::class)->strict(),
            Double::for(Container::class, override: true)->strict()->instance(),
        );

        $this->expectException(NotFoundHttpException::class);

        $handler->handle($request, $this->role('abort'), 'domain');
    }

    /**
     * Assert a missing effective role follows the uniform 404 path.
     */
    public function testMissingRoleAborts(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')
            ->with(TenantResolutionFailed::class)
            ->returns(false);
        $handler = new ResolutionFailureHandler(
            $events,
            Double::for(Redirector::class)->strict(),
            Double::for(Container::class, override: true)->strict()->instance(),
        );

        $this->expectException(NotFoundHttpException::class);

        $handler->handle(Request::create('/'), null, 'domain');
    }

    /**
     * Assert redirect failure behavior uses an external redirect.
     */
    public function testRedirectsToConfiguredTarget(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->returns(false);
        $response = Double::for(RedirectResponse::class)->strict();
        $redirector = Double::for(Redirector::class)->strict();
        $redirector->expects('away')
            ->with('https://status.example.test')
            ->returns($response);
        $handler = new ResolutionFailureHandler(
            $events,
            $redirector,
            Double::for(Container::class, override: true)->strict()->instance(),
        );

        $this->assertSame(
            $response,
            $handler->handle(
                Request::create('/'),
                $this->role('redirect:https://status.example.test'),
                'domain',
            ),
        );
    }

    /**
     * Assert application handlers own their configured failure branch.
     */
    public function testDelegatesToApplicationHandler(): void
    {
        $request = Request::create('/');
        $role = $this->role(TestUnresolvedTenantHandler::class);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->returns(false);
        $response = new Response('handled', 404);
        $applicationHandler = Double::for(UnresolvedTenantHandler::class)->strict();
        $applicationHandler->expects('handle')
            ->with(Argument::same($request), Argument::same($role))
            ->returns($response);
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('make')
            ->with(TestUnresolvedTenantHandler::class)
            ->returns($applicationHandler);
        $handler = new ResolutionFailureHandler(
            $events,
            Double::for(Redirector::class)->strict(),
            $container->instance(),
        );

        $this->assertSame(
            $response,
            $handler->handle($request, $role, 'domain'),
        );
    }

    /**
     * Assert an invalid application handler fails with remediation.
     */
    public function testRejectsInvalidApplicationHandler(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->returns(false);
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('make')
            ->with(TestUnresolvedTenantHandler::class)
            ->returns(new stdClass);
        $handler = new ResolutionFailureHandler(
            $events,
            Double::for(Redirector::class)->strict(),
            $container->instance(),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must implement ['
            . UnresolvedTenantHandler::class
            . ']',
        );

        $handler->handle(
            Request::create('/'),
            $this->role(TestUnresolvedTenantHandler::class),
            'domain',
        );
    }

    /**
     * Create a role with the requested failure behavior.
     */
    protected function role(string $onUnresolved): DomainRole
    {
        return new DomainRole(
            name: 'app',
            guard: 'web',
            requiresTenant: true,
            session: 'platform',
            resolver: 'domain',
            port: null,
            onUnresolved: $onUnresolved,
            canonicalDefault: DomainCanonicalBehavior::Serve,
        );
    }
}

class TestUnresolvedTenantHandler
{
}
