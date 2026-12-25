<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy;

use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\Integrations\Tenancy\Concerns\ParsesPassportSettings;
use Hypervel\Passport\ServerSettings;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyManager;

use function array_any;
use function hash;
use function is_array;
use function is_bool;
use function is_string;
use function json_encode;

class TenantPassportServerSettings implements ServerSettingsResolver
{
    use ParsesPassportSettings;

    /**
     * Create the tenant authorization-server settings resolver.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected SigningKeyRepository $keys,
    ) {
    }

    /**
     * Identify settings from the current tenant snapshot without querying storage.
     */
    public function current(): string
    {
        return $this->tenancy->tenantOrFail()->getTenantKey() . ':'
            . hash('xxh128', json_encode($this->passportSettings(), JSON_THROW_ON_ERROR));
    }

    /**
     * Load the tenant's keys and authorization-server overrides.
     */
    public function resolve(string $identifier): ServerSettings
    {
        $settings = $this->passportSettings();
        $scopes = $settings['scopes'] ?? [];
        $resources = $settings['resources'] ?? [];
        $issuer = $settings['issuer'] ?? null;
        $replayProtection = $settings['dpop_replay_protection'] ?? null;

        foreach (['scopes' => $scopes, 'resources' => $resources] as $name => $values) {
            if (! is_array($values)
                || array_any($values, static fn (mixed $description, int|string $id): bool => $id === '' || ($name === 'resources' && ! is_string($id)) || ! is_string($description))) {
                throw MisconfigurationException::because("Tenant passport.{$name} must map identifiers to descriptions.");
            }
        }

        if ($issuer !== null && ! is_string($issuer)) {
            throw MisconfigurationException::because('Tenant passport.issuer must be a string or null.');
        }

        if ($replayProtection !== null && ! is_bool($replayProtection)) {
            throw MisconfigurationException::because('Tenant passport.dpop_replay_protection must be a boolean or null.');
        }

        return new ServerSettings(
            keys: $this->keys->serverKeys(),
            tokensExpireIn: $this->passportDuration($settings, 'tokens_expire_in'),
            refreshTokensExpireIn: $this->passportDuration($settings, 'refresh_tokens_expire_in'),
            personalAccessTokensExpireIn: $this->passportDuration($settings, 'personal_access_tokens_expire_in'),
            clientCredentialsTokensExpireIn: $this->passportDuration($settings, 'client_credentials_tokens_expire_in'),
            scopes: $scopes,
            // @phpstan-ignore argument.type (the server settings reject an issuer that is not an absolute HTTPS URL)
            issuer: $issuer,
            metadataCacheLifetime: 0,
            resources: $resources,
            dpopTokensExpireIn: $this->passportDuration($settings, 'dpop_tokens_expire_in'),
            dpopReplayProtection: $replayProtection,
        );
    }
}
