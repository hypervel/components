<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportToken;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantToken extends Token implements HasTenantAccess
{
    use TenantBoundPassportToken;
}
