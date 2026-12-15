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
        $tenantKey = $this->tenantKeyFromRequest($request);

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

    /**
     * Resolve the credential tenant key from an explicit binding or tagged sources.
     */
    protected function tenantKeyFromRequest(Request $request): ?string
    {
        // Resolve this optional integration only when a token role actually
        // uses it, so applications without one need no dummy implementation.
        if ($this->container->bound(TokenTenantSource::class)) {
            return $this->container
                ->make(TokenTenantSource::class)
                ->tenantKeyFromRequest($request);
        }

        $hasSources = false;

        foreach ($this->container->tagged(TokenTenantSource::TAG) as $source) {
            if (! $source instanceof TokenTenantSource) {
                throw MisconfigurationException::because(
                    'every service tagged as a token tenant source must implement ['
                    . TokenTenantSource::class
                    . '].',
                );
            }

            $hasSources = true;
            $tenantKey = $source->tenantKeyFromRequest($request);

            if ($tenantKey !== null) {
                return $tenantKey;
            }
        }

        if (! $hasSources) {
            throw MisconfigurationException::because(
                'a token-resolver role requires an application binding for ['
                . TokenTenantSource::class
                . '] or a package service tagged with ['
                . TokenTenantSource::TAG
                . '] that returns the authenticated credential tenant key.',
            );
        }

        return null;
    }
}
