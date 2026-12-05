<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\Client as BaseClient;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportClient;

class Client extends BaseClient implements HasTenantAccess
{
    use TenantBoundPassportClient;
}
