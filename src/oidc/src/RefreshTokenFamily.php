<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\RefreshTokenFamily as PassportRefreshTokenFamily;

class RefreshTokenFamily extends PassportRefreshTokenFamily
{
    use HasOidcContext;
}
