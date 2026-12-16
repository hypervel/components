<?php

declare(strict_types=1);

namespace Hypervel\Fortify;

use Hypervel\Auth\CredentialLookup;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Database\QueryException;
use Hypervel\Http\Request;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Support\Str;

use function is_string;

class LoginRateLimiter
{
    protected const string LIMITER_NAME = 'fortify-login';

    /**
     * Create a new login rate limiter instance.
     */
    public function __construct(
        protected RateLimiter $limiter,
    ) {
    }

    /**
     * Get the number of attempts for the given key.
     */
    public function attempts(Request $request): int
    {
        $policy = $this->limit($request);
        $result = $this->limiter->inspect($policy, self::LIMITER_NAME);

        return $result->limit() - $result->remaining();
    }

    /**
     * Determine if the user has too many failed login attempts.
     */
    public function tooManyAttempts(Request $request): bool
    {
        return $this->limiter->inspect($this->limit($request), self::LIMITER_NAME)->denied();
    }

    /**
     * Increment the login attempts for the user.
     */
    public function increment(Request $request): void
    {
        $this->limiter->consume($this->limit($request), self::LIMITER_NAME);
    }

    /**
     * Determine the number of seconds until logging in is available again.
     */
    public function availableIn(Request $request): int
    {
        return $this->limiter->inspect($this->limit($request), self::LIMITER_NAME)->resetAfter();
    }

    /**
     * Clear the login locks for the given user credentials.
     */
    public function clear(Request $request): void
    {
        $this->limiter->clear($this->limit($request), self::LIMITER_NAME);
    }

    /**
     * Get the throttle key for the given request, for use by the application's login rate limiter.
     */
    public function throttleKeyFor(Request $request): string
    {
        return $this->throttleKey($request);
    }

    /**
     * Build the fixed login rate limit.
     */
    private function limit(Request $request): Limit
    {
        return Limit::perMinute(5)->by($this->throttleKey($request));
    }

    /**
     * Get the throttle key for the given request.
     *
     * Scoped to the current guard so lockouts in one actor silo never
     * block logins in another for the same user or username and IP.
     */
    protected function throttleKey(Request $request): string
    {
        $guard = Fortify::guardName();
        $usernameField = Fortify::username();
        $username = $request->input($usernameField);
        $effectiveUsername = is_string($username) && config()->boolean('fortify.lowercase_usernames')
            ? Str::lower($username)
            : $username;
        $ip = $request->ip();

        $cacheKey = [$guard, $usernameField, $effectiveUsername, $ip];

        /** @var null|array{0: array{0: string, 1: string, 2: mixed, 3: ?string}, 1: string} $cached */
        $cached = $request->attributes->get('fortify.login_throttle_key');

        if ($cached === null || $cached[0] !== $cacheKey) {
            $user = $this->resolveUser($request);

            $key = $user !== null
                ? $guard . '|user:' . $user->getAuthIdentifier() . '|' . $ip
                : $guard . '|username:' . (is_string($username) && $username !== '' ? Str::transliterate(Str::lower($username)) : '') . '|' . $ip;

            $request->attributes->set('fortify.login_throttle_key', [$cacheKey, $key]);

            return $key;
        }

        return $cached[1];
    }

    /**
     * Resolve the user the given login request refers to.
     */
    protected function resolveUser(Request $request): ?Authenticatable
    {
        $username = $request->input(Fortify::username());

        if (! is_string($username) || $username === '') {
            return null;
        }

        $provider = Container::getInstance()->make(StatefulGuard::class)->getProvider();

        if ($provider === null) {
            return null;
        }

        try {
            return CredentialLookup::isolated($provider, [
                Fortify::username() => config()->boolean('fortify.lowercase_usernames') ? Str::lower($username) : $username,
            ]);
        } catch (QueryException) {
            return null;
        }
    }
}
