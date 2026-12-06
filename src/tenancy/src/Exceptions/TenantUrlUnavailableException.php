<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

class TenantUrlUnavailableException extends TenancyException
{
    /**
     * Create an exception for a missing tenant surface.
     */
    public static function noServingDomain(
        string $tenantKey,
        string $role,
    ): self {
        return new self("Tenant [{$tenantKey}] has no serving domain for role [{$role}]. Add and activate that domain, change tenancy.urls.origin_role, or generate a URL for a role the tenant has.");
    }

    /**
     * Create an exception for a missing landlord hostname.
     */
    public static function forLandlordHost(): self
    {
        return new self('The landlord has no configured surface hostname. Configure TENANCY_LANDLORD_HOSTNAMES with the canonical landlord hostname.');
    }

    /**
     * Create an exception for a tenant and role from different surface types.
     */
    public static function roleNotAvailableToTenant(
        string $tenantKey,
        string $role,
    ): self {
        return new self("Tenant [{$tenantKey}] cannot generate URLs for role [{$role}]. Use the landlord role only with the landlord tenant, and tenant roles only with customer tenants.");
    }

    /**
     * Create an exception for a route with incompatible scheme or port requirements.
     */
    public static function incompatibleTransport(string $route, string $origin): self
    {
        return new self("The scheme or port required by route [{$route}] does not match tenant origin [{$origin}].");
    }

    /**
     * Create an exception for a declared route domain mismatch.
     */
    public static function declaredDomainMismatch(string $route, string $declaredOrigin, string $role): self
    {
        return new self("Route [{$route}] declares origin [{$declaredOrigin}], which does not match tenant role [{$role}]. Make the route host-neutral or target the role its declared domain belongs to.");
    }
}
