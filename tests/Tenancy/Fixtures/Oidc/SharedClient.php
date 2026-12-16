<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcClientMetadata;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient as PassportClient;

class SharedClient extends PassportClient
{
    use HasOidcClientMetadata;
}
