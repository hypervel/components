<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Integrations\Tenancy;

use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantPersonalAccessToken extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;
}
