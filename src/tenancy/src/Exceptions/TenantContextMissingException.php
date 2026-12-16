<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

class TenantContextMissingException extends TenancyException
{
    /**
     * Create an exception for an Eloquent query.
     */
    public static function forQuery(string $model): self
    {
        return new self("No tenant context is available for a query on [{$model}]. Resolve a tenant, wrap the call in Tenancy::forTenant(), or use BypassTenancy for an explicitly unscoped surface.");
    }

    /**
     * Create an exception for an Eloquent write.
     */
    public static function forWrite(string $model): self
    {
        return new self("No tenant context is available for a write on [{$model}]. Resolve a tenant, wrap the call in Tenancy::forTenant(), or perform deliberate unscoped work inside Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for a tenant-owned pivot relation.
     */
    public static function forPivotRelation(string $model): self
    {
        return new self("No tenant context is available for the tenant-owned pivot relation on [{$model}]. Resolve a tenant or wrap the call in Tenancy::forTenant(); bypass does not supply the pivot's ownership value.");
    }

    /**
     * Create an exception for an unowned bulk insert in bypass mode.
     */
    public static function forBulkInsert(string $model): self
    {
        return new self("A bypassed bulk insert on [{$model}] must provide tenant_id on every row. Assign each owner explicitly, or leave bypass mode and let the current tenant be injected.");
    }

    /**
     * Create an exception for model hydration.
     */
    public static function forRetrieval(string $model): self
    {
        return new self("No tenant context is available while hydrating [{$model}]. Keep its tenant scope enabled, or perform deliberate unscoped work inside Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for the current-tenant binding.
     */
    public static function forCurrentTenant(): self
    {
        return new self('No tenant is currently established. Resolve a tenant or wrap the call in Tenancy::forTenant().');
    }

    /**
     * Create an exception for a cached auth user lookup.
     */
    public static function forAuthCacheKey(string $model): self
    {
        return new self("No tenant context is available for the cached auth provider model [{$model}]. Resolve a tenant or wrap the lookup in Tenancy::forTenant().");
    }

    /**
     * Create an exception for a raw Redis key.
     */
    public static function forRedisKey(): self
    {
        return new self('No tenant context is available for a tenant-scoped Redis key. Resolve a tenant, pass an explicit tenant, or use the unscoped key deliberately.');
    }

    /**
     * Create an exception for a tenant disk.
     */
    public static function forDisk(string $baseDisk): self
    {
        return new self("No tenant context is available for a tenant disk backed by [{$baseDisk}]. Resolve a tenant, wrap the call in Tenancy::forTenant(), or choose an unscoped disk.");
    }

    /**
     * Create an exception for the tenant cache store.
     */
    public static function forCacheStore(): self
    {
        return new self('No tenant context is available for the tenant cache store. Resolve a tenant, wrap the call in Tenancy::forTenant(), or choose an unscoped store.');
    }

    /**
     * Create an exception for a Scout search.
     */
    public static function forScoutSearch(string $model): self
    {
        return new self("No tenant context is available for a Scout search on [{$model}]. Resolve a tenant, wrap the call in Tenancy::forTenant(), or perform deliberate global search work inside Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for direct-search credentials.
     */
    public static function forScoutCredentials(): self
    {
        return new self('No tenant context is available for direct-search credentials. Resolve an active tenant or wrap issuance in Tenancy::forTenant().');
    }

    /**
     * Create an exception for an outbound gRPC client.
     */
    public static function forGrpcClient(): self
    {
        return new self('No tenant context is available for this tenant-required gRPC client. Resolve a tenant or wrap the call in Tenancy::forTenant().');
    }

    /**
     * Create an exception for database presence validation.
     */
    public static function forValidation(string $table): self
    {
        return new self("No tenant context is available for presence validation on [{$table}]. Resolve a tenant, wrap the call in Tenancy::forTenant(), or perform deliberate global validation inside Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for token issuance on a tenant-scoped user.
     */
    public static function forTokenIssuance(string $model): self
    {
        return new self("No tenant context is available to issue a token for tenant-scoped user [{$model}]. Resolve a tenant or wrap issuance in Tenancy::forTenant().");
    }
}
