<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportPushedAuthorizationRequest;
use Hypervel\Passport\PushedAuthorizationRequest;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantPushedAuthorizationRequest extends PushedAuthorizationRequest implements HasTenantAccess
{
    use TenantBoundPassportPushedAuthorizationRequest;
}
