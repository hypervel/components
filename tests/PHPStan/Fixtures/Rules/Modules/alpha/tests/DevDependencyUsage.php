<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\Tests;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\Contracts\DeltaService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\Contracts\GammaService;

class DevDependencyUsage
{
    public function usesDevDependency(): GammaService
    {
        return GammaService::create();
    }

    public function usesUndeclaredDependency(): DeltaService
    {
        return DeltaService::create();
    }
}
