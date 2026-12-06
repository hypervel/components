<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Tests\Tenancy\Fixtures\Passport\RefreshTokenFamily as PassportRefreshTokenFamily;

class RefreshTokenFamily extends PassportRefreshTokenFamily
{
    use HasOidcContext;
}
