<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\AuthCode;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportGrant;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantAuthCode extends AuthCode implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
