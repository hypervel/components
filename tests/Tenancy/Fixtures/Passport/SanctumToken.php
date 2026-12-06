<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Sanctum\Concerns\TenantBoundToken;

class SanctumToken extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;
}
