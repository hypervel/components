<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Integrations\Tenancy\Models;

use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\Integrations\Tenancy\Concerns\TenantBoundOidcClientSession;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class TenantClientSession extends ClientSession implements HasTenantAccess
{
    use TenantBoundOidcClientSession;
}
