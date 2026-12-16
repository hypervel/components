<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\DeviceCode;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportGrant;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantDeviceCode extends DeviceCode implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
