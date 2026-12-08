<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\ServerMetadata;
use Hypervel\Support\Uri;
use LogicException;

use function array_keys;
use function array_unique;
use function array_values;
use function rtrim;

class ProviderMetadata implements Arrayable
{
    /**
     * Compose identity capabilities with Passport's current server metadata.
     */
    public function __construct(
        protected ServerMetadata $oauth,
        protected ServerFactory $servers,
        protected OidcSettingsResolver $settings,
        protected UrlGenerator $urls,
        protected Registrar $router,
    ) {
    }

    /**
     * Append discovery to the issuer path, unlike RFC 8414's prefix arrangement.
     */
    public function discoveryUrl(): string
    {
        $issuer = $this->servers->settings()->issuer
            ?? throw new LogicException('Configure a Passport issuer before publishing OpenID provider metadata.');
        $uri = Uri::of($issuer)->getUri();

        return $uri->withPath(rtrim($uri->getPath(), '/') . '/.well-known/openid-configuration')->toString();
    }

    /**
     * Add identity capabilities to the same authorization server's OAuth metadata.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $settings = $this->settings->resolve();
        $metadata = [
            ...$this->oauth->toArray(),
            'subject_types_supported' => $settings->pairwiseSecret === null ? ['public'] : ['public', 'pairwise'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'claims_parameter_supported' => true,
            'request_parameter_supported' => false,
            'request_uri_parameter_supported' => false,
            'claims_supported' => array_values(array_unique([
                'iss', 'sub', 'aud', 'exp', 'iat', 'auth_time', 'nonce', 'acr', 'amr', 'at_hash', 'sid',
                ...$settings->claimsForScopes(array_keys($settings->scopeClaims)),
            ])),
        ];

        if (! Passport::$dynamicClientRegistrationEnabled) {
            unset($metadata['registration_endpoint']);
        }

        if ($this->router->has('oidc.userinfo')) {
            $metadata['userinfo_endpoint'] = $this->urls->route('oidc.userinfo');
        }

        if ($this->router->has('oidc.logout')) {
            $metadata['end_session_endpoint'] = $this->urls->route('oidc.logout');
            $metadata['backchannel_logout_supported'] = true;
            $metadata['backchannel_logout_session_supported'] = true;
        }

        return $metadata;
    }
}
