<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\Nested\SubService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\PublicAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\PublicService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Database\Seeders\DatabaseSeeder;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Events\InternalEvent;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\PublicApiAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\PublicValue;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalService;

#[PublicAttribute]
#[PublicApiAttribute]
#[InternalAttribute]
class InternalsUsage extends InternalService
{
    public function allowed(PublicService $service, SubService $sub, PublicValue $value): PublicValue
    {
        PublicService::create();
        DatabaseSeeder::run();

        return PublicValue::make();
    }

    /**
     * @param InternalEvent $docEvent
     * @return null|InternalService
     */
    public function disallowed(InternalService $service, mixed $docEvent): mixed
    {
        InternalService::boot();
        InternalEvent::dispatch();

        return new InternalService;
    }
}
