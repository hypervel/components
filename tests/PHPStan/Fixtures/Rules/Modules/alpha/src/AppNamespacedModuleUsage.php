<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha;

use App\Modules\Orders\Contracts\OrderGateway;

class AppNamespacedModuleUsage
{
    public function run(OrderGateway $gateway): OrderGateway
    {
        return OrderGateway::create();
    }
}
