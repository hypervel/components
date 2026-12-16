<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;

class TokenTenantBinding
{
    /**
     * Create the token tenant-binding validator.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TenantRepository $repository,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Validate a credential's tenant owner against the current tenant or token-resolver role.
     */
    public function validate(
        string $tokenTenantKey,
        string $guardName,
        bool $isValid = true,
    ): bool {
        $currentTenantKey = $this->tenancy->tenantKey();

        if ($currentTenantKey !== null) {
            if ($tokenTenantKey !== $currentTenantKey) {
                if (
                    Tenant::isCanonicalKey($tokenTenantKey)
                    && $this->events->hasListeners(CrossTenantTokenAttempt::class)
                ) {
                    $this->events->dispatch(new CrossTenantTokenAttempt(
                        $tokenTenantKey,
                        $currentTenantKey,
                    ));
                }

                return false;
            }

            return $isValid;
        }

        if (! Tenant::isCanonicalKey($tokenTenantKey)) {
            return false;
        }

        $role = $this->tenancy->currentRole();

        if ($role?->resolver !== 'token' || $role->guard !== $guardName) {
            return false;
        }

        if ($tokenTenantKey === Tenant::LANDLORD_KEY) {
            if ($this->events->hasListeners(CrossTenantTokenAttempt::class)) {
                $this->events->dispatch(new CrossTenantTokenAttempt(
                    $tokenTenantKey,
                    null,
                ));
            }

            return false;
        }

        if (! $isValid) {
            return false;
        }

        $tenant = $this->repository->findByKey($tokenTenantKey);

        return $tenant !== null && $tenant->isActive();
    }

    /**
     * Return the current user-cache scope for the given token guard.
     */
    public function userCacheScope(string $guardName): string
    {
        $tenantKey = $this->tenancy->tenantKey();

        if ($tenantKey !== null) {
            return "tenant:{$tenantKey}";
        }

        $role = $this->tenancy->currentRole();

        if ($role?->resolver === 'token' && $role->guard === $guardName) {
            return "token-role:{$role->name}";
        }

        return 'central';
    }

    /**
     * Return the owner tenant scope to seed after token-role discovery succeeds.
     */
    public function discoveryOwnerScope(?string $tokenTenantKey, string $guardName): ?string
    {
        if (
            $this->tenancy->tenantKey() !== null
            || $tokenTenantKey === null
            || $tokenTenantKey === ''
        ) {
            return null;
        }

        $role = $this->tenancy->currentRole();

        if ($role?->resolver !== 'token' || $role->guard !== $guardName) {
            return null;
        }

        return "tenant:{$tokenTenantKey}";
    }
}
