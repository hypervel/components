<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\AuthCode as BaseAuthCode;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportGrant;

class AuthCode extends BaseAuthCode implements HasTenantAccess
{
    use TenantBoundPassportGrant;
}
