<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Facades;

use Closure;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Facades\Facade;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantBatchResult;

/**
 * @method static null|(Tenant&Model) tenant()
 * @method static Tenant&Model tenantOrFail()
 * @method static ?string tenantKey()
 * @method static bool hasTenant()
 * @method static void setTenant((Tenant&Model)|null $tenant)
 * @method static void setTenantByKey(string $key)
 * @method static void establish(ResolutionOutcome $outcome)
 * @method static void setRole(?DomainRole $role)
 * @method static ?DomainRole currentRole()
 * @method static void replaceCurrentTenant(Tenant&Model $tenant)
 * @method static void forgetTenant()
 * @method static mixed forTenant((Tenant&Model)|string $tenant, Closure $callback)
 * @method static mixed withoutTenant(Closure $callback)
 * @method static mixed withoutTenantScope(Closure $callback)
 * @method static bool isBypassed()
 * @method static ?ResolutionOutcome resolution()
 * @method static Tenant&Model landlord()
 * @method static void actAsLandlord()
 * @method static bool isLandlord()
 * @method static TenantBatchResult runForEach(Builder|iterable|null $tenants, Closure $callback, bool $includeLandlord = false)
 * @method static string tenantScopedKey(string $key, Tenant|string|null $tenant = null)
 *
 * @see TenancyManager
 */
class Tenancy extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return TenancyManager::class;
    }
}
