<?php

declare(strict_types=1);

namespace Hypervel\Permission\Middleware;

use Closure;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Http\Request;
use Hypervel\Permission\Exceptions\UnauthorizedException;
use Hypervel\Permission\Guard;
use Hypervel\Permission\Support\Config;
use Symfony\Component\HttpFoundation\Response;
use UnitEnum;

use function array_map;
use function explode;
use function Hypervel\Support\enum_value;
use function implode;
use function is_array;
use function is_null;
use function method_exists;

class RoleMiddleware
{
    /**
     * Create a new middleware instance.
     */
    public function __construct(protected AuthFactory $auth)
    {
    }

    /**
     * Handle an incoming request.
     *
     * @param array<array-key, string|UnitEnum>|string|UnitEnum $role
     */
    public function handle(Request $request, Closure $next, array|string|UnitEnum $role, ?string $guard = null): Response
    {
        $guard = Guard::normalizeName($guard);
        $authGuard = $this->auth->guard($guard);

        $user = $authGuard->user();

        // For machine-to-machine Passport clients
        if (! $user && $request->bearerToken() && Config::usePassportClientCredentials()) {
            $user = Guard::getPassportClient($guard);
        }

        if (! $user) {
            throw UnauthorizedException::notLoggedIn();
        }

        if (! method_exists($user, 'hasAnyRole')) {
            throw UnauthorizedException::missingTraitHasRoles($user);
        }

        $roles = explode('|', self::parseRolesToString($role));

        if (! $user->hasAnyRole($roles)) {
            throw UnauthorizedException::forRoles($roles);
        }

        return $next($request);
    }

    /**
     * Specify the role and guard for the middleware.
     *
     * @param array<array-key, string|UnitEnum>|string|UnitEnum $role
     */
    public static function using(array|string|UnitEnum $role, ?string $guard = null): string
    {
        $roleString = self::parseRolesToString($role);

        $args = is_null($guard) ? $roleString : "{$roleString},{$guard}";

        return static::class . ':' . $args;
    }

    /**
     * Parse the roles into a pipe-delimited string.
     *
     * @param array<array-key, string|UnitEnum>|string|UnitEnum $role
     */
    protected static function parseRolesToString(array|string|UnitEnum $role): string
    {
        $role = enum_value($role);

        if (is_array($role)) {
            return implode('|', array_map(enum_value(...), $role));
        }

        return (string) $role;
    }
}
