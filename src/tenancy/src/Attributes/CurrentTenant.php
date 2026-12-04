<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Attributes;

use Attribute;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Container\ContextualAttribute;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenancyManager;

#[Attribute(Attribute::TARGET_PARAMETER)]
class CurrentTenant implements ContextualAttribute
{
    /**
     * Resolve the current tenant.
     */
    public static function resolve(self $attribute, Container $container): Tenant
    {
        return $container->make(TenancyManager::class)->tenantOrFail();
    }
}
