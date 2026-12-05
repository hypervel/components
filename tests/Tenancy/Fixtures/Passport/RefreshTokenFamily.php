<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\RefreshTokenFamily as BaseRefreshTokenFamily;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportGrant;

class RefreshTokenFamily extends BaseRefreshTokenFamily implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
