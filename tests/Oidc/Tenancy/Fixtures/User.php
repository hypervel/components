<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy\Fixtures;

use Hypervel\Oidc\Concerns\HasOidcIdentity;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User as PassportUser;

class User extends PassportUser implements OidcAuthenticatable
{
    use HasOidcIdentity;

    protected ?string $table = 'users';
}
