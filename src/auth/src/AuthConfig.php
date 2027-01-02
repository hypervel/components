<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Hypervel\Contracts\Config\Repository;
use InvalidArgumentException;

use function gettype;
use function is_array;
use function is_string;

/** @internal */
final class AuthConfig
{
    /** @return null|array<string, mixed> */
    public static function guard(Repository $config, string $name): ?array
    {
        return self::record($config, 'auth.guards', $name);
    }

    /** @return null|array<string, mixed> */
    public static function provider(Repository $config, string $name): ?array
    {
        return self::record($config, 'auth.providers', $name);
    }

    /** @return null|array<string, mixed> */
    public static function broker(Repository $config, string $name): ?array
    {
        return self::record($config, 'auth.passwords', $name);
    }

    /** @param 'driver'|'passwords'|'provider' $field */
    public static function guardString(Repository $config, string $guard, string $field): ?string
    {
        $value = self::guard($config, $guard)[$field] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException("Configuration value for key [auth.guards.{$guard}.{$field}] must be a string or null, " . gettype($value) . ' given.');
        }

        return $value;
    }

    public static function providerModel(Repository $config, string $provider): ?string
    {
        $model = self::provider($config, $provider)['model'] ?? null;
        if ($model !== null && ! is_string($model)) {
            throw new InvalidArgumentException("Configuration value for key [auth.providers.{$provider}.model] must be a string or null, " . gettype($model) . ' given.');
        }

        return $model;
    }

    /** @return null|array<string, mixed> */
    private static function record(Repository $config, string $map, string $name): ?array
    {
        $record = $config->array($map, [])[$name] ?? null;
        if ($record !== null && ! is_array($record)) {
            throw new InvalidArgumentException("Configuration value for key [{$map}.{$name}] must be an array or null, " . gettype($record) . ' given.');
        }

        return $record;
    }
}
