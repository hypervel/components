<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Client;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportClient;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantClient extends Client implements HasTenantAccess
{
    use TenantBoundPassportClient;
}
