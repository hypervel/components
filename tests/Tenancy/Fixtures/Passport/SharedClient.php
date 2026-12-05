<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\Client;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\SharedPassportClient;

class SharedClient extends Client implements HasTenantAccess
{
    use SharedPassportClient;
}
