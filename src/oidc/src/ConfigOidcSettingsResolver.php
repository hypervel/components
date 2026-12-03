<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;

class ConfigOidcSettingsResolver implements OidcSettingsResolver
{
    /**
     * Create the configuration-backed identity settings resolver.
     */
    public function __construct(protected Repository $config)
    {
    }

    /**
     * Resolve the configured identity settings.
     */
    public function resolve(): OidcSettings
    {
        return new OidcSettings(
            $this->config->integer('oidc.id_token_lifetime'),
            $this->config->array('oidc.scope_claims'),
            $this->config->nullableString('oidc.pairwise_secret'),
        );
    }
}
