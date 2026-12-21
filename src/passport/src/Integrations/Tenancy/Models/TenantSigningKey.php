<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportSigningKey;
use Hypervel\Passport\SigningKey;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantSigningKey extends SigningKey implements HasTenantAccess
{
    use TenantBoundPassportSigningKey;
}
