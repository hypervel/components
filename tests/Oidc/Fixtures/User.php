<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Fixtures;

use Hypervel\Foundation\Auth\User as Authenticatable;
use Hypervel\Oidc\Concerns\HasOidcIdentity;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Passport\HasApiTokens;

class User extends Authenticatable implements OidcAuthenticatable
{
    use HasApiTokens;
    use HasOidcIdentity;

    protected ?string $table = 'users';

    protected array $guarded = [];
}
