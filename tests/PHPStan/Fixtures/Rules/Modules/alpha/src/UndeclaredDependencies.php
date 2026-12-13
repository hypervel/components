<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\Contracts\DeltaAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\Contracts\DeltaService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\Contracts\GammaAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\Contracts\GammaService;

#[DeltaAttribute]
class UndeclaredDependencies extends DeltaService
{
    /** @return null|DeltaService */
    public function indirect(DeltaService $service): mixed
    {
        DeltaService::create();

        return new DeltaService;
    }

    /** @return null|GammaService */
    #[GammaAttribute]
    public function devOnly(GammaService $service): mixed
    {
        GammaService::create();

        return new GammaService;
    }
}
