<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Oidc\Jobs;

use Hypervel\Oidc\Jobs\SendBackChannelLogout as OidcLogout;
use Hypervel\Tenancy\Contracts\TenantRequired;

class SendBackChannelLogout extends OidcLogout implements TenantRequired
{
}
