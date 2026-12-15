<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Validation;

use Hypervel\Tenancy\Database\TenantTableOwnershipResolver;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Validation\DatabaseCondition;
use Hypervel\Validation\DatabaseConditionOperator;
use Hypervel\Validation\DatabaseConditions;
use Hypervel\Validation\PresenceQuery;

class TenantPresenceConditions
{
    /**
     * Create the tenant presence condition resolver.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TenantTableOwnershipResolver $ownership,
    ) {
    }

    /**
     * Resolve tenant scoping conditions for a SQL presence query.
     */
    public function resolve(PresenceQuery $query): ?DatabaseConditions
    {
        if ($this->tenancy->isBypassed()) {
            return null;
        }

        if (! $this->ownership->isTenantOwned($query->connection, $query->collection)) {
            return null;
        }

        $tenantKey = $this->tenancy->tenantKey();

        if ($tenantKey === null) {
            throw TenantContextMissingException::forValidation($query->collection);
        }

        return new DatabaseConditions(
            new DatabaseCondition('tenant_id', DatabaseConditionOperator::Equals, $tenantKey),
        );
    }
}
