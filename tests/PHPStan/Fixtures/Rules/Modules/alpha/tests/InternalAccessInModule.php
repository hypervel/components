<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\Tests;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Events\InternalEvent;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalService;

class InternalAccessInModule
{
    public function arrange(): InternalService
    {
        InternalEvent::dispatch();

        return new InternalService;
    }
}
