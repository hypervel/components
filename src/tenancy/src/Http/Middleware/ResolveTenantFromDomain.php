<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\ResolverResultType;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;

/**
 * Resolve a request tenant directly from the serving domain record.
 *
 * Unlike ResolveTenant::handle(), which accepts a configured role name,
 * handle() accepts a mode ('optional' or null) and derives the effective
 * role and guard from the matched domain row.
 */
class ResolveTenantFromDomain extends ResolveTenant
{
    /**
     * Resolve and establish the request tenant from the serving domain.
     */
    public function handle(
        Request $request,
        Closure $next,
        ?string $mode = null,
    ): mixed {
        $optional = $mode === 'optional';

        if (
            $optional
            && (
                $this->tenancy->resolution() !== null
                || $this->tenancy->currentRole() !== null
            )
        ) {
            return $next($request);
        }

        $surface = $this->surfaces->match($request->getHost());

        if ($optional && $surface?->isLandlord()) {
            $this->establishResolvedTenant(new ResolutionOutcome(
                $this->tenancy->landlord(),
                'surface',
                $surface->role,
            ));

            return $next($request);
        }

        $result = $this->resolvers
            ->get('domain')
            ->resolve($request);

        if ($result->type === ResolverResultType::Resolved && $result->domain !== null) {
            /** @var Model&TenantContract $tenant */
            $tenant = $result->tenant;
            $role = $this->roles->get($result->domain->role);
            $outcome = new ResolutionOutcome(
                $tenant,
                'domain',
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

        if ($optional && $result->type === ResolverResultType::NotApplicable) {
            if ($surface !== null && ! $surface->role->requiresTenant) {
                $this->tenancy->setRole($surface->role);
                $this->auth->shouldUse($surface->role->guard);
            }

            return $next($request);
        }

        return $this->failures->handle(
            $request,
            $surface?->role,
            'domain',
        );
    }
}
