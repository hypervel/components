<?php

declare(strict_types=1);

namespace Hypervel\Sanctum;

use Hypervel\Auth\GuardHelpers;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Guard as GuardContract;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Sanctum\Contracts\HasApiTokens as HasApiTokensContract;
use Hypervel\Sanctum\Events\TokenAuthenticated;
use Hypervel\Sanctum\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;
use SensitiveParameter;
use stdClass;

use function hash;
use function Hypervel\Support\now;
use function is_array;
use function is_callable;
use function method_exists;

/**
 * Sanctum authentication guard.
 *
 * Implements GuardContract directly instead of using Laravel's RequestGuard
 * wrapper. This is intentional: RequestGuard stores user state on $this->user
 * which is process-global and unsafe under Swoole. This guard uses coroutine
 * Context for per-request user caching, keyed by token fingerprint.
 *
 * Token lookup and tokenable resolution are delegated to PersonalAccessToken,
 * which owns all cache logic (token caching, tokenable caching, last_used_at
 * write throttling). This keeps caching co-located with the model rather than
 * split across the guard and model.
 */
class SanctumGuard implements GuardContract
{
    use GuardHelpers;
    use Macroable;

    /**
     * Sentinel value indicating "user was resolved but not found".
     */
    private static object $nullUserSentinel;

    /**
     * The tenancy integration when Tenancy is enabled for the application.
     */
    protected ?TenancyIntegration $tenancy = null;

    /**
     * Create a new guard instance.
     *
     * @param array<int, string> $sessionGuards
     * @param null|int $expiration the number of minutes tokens should be allowed to remain valid
     */
    public function __construct(
        protected string $name,
        UserProvider $provider,
        protected Container $app,
        protected array $sessionGuards,
        protected ?Dispatcher $events = null,
        protected ?int $expiration = null,
        protected bool $trackLastUsedAt = true,
    ) {
        $this->provider = $provider;
        $this->tenancy = $app->bound(TenancyManager::class)
            ? $app->make(TenancyIntegration::class)
            : null;
    }

    /**
     * Get the currently authenticated user.
     *
     * RequestContext keeps resolved users local to the coroutine and clears them
     * when its request changes. Token fingerprints separate credentials, and a
     * sentinel caches "no user found" to avoid redundant lookups.
     */
    public function user(): ?Authenticatable
    {
        self::$nullUserSentinel ??= new stdClass;

        /** @var null|Authenticatable $explicitUser */
        $explicitUser = CoroutineContext::get($this->getExplicitUserContextKey());

        if ($explicitUser !== null) {
            return $explicitUser;
        }

        $token = $this->getTokenFromRequest();
        $contextKey = $this->getContextKeyForToken($token);
        $cached = $this->getCachedUser($contextKey);

        if ($cached === self::$nullUserSentinel) {
            return null;
        }

        if ($cached !== null) {
            return $cached;
        }

        foreach ($this->sessionGuards as $sessionGuardName) {
            $authFactory ??= $this->app->make('auth');
            $sessionGuard = $authFactory->guard($sessionGuardName);

            if (! $sessionGuard instanceof StatefulGuard) {
                throw new InvalidArgumentException(
                    "Auth guard [{$this->name}] lists [{$sessionGuardName}] in session_guards, but that guard is not a stateful guard."
                );
            }

            if (! $sessionGuard->check()) {
                continue;
            }

            $user = $sessionGuard->user();

            if (! $user || ! $this->hasValidProvider($user)) {
                continue;
            }

            if ($this->supportsTokens($user)) {
                /** @var Authenticatable&HasApiTokensContract $tokenUser */
                $tokenUser = $user;
                $user = $tokenUser->withAccessToken(new TransientToken);
            }

            $this->setCachedUser($contextKey, $user);

            return $user;
        }

        // Check for token authentication
        if ($token) {
            $model = Sanctum::personalAccessTokenModel();
            $accessToken = $model::findToken($token);

            if ($this->isValidAccessToken($accessToken)) {
                $tokenable = $model::findTokenable($accessToken);

                if ($this->supportsTokens($tokenable)) {
                    /** @var Authenticatable&HasApiTokensContract $tokenable */
                    $user = $tokenable->withAccessToken($accessToken);

                    if ($this->events?->hasListeners(TokenAuthenticated::class)) {
                        $this->events->dispatch(new TokenAuthenticated($accessToken));
                    }

                    if ($this->trackLastUsedAt) {
                        $accessToken->updateLastUsedAt();
                    }

                    $this->setCachedUser(
                        $contextKey,
                        $user,
                        $this->tenancy?->discoveryOwnerScope($accessToken, $this->name),
                    );

                    return $user;
                }
            }
        }

        $this->setCachedUser($contextKey, self::$nullUserSentinel);

        return null;
    }

    /**
     * Determine if the tokenable model supports API tokens.
     */
    protected function supportsTokens(?Authenticatable $tokenable = null): bool
    {
        return Sanctum::supportsTokens($tokenable);
    }

    /**
     * Get the token from the request.
     */
    protected function getTokenFromRequest(): ?string
    {
        // Read the active request directly from context, bypassing container request bindings and fallback creation.
        $request = RequestContext::getOrNull();

        if ($request === null) {
            return null;
        }

        if (is_callable(Sanctum::$accessTokenRetrievalCallback)) {
            return (string) (Sanctum::$accessTokenRetrievalCallback)($request);
        }

        return $request->bearerToken();
    }

    /**
     * Determine if the provided access token is valid.
     */
    protected function isValidAccessToken(?PersonalAccessToken $accessToken): bool
    {
        if (! $accessToken) {
            return false;
        }

        $model = Sanctum::personalAccessTokenModel();
        $isValid
            = (! $this->expiration || $accessToken->getAttribute('created_at')->gt(now()->subMinutes($this->expiration)))
            && (! $accessToken->getAttribute('expires_at') || ! $accessToken->getAttribute('expires_at')->isPast())
            && $this->hasValidProvider($model::findTokenable($accessToken));

        if (is_callable(Sanctum::$accessTokenAuthenticationCallback)) {
            $isValid = (bool) (Sanctum::$accessTokenAuthenticationCallback)($accessToken, $isValid);
        }

        if ($this->tenancy !== null) {
            $isValid = $this->tenancy->validateAccessToken($accessToken, $isValid, $this->name);
        }

        return $isValid;
    }

    /**
     * Determine if the tokenable model matches the provider's model type.
     */
    protected function hasValidProvider(?Authenticatable $tokenable): bool
    {
        if (! method_exists($this->provider, 'getModel')) {
            return true;
        }

        $model = $this->provider->getModel();

        return $tokenable instanceof $model;
    }

    /**
     * Determine if the guard has a user instance.
     */
    public function hasUser(): bool
    {
        self::$nullUserSentinel ??= new stdClass;

        if (CoroutineContext::has($this->getExplicitUserContextKey())) {
            return true;
        }

        $cached = $this->getCachedUser($this->getContextKeyForToken($this->getTokenFromRequest()));

        return $cached !== null && $cached !== self::$nullUserSentinel;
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
        RequestContext::forgetValue($this->getContextKeyForToken($this->getTokenFromRequest()));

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
     * Validate a user's credentials (not supported for token-based auth).
     */
    public function validate(array $credentials = []): bool
    {
        return false;
    }

    /**
     * Get the Context key for an explicitly assigned user.
     */
    protected function getExplicitUserContextKey(): string
    {
        return $this->contextKey('user.explicit');
    }

    /**
     * Get the Context key for caching the authenticated user, keyed by token.
     */
    protected function getContextKeyForToken(#[SensitiveParameter] ?string $token): string
    {
        if ($token === null || $token === '') {
            return $this->contextKey('user.default');
        }

        return $this->contextKey('user.' . hash('xxh128', $token));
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
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
