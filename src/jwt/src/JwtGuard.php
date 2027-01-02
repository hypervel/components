<?php

declare(strict_types=1);

namespace Hypervel\Jwt;

use Closure;
use Hypervel\Auth\Events\Attempting;
use Hypervel\Auth\Events\Authenticated;
use Hypervel\Auth\Events\Failed;
use Hypervel\Auth\Events\Login;
use Hypervel\Auth\Events\Logout;
use Hypervel\Auth\Events\Validated;
use Hypervel\Auth\GuardHelpers;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Events\QueuedClosure;
use Hypervel\Jwt\Contracts\ManagerContract;
use Hypervel\Jwt\Exceptions\JwtException;
use Hypervel\Jwt\Exceptions\TokenBlacklistedException;
use Hypervel\Jwt\Exceptions\TokenExpiredException;
use Hypervel\Jwt\Exceptions\TokenInvalidException;
use Hypervel\Jwt\Exceptions\UserNotDefinedException;
use Hypervel\Jwt\Http\Parser\Parser;
use Hypervel\Jwt\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Timebox;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Tenancy\TenancyManager;
use SensitiveParameter;
use stdClass;

use function array_merge;
use function hash;
use function is_array;
use function is_string;

class JwtGuard implements Guard
{
    use GuardHelpers;
    use Macroable;

    public const int DEFAULT_TTL = 120;

    private const string NO_EXPIRY = '__jwt.ttl.no_expiry';

    /**
     * Sentinel value indicating "user was resolved but not found".
     */
    private static object $nullUserSentinel;

    /**
     * The event dispatcher instance.
     */
    protected ?Dispatcher $events = null;

    /**
     * The tenancy integration when Tenancy is enabled for the application.
     */
    protected ?TenancyIntegration $tenancy = null;

    /**
     * Create a new JWT authentication guard.
     *
     * @param bool $rehashOnLogin indicates if passwords should be rehashed on login if needed
     * @param int $timeboxDuration the number of microseconds that the timebox should wait for
     * @param null|int $ttl token time-to-live in minutes, or null for no expiration
     */
    public function __construct(
        protected string $name,
        UserProvider $provider,
        protected ManagerContract $jwtManager,
        protected ClaimFactory $claimFactory,
        protected Parser $parser,
        Container $app,
        protected bool $rehashOnLogin,
        protected int $timeboxDuration,
        protected ?int $ttl = self::DEFAULT_TTL,
        protected Timebox $timebox = new Timebox,
    ) {
        JwtLifetime::validateTokenTtl($ttl);
        $this->provider = $provider;
        $this->tenancy = $app->bound(TenancyManager::class)
            ? $app->make(TenancyIntegration::class)
            : null;
    }

    /**
     * Attempt to authenticate a user using the given credentials.
     *
     * @param array<array-key, mixed> $credentials
     */
    public function attempt(#[SensitiveParameter] array $credentials = [], bool $login = true): string|bool
    {
        return (clone $this->timebox)->call(function (Timebox $timebox) use ($credentials, $login): string|bool {
            $this->fireAttemptEvent($credentials);

            $user = $this->provider->retrieveByCredentials($credentials);
            $this->setContextState('lastAttempted', $user);

            if ($user !== null && $this->provider->validateCredentials($user, $credentials)) {
                $this->fireValidatedEvent($user);

                if ($this->tenancy === null || $this->tenancy->allowsUserForIssuance($user)) {
                    $result = true;

                    if ($login) {
                        $this->rehashPasswordIfRequired($user, $credentials);

                        $result = $this->login($user);
                    }

                    $timebox->returnEarly();

                    return $result;
                }
            }

            $this->fireFailedEvent($user, $credentials);

            return false;
        }, $this->timeboxDuration);
    }

    /**
     * Parse the JWT token from the current request.
     */
    public function parseToken(): ?string
    {
        // Read the active request directly from context, bypassing container request bindings and fallback creation.
        $request = RequestContext::getOrNull();

        return $request === null ? null : $this->parser->parseToken($request);
    }

    /**
     * Log a user into the application and return the JWT token.
     */
    public function login(AuthenticatableContract $user): string
    {
        $token = $this->fromUser($user);

        $this->setToken($token);
        CoroutineContext::forget($this->getExplicitUserContextKey());
        $this->cacheUser($user);
        $this->fireLoginEvent($user);
        $this->fireAuthenticatedEvent($user);

        return $token;
    }

    /**
     * Get the currently authenticated user.
     */
    public function user(): ?AuthenticatableContract
    {
        self::$nullUserSentinel ??= new stdClass;

        /** @var null|AuthenticatableContract $explicitUser */
        $explicitUser = CoroutineContext::get($this->getExplicitUserContextKey());

        if ($explicitUser !== null) {
            return $explicitUser;
        }

        $token = $this->getToken();
        $contextKey = $this->getUserContextKey($token);
        $cached = $this->getCachedUser($contextKey);

        if ($cached === self::$nullUserSentinel) {
            return null;
        }

        if ($cached !== null) {
            return $cached;
        }

        if (! $token) {
            $this->setCachedUser($contextKey, self::$nullUserSentinel);

            return null;
        }

        try {
            $payload = $this->decodeToken($token);
        } catch (TokenInvalidException|TokenExpiredException|TokenBlacklistedException) {
            $this->setCachedUser($contextKey, self::$nullUserSentinel);

            return null;
        }

        if ($this->tenancy !== null && ! $this->tenancy->validatePayload($payload, $this->name)) {
            $this->setCachedUser($contextKey, self::$nullUserSentinel);

            return null;
        }

        $sub = $this->claimFactory->subjectMatchesProvider($payload, $this->provider)
            ? ($payload['sub'] ?? null)
            : null;

        $user = $sub !== null ? $this->provider->retrieveById($sub) : null;

        if ($user === null) {
            $this->setCachedUser($contextKey, self::$nullUserSentinel);

            return null;
        }

        $this->setCachedUser(
            $contextKey,
            $user,
            $this->tenancy?->discoveryOwnerScope($payload, $this->name),
        );
        $this->fireAuthenticatedEvent($user);

        return $user;
    }

    /**
     * Validate a user's credentials.
     */
    public function validate(#[SensitiveParameter] array $credentials = []): bool
    {
        return (bool) $this->attempt($credentials, false);
    }

    /**
     * Log a user into the application using their credentials without persisting.
     *
     * @param array<array-key, mixed> $credentials
     */
    public function once(#[SensitiveParameter] array $credentials = []): bool
    {
        if ($this->validate($credentials) && $user = $this->getLastAttempted()) {
            $this->rehashPasswordIfRequired($user, $credentials);

            $this->setUser($user);

            return true;
        }

        return false;
    }

    /**
     * Log the given user ID into the application.
     */
    public function onceUsingId(mixed $id): AuthenticatableContract|false
    {
        if ($user = $this->provider->retrieveById($id)) {
            $this->setUser($user);

            return $user;
        }

        return false;
    }

    /**
     * Create a new token for the given user without authenticating them.
     */
    public function fromUser(AuthenticatableContract $user): string
    {
        $customClaims = $this->pullCustomClaims();
        $ttl = $this->getTTL();

        try {
            $this->tenancy?->ensureUserCanIssue($user);

            return $this->jwtManager->encode($this->claimFactory->make(
                user: $user,
                provider: $this->provider,
                ttl: $ttl,
                customClaims: $customClaims,
            ));
        } finally {
            $this->forgetContextState('ttl');
        }
    }

    /**
     * Create a new token by user ID.
     */
    public function tokenById(mixed $id): ?string
    {
        if (! $user = $this->provider->retrieveById($id)) {
            return null;
        }

        return $this->fromUser($user);
    }

    /**
     * Alias for onceUsingId.
     */
    public function byId(mixed $id): AuthenticatableContract|false
    {
        return $this->onceUsingId($id);
    }

    /**
     * Get the currently authenticated user or throw an exception.
     *
     * @throws UserNotDefinedException
     */
    public function userOrFail(): AuthenticatableContract
    {
        if (! $user = $this->user()) {
            throw new UserNotDefinedException;
        }

        return $user;
    }

    /**
     * Get the ID for the current user from the token without loading the user.
     */
    public function getUserId(): int|string|null
    {
        if ($user = $this->getUser()) {
            return $user->getAuthIdentifier();
        }

        try {
            $payload = $this->getPayload();
        } catch (TokenInvalidException|TokenExpiredException|TokenBlacklistedException) {
            return null;
        }

        if ($this->tenancy !== null && ! $this->tenancy->validatePayload($payload, $this->name)) {
            return null;
        }

        if (! $this->claimFactory->subjectMatchesProvider($payload, $this->provider)) {
            return null;
        }

        return $payload['sub'] ?? null;
    }

    /**
     * Add custom claims to the next JWT token.
     *
     * @param array<string, mixed> $claims
     */
    public function claims(array $claims): static
    {
        $contextKey = $this->contextKey('claims');
        $existing = CoroutineContext::get($contextKey, []);

        CoroutineContext::set($contextKey, array_merge($existing, $claims));

        return $this;
    }

    /**
     * Get the payload from the current JWT token.
     *
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        $token = $this->getToken();

        if (! $token) {
            return [];
        }

        return $this->decodeToken($token);
    }

    /**
     * Alias for getPayload.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->getPayload();
    }

    /**
     * Set the token.
     */
    public function setToken(string $token): static
    {
        $this->setContextState('token', $token);

        return $this;
    }

    /**
     * Get the current token.
     */
    public function getToken(): ?string
    {
        $token = $this->getContextState('token');

        // Logout stores false so the guard stops reading the request's token.
        if ($token === false) {
            return null;
        }

        return is_string($token) && $token !== '' ? $token : $this->parseToken();
    }

    /**
     * Get the token TTL.
     */
    public function getTTL(): ?int
    {
        $ttl = $this->getContextState('ttl');

        if ($ttl === null) {
            return $this->ttl;
        }

        return $ttl === self::NO_EXPIRY ? null : (int) $ttl;
    }

    /**
     * Set the token TTL for the next token-producing operation.
     */
    public function setTTL(?int $ttl): static
    {
        JwtLifetime::validateTokenTtl($ttl);
        $this->setContextState('ttl', $ttl ?? self::NO_EXPIRY);

        return $this;
    }

    /**
     * Refresh the current JWT token.
     */
    public function refresh(bool $forceForever = false, bool $resetClaims = false): ?string
    {
        if (! $token = $this->getToken()) {
            return null;
        }

        $cachedUser = $this->getCachedUser($this->getUserContextKey($token));
        $customClaims = $this->pullCustomClaims();
        $ttl = $this->getTTL();

        try {
            if ($this->tenancy !== null) {
                $payload = $this->resolveUnvalidatedPayload($token);

                if (! $this->tenancy->validatePayload($payload, $this->name)) {
                    throw new TokenInvalidException('The token does not belong to the current tenant.');
                }

                if (($tenant = $this->tenancy->tenantForPayload($payload)) !== null) {
                    if (! $this->claimFactory->subjectMatchesProvider($payload, $this->provider)) {
                        throw new TokenInvalidException('The token subject does not match the authentication provider.');
                    }

                    $user = $cachedUser instanceof AuthenticatableContract
                        ? $cachedUser
                        : (isset($payload['sub']) ? $this->provider->retrieveById($payload['sub']) : null);

                    if ($user === null) {
                        throw new TokenInvalidException('The token subject could not be found.');
                    }

                    $this->tenancy->ensureUserCanIssue($user, $tenant);
                }
            }

            $newToken = $this->jwtManager->refresh($token, $forceForever, $resetClaims, $customClaims, $ttl);
        } finally {
            $this->forgetContextState('ttl');
            RequestContext::forgetValue($this->getUserContextKey($token));
            RequestContext::forgetValue($this->getPayloadContextKey($token));
        }

        $this->setToken($newToken);

        if ($cachedUser instanceof AuthenticatableContract) {
            $this->cacheUser($cachedUser);
        }

        return $newToken;
    }

    /**
     * Log the user out, invalidating the current token when the blacklist is enabled.
     */
    public function logout(bool $forceForever = false): void
    {
        $user = $this->user();
        $token = $this->getToken();

        if ($token && $this->jwtManager->hasBlacklistEnabled()) {
            if (
                $this->tenancy === null
                || $this->tenancy->validatePayload($this->resolveUnvalidatedPayload($token), $this->name)
            ) {
                $this->jwtManager->invalidate($token, $forceForever);
            }
        }

        $this->forgetUser();

        if ($token) {
            RequestContext::forgetValue($this->getPayloadContextKey($token));
        }

        $this->setContextState('token', false);

        $this->fireLogoutEvent($user);
    }

    /**
     * Invalidate the current token.
     */
    public function invalidate(bool $forceForever = false): static
    {
        $token = $this->requireToken();

        if (
            $this->tenancy !== null
            && ! $this->tenancy->validatePayload($this->resolveUnvalidatedPayload($token), $this->name)
        ) {
            throw new TokenInvalidException('The token does not belong to the current tenant.');
        }

        $this->jwtManager->invalidate($token, $forceForever);
        RequestContext::forgetValue($this->getUserContextKey($token));
        RequestContext::forgetValue($this->getPayloadContextKey($token));

        return $this;
    }

    /**
     * Return the currently cached user.
     */
    public function getUser(): ?AuthenticatableContract
    {
        self::$nullUserSentinel ??= new stdClass;

        /** @var null|AuthenticatableContract $explicitUser */
        $explicitUser = CoroutineContext::get($this->getExplicitUserContextKey());

        if ($explicitUser !== null) {
            return $explicitUser;
        }

        $cached = $this->getCachedUser($this->getUserContextKey());

        return ($cached === null || $cached === self::$nullUserSentinel) ? null : $cached;
    }

    /**
     * Determine if the guard has a user instance.
     */
    public function hasUser(): bool
    {
        return $this->getUser() !== null;
    }

    /**
     * Set the current user.
     */
    public function setUser(AuthenticatableContract $user): static
    {
        CoroutineContext::set($this->getExplicitUserContextKey(), $user);
        $this->fireAuthenticatedEvent($user);

        return $this;
    }

    /**
     * Forget the current user.
     */
    public function forgetUser(): static
    {
        CoroutineContext::forget($this->getExplicitUserContextKey());
        RequestContext::forgetValue($this->getUserContextKey());
        RequestContext::forgetValue($this->contextKey('user.default'));

        return $this;
    }

    /**
     * Get durable authentication Context keys.
     *
     * Per-request token resolution caches must not cross a request boundary.
     *
     * @return array<int, string>
     */
    public function getAuthContextKeys(): array
    {
        return [$this->getExplicitUserContextKey()];
    }

    /**
     * Register an authentication attempt event listener.
     *
     * When the dispatcher is the application's worker-shared dispatcher,
     * listener registrations persist and affect every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    public function attempting(array|callable|QueuedClosure|string $callback): void
    {
        $this->events?->listen(Attempting::class, $callback);
    }

    /**
     * Get the event dispatcher instance.
     */
    public function getDispatcher(): ?Dispatcher
    {
        return $this->events;
    }

    /**
     * Set the event dispatcher instance.
     *
     * The dispatcher is stored on the worker-lifetime guard and affects every
     * subsequent request.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setDispatcher(Dispatcher $events): void
    {
        $this->events = $events;
    }

    /**
     * Get the last user we attempted to authenticate.
     */
    public function getLastAttempted(): ?AuthenticatableContract
    {
        return $this->getContextState('lastAttempted');
    }

    /**
     * Rehash the user's password if enabled and required.
     *
     * @param array<array-key, mixed> $credentials
     */
    protected function rehashPasswordIfRequired(AuthenticatableContract $user, #[SensitiveParameter] array $credentials): void
    {
        if ($this->rehashOnLogin) {
            $this->provider->rehashPasswordIfRequired($user, $credentials);
        }
    }

    /**
     * Decode a JWT token, caching the result for the current request.
     *
     * @return array<string, mixed>
     */
    protected function decodeToken(#[SensitiveParameter] string $token): array
    {
        return RequestContext::getOrSetValue(
            $this->getPayloadContextKey($token),
            fn () => $this->jwtManager->decode($token)
        );
    }

    /**
     * Resolve the cached payload or decode without expiry/blacklist checks for token mutations.
     *
     * @return array<string, mixed>
     */
    private function resolveUnvalidatedPayload(#[SensitiveParameter] string $token): array
    {
        $cachedPayload = RequestContext::getValue($this->getPayloadContextKey($token));

        return is_array($cachedPayload)
            ? $cachedPayload
            : $this->jwtManager->decode($token, false, false);
    }

    /**
     * Cache the current user without firing guard events.
     */
    protected function cacheUser(AuthenticatableContract $user): void
    {
        $this->setCachedUser($this->getUserContextKey(), $user);
    }

    /**
     * Read a cached user entry for the current execution scope.
     */
    private function getCachedUser(string $contextKey): mixed
    {
        $cached = RequestContext::getValue($contextKey);

        if ($this->tenancy === null) {
            return $cached;
        }

        return is_array($cached)
            ? ($cached[$this->tenancy->userCacheScope($this->name)] ?? null)
            : null;
    }

    /**
     * Store a cached user entry for the current execution scope.
     */
    private function setCachedUser(string $contextKey, mixed $value, ?string $additionalScope = null): void
    {
        if ($this->tenancy === null) {
            RequestContext::setValue($contextKey, $value);

            return;
        }

        $cached = RequestContext::getValue($contextKey);
        $bucket = is_array($cached) ? $cached : [];
        $bucket[$this->tenancy->userCacheScope($this->name)] = $value;

        if ($additionalScope !== null) {
            $bucket[$additionalScope] = $value;
        }

        RequestContext::setValue($contextKey, $bucket);
    }

    /**
     * Get the Context key for an explicitly assigned user.
     */
    protected function getExplicitUserContextKey(): string
    {
        return $this->contextKey('user.explicit');
    }

    /**
     * Pull custom claims for the next token.
     *
     * @return array<string, mixed>
     */
    protected function pullCustomClaims(): array
    {
        $contextKey = $this->contextKey('claims');
        $claims = CoroutineContext::get($contextKey, []);
        CoroutineContext::forget($contextKey);

        return $claims;
    }

    /**
     * Require a token to be available.
     *
     * @throws JwtException
     */
    protected function requireToken(): string
    {
        if (! $token = $this->getToken()) {
            throw new JwtException('Token could not be parsed from the request.');
        }

        return $token;
    }

    /**
     * Get Context state.
     */
    protected function getContextState(string $key, mixed $default = null): mixed
    {
        return CoroutineContext::get($this->contextKey($key), $default);
    }

    /**
     * Set Context state.
     */
    protected function setContextState(string $key, mixed $value): void
    {
        CoroutineContext::set($this->contextKey($key), $value);
    }

    /**
     * Forget Context state.
     */
    protected function forgetContextState(string $key): void
    {
        CoroutineContext::forget($this->contextKey($key));
    }

    /**
     * Get the Context key for caching the authenticated user.
     */
    protected function getUserContextKey(?string $token = null): string
    {
        $token ??= $this->getToken();

        if ($token === null || $token === '') {
            return $this->contextKey('user.default');
        }

        return $this->contextKey('user.' . hash('xxh128', $token));
    }

    /**
     * Get the Context key for caching a decoded payload.
     */
    protected function getPayloadContextKey(string $token): string
    {
        return $this->contextKey('payload.' . hash('xxh128', $token));
    }

    /**
     * Dispatch the given event if listeners are registered.
     */
    protected function dispatchIfListening(string $eventClass, Closure $event): void
    {
        if ($this->events?->hasListeners($eventClass)) {
            $this->events->dispatch($event());
        }
    }

    /**
     * Fire the attempt event.
     *
     * @param array<array-key, mixed> $credentials
     */
    protected function fireAttemptEvent(array $credentials): void
    {
        $this->dispatchIfListening(Attempting::class, fn () => new Attempting($this->name, $credentials, false));
    }

    /**
     * Fire the validated event.
     */
    protected function fireValidatedEvent(AuthenticatableContract $user): void
    {
        $this->dispatchIfListening(Validated::class, fn () => new Validated($this->name, $user));
    }

    /**
     * Fire the failed authentication attempt event.
     *
     * @param array<array-key, mixed> $credentials
     */
    protected function fireFailedEvent(?AuthenticatableContract $user, array $credentials): void
    {
        $this->dispatchIfListening(Failed::class, fn () => new Failed($this->name, $user, $credentials));
    }

    /**
     * Fire the login event.
     */
    protected function fireLoginEvent(AuthenticatableContract $user): void
    {
        $this->dispatchIfListening(Login::class, fn () => new Login($this->name, $user, false));
    }

    /**
     * Fire the authenticated event.
     */
    protected function fireAuthenticatedEvent(AuthenticatableContract $user): void
    {
        $this->dispatchIfListening(Authenticated::class, fn () => new Authenticated($this->name, $user));
    }

    /**
     * Fire the logout event.
     */
    protected function fireLogoutEvent(?AuthenticatableContract $user): void
    {
        $this->dispatchIfListening(Logout::class, fn () => new Logout($this->name, $user));
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
