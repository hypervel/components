<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Tenancy\Contracts\UnresolvedTenantHandler;
use Hypervel\Tenancy\Events\TenantResolutionFailed;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function str_starts_with;
use function strlen;
use function substr;

class ResolutionFailureHandler
{
    /**
     * Create the resolution failure handler.
     */
    public function __construct(
        protected Dispatcher $events,
        protected Redirector $redirector,
        protected Container $container,
    ) {
    }

    /**
     * Report and handle a failed tenant resolution.
     */
    public function handle(
        Request $request,
        ?DomainRole $role,
        string $resolver,
    ): mixed {
        if ($this->events->hasListeners(TenantResolutionFailed::class)) {
            $this->events->dispatch(
                new TenantResolutionFailed($request, $resolver),
            );
        }

        if ($role === null) {
            throw new NotFoundHttpException;
        }

        $behavior = $role->onUnresolved;

        if ($behavior === 'abort') {
            throw new NotFoundHttpException;
        }

        if (str_starts_with($behavior, 'redirect:')) {
            $target = substr($behavior, strlen('redirect:'));

            if ($target === '') {
                throw MisconfigurationException::because(
                    "tenant role [{$role->name}] has an empty unresolved redirect. Configure a redirect target, use [abort], or name an unresolved-tenant handler.",
                );
            }

            return $this->redirector->away($target);
        }

        $handler = $this->container->make($behavior);

        if (! $handler instanceof UnresolvedTenantHandler) {
            throw MisconfigurationException::because(
                "tenant unresolved handler [{$behavior}] must implement ["
                . UnresolvedTenantHandler::class
                . '].',
            );
        }

        return $handler->handle($request, $role);
    }
}
