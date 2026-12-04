<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Saloon\Models;

use Hypervel\Saloon\OAuthAccount as BaseOAuthAccount;
use Hypervel\Tenancy\Concerns\TenantScoped;

class OAuthAccount extends BaseOAuthAccount
{
    use TenantScoped;
}
