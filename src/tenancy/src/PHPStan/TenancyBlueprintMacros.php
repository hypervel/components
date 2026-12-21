<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\PHPStan;

use Hypervel\PHPStan\Schema\BlueprintMacroCall;
use Hypervel\PHPStan\Schema\BlueprintMacroExtension;
use Hypervel\Tenancy\Database\Schema\TenancyBlueprints;

use function array_fill_keys;

class TenancyBlueprintMacros implements BlueprintMacroExtension
{
    /**
     * Get the tenant schema macros.
     */
    public function getMacros(): array
    {
        return array_fill_keys(['tenantUuid', 'tenantUnique', 'sameTenantForeign'], TenancyBlueprints::class);
    }

    /**
     * Describe the columns added by tenant schema macros.
     */
    public function apply(string $macro, BlueprintMacroCall $call): void
    {
        if ($macro === 'tenantUuid') {
            $call->addColumn('uuid', 'tenant_id');
        }
    }
}
