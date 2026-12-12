<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Events\InternalEvent;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalService;

#[InternalAttribute]
class OwnInternalUsage extends InternalService
{
    public function run(InternalEvent $event): InternalService
    {
        InternalEvent::dispatch();

        return new InternalService;
    }
}
