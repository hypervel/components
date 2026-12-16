<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class SanctumToken extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;
}
