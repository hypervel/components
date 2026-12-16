<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Integrations\Tenancy\Models;

use Hypervel\Oidc\Concerns\HasOidcClientMetadata;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantClient as PassportTenantClient;

class TenantClient extends PassportTenantClient
{
    use HasOidcClientMetadata;
}
