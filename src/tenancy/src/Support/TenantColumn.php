<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

class TenantColumn
{
    /**
     * Determine whether an assignment targets the physical tenant ownership column.
     */
    public static function isOwnershipColumn(string $name): bool
    {
        $segments = explode('.', explode('->', $name, 2)[0]);

        return strcasecmp(end($segments), 'tenant_id') === 0;
    }
}
