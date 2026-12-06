<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Attributes;

use Attribute;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Container\ExecutionScopedAttribute;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenancyManager;

#[Attribute(Attribute::TARGET_PARAMETER)]
class CurrentTenant implements ExecutionScopedAttribute
{
    /**
     * Determine whether the resolved tenant belongs to the current execution.
     */
    public function isExecutionScoped(): bool
    {
        return true;
    }

    /**
     * Resolve the current tenant.
     */
    public static function resolve(self $attribute, Container $container): Tenant
    {
        return $container->make(TenancyManager::class)->tenantOrFail();
    }
}
