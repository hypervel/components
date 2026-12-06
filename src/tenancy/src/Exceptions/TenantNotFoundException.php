<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

class TenantNotFoundException extends TenancyException
{
    /**
     * Create an exception for a missing tenant key.
     */
    public static function forKey(string $key): self
    {
        return new self("Tenant [{$key}] could not be found. Use an existing tenant UUID or create the tenant before establishing context.");
    }
}
