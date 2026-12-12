<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\Tests;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\UsesGammaTrait;

class UsesBetaTrait
{
    use UsesGammaTrait;
}
