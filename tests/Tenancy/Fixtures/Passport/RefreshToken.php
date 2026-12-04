<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\RefreshToken as BaseRefreshToken;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportGrant;

class RefreshToken extends BaseRefreshToken implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
