<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantAuthCode as PassportAuthCode;

class AuthCode extends PassportAuthCode
{
    use HasOidcContext;
}
