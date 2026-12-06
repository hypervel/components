<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\PushedAuthorizationRequest as BasePushedAuthorizationRequest;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportPushedAuthorizationRequest;

class PushedAuthorizationRequest extends BasePushedAuthorizationRequest implements HasTenantAccess
{
    use TenantBoundPassportPushedAuthorizationRequest;
}
