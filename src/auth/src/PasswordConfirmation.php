<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Hypervel\Contracts\Config\Repository;
use InvalidArgumentException;

use function gettype;
use function is_int;

final class PasswordConfirmation
{
    /**
     * Get the session key holding the password confirmation timestamp for the guard.
     */
    public static function sessionKey(string $guard): string
    {
        return 'auth.password_confirmed_at_' . GuardKey::segment($guard);
    }

    /**
     * Get the password confirmation timeout in seconds for the guard.
     *
     * An explicit override wins, followed by the guard declaration, then
     * the application-wide timeout.
     */
    public static function timeout(Repository $config, string $guard, string|int|null $override = null): int
    {
        if ($override !== null) {
            return (int) $override;
        }

        $timeout = AuthConfig::guard($config, $guard)['password_timeout'] ?? null;
        if ($timeout !== null && ! is_int($timeout)) {
            throw new InvalidArgumentException("Configuration value for key [auth.guards.{$guard}.password_timeout] must be an integer or null, " . gettype($timeout) . ' given.');
        }

        return $timeout ?? $config->integer('auth.password_timeout');
    }
}
