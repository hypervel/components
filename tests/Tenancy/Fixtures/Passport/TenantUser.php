<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Foundation\Auth\User as BaseUser;
use Hypervel\Passport\Contracts\OAuthenticatable;
use Hypervel\Passport\HasApiTokens;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantUser extends BaseUser implements OAuthenticatable, HasTenantAccess
{
    use HasApiTokens;
    use TenantScoped;
    use HasUuids;

    protected array $guarded = [];

    protected ?string $table = 'users';
}
