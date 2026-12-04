<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Grpc\Middleware;

use Closure;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\StatusCode;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\ResolverResultType;
use Hypervel\Tenancy\Events\TenantResolutionFailed;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Grpc\GrpcIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\Concerns\EstablishesResolvedTenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\HeaderResolver;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;

class ResolveTenant
{
    use EstablishesResolvedTenant;

    /**
     * Create the gRPC tenant-resolution middleware.
     */
    public function __construct(
        protected DomainRoleRegistry $roles,
        protected SurfaceMatcher $surfaces,
        protected HeaderResolver $resolver,
        protected TenancyManager $tenancy,
        protected TenantRepository $repository,
        protected AuthFactory $auth,
        protected Dispatcher $events,
        protected ConfigRepository $config,
    ) {
    }

    /**
     * Resolve and establish the RPC tenant.
     */
    public function handle(
        Request $request,
        Closure $next,
        string $roleName,
    ): mixed {
        $role = $this->roles->get($roleName);
        $surface = $this->surfaces->match($request->getHost());

        if ($surface?->isLandlord() || $role->isLandlord()) {
            if (! $surface?->isLandlord() || ! $role->isLandlord()) {
                $this->deny($request, 'surface');
            }

            return $this->resolveLandlord($request, $next, $role);
        }

        $this->tenancy->setRole($role);
        $this->auth->shouldUse($role->guard);

        if ($role->resolver === 'token') {
            return $next($request);
        }

        if ($role->resolver !== 'header') {
            throw MisconfigurationException::because(
                "gRPC tenant role [{$role->name}] uses unsupported resolver [{$role->resolver}]. Use a [header] or [token] resolver for tenant-aware RPC routes.",
            );
        }

        $result = $this->resolver->resolve($request);

        if ($result->type === ResolverResultType::Invalid) {
            $this->deny($request, 'header');
        }

        if ($result->type === ResolverResultType::NotApplicable) {
            if ($role->requiresTenant) {
                $this->deny($request, 'header');
            }

            return $next($request);
        }

        /** @var Model&TenantContract $tenant */
        $tenant = $result->tenant;

        $this->establishResolvedTenant(new ResolutionOutcome(
            $tenant,
            'header',
            $role,
        ));

        return $next($request);
    }

    /**
     * Establish the landlord from its configured RPC authority.
     */
    protected function resolveLandlord(
        Request $request,
        Closure $next,
        DomainRole $role,
    ): mixed {
        $metadata = $request->headers->all(
            $this->config->string('tenancy.resolvers.header.name'),
        );

        if (
            $metadata !== []
            && (
                count($metadata) !== 1
                || $metadata[0] !== Tenant::LANDLORD_KEY
            )
        ) {
            $this->deny($request, 'surface');
        }

        $this->repository->ensureLandlordDomainIsAvailable(
            $this->surfaces->landlordRegistrableDomain(),
        );

        $this->establishResolvedTenant(new ResolutionOutcome(
            $this->tenancy->landlord(),
            'surface',
            $role,
        ));

        return $next($request);
    }

    /**
     * Dispatch the resolution failure and return a uniform denial.
     */
    protected function deny(Request $request, string $resolver): never
    {
        if ($this->events->hasListeners(TenantResolutionFailed::class)) {
            $this->events->dispatch(
                new TenantResolutionFailed($request, $resolver),
            );
        }

        throw new RpcException(
            StatusCode::NotFound,
            GrpcIntegration::TENANT_NOT_FOUND_MESSAGE,
        );
    }
}
