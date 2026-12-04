<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Tests\Tenancy\Fixtures\Passport\DeviceCode as PassportDeviceCode;

class DeviceCode extends PassportDeviceCode
{
    use HasOidcContext;
}
