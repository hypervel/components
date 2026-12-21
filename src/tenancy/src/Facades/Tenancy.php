<?php

declare(strict_types=1);

// @TODO: Remove this exception once the installed PHP CS Fixer includes https://github.com/PHP-CS-Fixer/PHP-CS-Fixer/pull/9895.
// @php-cs-fixer-ignore phpdoc_types_order

namespace Hypervel\Tenancy\Facades;

use Closure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Facade;
use Hypervel\Tenancy\TenancyManager;

/**
 * @method static void actAsLandlord()
 * @method static void corsRoutes()
 * @method static \Hypervel\Tenancy\Resolution\DomainRole|null currentRole()
 * @method static void ensureTenantWriteAllowed(string $target)
 * @method static void establish(\Hypervel\Tenancy\Resolution\ResolutionOutcome $outcome)
 * @method static void flushState()
 * @method static void forgetTenant()
 * @method static TResult forLandlord<TResult>((Closure(): TResult) $callback)
 * @method static TResult forTenant<TResult>((\Hypervel\Tenancy\Contracts\Tenant&\Hypervel\Database\Eloquent\Model)|string $tenant, (Closure(): TResult) $callback)
 * @method static bool hasTenant()
 * @method static bool isBypassed()
 * @method static bool isLandlord()
 * @method static \Hypervel\Tenancy\Contracts\Tenant&\Hypervel\Database\Eloquent\Model landlord()
 * @method static void refreshTenant(\Hypervel\Tenancy\Contracts\Tenant&\Hypervel\Database\Eloquent\Model $tenant)
 * @method static \Hypervel\Tenancy\Resolution\ResolutionOutcome|null resolution()
 * @method static void routes(null|array<string, mixed> $attributes = null)
 * @method static \Hypervel\Tenancy\TenantBatchResult runForEach(null|\Hypervel\Database\Eloquent\Builder<covariant \Hypervel\Database\Eloquent\Model&\Hypervel\Tenancy\Contracts\Tenant>|iterable<mixed, \Hypervel\Database\Eloquent\Model&\Hypervel\Tenancy\Contracts\Tenant> $tenants, Closure $callback, bool $includeLandlord = false)
 * @method static void setRole(\Hypervel\Tenancy\Resolution\DomainRole|null $role)
 * @method static void setTenant((\Hypervel\Tenancy\Contracts\Tenant&\Hypervel\Database\Eloquent\Model)|null $tenant)
 * @method static void setTenantByKey(string $key)
 * @method static bool shouldRegisterRoutes()
 * @method static (\Hypervel\Tenancy\Contracts\Tenant&\Hypervel\Database\Eloquent\Model)|null tenant()
 * @method static string|null tenantKey()
 * @method static \Hypervel\Tenancy\Contracts\Tenant&\Hypervel\Database\Eloquent\Model tenantOrFail()
 * @method static string tenantScopedKey(string $key, \Hypervel\Tenancy\Contracts\Tenant|string|null $tenant = null)
 * @method static TResult withoutTenant<TResult>((Closure(): TResult) $callback)
 * @method static TResult withoutTenantScope<TResult>((Closure(): TResult) $callback)
 *
 * @see \Hypervel\Tenancy\TenancyManager
 */
class Tenancy extends Facade
{
    /**
     * Prevent tenancy from registering its credential routes automatically.
     *
     * The route registration flag persists in shared static state for the worker
     * lifetime and affects route bootstrapping.
     */
    #[BootOnly]
    public static function ignoreRoutes(): void
    {
        TenancyManager::ignoreRoutes();
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return TenancyManager::class;
    }
}
