<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken as PassportToken;

class Token extends PassportToken
{
    use HasOidcContext;
}
