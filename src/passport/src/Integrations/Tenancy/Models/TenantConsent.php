<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Models;

use Hypervel\Passport\Consent;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportConsent;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantConsent extends Consent implements HasTenantAccess
{
    use TenantBoundPassportConsent;
}
