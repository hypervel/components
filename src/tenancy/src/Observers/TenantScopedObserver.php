<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\TenancyManager;

use function array_key_exists;
use function is_string;

class TenantScopedObserver
{
    /**
     * Create the tenant-scoped observer.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected Repository $config,
    ) {
    }

    /**
     * Assign and validate ownership before creating a model.
     */
    public function creating(Model $model): void
    {
        if ($this->tenancy->isBypassed()) {
            return;
        }

        $tenantKey = $this->tenantKeyForWrite($model);
        $preset = $model->getAttribute('tenant_id');

        if ($preset !== null && $preset !== $tenantKey) {
            throw TenantMismatchException::onCreate(
                $model::class,
                $preset,
                $tenantKey,
            );
        }

        $model->setAttribute('tenant_id', $tenantKey);
        $model->setRelation('tenant', $this->tenancy->tenant());
    }

    /**
     * Validate ownership before updating a model.
     */
    public function updating(Model $model): void
    {
        $this->guardOwnerAttribute($model, 'update');

        if ($this->tenancy->isBypassed()) {
            return;
        }

        $tenantKey = $this->tenantKeyForWrite($model);
        $given = $model->getAttribute('tenant_id');

        if ($given !== $tenantKey) {
            throw TenantMismatchException::onUpdate(
                $model::class,
                $given,
                $tenantKey,
            );
        }
    }

    /**
     * Validate ownership before deleting a model.
     */
    public function deleting(Model $model): void
    {
        $this->guardOwnerAttribute($model, 'delete');

        if ($this->tenancy->isBypassed()) {
            return;
        }

        $tenantKey = $this->tenantKeyForWrite($model);
        $given = $model->getAttribute('tenant_id');

        if ($given !== $tenantKey) {
            throw TenantMismatchException::onDelete(
                $model::class,
                $given,
                $tenantKey,
            );
        }
    }

    /**
     * Validate ownership when a model is hydrated.
     */
    public function retrieved(Model $model): void
    {
        if ($this->tenancy->isBypassed()) {
            return;
        }

        $tenantKey = $this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forRetrieval($model::class);

        // Partial projections can be read; eventful writes still require their owner.
        if (! array_key_exists('tenant_id', $model->getAttributes())) {
            return;
        }

        if ($model->getAttribute('tenant_id') !== $tenantKey) {
            throw TenantMismatchException::onRetrieval($model::class);
        }

        if ($this->config->boolean('tenancy.models.hydrate_tenant_relation')) {
            $model->setRelation('tenant', $this->tenancy->tenant());
        }
    }

    /**
     * Require ownership provenance for an eventful model write.
     */
    protected function guardOwnerAttribute(Model $model, string $operation): void
    {
        // Deletion must report the persisted owner to tenant-partitioned cache listeners.
        if ($model->isDirty('tenant_id')) {
            throw TenantMismatchException::onOwnershipColumnWrite(
                $model::class,
                'tenant_id',
                $this->tenancy->tenantKey() ?? 'bypass',
            );
        }

        $tenantKey = $model->getAttribute('tenant_id');

        if (is_string($tenantKey) && $tenantKey !== '') {
            return;
        }

        $modelClass = $model::class;

        throw new TenancyException(
            "An eventful {$operation} of tenant-scoped model [{$modelClass}] requires a non-empty [tenant_id] owner attribute. Select the owner column before using Eloquent model events, or use a raw query for a deliberate no-events write.",
        );
    }

    /**
     * Return the current tenant key for an ordinary write.
     */
    protected function tenantKeyForWrite(Model $model): string
    {
        $tenantKey = $this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forWrite($model::class);

        $this->tenancy->ensureTenantWriteAllowed($model::class);

        return $tenantKey;
    }
}
