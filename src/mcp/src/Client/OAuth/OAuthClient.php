<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Client\OAuth;

use Hypervel\Http\RedirectResponse;
use Hypervel\Mcp\Client\Exceptions\OAuthException;
use Hypervel\Mcp\Client\OAuth\Concerns\InteractsWithOAuthEndpoints;
use Hypervel\Mcp\Client\OAuth\Enums\TokenEndpointAuthMethod;
use Hypervel\Support\Facades\Request;
use Hypervel\Support\Facades\Session;
use Hypervel\Support\Str;
use Hypervel\Support\Uri;
use SensitiveParameter;

use function array_filter;
use function array_unique;
use function filter_var;
use function hash;
use function hash_equals;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function parse_url;
use function preg_match;
use function preg_split;
use function rawurlencode;
use function serialize;
use function strtolower;
use function trim;

class OAuthClient
{
    use InteractsWithOAuthEndpoints;

    protected ?DiscoveryResult $discovered = null;

    protected ?string $returnTo = null;

    /**
     * Create an OAuth client for the configured resource.
     *
     * @param array<string, string> $resourceHeaders
     */
    public function __construct(
        protected OAuthConfig $config,
        protected string $resourceUrl,
        protected ?string $resourceMetadataUrl = null,
        protected ?string $challengeScope = null,
        protected AuthServerDiscovery $discovery = new AuthServerDiscovery,
        protected ?string $clientIdMetadataUrl = null,
        protected array $resourceHeaders = [],
    ) {
        $this->resourceUrl = Str::before($this->resourceUrl, '#');
    }

    /**
     * Redirect to the authorization server and remember the pending exchange.
     */
    public function redirect(?string $returnTo = null): RedirectResponse
    {
        if ($this->resourceMetadataUrl !== null) {
            $this->discovery->requireAdvertised($this->resourceUrl, $this->resourceMetadataUrl, $this->resourceHeaders);
        }

        $discovered = $this->discover();
        $metadata = $discovered->server;

        if ($metadata->codeChallengeMethodsSupported === []) {
            throw new OAuthException('The authorization server metadata does not advertise [code_challenge_methods_supported], so it does not support the required PKCE.');
        }

        if (! in_array('S256', $metadata->codeChallengeMethodsSupported, true)) {
            throw new OAuthException('The authorization server does not support the required S256 PKCE method.');
        }

        $clientId = $this->config->clientId;
        $clientSecret = $this->config->clientSecret;
        $redirectUri = $this->config->redirectUri ?? throw new OAuthException('A redirect URI is required.');

        $tokenAuthMethod = null;

        if ($clientId === null) {
            $registration = $this->usesClientIdMetadataDocument($metadata)
                ? new ClientRegistration(clientId: (string) $this->clientIdMetadataUrl)
                : $this->register($metadata, $redirectUri);

            $clientId = $registration->clientId;
            $clientSecret = $registration->clientSecret;
            $tokenAuthMethod = $registration->tokenEndpointAuthMethod;
        }

        $scope = $this->authorizationScope();
        $resource = $this->resourceIdentifier();
        $pkce = Pkce::generate();
        $state = Str::random(40);

        Session::put($this->sessionKey(), [
            'state' => $state,
            'code_verifier' => $pkce->verifier,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'token_endpoint' => $metadata->tokenEndpoint,
            'token_auth_method' => ($tokenAuthMethod ?? $this->resolveTokenAuthMethod($metadata, $clientSecret))->value,
            'redirect_uri' => $redirectUri,
            'return_to' => $returnTo,
            'issuer' => $metadata->issuer,
            'iss_supported' => $metadata->authorizationResponseIssParameterSupported,
            'scope' => $scope,
            'resource' => $resource,
        ]);

        $authorizeUrl = Uri::of($metadata->authorizationEndpoint)->withQuery(array_filter([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $pkce->challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
            'resource' => $resource,
        ], static fn (mixed $value): bool => $value !== null && $value !== ''));

        return new RedirectResponse((string) $authorizeUrl);
    }

    /**
     * Obtain a token using the configured client credentials.
     */
    public function clientCredentials(): TokenSet
    {
        if ($this->config->clientId === null) {
            throw new OAuthException('A client_id is required for the client_credentials grant.');
        }

        $discovered = $this->discover();

        return $this->requestToken(
            $discovered->server->tokenEndpoint,
            [
                'grant_type' => 'client_credentials',
                'scope' => $this->resolveScope(),
                'resource' => $this->resourceIdentifier(),
            ],
            $this->config->clientId,
            $this->config->clientSecret,
            $this->resolveTokenAuthMethod($discovered->server, $this->config->clientSecret),
        );
    }

    /**
     * Exchange the current authorization callback for a token.
     */
    public function exchangeCallback(): TokenSet
    {
        $this->throwOnServerError();

        $code = $this->query('code');

        if ($code === null) {
            throw new OAuthException('The OAuth callback did not include an authorization code.');
        }

        $state = Request::query('state');
        $iss = Request::query('iss');

        return $this->exchangeAuthorizationCode(
            $code,
            is_string($state) ? $state : '',
            is_string($iss) ? $iss : null,
        );
    }

    /**
     * Get the return URL remembered by the authorization exchange.
     */
    public function returnTo(): ?string
    {
        return $this->returnTo;
    }

    /**
     * Refresh an access token using its client credentials.
     */
    public function refreshCredentials(
        #[SensitiveParameter]
        string $refreshToken,
        ?string $clientId = null,
        #[SensitiveParameter]
        ?string $clientSecret = null,
        ?TokenEndpointAuthMethod $authMethod = null,
    ): TokenSet {
        $discovered = $this->discover();

        $clientId ??= $this->config->clientId;
        $clientSecret ??= $this->config->clientSecret;
        $authMethod ??= $this->resolveTokenAuthMethod($discovered->server, $clientSecret);

        $token = $this->requestToken(
            $discovered->server->tokenEndpoint,
            [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'scope' => filled($this->config->scope) ? $this->config->scope : null,
                'resource' => $this->resourceIdentifier(),
            ],
            $clientId,
            $clientSecret,
            $authMethod,
        );

        $token->clientId = $clientId;
        $token->clientSecret = $clientSecret;
        $token->tokenEndpointAuthMethod = $authMethod;
        $token->refreshToken ??= $refreshToken;

        return $token;
    }

    /**
     * Validate and exchange the authorization code against the pending session.
     */
    protected function exchangeAuthorizationCode(
        #[SensitiveParameter]
        string $code,
        string $state,
        ?string $iss,
    ): TokenSet {
        $stored = $this->pendingAuthorization($state, $iss);

        $this->returnTo = is_string($stored['return_to'] ?? null) && $stored['return_to'] !== ''
            ? $stored['return_to']
            : null;

        Session::forget($this->sessionKey());

        $clientId = (string) $stored['client_id'];
        $clientSecret = isset($stored['client_secret']) ? (string) $stored['client_secret'] : null;

        $tokenEndpoint = (string) $stored['token_endpoint'];

        $this->discovery->requireFetchable($tokenEndpoint, $this->resourceUrl);

        $authMethod = TokenEndpointAuthMethod::from((string) $stored['token_auth_method']);

        $token = $this->requestToken(
            $tokenEndpoint,
            [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => (string) $stored['redirect_uri'],
                'code_verifier' => (string) $stored['code_verifier'],
                'resource' => (string) $stored['resource'],
            ],
            $clientId,
            $clientSecret,
            $authMethod,
        );

        $token->clientId = $clientId;
        $token->clientSecret = $clientSecret;
        $token->tokenEndpointAuthMethod = $authMethod;
        $token->scope ??= $stored['scope'] ?? null;

        if (is_string($stored['scope'] ?? null) && filled($stored['scope'])) {
            // Pair remembered scopes with their issuer so switching authorization servers drops stale scopes.
            Session::put($this->requestedScopeSessionKey(), [
                'issuer' => (string) $stored['issuer'],
                'scope' => $stored['scope'],
            ]);
        }

        return $token;
    }

    /**
     * Validate the callback against its pending authorization.
     *
     * @return array<string, mixed>
     */
    private function pendingAuthorization(string $state, ?string $iss): array
    {
        /** @var null|array<string, mixed> $stored */
        $stored = Session::get($this->sessionKey());

        if (! is_array($stored)) {
            throw new OAuthException('No pending OAuth authorization was found in the session.');
        }

        if (! is_string($stored['state'] ?? null) || ! hash_equals($stored['state'], $state)) {
            throw new OAuthException('The OAuth state parameter did not match. Possible CSRF attempt.');
        }

        $this->validateIssuer($stored, $iss);

        return $stored;
    }

    /**
     * Determine whether the client can identify itself through a metadata document.
     */
    protected function usesClientIdMetadataDocument(AuthServerMetadata $metadata): bool
    {
        if (! $metadata->clientIdMetadataDocumentSupported || $this->clientIdMetadataUrl === null) {
            return false;
        }

        $url = parse_url($this->clientIdMetadataUrl);

        // Schemes are case-insensitive; the original URL is still sent as the exact client identifier.
        if (! is_array($url) || strtolower($url['scheme'] ?? '') !== 'https' || ($url['path'] ?? '/') === '/') {
            return false;
        }

        if (isset($url['fragment']) || isset($url['query'])) {
            return false;
        }

        return $this->isPubliclyResolvable((string) ($url['host'] ?? ''));
    }

    /**
     * Determine whether a metadata document host is eligible for public discovery.
     */
    protected function isPubliclyResolvable(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === '' || $host === 'localhost' || preg_match('/\.(test|local|localhost|internal|invalid|example)$/', $host) === 1) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Register a client when no configured client identifier is available.
     */
    protected function register(AuthServerMetadata $metadata, string $redirectUri): ClientRegistration
    {
        if ($metadata->registrationEndpoint === null) {
            throw new OAuthException('No client_id was configured, no https client ID metadata document URL is available, and the authorization server does not support dynamic client registration.');
        }

        return (new DynamicClientRegistration($this->discovery))->register(
            $metadata->registrationEndpoint,
            $redirectUri,
            $this->authorizationScope(),
            applicationType: $this->applicationType($redirectUri),
            tokenEndpointAuthMethod: $this->resolveTokenAuthMethod($metadata, 'confidential'),
        );
    }

    /**
     * Request a token using the selected client authentication method.
     *
     * @param array<string, mixed> $params
     */
    protected function requestToken(
        string $tokenEndpoint,
        array $params,
        ?string $clientId,
        #[SensitiveParameter]
        ?string $clientSecret,
        TokenEndpointAuthMethod $authMethod,
    ): TokenSet {
        $request = $this->discovery->pin($this->oAuthRequest())->asForm();

        $credentials = match ($authMethod) {
            TokenEndpointAuthMethod::ClientSecretBasic => [],
            TokenEndpointAuthMethod::ClientSecretPost => ['client_id' => $clientId, 'client_secret' => $clientSecret],
            TokenEndpointAuthMethod::None => ['client_id' => $clientId],
        };

        if ($authMethod === TokenEndpointAuthMethod::ClientSecretBasic) {
            // Encode each credential per RFC 6749 section 2.3.1; %20 also works with percent-only decoders.
            $request = $request->withBasicAuth(rawurlencode((string) $clientId), rawurlencode((string) $clientSecret));
        }

        $response = $request->post($tokenEndpoint, array_filter([...$params, ...$credentials], static fn (mixed $value): bool => $value !== null));

        if (! $response->successful()) {
            throw new OAuthException("Token request to [{$tokenEndpoint}] failed with status [{$response->status()}].");
        }

        $data = $response->json();

        if (! is_array($data) || empty($data['access_token'])) {
            throw new OAuthException('The token response did not include an access_token.');
        }

        $token = TokenSet::fromResponse($data);
        // OAuth permits omitting response scope only when it matches the requested scope.
        $token->scope ??= $params['scope'] ?? null;

        return $token;
    }

    /**
     * Report an authorization error returned in the callback.
     */
    protected function throwOnServerError(): void
    {
        if (($error = $this->query('error')) === null) {
            return;
        }

        $state = Request::query('state');
        $iss = Request::query('iss');

        // Error callbacks require the same issuer validation before their descriptions can be trusted.
        $this->pendingAuthorization(
            is_string($state) ? $state : '',
            is_string($iss) ? $iss : null,
        );

        $description = $this->query('error_description');

        throw new OAuthException($description === null
            ? "The authorization server returned an error [{$error}]."
            : "The authorization server returned an error [{$error}]: {$description}");
    }

    /**
     * Get a nonempty string from the callback query.
     */
    protected function query(string $key): ?string
    {
        $value = Request::query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Discover the authorization server once for this client.
     */
    protected function discover(): DiscoveryResult
    {
        return $this->discovered ??= $this->discovery->discover($this->resourceUrl, $this->resourceMetadataUrl);
    }

    /**
     * Resolve the challenged, configured, or advertised scope.
     */
    protected function resolveScope(): ?string
    {
        $supported = trim(implode(' ', $this->discover()->scopesSupported));

        // Omit scope instead of assuming 'mcp:use' when none is challenged, configured, or advertised.
        return match (true) {
            filled($this->challengeScope) => $this->challengeScope,
            filled($this->config->scope) => $this->config->scope,
            $supported !== '' => $supported,
            default => null,
        };
    }

    /**
     * Resolve the authorization scope, retaining step-up scopes and adding offline_access when supported.
     */
    protected function authorizationScope(): ?string
    {
        $scopes = $this->splitScope($this->resolveScope());

        if (filled($this->challengeScope)) {
            $requested = Session::get($this->requestedScopeSessionKey());

            if (is_array($requested)
                && is_string($requested['issuer'] ?? null)
                && is_string($requested['scope'] ?? null)
                && $requested['issuer'] === $this->discover()->server->issuer) {
                $scopes = [...$this->splitScope($requested['scope']), ...$scopes];
            }
        }

        // Only append offline_access when scopes are requested, preserving Hypervel's omitted-scope behavior.
        if ($scopes !== [] && blank($this->config->scope) && in_array('offline_access', $this->discover()->server->scopesSupported, true)) {
            $scopes[] = 'offline_access';
        }

        return $scopes === [] ? null : implode(' ', array_unique($scopes));
    }

    /**
     * Split a space-delimited scope string into individual scopes.
     *
     * @return array<int, string>
     */
    protected function splitScope(?string $scope): array
    {
        return preg_split('/\s+/', $scope ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Get the resource identifier to include in authorization and token requests.
     */
    protected function resourceIdentifier(): string
    {
        return $this->discover()->resource ?? $this->resourceUrl;
    }

    /**
     * Choose a supported authentication method for the available credentials.
     */
    protected function resolveTokenAuthMethod(
        AuthServerMetadata $metadata,
        #[SensitiveParameter]
        ?string $clientSecret,
    ): TokenEndpointAuthMethod {
        if (blank($clientSecret)) {
            return TokenEndpointAuthMethod::None;
        }

        $supported = $metadata->tokenEndpointAuthMethodsSupported ?: [TokenEndpointAuthMethod::ClientSecretBasic->value];

        foreach ([TokenEndpointAuthMethod::ClientSecretPost, TokenEndpointAuthMethod::ClientSecretBasic, TokenEndpointAuthMethod::None] as $method) {
            if (in_array($method->value, $supported, true)) {
                return $method;
            }
        }

        throw new OAuthException('The authorization server does not advertise a supported token authentication method.');
    }

    /**
     * Identify loopback callback applications as native clients.
     */
    protected function applicationType(string $redirectUri): string
    {
        $host = parse_url($redirectUri, PHP_URL_HOST);

        return is_string($host) && $this->isLocalhost($this->normalizedHost($host))
            ? 'native'
            : 'web';
    }

    /**
     * Validate the callback issuer against the pending authorization.
     *
     * @param array<string, mixed> $stored
     */
    protected function validateIssuer(array $stored, ?string $iss): void
    {
        $expectedIssuer = is_string($stored['issuer'] ?? null) ? $stored['issuer'] : '';

        if ($iss !== null) {
            if ($expectedIssuer === '' || ! hash_equals($expectedIssuer, $iss)) {
                throw new OAuthException('The OAuth issuer (iss) parameter did not match the expected issuer. Possible mix-up attack.');
            }

            return;
        }

        if ($stored['iss_supported'] ?? false) {
            throw new OAuthException('The authorization response is missing the required iss parameter.');
        }
    }

    /**
     * Get the session key for this client's pending authorization.
     */
    protected function sessionKey(): string
    {
        return 'mcp.oauth.' . $this->sessionKeyHash();
    }

    /**
     * Get the session key for scopes previously requested by this client.
     */
    protected function requestedScopeSessionKey(): string
    {
        return 'mcp.oauth_requested_scope.' . $this->sessionKeyHash();
    }

    /**
     * Build the per-client identity hash used for OAuth session keys.
     */
    private function sessionKeyHash(): string
    {
        return hash('xxh128', serialize([
            $this->resourceUrl,
            $this->config->clientId,
            $this->config->redirectUri,
            $this->clientIdMetadataUrl,
        ]));
    }
}
