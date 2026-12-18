<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Integrations\Tenancy;

use Hypervel\Http\Request;
use Hypervel\Support\Uri;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use League\Uri\Contracts\UriException;

use function in_array;
use function is_string;

class StatefulRequestResolver
{
    /**
     * Create the stateful-request resolver.
     */
    public function __construct(
        protected DomainNormalizer $domains,
        protected DomainRoleRegistry $roles,
        protected SurfaceMatcher $surfaces,
        protected TenantRepository $repository,
        protected TenantOriginGenerator $origins,
    ) {
    }

    /**
     * Determine whether a request came from an authoritative tenant origin.
     */
    public function isStateful(Request $request): bool
    {
        $value = $request->headers->get('referer')
            ?: $request->headers->get('origin');

        if (! is_string($value)) {
            return false;
        }

        try {
            $uri = Uri::of($value);
        } catch (UriException) {
            return false;
        }

        $scheme = $uri->scheme();
        $host = $uri->host();

        if (
            ! is_string($scheme)
            || ! in_array($scheme, ['http', 'https'], true)
            || ! is_string($host)
            || $uri->user() !== null
        ) {
            return false;
        }

        try {
            $hostname = $this->domains
                ->normalizeSurfaceHostname($host);
        } catch (InvalidDomainException) {
            return false;
        }

        $surface = $this->surfaces->match($hostname);
        $role = $surface?->role;

        if ($role === null) {
            $domain = $this->repository->findByHostname($hostname, $request);

            if (
                $domain === null
                || $domain->tenantKey === Tenant::LANDLORD_KEY
                || $domain->role === DomainRole::LANDLORD_NAME
            ) {
                return false;
            }

            $tenant = $this->repository->findByKey($domain->tenantKey);

            if ($tenant === null || ! $tenant->isActive()) {
                return false;
            }

            $role = $this->roles->get($domain->role);
        }

        $authority = $hostname
            . ($uri->port() === null ? '' : ":{$uri->port()}");
        $origin = "{$scheme}://{$authority}";

        return $this->origins->generate($hostname, $role) === $origin;
    }
}
