<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Integrations\Tenancy\Models;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantDeviceCode as PassportTenantDeviceCode;

class TenantDeviceCode extends PassportTenantDeviceCode
{
    use HasOidcContext;
}
