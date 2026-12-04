<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\Token as PassportToken;

class Token extends PassportToken
{
    use HasOidcContext;
}
