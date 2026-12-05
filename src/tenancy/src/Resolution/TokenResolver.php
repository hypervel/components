<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Container\Container;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TenantResolver;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

class TokenResolver implements TenantResolver
{
    /**
     * Create the token tenant resolver.
     */
    public function __construct(
        protected Container $container,
        protected TenantRepository $repository,
    ) {
    }

    /**
     * Resolve a tenant from the authenticated credential.
     */
    public function resolve(Request $request): ResolverResult
    {
        // Resolve this optional integration only when a token role actually
        // uses it, so applications without one need no dummy implementation.
        if (! $this->container->bound(TokenTenantSource::class)) {
            throw MisconfigurationException::because(
                'a token-resolver role requires an application binding for ['
                . TokenTenantSource::class
                . '] that returns the authenticated credential tenant key.',
            );
        }

        $tenantKey = $this->container
            ->make(TokenTenantSource::class)
            ->tenantKeyFromRequest($request);

        if ($tenantKey === null) {
            return ResolverResult::notApplicable();
        }

        if (
            ! Tenant::isCanonicalKey($tenantKey)
            || $tenantKey === Tenant::LANDLORD_KEY
        ) {
            return ResolverResult::invalid();
        }

        $tenant = $this->repository->findByKey($tenantKey);

        if ($tenant === null || ! $tenant->isActive()) {
            return ResolverResult::invalid();
        }

        return ResolverResult::resolved($tenant);
    }
}
