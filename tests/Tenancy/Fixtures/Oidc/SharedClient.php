<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\Oidc;

use Hypervel\Oidc\Concerns\HasOidcClientMetadata;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SharedClient as PassportClient;

class SharedClient extends PassportClient
{
    use HasOidcClientMetadata;
}
