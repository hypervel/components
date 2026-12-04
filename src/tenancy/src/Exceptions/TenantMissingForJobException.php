<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

class TenantMissingForJobException extends TenancyException
{
    /**
     * Create an exception for a tenant-required job dispatched without a tenant.
     */
    public static function forRequiredJob(string $job): self
    {
        return new self("Job [{$job}] requires tenant context, but its payload carries no tenant key. Dispatch it while a tenant is established, or remove the TenantRequired marker if tenantless execution is valid.");
    }

    /**
     * Create an exception for a job whose tenant cannot be restored.
     */
    public static function forJob(string $job, string $tenantKey): self
    {
        return new self("Job [{$job}] cannot restore tenant [{$tenantKey}]. Restore the tenant before retrying, or discard the tenant-bound job.");
    }
}
