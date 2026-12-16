<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshToken as PassportRefreshToken;

class RefreshToken extends PassportRefreshToken
{
    use HasOidcContext;
}
