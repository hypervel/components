<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

class TenantArchivedException extends TenancyException
{
    /**
     * Create an exception for a write under an archived tenant.
     */
    public static function forWrite(string $model): self
    {
        return new self("Cannot write [{$model}] while the tenant is archived. Restore the tenant before ordinary writes, or use the owning export or purge operation.");
    }
}
