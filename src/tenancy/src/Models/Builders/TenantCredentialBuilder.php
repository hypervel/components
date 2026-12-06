<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Builders;

use Hypervel\Database\Eloquent\Model;

use function array_key_exists;

/**
 * @template TModel of Model
 * @extends TenantEloquentBuilder<TModel>
 */
class TenantCredentialBuilder extends TenantEloquentBuilder
{
    /**
     * Update credentials without reassigning their ownership.
     */
    public function update(array $values): int
    {
        if (array_key_exists('tenant_id', $values)
            && ! $this->tenancy->isBypassed()
            && ($tenantKey = $this->tenancy->tenantKey()) !== null
            && $values['tenant_id'] === $tenantKey) {
            // Device approval carries its original owner among the authorization attributes.
            unset($values['tenant_id']);
        }

        return parent::update($values);
    }

    /**
     * Guard tenant writes while allowing central credential operations.
     */
    protected function tenantKeyForBulkWrite(): ?string
    {
        if ($this->tenancy->isBypassed()) {
            return null;
        }

        $this->tenancy->ensureTenantWriteAllowed($this->getModel()::class);

        return $this->tenancy->tenantKey();
    }
}
