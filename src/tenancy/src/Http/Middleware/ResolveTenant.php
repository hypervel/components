<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\ResolverResultType;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\RoleMismatchException;
use Hypervel\Tenancy\Resolution\Concerns\EstablishesResolvedTenant;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionFailureHandler;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\Resolution\TenantResolverRegistry;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ResolveTenant
{
    use EstablishesResolvedTenant;

    /**
     * Create the tenant-resolution middleware.
     */
    public function __construct(
        protected SurfaceMatcher $surfaces,
        protected DomainRoleRegistry $roles,
        protected TenantResolverRegistry $resolvers,
        protected TenancyManager $tenancy,
        protected TenantRepository $repository,
        protected AuthFactory $auth,
        protected Dispatcher $events,
        protected Redirector $redirector,
        protected ResolutionFailureHandler $failures,
        protected TenantOriginGenerator $origins,
    ) {
    }

    /**
     * Resolve and establish the request tenant.
     */
    public function handle(
        Request $request,
        Closure $next,
        ?string $roleName = null,
    ): mixed {
        $surface = $this->surfaces->match($request->getHost());
        $role = $roleName === null
            ? null
            : $this->roles->get($roleName);

        if ($surface?->isLandlord()) {
            if ($role !== null && ! $role->isLandlord()) {
                throw RoleMismatchException::nonLandlordOnLandlordHost(
                    $role->name,
                    $request->getHost(),
                );
            }

            $this->repository->ensureLandlordDomainIsAvailable(
                $this->surfaces->landlordRegistrableDomain(),
            );

            $tenant = $this->tenancy->landlord();
            $outcome = new ResolutionOutcome(
                $tenant,
                'surface',
                $surface->role,
            );
            $this->establishResolvedTenant($outcome);

            return $next($request);
        }

        if ($role?->isLandlord()) {
            throw RoleMismatchException::landlordOffHost(
                $request->getHost(),
            );
        }

        $role ??= $surface?->role;

        if ($role !== null) {
            $this->tenancy->setRole($role);
            $this->auth->shouldUse($role->guard);
        }

        if ($role?->resolver === 'token') {
            return $next($request);
        }

        if (
            $surface !== null
            && $role !== null
            && ! $role->requiresTenant
            && $roleName === null
        ) {
            return $next($request);
        }

        $resolverName = $role === null ? 'domain' : $role->resolver;
        $result = $this->resolvers
            ->get($resolverName)
            ->resolve($request);

        if ($result->type === ResolverResultType::Invalid) {
            return $this->failures->handle(
                $request,
                $role,
                $resolverName,
            );
        }

        if ($result->type === ResolverResultType::Resolved) {
            /** @var Model&TenantContract $tenant */
            $tenant = $result->tenant;

            if ($result->domain !== null) {
                $domainRole = $this->roles->get($result->domain->role);

                if (
                    $roleName !== null
                    && $domainRole->name !== $role?->name
                ) {
                    throw RoleMismatchException::forDomain(
                        $roleName,
                        $domainRole->name,
                        $request->getHost(),
                    );
                }

                $role = $domainRole;
            }

            if ($role === null) {
                throw MisconfigurationException::because(
                    "tenant resolver [{$resolverName}] resolved a tenant without an effective domain role. Configure the route or matched domain with a tenant role.",
                );
            }

            $outcome = new ResolutionOutcome(
                $tenant,
                $resolverName,
                $role,
                $result->domain,
            );

            if ($redirect = $this->canonicalRedirect($request, $outcome)) {
                // Keep the match available to diagnostics without establishing a tenant for the redirect.
                $request->attributes->set(ResolutionOutcome::class, $outcome);

                return $redirect;
            }

            $this->establishResolvedTenant($outcome);

            return $next($request);
        }

        if ($role !== null && ! $role->requiresTenant) {
            return $next($request);
        }

        return $this->failures->handle(
            $request,
            $role,
            $resolverName,
        );
    }

    /**
     * Return the canonical primary-domain redirect when required.
     */
    protected function canonicalRedirect(
        Request $request,
        ResolutionOutcome $outcome,
    ): ?RedirectResponse {
        $domain = $outcome->domain;

        if (
            $domain === null
            || $domain->isPrimary
            || $domain->canonicalBehavior === DomainCanonicalBehavior::Serve
        ) {
            return null;
        }

        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            throw new NotFoundHttpException;
        }

        $hostname = $this->repository->primaryHostname(
            $outcome->tenant->getTenantKey(),
            $outcome->role->name,
        );

        if ($hostname === null) {
            throw new NotFoundHttpException;
        }

        return $this->redirector->away(
            $this->origins->generate($hostname, $outcome->role)
                . $request->getRequestUri(),
            301,
        );
    }
}
