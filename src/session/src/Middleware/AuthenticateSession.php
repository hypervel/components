<?php

declare(strict_types=1);

namespace Hypervel\Session\Middleware;

use BadMethodCallException;
use Closure;
use Hypervel\Auth\AuthenticationException;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Session\Middleware\AuthenticatesSessions;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;

use function call_user_func;
use function explode;
use function hash_equals;
use function is_null;
use function is_string;
use function sprintf;

class AuthenticateSession implements AuthenticatesSessions
{
    /**
     * The callback that should be used to generate the authentication redirect path.
     *
     * @var null|callable
     */
    protected static $redirectToCallback;

    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected AuthFactory $auth,
    ) {
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $request->hasSession() || ! $request->user() || ! $request->user()->getAuthPassword()) {
            return $next($request);
        }

        $guard = $this->resolveStatefulGuard();

        if ($guard->viaRemember()) {
            $recaller = $request->cookies->get($guard->getRecallerName());
            $passwordHashFromCookie = is_string($recaller) ? (explode('|', $recaller)[2] ?? null) : null;

            if (! $passwordHashFromCookie
                || ! $this->validatePasswordHash($request->user()->getAuthPassword(), $passwordHashFromCookie)) {
                $this->logout($request);
            }
        }

        if (! $request->session()->has('password_hash_' . $this->auth->getDefaultDriver())) {
            $this->storePasswordHashInSession($request);
        }

        $sessionPasswordHash = $request->session()->get('password_hash_' . $this->auth->getDefaultDriver());

        if (! $this->validatePasswordHash($request->user()->getAuthPassword(), $sessionPasswordHash)) {
            $this->logout($request);
        }

        return tap($next($request), function () use ($request) {
            if (! is_null($this->resolveStatefulGuard()->user())) {
                $this->storePasswordHashInSession($request);
            }
        });
    }

    /**
     * Store the user's current password hash in the session.
     */
    protected function storePasswordHashInSession(Request $request): void
    {
        if (! $request->user()) {
            return;
        }

        $passwordHash = $request->user()->getAuthPassword();

        $passwordHash = $this->resolveStatefulGuard()->hashPasswordForCookie($passwordHash);

        $request->session()->put([
            'password_hash_' . $this->auth->getDefaultDriver() => $passwordHash,
        ]);
    }

    /**
     * Validate the password hash against the stored value.
     *
     * Only HMAC artifacts are valid. Custom guards must provide
     * hashPasswordForCookie(); the raw-hash and missing-method fallbacks
     * are intentionally omitted.
     */
    protected function validatePasswordHash(string $passwordHash, mixed $storedValue): bool
    {
        return is_string($storedValue)
            && hash_equals($this->resolveStatefulGuard()->hashPasswordForCookie($passwordHash), $storedValue);
    }

    /**
     * Log the user out of the application.
     *
     * @throws AuthenticationException
     */
    protected function logout(Request $request): void
    {
        $this->resolveStatefulGuard()->logoutCurrentDevice();

        $request->session()->flush();

        throw new AuthenticationException(
            'Unauthenticated.',
            [$this->auth->getDefaultDriver()],
            $this->redirectTo($request)
        );
    }

    /**
     * Get the guard instance that should be used by the middleware.
     */
    protected function guard(): AuthFactory|Guard
    {
        return $this->auth;
    }

    /**
     * Resolve the stateful guard used by the middleware.
     *
     * @throws BadMethodCallException
     */
    protected function resolveStatefulGuard(): StatefulGuard
    {
        $guard = $this->guard();

        if ($guard instanceof AuthFactory) {
            $guard = $guard->guard();
        }

        if (! $guard instanceof StatefulGuard) {
            throw new BadMethodCallException(sprintf(
                'Guard [%s] does not support session authentication.',
                $guard::class
            ));
        }

        return $guard;
    }

    /**
     * Get the path the user should be redirected to when their session is not authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        if (static::$redirectToCallback) {
            return call_user_func(static::$redirectToCallback, $request);
        }

        return null;
    }

    /**
     * Specify the callback that should be used to generate the redirect path.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every subsequent session-mismatch.
     */
    #[BootOnly]
    public static function redirectUsing(callable $redirectToCallback): void
    {
        static::$redirectToCallback = $redirectToCallback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$redirectToCallback = null;
    }
}
