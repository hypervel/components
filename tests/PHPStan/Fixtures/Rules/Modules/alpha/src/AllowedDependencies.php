<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\PublicAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\PublicService;

#[PublicAttribute]
class AllowedDependencies extends PublicService
{
    public function run(PublicService $service): PublicService
    {
        PublicService::create();

        return new PublicService;
    }
}
