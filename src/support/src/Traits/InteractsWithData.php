<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use BackedEnum;
use Carbon\CarbonImmutable as BaseCarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Carbon\Exceptions\InvalidFormatException;
use Carbon\Unit;
use Closure;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\DateFactory;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Number;
use Hypervel\Support\Stringable;
use InvalidArgumentException;
use stdClass;
use Stringable as BaseStringable;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use UnitEnum;

use function array_filter;
use function array_map;
use function filter_var;
use function func_get_args;
use function Hypervel\Support\enum_try_from;
use function Hypervel\Support\enum_value;
use function Hypervel\Support\parse_boolean;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function number_format;
use function trim;

trait InteractsWithData
{
    /**
     * Retrieve all data from the instance.
     *
     * @return array<array-key, mixed>
     */
    abstract public function all(mixed $keys = null): array;

    /**
     * Retrieve data from the instance.
     */
    abstract protected function data(?string $key = null, mixed $default = null): mixed;

    /**
     * Determine if the data contains a given key.
     *
     * @param array<int, string>|string $key
     */
    public function exists(array|string $key): bool
    {
        return $this->has($key);
    }

    /**
     * Determine if the data contains a given key.
     *
     * @param array<int, string>|string $key
     */
    public function has(array|string $key): bool
    {
        $keys = is_array($key) ? $key : func_get_args();

        $data = $this->all();

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $value) {
            if (! Arr::has($data, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the instance contains any of the given keys.
     *
     * @param array<int, string>|string $keys
     */
    public function hasAny(array|string $keys): bool
    {
        $keys = is_array($keys) ? $keys : func_get_args();

        $data = $this->all();

        return Arr::hasAny($data, $keys);
    }

    /**
     * Apply the callback if the instance contains the given key.
     *
     * @template TReturn = never
     * @template TReturnDefault = never
     *
     * @param callable(mixed): (null|TReturn|void) $callback
     * @param null|(callable(): TReturnDefault) $default
     * @return $this|TReturn|TReturnDefault
     */
    public function whenHas(string $key, callable $callback, ?callable $default = null): mixed
    {
        if ($this->has($key)) {
            /** @var null|TReturn $result */
            $result = $callback(data_get($this->all(), $key));

            return $result ?: $this;
        }

        if ($default) {
            return $default();
        }

        return $this;
    }

    /**
     * Determine if the instance contains a non-empty value for the given key.
     *
     * @param array<int, string>|string $key
     */
    public function filled(array|string $key): bool
    {
        $keys = is_array($key) ? $key : func_get_args();

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $value) {
            if ($this->isEmptyString($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the instance contains an empty value for the given key.
     *
     * @param array<int, string>|string $key
     */
    public function isNotFilled(array|string $key): bool
    {
        $keys = is_array($key) ? $key : func_get_args();

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $value) {
            if (! $this->isEmptyString($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the instance contains a non-empty value for any of the given keys.
     *
     * @param array<int, string>|string $keys
     */
    public function anyFilled(array|string $keys): bool
    {
        $keys = is_array($keys) ? $keys : func_get_args();

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $key) {
            if ($this->filled($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apply the callback if the instance contains a non-empty value for the given key.
     *
     * @template TReturn = never
     * @template TReturnDefault = never
     *
     * @param callable(mixed): (null|TReturn|void) $callback
     * @param null|(callable(): TReturnDefault) $default
     * @return $this|TReturn|TReturnDefault
     */
    public function whenFilled(string $key, callable $callback, ?callable $default = null): mixed
    {
        if ($this->filled($key)) {
            /** @var null|TReturn $result */
            $result = $callback(data_get($this->all(), $key));

            return $result ?: $this;
        }

        if ($default) {
            return $default();
        }

        return $this;
    }

    /**
     * Apply the callback if the instance contains a valid enum value for the given key.
     *
     * @template TEnum of BackedEnum
     * @template TReturn = never
     * @template TReturnDefault = never
     *
     * @param class-string<TEnum> $enumClass
     * @param callable(TEnum): (null|TReturn|void) $callback
     * @param null|(callable(): TReturnDefault) $default
     * @return $this|TReturn|TReturnDefault
     */
    public function whenEnum(string $key, string $enumClass, callable $callback, ?callable $default = null): mixed
    {
        if ($this->filled($key) && ($enum = enum_try_from($enumClass, data_get($this->all(), $key))) !== null) {
            /** @var null|TReturn $result */
            $result = $callback($enum);

            return $result ?: $this;
        }

        if ($default) {
            return $default();
        }

        return $this;
    }

    /**
     * Determine if the instance is missing a given key.
     *
     * @param array<int, string>|string $key
     */
    public function missing(array|string $key): bool
    {
        $keys = is_array($key) ? $key : func_get_args();

        return ! $this->has($keys);
    }

    /**
     * Apply the callback if the instance is missing the given key.
     *
     * @template TReturn = never
     * @template TReturnDefault = never
     *
     * @param callable(mixed): (null|TReturn|void) $callback
     * @param null|(callable(): TReturnDefault) $default
     * @return $this|TReturn|TReturnDefault
     */
    public function whenMissing(string $key, callable $callback, ?callable $default = null): mixed
    {
        if ($this->missing($key)) {
            /** @var null|TReturn $result */
            $result = $callback(data_get($this->all(), $key));

            return $result ?: $this;
        }

        if ($default) {
            return $default();
        }

        return $this;
    }

    /**
     * Determine if the given key is an empty string for "filled".
     */
    protected function isEmptyString(string $key): bool
    {
        $value = $this->data($key);

        return $value === null
            || (is_string($value) && trim($value) === '')
            || ($value instanceof BaseStringable && trim((string) $value) === '');
    }

    /**
     * Retrieve data from the instance as a Stringable instance.
     */
    public function str(string $key, mixed $default = null, bool $strict = false): Stringable
    {
        return $this->string($key, $default, $strict);
    }

    /**
     * Retrieve data from the instance as a Stringable instance.
     *
     * When strict, values that are not strings, numbers, or Stringable objects return the default.
     */
    public function string(string $key, mixed $default = null, bool $strict = false): Stringable
    {
        // Strict mode resolves the default only after rejecting the value, so a lazy default runs once.
        $value = $this->data($key, $strict ? null : $default);

        if ($strict && ! is_string($value) && ! is_int($value) && ! is_float($value) && ! $value instanceof BaseStringable) {
            $value = value($default);
        }

        return new Stringable($value);
    }

    /**
     * Retrieve data as a boolean value.
     *
     * Returns true when value is "1", "true", "on", and "yes". Otherwise, returns false.
     * When strict, unrecognized or empty values return the default.
     *
     * @template TDefault of bool|null
     *
     * @param (Closure(): TDefault)|TDefault $default
     * @return ($strict is true ? bool|TDefault : bool)
     */
    public function boolean(?string $key = null, Closure|bool|null $default = false, bool $strict = false): ?bool
    {
        if ($strict) {
            // A null key reads all of the data, which is never a valid boolean.
            return $key === null || $this->isNotFilled($key)
                ? value($default)
                : parse_boolean($this->data($key)) ?? value($default);
        }

        return parse_boolean($this->data($key, $default)) ?? false;
    }

    /**
     * Retrieve data as an integer value.
     *
     * When strict, values that are not valid integers return the default.
     *
     * @template TDefault of int|null
     *
     * @param (Closure(): TDefault)|TDefault $default
     * @return ($strict is true ? int|TDefault : int)
     */
    public function integer(string $key, Closure|int|null $default = 0, bool $strict = false): ?int
    {
        if ($strict) {
            $value = $this->data($key);

            if (is_int($value)) {
                return $value;
            }

            if (is_float($value)) {
                return Number::tryConvertFloatToInteger($value) ?? value($default);
            }

            // FILTER_VALIDATE_INT accepts true as 1.
            if (is_bool($value)) {
                return value($default);
            }

            // Return the filtered value: a numeric Stringable passes the filter, but casting it to int fails.
            return filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? value($default);
        }

        $value = $this->data($key, $default);

        return is_float($value) ? Number::castFloatToInteger($value) : (int) $value;
    }

    /**
     * Retrieve data as a float value.
     *
     * When strict, values that are not valid numbers return the default.
     *
     * @template TDefault of float|null
     *
     * @param (Closure(): TDefault)|TDefault $default
     * @return ($strict is true ? float|TDefault : float)
     */
    public function float(string $key, Closure|float|null $default = 0.0, bool $strict = false): ?float
    {
        if ($strict) {
            $value = $this->data($key);

            if (is_float($value)) {
                // Filtering an already-decoded float would round it to PHP's display precision.
                return is_finite($value) ? $value : value($default);
            }

            if (is_int($value)) {
                return (float) $value;
            }

            if (is_bool($value)) {
                return value($default);
            }

            // Return the filtered value: a numeric Stringable passes the filter, but casting it to float fails.
            return filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE) ?? value($default);
        }

        return (float) $this->data($key, $default);
    }

    /**
     * Retrieve data clamped between min and max values.
     */
    public function clamp(string $key, int|float $min, int|float $max, int|float $default = 0): int|float
    {
        $value = $this->data($key, $default);

        if (! is_numeric($value)) {
            $value = $default;
        } elseif (is_string($value)) {
            $value += 0;
        }

        return Number::clamp($value, $min, $max);
    }

    /**
     * Retrieve data from the instance as a Carbon instance.
     *
     * @return null|BaseCarbonImmutable
     * @throws InvalidFormatException
     */
    public function date(string $key, ?string $format = null, UnitEnum|string|null $tz = null): ?CarbonInterface
    {
        $tz = enum_value($tz);

        if ($this->isNotFilled($key)) {
            return null;
        }

        if (is_null($format)) {
            return Date::parse($this->data($key), $tz);
        }

        return DateFactory::parseFormattedInput($format, $this->data($key), $tz);
    }

    /**
     * Retrieve data from the instance as a CarbonInterval instance.
     */
    public function interval(string $key, Unit|string|null $unit = null): ?CarbonInterval
    {
        if ($this->isNotFilled($key)) {
            return null;
        }

        $value = $this->data($key);

        if (is_null($unit)) {
            return CarbonInterval::make($value);
        }

        $unit = $unit instanceof Unit ? $unit : Unit::fromName($unit);

        return CarbonInterval::fromString(number_format((float) $value, 10, '.', '') . ' ' . $unit->name);
    }

    /**
     * Retrieve data from the instance as a UUID instance.
     *
     * @throws InvalidArgumentException
     */
    public function uuid(string $key): ?Uuid
    {
        if ($this->isNotFilled($key)) {
            return null;
        }

        // Require hyphenated UUIDs to match validation. Symfony's fromString()
        // also accepts ULID, base58 and binary representations.
        return Uuid::fromRfc4122($this->data($key));
    }

    /**
     * Retrieve data from the instance as a ULID instance.
     *
     * @throws InvalidArgumentException
     */
    public function ulid(string $key): ?Ulid
    {
        if ($this->isNotFilled($key)) {
            return null;
        }

        return new Ulid($this->data($key));
    }

    /**
     * Retrieve data from the instance as an enum.
     *
     * @template TEnum of BackedEnum
     *
     * @param class-string<TEnum> $enumClass
     * @param null|(Closure(): (null|TEnum))|TEnum $default
     * @return ($default is (Closure(): TEnum)|TEnum ? TEnum : null|TEnum)
     */
    public function enum(string $key, string $enumClass, mixed $default = null): mixed
    {
        if ($this->isNotFilled($key)) {
            return value($default);
        }

        return enum_try_from($enumClass, $this->data($key)) ?? value($default);
    }

    /**
     * Retrieve data from the instance as an array of enums.
     *
     * @template TEnum of BackedEnum
     *
     * @param class-string<TEnum> $enumClass
     * @return TEnum[]
     */
    public function enums(string $key, string $enumClass): array
    {
        if ($this->isNotFilled($key)) {
            return [];
        }

        return array_filter(array_map(
            fn ($value) => enum_try_from($enumClass, $value),
            $this->collect($key)->all()
        ));
    }

    /**
     * Retrieve data from the instance as an array.
     *
     * @param null|array<int, string>|string $key
     * @return array<array-key, mixed>
     */
    public function array(array|string|null $key = null): array
    {
        $value = is_array($key) ? $this->only($key) : $this->data($key);

        return is_object($value) ? Arr::from($value) : (array) $value;
    }

    /**
     * Retrieve data from the instance as a collection.
     *
     * @param null|array<int, string>|string $key
     * @return Collection<array-key, mixed>
     */
    public function collect(array|string|null $key = null): Collection
    {
        return new Collection(is_array($key) ? $this->only($key) : $this->data($key));
    }

    /**
     * Get a subset containing the provided keys with values from the instance data.
     *
     * @return array<array-key, mixed>
     */
    public function only(mixed $keys): array
    {
        $results = [];

        $data = $this->all();

        $placeholder = new stdClass;

        foreach (is_array($keys) ? $keys : func_get_args() as $key) {
            $value = data_get($data, $key, $placeholder);

            if ($value !== $placeholder) {
                Arr::set($results, $key, $value);
            }
        }

        // @phpstan-ignore return.type (A null key copies the entire input array, so the result stays an array.)
        return $results;
    }

    /**
     * Get all of the data except for a specified array of items.
     *
     * @return array<array-key, mixed>
     */
    public function except(mixed $keys): array
    {
        $keys = is_array($keys) ? $keys : func_get_args();

        $results = $this->all();

        Arr::forget($results, $keys);

        return $results;
    }
}
