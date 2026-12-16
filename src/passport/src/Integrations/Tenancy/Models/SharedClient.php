<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Client;
use Hypervel\Passport\Integrations\Tenancy\Concerns\SharedPassportClient;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class SharedClient extends Client implements HasTenantAccess
{
    use SharedPassportClient;
}
