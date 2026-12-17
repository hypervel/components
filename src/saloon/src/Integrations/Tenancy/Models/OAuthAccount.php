<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Integrations\Tenancy\Models;

use Hypervel\Saloon\OAuthAccount as BaseOAuthAccount;
use Hypervel\Tenancy\Concerns\TenantScoped;

/**
 * @property string $tenant_id
 */
class OAuthAccount extends BaseOAuthAccount
{
    use TenantScoped;
}
