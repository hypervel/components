<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console\Concerns;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

/**
 * @property TenantRepository $tenants
 *
 * @internal
 *
 * @phpstan-require-extends Command
 */
trait ResolvesTenantArgument
{
    /**
     * Resolve the command's tenant argument.
     */
    protected function tenantArgument(): Tenant
    {
        $identifier = (string) $this->argument('tenant');
        $tenant = $this->tenants->findByKeyOrSlug($identifier);

        if (! $tenant instanceof Tenant) {
            $this->fail("Tenant [{$identifier}] was not found.");
        }

        return $tenant;
    }
}
