<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

final readonly class TenantAccessGrantRecord
{
    /**
     * Create a tenant access-grant record.
     */
    public function __construct(
        public ?string $grantType,
        public bool $isActive,
    ) {
    }
}
