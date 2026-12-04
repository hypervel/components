<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\TenancyManager;

class TenantCredentialObserver
{
    /**
     * Create the credential observer.
     */
    public function __construct(protected TenancyManager $tenancy)
    {
    }

    /**
     * Validate ownership before updating a credential.
     */
    public function updating(Model $model): void
    {
        $this->ensureOwnership($model, 'update');
    }

    /**
     * Validate ownership before deleting a credential.
     */
    public function deleting(Model $model): void
    {
        $this->ensureOwnership($model, 'delete');
    }

    /**
     * Guard instance writes, which do not apply the listing scope.
     */
    protected function ensureOwnership(Model $model, string $operation): void
    {
        $tenantKey = $this->tenancy->tenantKey();

        if ($model->isDirty('tenant_id')) {
            throw TenantMismatchException::onOwnershipColumnWrite(
                $model::class,
                'tenant_id',
                $tenantKey ?? 'bypass',
            );
        }

        if ($tenantKey === null || $this->tenancy->isBypassed()) {
            return;
        }

        $owner = $model->getAttribute('tenant_id');

        if ($owner !== $tenantKey) {
            throw $operation === 'delete'
                ? TenantMismatchException::onDelete($model::class, $owner, $tenantKey)
                : TenantMismatchException::onUpdate($model::class, $owner, $tenantKey);
        }

        $this->tenancy->ensureTenantWriteAllowed($model::class);
    }
}
