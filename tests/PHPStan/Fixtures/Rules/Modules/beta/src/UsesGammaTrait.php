<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\Contracts\GammaService;

/**
 * @api
 */
trait UsesGammaTrait
{
    public function callGamma(): GammaService
    {
        return GammaService::create();
    }
}
