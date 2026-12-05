<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\DeviceCode as BaseDeviceCode;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportGrant;

class DeviceCode extends BaseDeviceCode implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
