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

    #[TestWith([true, 'trigger_id', false, true], 'missing column')]
    #[TestWith([true, 'trigger_id', true, false], 'existing column')]
    #[TestWith([true, 'trigger_id', null, false], 'unknown column presence')]
    #[TestWith([true, null, null, true], 'dynamic column name')]
    #[TestWith([false, 'trigger_id', false, false], 'alter table')]
    public function testSameTenantForeignColumnChanges(bool $creating, ?string $localKey, ?bool $hasColumn, bool $addsColumn): void
    {
        $call = Double::for(BlueprintMacroCall::class)->strict();
        $call->allows('creating')->returns($creating);
        $call->allows('name')->with(1, 'localKey')->returns($localKey);
        $call->allows('hasColumn')->with($localKey)->returns($hasColumn);

        if ($addsColumn) {
            $call->expects('addColumn')->with('uuid', $localKey);
        } else {
            $call->expects('addColumn')->never();
        }

        (new TenancyBlueprintMacros)->apply('sameTenantForeign', $call);
    }
}
