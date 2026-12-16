<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy\Fixtures;

use Hypervel\Oidc\Concerns\HasOidcIdentity;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Tests\Passport\Tenancy\Fixtures\TenantUser as PassportUser;

class TenantUser extends PassportUser implements OidcAuthenticatable
{
    use HasOidcIdentity;
}
