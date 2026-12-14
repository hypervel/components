<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\App;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\PublicService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Database\Seeders\DatabaseSeeder;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Events\InternalEvent;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\PublicValue;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\Contracts\DeltaService;

class AppInternalsUsage
{
    public function allowed(): PublicValue
    {
        PublicService::create();
        DatabaseSeeder::run();
        DeltaService::create();

        return PublicValue::make();
    }

    public function disallowed(): InternalService
    {
        InternalEvent::dispatch();

        return new InternalService;
    }
}
