<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\ResolverResultType;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Resolution\Concerns\EstablishesResolvedTenant;
use Hypervel\Tenancy\Resolution\ResolutionFailureHandler;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\TokenResolver;
use Hypervel\Tenancy\TenancyManager;

class ResolveTenantFromToken
{
    use EstablishesResolvedTenant;

    /**
     * Create the post-auth token resolution middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TokenResolver $resolver,
        protected ResolutionFailureHandler $failures,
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
                'tenancy.resolve-token must run only after tenancy.resolve selected a token-resolver role. Remove it from non-token and landlord routes.',
            );
        }

        $result = $this->resolver->resolve($request);

        if ($result->type === ResolverResultType::Invalid) {
            return $this->failures->handle($request, $role, 'token');
        }

        if ($result->type === ResolverResultType::NotApplicable) {
            return $role->requiresTenant
                ? $this->failures->handle($request, $role, 'token')
                : $next($request);
        }

        /** @var Model&TenantContract $tenant */
        $tenant = $result->tenant;

        $outcome = new ResolutionOutcome(
            $tenant,
            'token',
            $role,
        );

        $this->establishResolvedTenant($outcome);

        return $next($request);
    }
}
