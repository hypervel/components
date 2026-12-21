<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportGrant;
use Hypervel\Passport\RefreshTokenFamily;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantRefreshTokenFamily extends RefreshTokenFamily implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
