<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Oidc\Concerns\HasOidcClientMetadata;
use Hypervel\Passport\Client as PassportClient;

class Client extends PassportClient
{
    use HasOidcClientMetadata;
}
