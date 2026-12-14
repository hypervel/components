<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Oidc;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Oidc\ConfigOidcSettingsResolver;
use Hypervel\Oidc\OidcSettings;
use Hypervel\Tenancy\Enums\PassportServers;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyManager;

use function array_is_list;
use function is_array;
use function is_int;

class TenantOidcSettingsResolver extends ConfigOidcSettingsResolver
{
    /**
     * Create the tenant identity settings resolver.
     */
    public function __construct(Repository $config, protected TenancyManager $tenancy)
    {
        parent::__construct($config);
    }

    /**
     * Keep shared-server identity policy independent of the credential's tenant.
     */
    public function resolve(): OidcSettings
    {
        if ($this->config->enum('tenancy.passport.servers', PassportServers::class) === PassportServers::Shared) {
            return parent::resolve();
        }

        $settings = $this->tenancy->tenantOrFail()->getAttribute('settings')['oidc'] ?? [];

        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw MisconfigurationException::because('Tenant oidc settings must be an object.');
        }

        $settings += [
            'id_token_lifetime' => $this->config->integer('oidc.id_token_lifetime'),
            'scope_claims' => $this->config->array('oidc.scope_claims'),
        ];

        if (! is_int($settings['id_token_lifetime']) || ! is_array($settings['scope_claims'])) {
            throw MisconfigurationException::because('Tenant oidc settings require an integer id_token_lifetime and a scope_claims map.');
        }

        // Tenant settings are ordinary exported JSON, not a secret store.
        return new OidcSettings($settings['id_token_lifetime'], $settings['scope_claims'], $this->config->nullableString('oidc.pairwise_secret'));
    }
}
