<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcIdentity;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Tests\Tenancy\Fixtures\Passport\User as PassportUser;

class User extends PassportUser implements OidcAuthenticatable
{
    use HasOidcIdentity;

    protected ?string $table = 'users';
}
