<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static array<array-key, mixed> all()
 * @method static array<array-key, mixed> array(string $key, null|array<array-key, mixed>|(\Closure(): (null|array<array-key, mixed>)) $default = null)
 * @method static bool boolean(string $key, null|bool|(\Closure(): (null|bool)) $default = null)
 * @method static \Hypervel\Support\Collection<array-key, mixed> collection(string $key, null|array<array-key, mixed>|(\Closure(): (null|array<array-key, mixed>)) $default = null)
 * @method static TEnum enum<TEnum of \UnitEnum>(string $key, class-string<TEnum> $enumClass, null|\Closure(): (null|TEnum)|TEnum $default = null)
 * @method static float float(string $key, null|(\Closure(): (null|float))|float $default = null)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static ($key is array ? array<array-key, mixed> : mixed) get(array<array-key, mixed>|string $key, mixed $default = null)
 * @method static array<array-key, mixed> getMany(array<array-key, mixed> $keys)
 * @method static bool has(string $key)
 * @method static bool hasMacro(string $name)
 * @method static int integer(string $key, null|(\Closure(): (null|int))|int $default = null)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static null|array<array-key, mixed> nullableArray(string $key, null|array<array-key, mixed>|(\Closure(): (null|array<array-key, mixed>)) $default = null)
 * @method static bool|null nullableBoolean(string $key, null|bool|(\Closure(): (null|bool)) $default = null)
 * @method static null|TEnum nullableEnum<TEnum of \UnitEnum>(string $key, class-string<TEnum> $enumClass, null|\Closure(): (null|TEnum)|TEnum $default = null)
 * @method static float|null nullableFloat(string $key, null|(\Closure(): (null|float))|float $default = null)
 * @method static int|null nullableInteger(string $key, null|(\Closure(): (null|int))|int $default = null)
 * @method static string|null nullableString(string $key, null|(\Closure(): (null|string))|string $default = null)
 * @method static void prepend(string $key, mixed $value)
 * @method static void push(string $key, mixed $value)
 * @method static void set(array<array-key, mixed>|string $key, mixed $value = null)
 * @method static string string(string $key, null|(\Closure(): (null|string))|string $default = null)
 *
 * @see \Hypervel\Config\Repository
 */
class Config extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'config';
    }
}
