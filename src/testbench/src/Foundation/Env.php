<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation;

use Hypervel\Support\UndefinedValue;

use function is_bool;

/**
 * @api
 */
class Env extends \Hypervel\Support\Env
{
    /**
     * Determine if environment variable is available.
     */
    public static function has(string $key): bool
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (has() is an Env reader built on get())
        return static::get($key, new UndefinedValue) instanceof UndefinedValue === false;
    }

    /**
     * Set an environment value.
     */
    public static function set(string $key, string $value): void
    {
        static::getRepository()->set($key, $value);
    }

    /**
     * Forget an environment variable.
     */
    public static function forget(string $key): bool
    {
        return static::getRepository()->clear($key);
    }

    /**
     * Forward environment value.
     */
    public static function forward(string $key, mixed $default = new UndefinedValue): mixed
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (forward() is an Env reader built on get())
        $value = static::get($key, $default);

        if ($value instanceof UndefinedValue) {
            return false;
        }

        return static::encode($value);
    }

    /**
     * Encode environment variable value.
     */
    public static function encode(mixed $value): mixed
    {
        if ($value === null) {
            return '(null)';
        }

        if (is_bool($value)) {
            // Raw environment consumers do not recognize Laravel's parenthesized booleans.
            return $value === true ? 'true' : 'false';
        }

        if ($value === '') {
            return '(empty)';
        }

        return $value;
    }
}
