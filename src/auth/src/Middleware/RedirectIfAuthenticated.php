<?php

declare(strict_types=1);

namespace Hypervel\Auth\Middleware;

use Closure;
use Hypervel\Auth\AuthenticationRedirects;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

use function call_user_func;
use function implode;

class RedirectIfAuthenticated
{
    /**
     * The callback that should be used to generate the authentication redirect path.
     *
     * @var null|callable
     */
    protected static $redirectToCallback;

    /**
     * Specify the guards for the middleware.
     */
    public static function using(string $guard, string ...$others): string
    {
        return static::class . ':' . implode(',', [$guard, ...$others]);
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next, string ...$guards): Response
    {
        $checkGuards = $guards ?: [null];

        foreach ($checkGuards as $guard) {
            if (Auth::guard($guard)->check()) {
                // @phpstan-ignore return.type (a redirect needs a destination and a missing one must fail here)
                return redirect($this->redirectTo($request));
            }
        }

        // Naming a guard on an auth middleware makes it current. The first
        // listed guard is the primary guard for guest pass-through.
        if ($guards !== []) {
            Auth::shouldUse($guards[0]);
        }

        return $next($request);
    }

    /**
     * Get the path the user should be redirected to when they are authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        return static::$redirectToCallback
            ? call_user_func(static::$redirectToCallback, $request)
            : AuthenticationRedirects::userDestination($request);
    }

    // AuthenticationRedirects owns the fallback shared with Fortify and Passkeys in place of defaultRedirectUri().

    /**
     * Specify the callback that should be used to generate the redirect path.
     *
     * The callback persists in a static property for the worker lifetime and
     * runs on every already-authenticated request handled by this middleware.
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
