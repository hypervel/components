<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\RefreshToken as PassportRefreshToken;

class RefreshToken extends PassportRefreshToken
{
    use HasOidcContext;
}
