<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\ClientSession as OidcClientSession;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Integrations\Oidc\Concerns\TenantBoundOidcClientSession;

class ClientSession extends OidcClientSession implements HasTenantAccess
{
    use TenantBoundOidcClientSession;
}
