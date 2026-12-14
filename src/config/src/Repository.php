<?php

declare(strict_types=1);

namespace Hypervel\Config;

use ArrayAccess;
use BackedEnum;
use Closure;
use Hypervel\Contracts\Config\Repository as ConfigContract;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use stdClass;
use UnitEnum;

use function array_unshift;
use function call_user_func;
use function func_num_args;
use function get_debug_type;
use function gettype;
use function Hypervel\Support\enum_try_from;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function is_subclass_of;
use function sprintf;
use function var_export;

/**
 * @implements ArrayAccess<array-key, mixed>
 */
class Repository implements ArrayAccess, ConfigContract
{
    use Macroable;

    /**
     * The observer invoked after each configuration mutation.
     */
    protected ?Closure $mutationObserver = null;

    /**
     * Create a new configuration repository.
     *
     * @param array<array-key, mixed> $items
     */
    public function __construct(protected array $items = [])
    {
    }

    /**
     * Determine if the given configuration value exists.
     */
    public function has(string $key): bool
    {
        return Arr::has($this->items, $key);
    }

    /**
     * Get the specified configuration value.
     */
    public function get(array|string $key, mixed $default = null): mixed
    {
        if (is_array($key)) {
            return $this->getMany($key);
        }

        return Arr::get($this->items, $key, $default);
    }

    /**
     * Get a required configuration value, including a configured null.
     */
    private function getRequired(string $key): mixed
    {
        static $missing = new stdClass;

        $value = $this->get($key, $missing);

        if ($value === $missing) {
            throw new InvalidArgumentException(sprintf('Configuration value for key [%s] is not defined.', $key));
        }

        return $value;
    }

    /**
     * Get many configuration values.
     *
     * @param array<array-key, mixed> $keys
     * @return array<array-key, mixed>
     */
    public function getMany(array $keys): array
    {
        $config = [];

        foreach ($keys as $key => $default) {
            if (is_numeric($key)) {
                [$key, $default] = [$default, null];
            }

            $config[$key] = Arr::get($this->items, $key, $default);
        }

        return $config;
    }

    /**
     * Get the specified string configuration value.
     *
     * @param null|(Closure():(null|string))|string $default
     * @throws InvalidArgumentException
     */
    public function string(string $key, mixed $default = null): string
    {
        $value = $this->get($key, $default);

        if (! is_string($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be a string, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified nullable string configuration value.
     *
     * Without a default the key must be present, even if its value is null.
     *
     * @param null|(Closure():(null|string))|string $default
     * @throws InvalidArgumentException
     */
    public function nullableString(string $key, mixed $default = null): ?string
    {
        $value = func_num_args() === 1 ? $this->getRequired($key) : $this->get($key, $default);

        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be a string or null, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified integer configuration value.
     *
     * @param null|(Closure():(null|int))|int $default
     * @throws InvalidArgumentException
     */
    public function integer(string $key, mixed $default = null): int
    {
        $value = $this->get($key, $default);

        if (! is_int($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be an integer, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified nullable integer configuration value.
     *
     * Without a default the key must be present, even if its value is null.
     *
     * @param null|(Closure():(null|int))|int $default
     * @throws InvalidArgumentException
     */
    public function nullableInteger(string $key, mixed $default = null): ?int
    {
        $value = func_num_args() === 1 ? $this->getRequired($key) : $this->get($key, $default);

        if ($value !== null && ! is_int($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be an integer or null, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified float configuration value.
     *
     * @param null|(Closure():(null|float))|float $default
     * @throws InvalidArgumentException
     */
    public function float(string $key, mixed $default = null): float
    {
        $value = $this->get($key, $default);

        if (! is_float($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be a float, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified nullable float configuration value.
     *
     * Without a default the key must be present, even if its value is null.
     *
     * @param null|(Closure():(null|float))|float $default
     * @throws InvalidArgumentException
     */
    public function nullableFloat(string $key, mixed $default = null): ?float
    {
        $value = func_num_args() === 1 ? $this->getRequired($key) : $this->get($key, $default);

        if ($value !== null && ! is_float($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be a float or null, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified boolean configuration value.
     *
     * @param null|bool|(Closure():(null|bool)) $default
     * @throws InvalidArgumentException
     */
    public function boolean(string $key, mixed $default = null): bool
    {
        $value = $this->get($key, $default);

        if (! is_bool($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be a boolean, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified nullable boolean configuration value.
     *
     * Without a default the key must be present, even if its value is null.
     *
     * @param null|bool|(Closure():(null|bool)) $default
     * @throws InvalidArgumentException
     */
    public function nullableBoolean(string $key, mixed $default = null): ?bool
    {
        $value = func_num_args() === 1 ? $this->getRequired($key) : $this->get($key, $default);

        if ($value !== null && ! is_bool($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be a boolean or null, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified array configuration value.
     *
     * @param null|array<array-key, mixed>|(Closure():(null|array<array-key, mixed>)) $default
     * @return array<array-key, mixed>
     * @throws InvalidArgumentException
     */
    public function array(string $key, mixed $default = null): array
    {
        $value = $this->get($key, $default);

        if (! is_array($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be an array, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified nullable array configuration value.
     *
     * Without a default the key must be present, even if its value is null.
     *
     * @param null|array<array-key, mixed>|(Closure():(null|array<array-key, mixed>)) $default
     * @return null|array<array-key, mixed>
     * @throws InvalidArgumentException
     */
    public function nullableArray(string $key, mixed $default = null): ?array
    {
        $value = func_num_args() === 1 ? $this->getRequired($key) : $this->get($key, $default);

        if ($value !== null && ! is_array($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be an array or null, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified enum configuration value.
     *
     * @template TEnum of UnitEnum
     * @param class-string<TEnum> $enumClass
     * @param null|(Closure():(null|TEnum))|TEnum $default
     * @return TEnum
     * @throws InvalidArgumentException
     */
    public function enum(string $key, string $enumClass, mixed $default = null): UnitEnum
    {
        return $this->resolveEnum($key, $enumClass, $this->get($key, $default));
    }

    /**
     * Get the specified nullable enum configuration value.
     *
     * Without a default the key must be present, even if its value is null.
     *
     * @template TEnum of UnitEnum
     * @param class-string<TEnum> $enumClass
     * @param null|(Closure():(null|TEnum))|TEnum $default
     * @return null|TEnum
     * @throws InvalidArgumentException
     */
    public function nullableEnum(string $key, string $enumClass, mixed $default = null): ?UnitEnum
    {
        $value = func_num_args() === 2 ? $this->getRequired($key) : $this->get($key, $default);

        return $value === null ? null : $this->resolveEnum($key, $enumClass, $value);
    }

    /**
     * Resolve an enum case or its exact backing value.
     *
     * @template TEnum of UnitEnum
     * @param class-string<TEnum> $enumClass
     * @return TEnum
     */
    private function resolveEnum(string $key, string $enumClass, mixed $value): UnitEnum
    {
        if ($value instanceof $enumClass) {
            return $value;
        }

        if ((is_string($value) || is_int($value)) && is_subclass_of($enumClass, BackedEnum::class)) {
            $case = enum_try_from($enumClass, $value);

            if ($case !== null && $case->value === $value) {
                return $case;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Configuration value for key [%s] must be a case or backing value of [%s], %s given.',
            $key,
            $enumClass,
            is_string($value) || is_int($value) ? var_export($value, true) : get_debug_type($value),
        ));
    }

    /**
     * Get the specified configuration value as a Collection.
     *
     * @param null|array<array-key, mixed>|(Closure():(null|array<array-key, mixed>)) $default
     * @return Collection<array-key, mixed>
     * @throws InvalidArgumentException
     */
    public function collection(string $key, mixed $default = null): Collection
    {
        return new Collection($this->array($key, $default));
    }

    /**
     * Set a given configuration value.
     *
     * The config repository is a process-global singleton; per-request mutation
     * races across coroutines and affects every concurrent request.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function set(array|string $key, mixed $value = null): void
    {
        $keys = is_array($key) ? $key : [$key => $value];

        foreach ($keys as $key => $value) {
            Arr::set($this->items, $key, $value);
        }

        if ($this->mutationObserver) {
            call_user_func($this->mutationObserver, $keys);
        }
    }

    /**
     * Prepend a value onto an array configuration value.
     *
     * The config repository is a process-global singleton; per-request mutation
     * races across coroutines and affects every concurrent request.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function prepend(string $key, mixed $value): void
    {
        $array = $this->get($key, []);

        array_unshift($array, $value);

        $this->set($key, $array);
    }

    /**
     * Push a value onto an array configuration value.
     *
     * The config repository is a process-global singleton; per-request mutation
     * races across coroutines and affects every concurrent request.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function push(string $key, mixed $value): void
    {
        $array = $this->get($key, []);

        $array[] = $value;

        $this->set($key, $array);
    }

    /**
     * Get all of the configuration items for the application.
     *
     * @return array<array-key, mixed>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * Replace all configuration items without reporting a mutation.
     *
     * @param array<array-key, mixed> $items
     *
     * @internal
     */
    public function replaceItems(array $items): void
    {
        $this->items = $items;
    }

    /**
     * Set the observer invoked after each configuration mutation.
     *
     * @internal
     */
    public function setMutationObserver(?Closure $observer): void
    {
        $this->mutationObserver = $observer;
    }

    /**
     * Determine if the given configuration option exists.
     *
     * @param int|string $offset
     */
    public function offsetExists($offset): bool
    {
        return $this->has((string) $offset);
    }

    /**
     * Get a configuration option.
     *
     * @param int|string $offset
     */
    public function offsetGet($offset): mixed
    {
        return $this->get((string) $offset);
    }

    /**
     * Set a configuration option.
     *
     * The config repository is a process-global singleton; per-request mutation
     * races across coroutines and affects every concurrent request.
     *
     * @param int|string $offset
     * @param mixed $value
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function offsetSet($offset, $value): void
    {
        $this->set((string) $offset, $value);
    }

    /**
     * Unset a configuration option.
     *
     * The config repository is a process-global singleton; per-request mutation
     * races across coroutines and affects every concurrent request.
     *
     * @param int|string $offset
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function offsetUnset($offset): void
    {
        $this->set((string) $offset, null);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
