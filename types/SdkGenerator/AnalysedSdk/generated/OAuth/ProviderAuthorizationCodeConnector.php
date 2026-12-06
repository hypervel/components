<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\OAuth;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Hypervel\Saloon\Data\OAuthConfig;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Traits\OAuth2\AuthorizationCodeGrant;
use SensitiveParameter;

/**
 * @extends Connector<mixed>
 */
class ProviderAuthorizationCodeConnector extends Connector
{
    use AuthorizationCodeGrant;

    /** Read items. */
    public const string READ_ITEMS = 'read:items';

    /**
     * Create the OAuth connector with runtime credentials.
     */
    public function __construct(
        private readonly string $clientId,
        #[SensitiveParameter]
        private readonly string $clientSecret,
        private readonly string $redirectUri,
        private readonly string $baseUrl = 'https://api.example.test',
    ) {
    }

    /**
     * Resolve the server used by this OAuth flow.
     */
    public function resolveBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Define the OAuth endpoints without requesting default scopes.
     */
    protected function defaultOAuthConfig(): OAuthConfig
    {
        return new OAuthConfig(
            clientId: $this->clientId,
            clientSecret: $this->clientSecret,
            redirectUri: $this->redirectUri,
            tokenEndpoint: (string) UriResolver::resolve(new Uri($this->baseUrl), new Uri('/oauth/token')),
            authorizeEndpoint: (string) UriResolver::resolve(new Uri($this->baseUrl), new Uri('/oauth/authorize')),
            refreshEndpoint: (string) UriResolver::resolve(new Uri($this->baseUrl), new Uri('/oauth/refresh')),
            allowBaseUrlOverride: true,
        );
    }
}
