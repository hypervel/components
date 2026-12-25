<?php

declare(strict_types=1);

namespace Hypervel\Passport\Guards;

use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Hypervel\Auth\GuardHelpers;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Cookie\CookieValuePrefix;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Http\Request;
use Hypervel\Passport\AccessToken;
use Hypervel\Passport\Bridge\BearerRequestFactory;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Contracts\OAuthenticatable;
use Hypervel\Passport\Http\AuthenticationChallenge;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportUserProvider;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\TransientToken;
use Hypervel\Support\Traits\Macroable;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

use function hash;
use function hash_equals;
use function is_string;
use function random_int;
use function serialize;

class TokenGuard implements Guard
{
    /** @use GuardHelpers<PassportUserProvider> */
    use GuardHelpers;

    use Macroable;

    /**
     * The user provider implementation.
     *
     * @var PassportUserProvider
     */
    protected ?UserProvider $provider = null;

    /**
     * The seed for request credential context keys.
     */
    protected int $hashSeed;

    /**
     * Create a new token guard instance.
     */
    public function __construct(
        protected string $name,
        protected ServerFactory $servers,
        PassportUserProvider $provider,
        protected ClientRepository $clients,
        protected Encrypter $encrypter,
        protected Container $app,
    ) {
        $this->provider = $provider;
        $this->hashSeed = random_int(1, PHP_INT_MAX);
    }

    /**
     * Get the user for the incoming request.
     *
     * @return null|OAuthenticatable
     */
    public function user(): ?Authenticatable
    {
        if ($user = CoroutineContext::get($this->getExplicitUserContextKey())) {
            return $user;
        }

        // Read the active request directly from context, bypassing container request bindings and fallback creation.
        $request = RequestContext::getOrNull();

        if ($request === null) {
            return null;
        }

        $contextKey = $this->getContextKey($request, 'user');
        $hasAccessToken = $this->hasAccessToken($request);
        $server = $hasAccessToken ? $this->servers->resourceServer() : null;
        $tenancy = Passport::tenancyIntegration();
        $scope = $tenancy?->userCacheScope($this->name, $request);

        if (($cached = RequestContext::getValue($contextKey)) !== null
            && $cached['server'] === $server
            && ($cached['scope'] === $scope || ($scope !== null && $cached['ownerScope'] === $scope))) {
            return $cached['result'];
        }

        $user = match (true) {
            $hasAccessToken => $this->authenticateViaBearerToken($request),
            (bool) $request->cookie(Passport::cookie()) => $this->authenticateViaCookie($request),
            default => null,
        };

        $token = $hasAccessToken ? $user?->currentAccessToken() : null;

        RequestContext::setValue($contextKey, [
            'server' => $server,
            'scope' => $scope,
            'ownerScope' => $token instanceof AccessToken ? $tenancy?->discoveryOwnerScope($token, $this->name) : null,
            'result' => $user,
        ]);

        if ($user === null) {
            $this->app->make(AuthenticationChallenge::class)->forGuard($request, $this->name);
        }

        return $user;
    }

    /**
     * Validate a user's credentials.
     */
    public function validate(#[SensitiveParameter] array $credentials = []): bool
    {
        $request = $credentials['request'];

        return match (true) {
            $this->hasAccessToken($request) => $this->authenticateViaBearerToken($request, false) !== null,
            (bool) $request->cookie(Passport::cookie()) => $this->authenticateViaCookie($request) !== null,
            default => false,
        };
    }

    /**
     * Get the client for the incoming request.
     */
    public function client(): ?Client
    {
        if ($client = CoroutineContext::get($this->getExplicitClientContextKey())) {
            return $client;
        }

        $request = RequestContext::getOrNull();

        if ($request === null) {
            return null;
        }

        if (! $this->hasAccessToken($request)) {
            return null;
        }

        $contextKey = $this->getContextKey($request, 'client');
        $server = $this->servers->resourceServer();
        $tenancy = Passport::tenancyIntegration();
        $scope = $tenancy?->userCacheScope($this->name, $request);

        if (($cached = RequestContext::getValue($contextKey)) !== null
            && $cached['server'] === $server
            && ($cached['scope'] === $scope || ($scope !== null && $cached['ownerScope'] === $scope))) {
            return $cached['result'];
        }

        $psr = $this->getPsrRequestViaBearerToken($request);
        $client = $psr ? $this->clients->findActive($psr->getAttribute('oauth_client_id')) : null;
        RequestContext::setValue($contextKey, [
            'server' => $server,
            'scope' => $scope,
            'ownerScope' => $psr !== null && $client !== null ? $tenancy?->discoveryOwnerScope($psr, $this->name) : null,
            'result' => $client,
        ]);

        return $client;
    }

    /**
     * Get the validated bearer token for the current request.
     */
    public function token(): ?AccessToken
    {
        $request = RequestContext::getOrNull();

        if ($request === null) {
            return null;
        }

        if (! $this->hasAccessToken($request) || ! $psr = $this->getPsrRequestViaBearerToken($request)) {
            return null;
        }

        return AccessToken::fromPsrRequest($psr);
    }

    /**
     * Determine whether the request supplies a Bearer or DPoP credential.
     */
    protected function hasAccessToken(Request $request): bool
    {
        return BearerRequestFactory::credentials($request->headers->get('Authorization') ?? '') !== null;
    }

    /**
     * Authenticate the incoming request via the Bearer token.
     *
     * @return null|OAuthenticatable
     */
    protected function authenticateViaBearerToken(Request $request, bool $cache = true): ?Authenticatable
    {
        if (! $psr = $this->getPsrRequestViaBearerToken($request, $cache)) {
            return null;
        }

        $client = $this->clients->findActive(
            $psr->getAttribute('oauth_client_id')
        );

        if (! $client) {
            return null;
        }

        $oauthUserId = $psr->getAttribute('oauth_user_id');

        if ($oauthUserId === null || $oauthUserId === '') {
            return null;
        }

        $token = AccessToken::fromPsrRequest($psr);

        // Machine tokens have no user provider; a user's identifier may equal the client's ID.
        if ($token->provider !== $this->provider->getProviderName()) {
            return null;
        }

        // If the access token is valid we will retrieve the user according to the user ID
        // associated with the token. We will use the provider implementation which may
        // be used to retrieve users from Eloquent. Next, we'll be ready to continue.
        $user = $this->provider->retrieveById($oauthUserId);

        // Next, we will assign a token instance to this user which the developers may use
        // to determine if the token has a given scope, etc. This will be useful during
        // authorization such as within the developer's Hypervel model policy classes.
        return $user?->withAccessToken($token);
    }

    /**
     * Authenticate and get the incoming PSR-7 request via the Bearer token.
     */
    protected function getPsrRequestViaBearerToken(Request $request, bool $cache = true): ?ServerRequestInterface
    {
        try {
            return $this->servers->validateAuthenticatedRequest($request, $cache);
        } catch (OAuthServerException) {
            // Invalid tokens are expected client errors; leave the header for other guards and do not report them.
            return null;
        }
    }

    /**
     * Authenticate the incoming request via the token cookie.
     *
     * @return null|OAuthenticatable
     */
    protected function authenticateViaCookie(Request $request): ?Authenticatable
    {
        if (! $token = $this->getTokenViaCookie($request)) {
            return null;
        }

        if (! isset($token['provider']) || $token['provider'] !== $this->provider->getProviderName()) {
            return null;
        }

        if (Passport::hasCookieBinding() && ($token['bind'] ?? null) !== Passport::cookieBinding($request)) {
            return null;
        }

        // If this user exists, we will return this user and attach a "transient" token to
        // the user model. The transient token assumes it has all scopes since the user
        // is physically logged into the application via the application's interface.
        $user = $this->provider->retrieveById($token['sub']);

        return $user?->withAccessToken(new TransientToken);
    }

    /**
     * Get the token cookie via the incoming request.
     *
     * @return null|array<string, mixed>
     */
    protected function getTokenViaCookie(Request $request): ?array
    {
        $cookie = $request->cookie(Passport::cookie());

        // Cookie names using array syntax are parsed into arrays by PHP and Swoole.
        if (! is_string($cookie) || $cookie === '') {
            return null;
        }

        // If we need to retrieve the token from the cookie, it'll be encrypted so we must
        // first decrypt the cookie and then verify the token's signature and expiration.
        // If we can't decrypt or verify the value we'll bail out with a null return.
        try {
            $token = $this->decodeJwtTokenCookie($request);
        } catch (Exception) {
            return null;
        }

        // Legacy expiry-claim cookies are omitted; the decoder validates exp.

        // We will compare the CSRF token in the decoded API token against the CSRF header
        // sent with the request. If they don't match then this request isn't sent from
        // a valid source and we won't authenticate the request for further handling.
        if (! Passport::$ignoreCsrfToken && ! $this->validCsrf($token, $request)) {
            return null;
        }

        return $token;
    }

    /**
     * Decode and decrypt the JWT token cookie.
     *
     * @return array<string, mixed>
     */
    protected function decodeJwtTokenCookie(Request $request): array
    {
        $jwt = $request->cookie(Passport::cookie());

        return (array) JWT::decode(
            // @phpstan-ignore argument.type (the caller checked that the cookie is a string)
            Passport::$decryptsCookies
                // @phpstan-ignore argument.type (the caller checked that the cookie is a string)
                ? CookieValuePrefix::remove($this->encrypter->decrypt($jwt, Passport::$unserializesCookies))
                : $jwt,
            new Key($this->servers->cookieKey(), 'HS256')
        );
    }

    /**
     * Determine if the CSRF / header are valid and match.
     *
     * @param array<string, mixed> $token
     */
    protected function validCsrf(array $token, Request $request): bool
    {
        $requestToken = $this->getTokenFromRequest($request);

        return isset($token['csrf'])
               && is_string($requestToken)
               && hash_equals($token['csrf'], $requestToken);
    }

    /**
     * Get the CSRF token from the request.
     */
    protected function getTokenFromRequest(Request $request): ?string
    {
        $token = $request->header('X-CSRF-TOKEN');

        if (! $token && $header = $request->header('X-XSRF-TOKEN')) {
            try {
                $token = CookieValuePrefix::remove($this->encrypter->decrypt($header, static::serialized()));
            } catch (DecryptException) {
                $token = null;
            }
        }

        return $token;
    }

    // setRequest() is omitted; RequestContext owns the coroutine's request.

    /**
     * Determine if the cookie contents should be serialized.
     */
    public static function serialized(): bool
    {
        return EncryptCookies::serialized('XSRF-TOKEN');
    }

    /**
     * Set the client for the current request.
     */
    public function setClient(Client $client): static
    {
        CoroutineContext::set($this->getExplicitClientContextKey(), $client);

        return $this;
    }

    /**
     * Determine if the guard has a user instance.
     */
    public function hasUser(): bool
    {
        if (CoroutineContext::has($this->getExplicitUserContextKey())) {
            return true;
        }

        $request = RequestContext::getOrNull();

        if ($request === null) {
            return false;
        }

        $cached = RequestContext::getValue($this->getContextKey($request, 'user'));
        $scope = Passport::tenancyIntegration()?->userCacheScope($this->name, $request);

        return $cached !== null && $cached['result'] !== null
            && $cached['server'] === ($this->hasAccessToken($request) ? $this->servers->resourceServer() : null)
            && ($cached['scope'] === $scope || ($scope !== null && $cached['ownerScope'] === $scope));
    }

    /**
     * Set the current user.
     */
    public function setUser(Authenticatable $user): static
    {
        CoroutineContext::set($this->getExplicitUserContextKey(), $user);

        return $this;
    }

    /**
     * Forget the current user.
     */
    public function forgetUser(): static
    {
        CoroutineContext::forget($this->getExplicitUserContextKey());

        if (($request = RequestContext::getOrNull()) !== null) {
            RequestContext::forgetValue($this->getContextKey($request, 'user'));
        }

        return $this;
    }

    /**
     * Get durable authentication context keys.
     *
     * @return list<string>
     */
    public function getAuthContextKeys(): array
    {
        return [$this->getExplicitUserContextKey(), $this->getExplicitClientContextKey()];
    }

    /**
     * Get the context key for an explicitly assigned user.
     */
    protected function getExplicitUserContextKey(): string
    {
        return $this->contextKey('user.explicit');
    }

    /**
     * Get the context key for an explicitly assigned client.
     */
    protected function getExplicitClientContextKey(): string
    {
        return $this->contextKey('client.explicit');
    }

    /**
     * Get the context key for credentials resolved in the current request.
     */
    protected function getContextKey(Request $request, string $type): string
    {
        if ($this->hasAccessToken($request)) {
            return $this->contextKey($type . '.' . $this->servers->authenticationFingerprint($request));
        }

        $credentials = serialize([
            $request->cookie(Passport::cookie()),
            $request->header('X-CSRF-TOKEN'),
            $request->header('X-XSRF-TOKEN'),
        ]);

        return $this->contextKey($type . '.' . hash('xxh128', $credentials, options: ['seed' => $this->hashSeed]));
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
