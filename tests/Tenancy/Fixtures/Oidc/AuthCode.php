<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Tests\Tenancy\Fixtures\Passport\AuthCode as PassportAuthCode;

class AuthCode extends PassportAuthCode
{
    use HasOidcContext;
}
