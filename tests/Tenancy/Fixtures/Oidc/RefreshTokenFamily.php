<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshTokenFamily as PassportRefreshTokenFamily;

class RefreshTokenFamily extends PassportRefreshTokenFamily
{
    use HasOidcContext;
}
