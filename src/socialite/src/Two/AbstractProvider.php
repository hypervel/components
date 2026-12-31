<?php

declare(strict_types=1);

namespace Hypervel\Socialite\Two;

use Closure;
use GuzzleHttp\RequestOptions;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Socialite\AbstractProvider as BaseProvider;
use Hypervel\Socialite\Two\Exceptions\InvalidAudienceException;
use Hypervel\Socialite\Two\Exceptions\InvalidCodeException;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use SensitiveParameter;

use function array_merge;
use function array_unique;
use function array_values;
use function base64_encode;
use function ctype_digit;
use function explode;
use function filter_var;
use function hash;
use function hash_equals;
use function http_build_query;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function ltrim;
use function rtrim;
use function str_contains;
use function strtr;

abstract class AbstractProvider extends BaseProvider implements ProviderInterface
{
    /**
     * The scopes being requested.
     *
     * @var array<int, string>
     */
    protected array $scopes = [];

    /**
     * The separating character for the requested scopes.
     *
     * @var non-empty-string
     */
    protected string $scopeSeparator = ',';

    /**
     * The type of the encoding in the query.
     *
     * @var int can be either PHP_QUERY_RFC3986 or PHP_QUERY_RFC1738
     */
    protected int $encodingType = PHP_QUERY_RFC1738;

    /**
     * Indicates if PKCE should be used.
     */
    protected bool $usesPKCE = false;

    /**
     * The callback that formats redirect URLs for the provider.
     *
     * @var null|(Closure(array<array-key, mixed>): string)
     */
    protected ?Closure $redirectFormatter = null;

    /**
     * Create a new provider instance.
     *
     * @param Request $request the HTTP request instance
     * @param string $clientId the client ID
     * @param string $clientSecret the client secret
     * @param Closure|string $redirectUrl the redirect URL
     * @param array<string, mixed> $guzzle the custom Guzzle configuration options
     */
    public function __construct(
        Request $request,
        protected string $clientId,
        #[SensitiveParameter]
        protected string $clientSecret,
        protected Closure|string $redirectUrl,
        array $guzzle = []
    ) {
        parent::__construct($request, $guzzle);
    }

    /**
     * Get the authentication URL for the provider.
     */
    abstract protected function getAuthUrl(?string $state): string;

    /**
     * Get the token URL for the provider.
     */
    abstract protected function getTokenUrl(): string;

    /**
     * Get the raw user for the given access token.
     *
     * @return array<array-key, mixed>
     */
    abstract protected function getUserByToken(#[SensitiveParameter] string $token): array;

    /**
     * Map the raw user array to a Socialite User instance.
     *
     * @param array<array-key, mixed> $user
     */
    abstract protected function mapUserToObject(array $user): User;

    /**
     * Redirect the user of the application to the provider's authentication screen.
     */
    public function redirect(): RedirectResponse
    {
        $state = null;

        if ($this->usesState()) {
            $this->getRequest()->session()->put('state', $state = $this->getState());
        }

        if ($this->usesPKCE()) {
            $this->getRequest()->session()->put('code_verifier', $this->getCodeVerifier());
        }

        return new RedirectResponse($this->getAuthUrl($state));
    }

    /**
     * Build the authentication URL for the provider from the given base URL.
     */
    protected function buildAuthUrlFromBase(string $url, ?string $state): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($this->getCodeFields($state), '', '&', $this->encodingType);
    }

    /**
     * Get the GET parameters for the code request.
     *
     * @return array<string, mixed>
     */
    protected function getCodeFields(?string $state = null): array
    {
        $fields = [
            'client_id' => $this->getClientId(),
            'redirect_uri' => $this->getRedirectUrl(),
            'scope' => $this->formatScopes($this->getScopes(), $this->scopeSeparator),
            'response_type' => 'code',
        ];

        if ($this->usesState()) {
            $fields['state'] = $state;
        }

        if ($this->usesPKCE()) {
            $fields['code_challenge'] = $this->getCodeChallenge();
            $fields['code_challenge_method'] = $this->getCodeChallengeMethod();
        }

        return array_merge($fields, $this->getParameters());
    }

    /**
     * Format the given scopes.
     *
     * @param array<int, string> $scopes
     */
    protected function formatScopes(array $scopes, string $scopeSeparator): string
    {
        return implode($scopeSeparator, $scopes);
    }

    /**
     * Get the User instance for the authenticated user.
     *
     * @throws InvalidStateException
     * @throws InvalidCodeException
     */
    public function user(): User
    {
        if ($user = $this->getUser()) {
            return $user;
        }

        if ($this->hasInvalidState()) {
            throw new InvalidStateException;
        }

        $response = $this->getAccessTokenResponse($this->getCode());

        return $this->userInstance($response, $this->getUserByTokenResponse($response));
    }

    /**
     * Get the user instance from the context.
     */
    protected function getUser(): ?User
    {
        return $this->getContext('user');
    }

    /**
     * Set the user instance in the context.
     *
     * @return $this
     */
    protected function setUser(User $user): static
    {
        $this->setContext('user', $user);

        return $this;
    }

    /**
     * Create a user instance from the given data.
     *
     * @param array<array-key, mixed> $response
     * @param array<array-key, mixed> $user
     */
    protected function userInstance(#[SensitiveParameter] array $response, array $user): User
    {
        $instance = $this->mapUserToObject($user);

        $instance->setToken($this->parseAccessToken($response))
            ->setRefreshToken($this->parseRefreshToken($response))
            ->setExpiresIn($this->parseExpiresIn($response))
            ->setApprovedScopes($this->parseApprovedScopes($response))
            ->setAccessTokenResponseBody($response);

        $this->setUser($instance);

        return $instance;
    }

    /**
     * Get the raw user from the token response.
     *
     * @param array<array-key, mixed> $response
     * @return array<array-key, mixed>
     */
    protected function getUserByTokenResponse(#[SensitiveParameter] array $response): array
    {
        return $this->getUserByToken($this->parseAccessToken($response));
    }

    /**
     * Get a Social User instance from a known access token.
     */
    public function userFromToken(#[SensitiveParameter] string $token): User
    {
        return $this->mapUserToObject($this->getUserByToken($token))
            ->setToken($token);
    }

    /**
     * Determine if the current request / session has a mismatching "state".
     */
    protected function hasInvalidState(): bool
    {
        if ($this->isStateless()) {
            return false;
        }

        $state = $this->getRequest()->session()->pull('state');

        if (empty($state)) {
            return true;
        }

        $requestState = $this->getRequest()->input('state');

        return ! is_string($requestState) || ! hash_equals($state, $requestState);
    }

    /**
     * Get the access token response for the given code.
     *
     * @return array<array-key, mixed>
     */
    public function getAccessTokenResponse(#[SensitiveParameter] string $code): array
    {
        $response = $this->getHttpClient()->post($this->getTokenUrl(), [
            RequestOptions::HEADERS => $this->getTokenHeaders($code),
            RequestOptions::FORM_PARAMS => $this->getTokenFields($code),
        ]);

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * Get the headers for the access token request.
     *
     * @return array<array-key, non-empty-array<int, string>|string>
     */
    protected function getTokenHeaders(#[SensitiveParameter] string $code): array
    {
        return ['Accept' => 'application/json'];
    }

    /**
     * Get the POST fields for the token request.
     *
     * @return array<string, mixed>
     */
    protected function getTokenFields(#[SensitiveParameter] string $code): array
    {
        $fields = [
            'grant_type' => 'authorization_code',
            'client_id' => $this->getClientId(),
            'client_secret' => $this->getClientSecret(),
            'code' => $code,
            'redirect_uri' => $this->getRedirectUrl(),
        ];

        if ($this->usesPKCE()) {
            $fields['code_verifier'] = $this->getRequest()->session()->pull('code_verifier');
        }

        return array_merge($fields, $this->getParameters());
    }

    /**
     * Refresh a user's access token with a refresh token.
     */
    public function refreshToken(#[SensitiveParameter] string $refreshToken): Token
    {
        $response = $this->getRefreshTokenResponse($refreshToken);

        return new Token(
            $this->parseAccessToken($response),
            $this->parseRefreshToken($response) ?? $refreshToken,
            $this->parseExpiresIn($response),
            $this->parseApprovedScopes($response)
        );
    }

    /**
     * Get the refresh token response for the given refresh token.
     *
     * @return array<array-key, mixed>
     */
    protected function getRefreshTokenResponse(#[SensitiveParameter] string $refreshToken): array
    {
        return json_decode((string) $this->getHttpClient()->post($this->getTokenUrl(), [
            RequestOptions::HEADERS => ['Accept' => 'application/json'],
            RequestOptions::FORM_PARAMS => [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => $this->getClientId(),
                'client_secret' => $this->getClientSecret(),
            ],
        ])->getBody(), true);
    }

    /**
     * Parse the access token from a token response.
     *
     * @param array<array-key, mixed> $response
     */
    protected function parseAccessToken(#[SensitiveParameter] array $response): string
    {
        return Arr::get($response, 'access_token');
    }

    /**
     * Parse the refresh token from a token response.
     *
     * @param array<array-key, mixed> $response
     */
    protected function parseRefreshToken(#[SensitiveParameter] array $response): ?string
    {
        return Arr::get($response, 'refresh_token');
    }

    /**
     * Parse the expiration period from a token response.
     *
     * @param array<array-key, mixed> $response
     */
    protected function parseExpiresIn(#[SensitiveParameter] array $response): ?int
    {
        $expiresIn = Arr::get($response, 'expires_in');

        if (is_int($expiresIn)) {
            return $expiresIn >= 0 ? $expiresIn : null;
        }

        if (! is_string($expiresIn) || ! ctype_digit($expiresIn)) {
            return null;
        }

        $normalized = ltrim($expiresIn, '0');
        $parsed = filter_var($normalized === '' ? '0' : $normalized, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    /**
     * Parse the approved scopes from a token response.
     *
     * @param array<array-key, mixed> $response
     * @return array<int, string>
     */
    protected function parseApprovedScopes(#[SensitiveParameter] array $response): array
    {
        $scopes = Arr::get($response, 'scope');

        return is_array($scopes)
            ? $scopes
            : (is_string($scopes) && $scopes !== '' ? explode($this->scopeSeparator, $scopes) : []);
    }

    /**
     * Get the code from the request.
     *
     * @throws InvalidCodeException
     */
    protected function getCode(): string
    {
        $code = $this->getRequest()->input('code');

        // Declined authorization can omit the code; throw an Exception rather than letting the return type raise a TypeError.
        if (! is_string($code) || $code === '') {
            throw new InvalidCodeException('The authorization code is missing or invalid.');
        }

        return $code;
    }

    /**
     * Merge the scopes of the requested access.
     *
     * @param array<int, string>|string $scopes
     * @return $this
     */
    public function scopes(array|string $scopes): static
    {
        $this->setScopes(array_merge($this->getScopes(), Arr::wrap($scopes)));

        return $this;
    }

    /**
     * Set the scopes of the requested access.
     *
     * @param array<int, string>|string $scopes
     * @return $this
     */
    public function setScopes(array|string $scopes): static
    {
        $this->setContext(
            'scopes',
            array_values(array_unique(Arr::wrap($scopes)))
        );

        return $this;
    }

    /**
     * Get the current scopes.
     *
     * @return list<string>
     */
    public function getScopes(): array
    {
        return $this->getContext('scopes')
            ?? array_values(array_unique(array_merge($this->scopes, $this->getConfig('scopes', []))));
    }

    /**
     * Set the callback that formats redirect URLs for the provider.
     *
     * On a worker-cached provider, the callback persists and affects every
     * subsequent request. Use setConfig() for per-request redirect values.
     *
     * @param Closure(array<array-key, mixed>): string $formatter
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function withRedirectFormatter(Closure $formatter): static
    {
        $this->redirectFormatter = $formatter;

        return $this;
    }

    /**
     * Set the redirect URL.
     *
     * @return $this
     */
    public function redirectUrl(string $url): static
    {
        $this->setContext('redirectUrl', $url);
        $this->forgetContext('resolvedRedirectUrl');

        return $this;
    }

    /**
     * Get the redirect URL.
     */
    protected function getRedirectUrl(): string
    {
        // Stateless redirects need no request; copied contexts must not reuse another request's origin.
        $request = $this->getContext('request');
        $resolved = $this->getContext('resolvedRedirectUrl');

        if ($resolved !== null && $resolved['request'] === $request) {
            return $resolved['value'];
        }

        $redirect = $this->getContext('redirectUrl', $this->redirectUrl);

        if ($this->redirectFormatter === null) {
            $url = value($redirect);
        } else {
            $config = $this->getConfig();
            $config['redirect'] = $redirect;

            $url = ($this->redirectFormatter)($config);
        }

        $this->setContext('resolvedRedirectUrl', ['request' => $request, 'value' => $url]);

        return $url;
    }

    /**
     * Get the client ID.
     */
    protected function getClientId(): string
    {
        return $this->getContext('clientId', $this->clientId);
    }

    /**
     * Get the client secret.
     */
    protected function getClientSecret(): string
    {
        return $this->getContext('clientSecret', $this->clientSecret);
    }

    /**
     * Validate the token audience for the provider.
     */
    protected function validateAudience(mixed $audience): void
    {
        $audiences = is_array($audience) ? $audience : [$audience];
        $trusted = [$this->getClientId(), ...Arr::wrap($this->getConfig('trusted_audiences', []))];

        if (! in_array($this->getClientId(), $audiences, true)) {
            throw new InvalidAudienceException;
        }

        foreach ($audiences as $candidate) {
            if (! is_string($candidate) || ! in_array($candidate, $trusted, true)) {
                throw new InvalidAudienceException;
            }
        }
    }

    /**
     * Determine if the provider uses PKCE.
     */
    protected function usesPKCE(): bool
    {
        return $this->getContext('usesPKCE', $this->usesPKCE);
    }

    /**
     * Enable PKCE for the provider.
     *
     * @return $this
     */
    public function enablePKCE(): static
    {
        $this->setContext('usesPKCE', true);

        return $this;
    }

    /**
     * Generate a random string of the right length for the PKCE code verifier.
     */
    protected function getCodeVerifier(): string
    {
        return Str::random(96);
    }

    /**
     * Generate the PKCE code challenge based on the PKCE code verifier in the session.
     */
    protected function getCodeChallenge(): string
    {
        $hashed = hash('sha256', $this->getRequest()->session()->get('code_verifier'), true);

        return rtrim(strtr(base64_encode($hashed), '+/', '-_'), '=');
    }

    /**
     * Return the hash method used to calculate the PKCE code challenge.
     */
    protected function getCodeChallengeMethod(): string
    {
        return 'S256';
    }

    /**
     * Override provider configuration for the current request.
     *
     * Extends the base setConfig to also handle OAuth2-specific credential
     * keys (client_id, client_secret, redirect) in coroutine context.
     *
     * @return $this
     */
    public function setConfig(#[SensitiveParameter] array $config): static
    {
        if (isset($config['client_id'])) {
            $this->setContext('clientId', $config['client_id']);
        }

        if (isset($config['client_secret'])) {
            $this->setContext('clientSecret', $config['client_secret']);
        }

        if (isset($config['redirect'])) {
            $this->setContext('redirectUrl', $config['redirect']);
        }

        $this->forgetContext('resolvedRedirectUrl');

        return parent::setConfig($config);
    }
}
