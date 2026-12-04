<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\SigningKey as BaseSigningKey;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportSigningKey;

class SigningKey extends BaseSigningKey implements HasTenantAccess
{
    use TenantBoundPassportSigningKey;
}
