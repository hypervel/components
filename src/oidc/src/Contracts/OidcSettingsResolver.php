<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Contracts;

use Hypervel\Oidc\OidcSettings;

interface OidcSettingsResolver
{
    /**
     * Resolve the current server's identity settings.
     */
    public function resolve(): OidcSettings;
}
