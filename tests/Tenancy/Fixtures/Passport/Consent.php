<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Passport;

use Hypervel\Passport\Consent as BaseConsent;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportConsent;

class Consent extends BaseConsent implements HasTenantAccess
{
    use TenantBoundPassportConsent;
}
