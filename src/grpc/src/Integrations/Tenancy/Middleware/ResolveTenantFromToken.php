<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Integrations\Tenancy\Middleware;

use Closure;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Grpc\StatusCode;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Enums\ResolverResultType;
use Hypervel\Tenancy\Events\TenantResolutionFailed;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Resolution\Concerns\EstablishesResolvedTenant;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\TokenResolver;
use Hypervel\Tenancy\TenancyManager;

use function count;

class ResolveTenantFromToken
{
    use EstablishesResolvedTenant;

    /**
     * Create the post-auth gRPC token-resolution middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TokenResolver $resolver,
        protected Repository $config,
        protected AuthFactory $auth,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Resolve and establish the authenticated credential tenant.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $role = $this->tenancy->currentRole();

        if ($role === null || $role->resolver !== 'token') {
            throw MisconfigurationException::because(
                'tenancy.grpc.resolve-token must run only after tenancy.grpc.resolve selected a token-resolver role. Remove it from non-token and landlord RPC routes.',
            );
        }

        $metadata = $request->headers->all(
            $this->config->string('tenancy.resolvers.header.name'),
        );
        $result = $this->resolver->resolve($request);

        if ($result->type === ResolverResultType::Invalid) {
            $this->deny($request);
        }

        if ($result->type === ResolverResultType::NotApplicable) {
            if ($metadata !== [] || $role->requiresTenant) {
                $this->deny($request);
            }

            return $next($request);
        }

        /** @var Model&Tenant $tenant */
        $tenant = $result->tenant;

        if (
            $metadata !== []
            && (
                count($metadata) !== 1
                || $metadata[0] !== $tenant->getTenantKey()
            )
        ) {
            $this->deny($request);
        }

        $outcome = new ResolutionOutcome(
            $tenant,
            'token',
            $role,
        );

        $this->establishResolvedTenant($outcome);

        return $next($request);
    }

    /**
     * Dispatch the resolution failure and return a uniform denial.
     */
    protected function deny(Request $request): never
    {
        if ($this->events->hasListeners(TenantResolutionFailed::class)) {
            $this->events->dispatch(
                new TenantResolutionFailed($request, 'token'),
            );
        }

        throw new RpcException(
            StatusCode::NotFound,
            TenancyIntegration::TENANT_NOT_FOUND_MESSAGE,
        );
    }
}
