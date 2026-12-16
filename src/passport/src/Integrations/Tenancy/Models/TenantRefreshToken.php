<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportGrant;
use Hypervel\Passport\RefreshToken;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantRefreshToken extends RefreshToken implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
