<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database;

use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Query\Builder;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyManager;

class TenantQueryFactory
{
    /**
     * Create the tenant query factory.
     */
    public function __construct(
        protected DatabaseManager $database,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Begin a raw query constrained to the current tenant.
     */
    public function table(string $table): Builder
    {
        $tenantKey = $this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forRawQuery($table);

        return $this->database
            ->table($table)
            ->where('tenant_id', $tenantKey);
    }
}
