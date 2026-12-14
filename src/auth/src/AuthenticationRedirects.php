<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Routing\Exceptions\UrlGenerationException;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Route;

use function is_string;

class AuthenticationRedirects
{
    /** @var null|Closure(Request): ?string */
    protected static ?Closure $guestDestinationCallback = null;

    /** @var null|Closure(Request): string */
    protected static ?Closure $userDestinationCallback = null;

    /**
     * Set the shared login destination for the worker lifetime.
     *
     * Pass null to disable guest redirects.
     */
    #[BootOnly]
    public static function redirectGuestsTo(callable|string|null $redirect): void
    {
        static::$guestDestinationCallback = is_string($redirect) || $redirect === null
            ? static fn () => $redirect
            : Closure::fromCallable($redirect);
    }

    /**
     * Set the shared signed-in destination for the worker lifetime.
     */
    #[BootOnly]
    public static function redirectUsersTo(callable|string $redirect): void
    {
        static::$userDestinationCallback = is_string($redirect) ? static fn () => $redirect : Closure::fromCallable($redirect);
    }

    /**
     * Configure the shared login and signed-in destinations for the worker lifetime.
     */
    #[BootOnly]
    public static function redirectTo(callable|string|null $guests = null, callable|string|null $users = null): void
    {
        if ($guests !== null) {
            static::redirectGuestsTo($guests);
        }

        if ($users !== null) {
            static::redirectUsersTo($users);
        }
    }

    /**
     * Resolve the login destination, if the application provides one.
     */
    public static function guestDestination(Request $request): ?string
    {
        if (static::$guestDestinationCallback !== null) {
            return (static::$guestDestinationCallback)($request);
        }

        return static::namedDestination('login');
    }

    /**
     * Resolve the signed-in destination for the current request.
     */
    public static function userDestination(Request $request): string
    {
        if (static::$userDestinationCallback !== null) {
            return (static::$userDestinationCallback)($request);
        }

        foreach (['dashboard', 'home'] as $uri) {
            if (($destination = static::namedDestination($uri)) !== null) {
                return $destination;
            }
        }

        $routes = Route::getRoutes()->get('GET');

        foreach (['dashboard', 'home'] as $uri) {
            if (isset($routes[$uri])) {
                return '/' . $uri;
            }
        }

        return '/';
    }

    /**
     * Resolve a conventional route when its required parameters are available.
     */
    protected static function namedDestination(string $name): ?string
    {
        if (! Route::has($name)) {
            return null;
        }

        try {
            return route($name);
        } catch (UrlGenerationException) {
            return null;
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$guestDestinationCallback = null;
        static::$userDestinationCallback = null;
    }
}
