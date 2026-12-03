<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\AuthCode as PassportAuthCode;

class AuthCode extends PassportAuthCode
{
    use HasOidcContext;
}
