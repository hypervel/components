<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\PHPStan\Schema\BlueprintMacroCall;
use Hypervel\Tenancy\PHPStan\TenancyBlueprintMacros;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

class TenancyBlueprintMacrosTest extends TestCase
{
    use VerifiesDoubles;

    public function testTenantUuidAddsTenantIdUuidColumn(): void
    {
        $call = Double::for(BlueprintMacroCall::class)->strict();
        $call->expects('addColumn')->with('uuid', 'tenant_id');

        (new TenancyBlueprintMacros)->apply('tenantUuid', $call);
    }

    #[TestWith(['sameTenantForeign'])]
    #[TestWith(['tenantUnique'])]
    public function testConstraintOnlyMacrosDoNotAddColumns(string $macro): void
    {
        $call = Double::for(BlueprintMacroCall::class)->strict();
        $call->expects('addColumn')->never();

        (new TenancyBlueprintMacros)->apply($macro, $call);
    }
}
