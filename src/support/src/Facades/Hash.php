<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use RuntimeException;
use SensitiveParameter;

/**
 * @method static bool check(string $value, string|null $hashedValue, array<string, mixed> $options = [])
 * @method static \Hypervel\Hashing\Argon2IdHasher createArgon2idDriver()
 * @method static \Hypervel\Hashing\ArgonHasher createArgonDriver()
 * @method static \Hypervel\Hashing\BcryptHasher createBcryptDriver()
 * @method static \Hypervel\Contracts\Hashing\Hasher driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Hashing\HashManager extend(string $driver, \Closure $callback)
 * @method static \Hypervel\Hashing\HashManager forgetDrivers()
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static string getDefaultDriver()
 * @method static array<array-key, mixed> getDrivers()
 * @method static array{algo: null|string, algoName: string, options: array<string, mixed>} info(string $hashedValue)
 * @method static bool isHashed(string $value)
 * @method static string make(string $value, array<string, mixed> $options = [])
 * @method static bool needsRehash(string|null $hashedValue, array<string, mixed> $options = [])
 * @method static \Hypervel\Hashing\HashManager setContainer(\Hypervel\Contracts\Container\Container $container)
 *
 * @see \Hypervel\Hashing\HashManager
 */
class Hash extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'hash';
    }

    /**
     * Handle dynamic, static calls to the hasher.
     *
     * @param array<array-key, mixed> $args
     *
     * @throws RuntimeException
     */
    public static function __callStatic(string $method, #[SensitiveParameter] array $args): mixed
    {
        // This mirrors Facade::__callStatic() locally because delegating to the
        // parent would retain the sensitive packed arguments in its stack frame.
        $instance = static::getFacadeRoot();

        if (! $instance) {
            throw new RuntimeException('A facade root has not been set.');
        }

        return $instance->{$method}(...$args);
    }
}
