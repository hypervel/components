<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ArgumentCountError;
use ArrayAccess;
use Closure;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use JsonSerializable;
use Random\Randomizer;
use SortDirection;
use Stringable as BaseStringable;
use Traversable;
use UnitEnum;
use WeakMap;

use function abs;
use function array_all;
use function array_any;
use function array_combine;
use function array_fill_keys;
use function array_filter;
use function array_find_key;
use function array_first;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_last;
use function array_map;
use function array_merge;
use function array_pop;
use function array_push;
use function array_reverse;
use function array_shift;
use function array_slice;
use function array_unshift;
use function array_values;
use function count;
use function explode;
use function filter_var;
use function func_num_args;
use function gettype;
use function http_build_query;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function iterator_to_array;
use function json_decode;
use function krsort;
use function ksort;
use function method_exists;
use function rsort;
use function sort;
use function sprintf;
use function str_contains;

/**
 * @phpstan-import-type SortComparison from Enumerable
 */
class Arr
{
    use Macroable;

    /**
     * Determine whether the given value is array accessible.
     *
     * @phpstan-assert-if-true array<array-key, mixed>|ArrayAccess<array-key, *> $value
     */
    public static function accessible(mixed $value): bool
    {
        return is_array($value) || $value instanceof ArrayAccess;
    }

    /**
     * Determine whether the given value is arrayable.
     *
     * @return ($value is array|Arrayable|Jsonable|JsonSerializable|Traversable ? true : false)
     */
    public static function arrayable(mixed $value): bool
    {
        return is_array($value)
            || $value instanceof Arrayable
            || $value instanceof Traversable
            || $value instanceof Jsonable
            || $value instanceof JsonSerializable;
    }

    /**
     * Add an element to an array using "dot" notation if it doesn't exist.
     *
     * @param array<array-key, mixed> $array
     * @return array<array-key, mixed>
     */
    public static function add(array $array, string|int|float $key, mixed $value): array
    {
        if (is_null(static::get($array, $key))) {
            static::set($array, $key, $value);
        }

        return $array;
    }

    /**
     * Get an array item from an array using "dot" notation.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     * @param null|array<array-key, mixed> $default
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    public static function array(ArrayAccess|array $array, string|int|null $key, ?array $default = null): array
    {
        $value = Arr::get($array, $key, $default);

        if (! is_array($value)) {
            throw new InvalidArgumentException(
                sprintf('Array value for key [%s] must be an array, %s found.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get a boolean item from an array using "dot" notation.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     *
     * @throws InvalidArgumentException
     */
    public static function boolean(ArrayAccess|array $array, string|int|null $key, ?bool $default = null): bool
    {
        $value = Arr::get($array, $key, $default);

        if (! is_bool($value)) {
            throw new InvalidArgumentException(
                sprintf('Array value for key [%s] must be a boolean, %s found.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Collapse an array of arrays into a single array.
     *
     * @param iterable<mixed, mixed> $array
     * @return array<array-key, mixed>
     */
    public static function collapse(iterable $array): array
    {
        $results = [];

        foreach ($array as $values) {
            if ($values instanceof Enumerable) {
                $results[] = $values->all();
            } elseif (is_array($values)) {
                $results[] = $values;
            }
        }

        return array_merge([], ...$results);
    }

    /**
     * Cross join the given arrays, returning all possible permutations.
     *
     * @template TValue
     *
     * @param iterable<TValue> ...$arrays
     * @return array<int, array<array-key, TValue>>
     */
    public static function crossJoin(iterable ...$arrays): array
    {
        $results = [[]];

        foreach ($arrays as $index => $array) {
            if ($results === []) {
                break;
            }

            // Snapshot yielded values so a single-use dimension can be replayed even if it yields references.
            if (is_array($array)) {
                $values = $array;
            } else {
                $values = [];

                foreach ($array as $value) {
                    $values[] = $value;
                }
            }

            $append = [];

            foreach ($results as $product) {
                foreach ($values as $item) {
                    $product[$index] = $item;

                    $append[] = $product;
                }
            }

            $results = $append;
        }

        return $results;
    }

    /**
     * Divide an array into two arrays. One with keys and the other with values.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @return array{TKey[], TValue[]}
     */
    public static function divide(array $array): array
    {
        return [array_keys($array), array_values($array)];
    }

    /**
     * Flatten a multi-dimensional associative array with dots.
     *
     * @param iterable<array-key, mixed> $array
     * @return array<array-key, mixed>
     */
    public static function dot(iterable $array, string $prepend = '', int|float $depth = INF): array
    {
        $results = [];

        $flatten = function ($data, $prefix, $currentDepth) use (&$results, &$flatten, $depth): void {
            foreach ($data as $key => $value) {
                $newKey = $prefix . $key;

                if (is_array($value) && ! empty($value) && $currentDepth < $depth) {
                    $flatten($value, $newKey . '.', $currentDepth + 1);
                } else {
                    $results[$newKey] = $value;
                }
            }
        };

        $flatten($array, $prepend, 0);

        // Destroy self-referencing closure to avoid memory leak...
        $flatten = null;

        return $results;
    }

    /**
     * Convert a flatten "dot" notation array into an expanded array.
     *
     * @param iterable<array-key, mixed> $array
     * @return array<array-key, mixed>
     */
    public static function undot(iterable $array): array
    {
        $results = [];

        foreach ($array as $key => $value) {
            static::set($results, $key, $value);
        }

        return $results;
    }

    /**
     * Get all of the given array except for a specified array of keys.
     *
     * @param array<array-key, mixed> $array
     * @param null|array<array-key, null|float|int|string>|float|int|string $keys
     * @return array<array-key, mixed>
     */
    public static function except(array $array, array|string|int|float|null $keys): array
    {
        static::forget($array, $keys);

        return $array;
    }

    /**
     * Get all of the given array except for a specified array of values.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @return array<TKey, TValue>
     */
    public static function exceptValues(array $array, mixed $values, bool $strict = false): array
    {
        $values = (array) $values;

        return array_filter($array, function ($value) use ($values, $strict) {
            return ! in_array($value, $values, $strict);
        });
    }

    /**
     * Determine if the given key exists in the provided array.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     */
    public static function exists(ArrayAccess|array $array, string|int|float|null $key): bool
    {
        // Array-backed objects can silently truncate a decimal offset to an integer.
        if (is_float($key) || is_null($key)) {
            $key = (string) $key;
        }

        if ($array instanceof Enumerable) {
            return $array->has($key);
        }

        if ($array instanceof ArrayAccess) {
            return $array->offsetExists($key);
        }

        return array_key_exists($key, $array);
    }

    /**
     * Return the first element in an iterable passing a given truth test.
     *
     * @template TKey
     * @template TValue
     * @template TFirstDefault
     *
     * @param iterable<TKey, TValue> $array
     * @param null|(callable(TValue, TKey): bool) $callback
     * @param (Closure(): TFirstDefault)|TFirstDefault $default
     * @return TFirstDefault|TValue
     */
    public static function first(iterable $array, ?callable $callback = null, mixed $default = null): mixed
    {
        if (is_null($callback)) {
            if (empty($array)) {
                return value($default);
            }

            if (is_array($array)) {
                return array_first($array);
            }

            foreach ($array as $item) {
                return $item;
            }

            return value($default);
        }

        if (! is_array($array)) {
            foreach ($array as $key => $value) {
                if ($callback($value, $key)) {
                    return $value;
                }
            }

            return value($default);
        }

        $key = array_find_key($array, $callback);

        return $key !== null ? $array[$key] : value($default);
    }

    /**
     * Return the last element in an iterable passing a given truth test.
     *
     * @template TKey
     * @template TValue
     * @template TLastDefault
     *
     * @param null|iterable<TKey, TValue> $array
     * @param null|(callable(TValue, TKey): bool) $callback
     * @param (Closure(): TLastDefault)|TLastDefault $default
     * @return TLastDefault|TValue
     */
    public static function last(?iterable $array, ?callable $callback = null, mixed $default = null): mixed
    {
        if ($array === null) {
            return value($default);
        }

        if (! is_array($array)) {
            if (is_null($callback)) {
                $found = false;
                $last = null;

                foreach ($array as $value) {
                    $found = true;
                    $last = $value;
                }

                return $found ? $last : value($default);
            }

            // Preserve the array path's reverse callback order without collapsing duplicate iterator keys.
            $items = [];

            foreach ($array as $key => $value) {
                $items[] = [$key, $value];
            }

            for ($index = count($items) - 1; $index >= 0; --$index) {
                [$key, $value] = $items[$index];

                if ($callback($value, $key)) {
                    return $value;
                }
            }

            return value($default);
        }

        if (is_null($callback)) {
            return empty($array) ? value($default) : array_last($array);
        }

        return static::first(array_reverse($array, true), $callback, $default);
    }

    /**
     * Take the first or last {$limit} items from an array.
     *
     * @template TValue
     *
     * @param array<array-key, TValue> $array
     * @return array<array-key, TValue>
     */
    public static function take(array $array, int $limit): array
    {
        if ($limit < 0) {
            return array_slice($array, $limit, abs($limit));
        }

        return array_slice($array, 0, $limit);
    }

    /**
     * Flatten a multi-dimensional array into a single level.
     *
     * @param iterable<mixed, mixed> $array
     * @return list<mixed>
     */
    public static function flatten(iterable $array, float $depth = INF): array
    {
        $result = [];

        foreach ($array as $item) {
            if ($item instanceof Enumerable) {
                $item = $item->all();
            }

            if (! is_array($item)) {
                $result[] = $item;
                continue;
            }

            if ($depth !== 1.0) {
                $item = static::flatten($item, $depth - 1);
            }

            foreach ($item as $value) {
                $result[] = $value;
            }
        }

        return $result;
    }

    /**
     * Get a float item from an array using "dot" notation.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     *
     * @throws InvalidArgumentException
     */
    public static function float(ArrayAccess|array $array, string|int|null $key, ?float $default = null): float
    {
        $value = Arr::get($array, $key, $default);

        if (! is_float($value)) {
            throw new InvalidArgumentException(
                sprintf('Array value for key [%s] must be a float, %s found.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Remove one or many array items from a given array using "dot" notation.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     * @param null|array<array-key, null|float|int|string>|float|int|string $keys
     * @param-out ($array is array ? array<array-key, mixed> : ArrayAccess<array-key, *>) $array
     */
    public static function forget(ArrayAccess|array &$array, array|string|int|float|null $keys): void
    {
        $keys = (array) $keys;

        if ($keys === []) {
            return;
        }

        foreach ($keys as $key) {
            // if the exact key exists in the top-level, remove it
            if (static::exists($array, $key)) {
                unset($array[is_float($key) || is_null($key) ? (string) $key : $key]);

                continue;
            }

            static::forgetPath($array, explode('.', (string) $key));
        }
    }

    /**
     * Remove an item along a segmented path without matching nested literal-dot keys.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     * @param list<string> $parts
     * @param-out ($array is array ? array<array-key, mixed> : ArrayAccess<array-key, *>) $array
     */
    protected static function forgetPath(ArrayAccess|array &$array, array $parts): void
    {
        $last = count($parts) - 1;

        for ($index = 0; $index < $last; ++$index) {
            $part = $parts[$index];

            if ($array instanceof ArrayAccess) {
                $nested = $array[$part] ?? null;

                if (static::accessible($nested)) {
                    static::forgetPath($nested, array_slice($parts, $index + 1));

                    // ArrayAccess reads may return arrays by value; object children mutate in place.
                    if (is_array($nested)) {
                        // @phpstan-ignore offsetAssign.valueType (writing back a modified array copy read from this offset on a star-projected ArrayAccess)
                        $array[$part] = $nested;
                    }
                }

                return;
            }

            if (! isset($array[$part]) || ! static::accessible($array[$part])) {
                return;
            }

            if (is_array($array[$part])) {
                $array = &$array[$part];

                continue;
            }

            // Bind to the object locally so offset callbacks can safely copy the parent array.
            $child = $array[$part];
            $array = &$child;
        }

        unset($array[$parts[$last]]);
    }

    /**
     * Get the underlying array of items from the given argument.
     *
     * @template TKey of array-key = array-key
     * @template TValue = mixed
     *
     * @param array<TKey, TValue>|Arrayable<array<TKey, TValue>>|Enumerable<TKey, TValue>|Jsonable|JsonSerializable|object|Traversable<TKey, TValue>|WeakMap<*, TValue> $items
     * @return ($items is WeakMap<*, *> ? list<TValue> : array<TKey, TValue>)
     *
     * @throws InvalidArgumentException
     */
    public static function from(mixed $items): array
    {
        return match (true) {
            is_array($items) => $items,
            $items instanceof Enumerable => $items->all(),
            $items instanceof Arrayable => $items->toArray(),
            $items instanceof WeakMap => iterator_to_array($items, false),
            $items instanceof Traversable => iterator_to_array($items),
            // Support depends on Collections, so this native depth cannot reference Support\Json; 513 reads 512 containers.
            $items instanceof Jsonable => json_decode($items->toJson(), true, 513),
            $items instanceof JsonSerializable => (array) $items->jsonSerialize(),
            is_object($items) => (array) $items,
            default => throw new InvalidArgumentException('Items cannot be represented by a scalar value.'),
        };
    }

    /**
     * Get an item from an array using "dot" notation.
     */
    public static function get(mixed $array, string|int|float|null $key, mixed $default = null): mixed
    {
        if ($key === null) {
            return static::accessible($array) ? $array : value($default);
        }

        // A subclass may customize both accessible() and exists().
        if (is_array($array) && static::class === self::class) {
            if (is_float($key)) {
                $key = (string) $key;
            }

            if (array_key_exists($key, $array)) {
                return $array[$key];
            }
        } elseif (! static::accessible($array)) {
            return value($default);
        } elseif (static::exists($array, $key)) {
            return $array[is_float($key) ? (string) $key : $key];
        }

        if (! str_contains((string) $key, '.')) {
            return value($default);
        }

        $native = static::class === self::class;

        foreach (explode('.', (string) $key) as $segment) {
            $exists = $native && is_array($array)
                ? array_key_exists($segment, $array)
                : static::accessible($array) && static::exists($array, $segment);

            if ($exists) {
                $array = $array[$segment];
            } else {
                return value($default);
            }
        }

        return $array;
    }

    /**
     * Check if an item or items exist in an array using "dot" notation.
     *
     * @param null|array<array-key, null|float|int|string>|float|int|string $keys
     */
    public static function has(mixed $array, array|string|int|float|null $keys): bool
    {
        $keys = (array) $keys;

        if (! $array || $keys === []) {
            return false;
        }

        $native = static::class === self::class;

        foreach ($keys as $key) {
            $subKeyArray = $array;

            if ($native && is_array($array)) {
                if (array_key_exists(is_float($key) || is_null($key) ? (string) $key : $key, $array)) {
                    continue;
                }
            } elseif (static::exists($array, $key)) {
                continue;
            }

            foreach (explode('.', (string) $key) as $segment) {
                if ($native && is_array($subKeyArray)) {
                    if (! array_key_exists($segment, $subKeyArray)) {
                        return false;
                    }

                    $subKeyArray = $subKeyArray[$segment];
                } elseif (static::accessible($subKeyArray) && static::exists($subKeyArray, $segment)) {
                    $subKeyArray = $subKeyArray[$segment];
                } else {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Determine if all keys exist in an array using "dot" notation.
     *
     * @param null|array<array-key, null|float|int|string>|float|int|string $keys
     */
    public static function hasAll(mixed $array, array|string|int|float|null $keys): bool
    {
        $keys = (array) $keys;

        if (! $array || $keys === []) {
            return false;
        }

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $key) {
            if (! static::has($array, $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if any of the keys exist in an array using "dot" notation.
     *
     * @param null|array<array-key, null|float|int|string>|float|int|string $keys
     */
    public static function hasAny(mixed $array, array|string|int|float|null $keys): bool
    {
        if (is_null($keys)) {
            return false;
        }

        $keys = (array) $keys;

        if (! $array) {
            return false;
        }

        if ($keys === []) {
            return false;
        }

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $key) {
            if (static::has($array, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if all items pass the given truth test.
     *
     * @param iterable<mixed, mixed> $array
     */
    public static function every(iterable $array, callable $callback): bool
    {
        if (is_array($array)) {
            return array_all($array, $callback);
        }

        foreach ($array as $key => $value) {
            if (! $callback($value, $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if some items pass the given truth test.
     *
     * @param iterable<mixed, mixed> $array
     */
    public static function some(iterable $array, callable $callback): bool
    {
        if (is_array($array)) {
            return array_any($array, $callback);
        }

        foreach ($array as $key => $value) {
            if ($callback($value, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get an integer item from an array using "dot" notation.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     *
     * @throws InvalidArgumentException
     */
    public static function integer(ArrayAccess|array $array, string|int|null $key, ?int $default = null): int
    {
        $value = Arr::get($array, $key, $default);

        if (! is_int($value)) {
            throw new InvalidArgumentException(
                sprintf('Array value for key [%s] must be an integer, %s found.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Determines if an array is associative.
     *
     * An array is "associative" if it doesn't have sequential numerical keys beginning with zero.
     *
     * @param array<array-key, mixed> $array
     * @return ($array is list ? false : true)
     */
    public static function isAssoc(array $array): bool
    {
        return ! array_is_list($array);
    }

    /**
     * Determines if an array is a list.
     *
     * An array is a "list" if all array keys are sequential integers starting from 0 with no gaps in between.
     *
     * @param array<array-key, mixed> $array
     * @return ($array is list ? true : false)
     */
    public static function isList(array $array): bool
    {
        return array_is_list($array);
    }

    /**
     * Join all items using a string. The final items can use a separate glue string.
     *
     * @param array<array-key, mixed> $array
     */
    public static function join(array $array, string $glue, string $finalGlue = ''): string
    {
        if ($finalGlue === '') {
            return implode($glue, $array);
        }

        if (count($array) === 0) {
            return '';
        }

        if (count($array) === 1) {
            return (string) array_last($array);
        }

        $finalItem = array_pop($array);

        return implode($glue, $array) . $finalGlue . $finalItem;
    }

    /**
     * Key an associative array by a field or using a callback.
     *
     * @template TKey of array-key
     * @template TValue
     * @template TNewKey of array-key|null|UnitEnum|BaseStringable
     *
     * @param iterable<TKey, TValue> $array
     * @param array<array-key, int|string>|(callable(TValue, TKey): TNewKey)|int|string $keyBy
     * @return ($keyBy is (array|int|string)
     *     ? array<array-key, TValue>
     *     : (TNewKey is array-key
     *         ? array<TNewKey, TValue>
     *         : (TNewKey is (null|BaseStringable) ? array<string, TValue> : array<array-key, TValue>)))
     */
    public static function keyBy(iterable $array, callable|array|int|string $keyBy): array
    {
        return (new Collection($array))->keyBy($keyBy)->all();
    }

    /**
     * Prepend the key names of an associative array.
     *
     * @template TValue
     *
     * @param array<TValue> $array
     * @return array<array-key, TValue>
     */
    public static function prependKeysWith(array $array, string $prependWith): array
    {
        return static::mapWithKeys($array, fn ($item, $key) => [$prependWith . $key => $item]);
    }

    /**
     * Get a subset of the items from the given array.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @param null|array<array-key, null|float|int|string>|float|int|string $keys
     * @return array<TKey, TValue>
     */
    public static function only(array $array, array|string|int|float|null $keys): array
    {
        return array_intersect_key($array, array_fill_keys((array) $keys, true));
    }

    /**
     * Get a subset of the items from the given array by value.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @return array<TKey, TValue>
     */
    public static function onlyValues(array $array, mixed $values, bool $strict = false): array
    {
        $values = (array) $values;

        return array_filter($array, function ($value) use ($values, $strict) {
            return in_array($value, $values, $strict);
        });
    }

    /**
     * Select an array of values from an array.
     *
     * @param array<array-key, mixed> $array
     * @param null|array<array-key, null|float|int|string>|float|int|string $keys
     * @return array<array-key, array<array-key, mixed>>
     */
    public static function select(array $array, array|string|int|float|null $keys): array
    {
        $keys = static::wrap($keys);

        return static::map($array, function ($item) use ($keys) {
            $result = [];

            foreach ($keys as $key) {
                if (is_float($key) || is_null($key)) {
                    $key = (string) $key;
                }

                if (Arr::accessible($item) && Arr::exists($item, $key)) {
                    $result[$key] = $item[$key];
                } elseif (is_object($item) && isset($item->{$key})) {
                    $result[$key] = $item->{$key};
                }
            }

            return $result;
        });
    }

    /**
     * Pluck an array of values from an array.
     *
     * @param iterable<mixed, mixed> $array
     * @param null|array<array-key, null|int|string>|Closure|int|string $value
     * @param null|array<array-key, null|int|string>|Closure|int|string $key
     * @return array<array-key, mixed>
     */
    public static function pluck(iterable $array, string|array|int|Closure|null $value, string|array|int|Closure|null $key = null): array
    {
        $results = [];

        [$value, $key] = static::explodePluckParameters($value, $key);

        foreach ($array as $item) {
            $itemValue = $value instanceof Closure
                ? $value($item)
                : data_get($item, $value);

            // If the key is "null", we will just append the value to the array and keep
            // looping. Otherwise we will key the array using the value of the key we
            // received from the developer. Then we'll return the final array form.
            if (is_null($key)) {
                $results[] = $itemValue;
            } else {
                $itemKey = $key instanceof Closure
                    ? $key($item)
                    : data_get($item, $key);

                if (is_object($itemKey) && method_exists($itemKey, '__toString')) {
                    $itemKey = (string) $itemKey;
                }

                $results[$itemKey] = $itemValue;
            }
        }

        return $results;
    }

    /**
     * Explode the "value" and "key" arguments passed to "pluck".
     *
     * @param null|array<array-key, null|int|string>|Closure|int|string $value
     * @param null|array<array-key, null|int|string>|Closure|int|string $key
     * @return array{null|array<array-key, null|int|string>|Closure|int, null|array<array-key, null|int|string>|Closure|int}
     */
    protected static function explodePluckParameters(string|array|int|Closure|null $value, string|array|int|Closure|null $key): array
    {
        $value = is_string($value) ? explode('.', $value) : $value;

        $key = is_null($key) || is_array($key) || is_int($key) || $key instanceof Closure ? $key : explode('.', $key);

        return [$value, $key];
    }

    /**
     * Run a map over each of the items in the array.
     *
     * @template TKey of array-key
     * @template TValue
     * @template TMapValue
     *
     * @param array<TKey, TValue> $array
     * @param callable(TValue, TKey): TMapValue $callback
     * @return array<TKey, TMapValue>
     */
    public static function map(array $array, callable $callback): array
    {
        $keys = array_keys($array);

        try {
            $items = array_map($callback, $array, $keys);
        } catch (ArgumentCountError $exception) {
            if (! is_unary_internal_callable($callback)) {
                throw $exception;
            }

            unset($exception, $keys);

            // @phpstan-ignore argument.type (a unary internal callback takes only the value)
            return array_map($callback, $array);
        }

        // A list already has the keys array_combine() would assign.
        return array_is_list($array) ? $items : array_combine($keys, $items);
    }

    /**
     * Run an associative map over each of the items.
     *
     * The callback should return an associative array with a single key/value pair.
     *
     * @template TKey of array-key
     * @template TValue
     * @template TMapWithKeysKey of array-key
     * @template TMapWithKeysValue
     *
     * @param array<TKey, TValue> $array
     * @param callable(TValue, TKey): array<TMapWithKeysKey, TMapWithKeysValue> $callback
     * @return array<TMapWithKeysKey, TMapWithKeysValue>
     */
    public static function mapWithKeys(array $array, callable $callback): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            $assoc = $callback($value, $key);

            foreach ($assoc as $mapKey => $mapValue) {
                $result[$mapKey] = $mapValue;
            }
        }

        return $result;
    }

    /**
     * Run a map over each nested chunk of items.
     *
     * @template TKey
     *
     * @param array<TKey, array<int, mixed>> $array
     * @return array<TKey, mixed>
     */
    public static function mapSpread(array $array, callable $callback): array
    {
        return static::map($array, function ($chunk, $key) use ($callback) {
            $chunk[] = $key;

            return $callback(...$chunk);
        });
    }

    /**
     * Push an item onto the beginning of an array.
     *
     * @param array<array-key, mixed> $array
     * @return array<array-key, mixed>
     */
    public static function prepend(array $array, mixed $value, mixed $key = null): array
    {
        if (func_num_args() == 2) {
            array_unshift($array, $value);
        } else {
            $array = [$key ?? '' => $value] + $array;
        }

        return $array;
    }

    /**
     * Get a value from the array, and remove it.
     *
     * @param array<array-key, mixed> $array
     */
    public static function pull(array &$array, string|int $key, mixed $default = null): mixed
    {
        $value = static::get($array, $key, $default);

        static::forget($array, $key);

        return $value;
    }

    /**
     * Convert the array into a query string.
     *
     * @param array<array-key, mixed> $array
     */
    public static function query(array $array): string
    {
        return http_build_query($array, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Get one or a specified number of random values from an array.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @return ($number is null ? TValue : array<($preserveKeys is true ? TKey : int), TValue>)
     *
     * @throws InvalidArgumentException
     */
    public static function random(array $array, int|string|null $number = null, bool $preserveKeys = false): mixed
    {
        if (is_string($number)) {
            if (filter_var($number, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException("The requested number [{$number}] must be an integer.");
            }

            $number = (int) $number;
        }

        $requested = $number ?? 1;

        $count = count($array);

        if ($requested > $count) {
            throw new InvalidArgumentException(
                "You requested {$requested} items, but there are only {$count} items available."
            );
        }

        if ($requested <= 0) {
            return [];
        }

        /**
         * @var non-empty-array<TKey, TValue> $array
         * @var non-empty-list<TKey> $keys
         */
        $keys = (new Randomizer)->pickArrayKeys($array, $requested);

        if (is_null($number)) {
            return $array[$keys[0]];
        }

        $results = [];

        if ($preserveKeys) {
            foreach ($keys as $key) {
                $results[$key] = $array[$key];
            }
        } else {
            foreach ($keys as $key) {
                $results[] = $array[$key];
            }
        }

        return $results;
    }

    /**
     * Set an array item to a given value using "dot" notation.
     *
     * If no key is given to the method, the entire array will be replaced.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     * @param-out ($key is null ? ($value is ArrayAccess<array-key, *> ? ArrayAccess<array-key, *> : array<array-key, mixed>) : ($array is array ? array<array-key, mixed> : ArrayAccess<array-key, *>)) $array
     * @return ($key is null ? ($value is ArrayAccess<array-key, *> ? ArrayAccess<array-key, *> : array<array-key, mixed>) : array<array-key, mixed>|ArrayAccess<array-key, *>)
     */
    public static function set(ArrayAccess|array &$array, string|int|float|null $key, mixed $value): ArrayAccess|array
    {
        if (is_null($key)) {
            return $array = $value;
        }

        if ($array instanceof ArrayAccess && str_contains((string) $key, '.')) {
            // Userland offsetGet() may return arrays by value, so nested changes need writeback.
            [$segment, $path] = explode('.', (string) $key, 2);
            $nested = $array[$segment] ?? null;

            if (! static::accessible($nested)) {
                $nested = [];
            }

            $result = static::set($nested, $path, $value);

            if (is_array($nested)) {
                // @phpstan-ignore offsetAssign.valueType (writing back a modified array copy read from this offset on a star-projected ArrayAccess)
                $array[$segment] = $nested;
            }

            return $result;
        }

        $keys = explode('.', (string) $key);

        foreach ($keys as $i => $key) {
            if (count($keys) === 1) {
                break;
            }

            unset($keys[$i]);

            /** @var array<array-key, mixed> $array */
            // If the key doesn't exist at this depth, we will just create an empty array
            // to hold the next value, allowing us to create the arrays to hold final
            // values at the correct depth. Then we'll keep digging into the array.
            if (! isset($array[$key]) || ! static::accessible($array[$key])) {
                $array[$key] = [];
            }

            if ($array[$key] instanceof ArrayAccess) {
                // As in forgetPath(), callbacks must not inherit a reference into the parent array.
                $child = $array[$key];
                unset($array);

                return static::set($child, implode('.', $keys), $value);
            }

            $array = &$array[$key];
        }

        $array[array_shift($keys)] = $value;

        return $array;
    }

    /**
     * Push an item into an array using "dot" notation.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     * @param-out ($array is array ? array<array-key, mixed> : ArrayAccess<array-key, *>) $array
     * @return array<array-key, mixed>|ArrayAccess<array-key, *>
     */
    public static function push(ArrayAccess|array &$array, string|int|null $key, mixed ...$values): ArrayAccess|array
    {
        if ($key === null && $array instanceof ArrayAccess) {
            // Arr::array() only reads arrays, so append to an ArrayAccess root through its offsets.
            foreach ($values as $value) {
                $array[] = $value;
            }

            return $array;
        }

        $target = static::array($array, $key, []);

        array_push($target, ...$values);

        return static::set($array, $key, $target);
    }

    /**
     * Shuffle the given array and return the result.
     *
     * @template TValue
     *
     * @param array<array-key, TValue> $array
     * @return list<TValue>
     */
    public static function shuffle(array $array): array
    {
        return (new Randomizer)->shuffleArray($array);
    }

    /**
     * Get the first item in the array, but only if exactly one item exists. Otherwise, throw an exception.
     *
     * @template TValue
     *
     * @param array<array-key, TValue> $array
     * @return TValue
     *
     * @throws ItemNotFoundException
     * @throws MultipleItemsFoundException
     */
    public static function sole(array $array, ?callable $callback = null): mixed
    {
        if ($callback) {
            $array = static::where($array, $callback);
        }

        $count = count($array);

        if ($count === 0) {
            throw new ItemNotFoundException;
        }

        if ($count > 1) {
            throw new MultipleItemsFoundException($count);
        }

        return static::first($array);
    }

    /**
     * Sort the array using the given callback or "dot" notation.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param iterable<TKey, TValue> $array
     * @param null|array<array-key, SortComparison<TValue>>|(callable(TValue, TKey): mixed)|int|string $callback
     * @return array<TKey, TValue>
     */
    public static function sort(iterable $array, callable|array|int|string|null $callback = null): array
    {
        $collection = new Collection($array);

        if (is_null($callback)) {
            return $collection->sort()->all();
        }

        return $collection->sortBy($callback)->all();
    }

    /**
     * Sort the array in descending order using the given callback or "dot" notation.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param iterable<TKey, TValue> $array
     * @param null|array<array-key, SortComparison<TValue>>|(callable(TValue, TKey): mixed)|int|string $callback
     * @return array<TKey, TValue>
     */
    public static function sortDesc(iterable $array, callable|array|int|string|null $callback = null): array
    {
        $collection = new Collection($array);

        if (is_null($callback)) {
            return $collection->sortDesc()->all();
        }

        return $collection->sortByDesc($callback)->all();
    }

    /**
     * Recursively sort an array by keys and values.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     * @return array<TKey, TValue>
     */
    public static function sortRecursive(array $array, int $options = SORT_REGULAR, SortDirection|bool $descending = false): array
    {
        foreach ($array as &$value) {
            if (is_array($value)) {
                $value = static::sortRecursive($value, $options, $descending);
            }
        }

        if (! array_is_list($array)) {
            match ($descending) {
                false, SortDirection::Ascending => ksort($array, $options),
                true, SortDirection::Descending => krsort($array, $options),
            };
        } else {
            match ($descending) {
                false, SortDirection::Ascending => sort($array, $options),
                true, SortDirection::Descending => rsort($array, $options),
            };
        }

        /** @var array<TKey, TValue> $array */
        return $array;
    }

    /**
     * Recursively sort an array by keys and values in descending order.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     * @return array<TKey, TValue>
     */
    public static function sortRecursiveDesc(array $array, int $options = SORT_REGULAR): array
    {
        return static::sortRecursive($array, $options, SortDirection::Descending);
    }

    /**
     * Get a string item from an array using "dot" notation.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     *
     * @throws InvalidArgumentException
     */
    public static function string(ArrayAccess|array $array, string|int|null $key, ?string $default = null): string
    {
        $value = Arr::get($array, $key, $default);

        if (! is_string($value)) {
            throw new InvalidArgumentException(
                sprintf('Array value for key [%s] must be a string, %s found.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Conditionally compile classes from an array into a CSS class list.
     *
     * @param array<array-key, mixed>|string $array
     */
    public static function toCssClasses(array|string $array): string
    {
        $classList = static::wrap($array);

        $classes = [];

        foreach ($classList as $class => $constraint) {
            if (is_numeric($class)) {
                $classes[] = $constraint;
            } elseif ($constraint) {
                $classes[] = $class;
            }
        }

        return implode(' ', $classes);
    }

    /**
     * Conditionally compile styles from an array into a style list.
     *
     * @param array<array-key, mixed>|string $array
     */
    public static function toCssStyles(array|string $array): string
    {
        $styleList = static::wrap($array);

        $styles = [];

        foreach ($styleList as $class => $constraint) {
            if (is_numeric($class)) {
                $styles[] = Str::finish($constraint, ';');
            } elseif ($constraint) {
                $styles[] = Str::finish($class, ';');
            }
        }

        return implode(' ', $styles);
    }

    /**
     * Filter the array using the given callback.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @param callable(TValue, TKey): bool $callback
     * @return array<TKey, TValue>
     */
    public static function where(array $array, callable $callback): array
    {
        return array_filter($array, $callback, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Filter the array using the negation of the given callback.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, TValue> $array
     * @param callable(TValue, TKey): bool $callback
     * @return array<TKey, TValue>
     */
    public static function reject(array $array, callable $callback): array
    {
        return static::where($array, fn ($value, $key) => ! $callback($value, $key));
    }

    /**
     * Partition the array into two arrays using the given callback.
     *
     * @template TKey of array-key
     * @template TValue of mixed
     *
     * @param iterable<TKey, TValue> $array
     * @param callable(TValue, TKey): bool $callback
     * @return array<int<0, 1>, array<TKey, TValue>>
     */
    public static function partition(iterable $array, callable $callback): array
    {
        $passed = [];
        $failed = [];

        foreach ($array as $key => $item) {
            if ($callback($item, $key)) {
                $passed[$key] = $item;
            } else {
                $failed[$key] = $item;
            }
        }

        return [$passed, $failed];
    }

    /**
     * Filter items where the value is not null.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<TKey, null|TValue> $array
     * @return array<TKey, TValue>
     */
    public static function whereNotNull(array $array): array
    {
        return static::where($array, fn ($value) => ! is_null($value));
    }

    /**
     * If the given value is not an array and not null, wrap it in one.
     *
     * @template TKey of array-key = array-key
     * @template TValue = mixed
     *
     * @param null|array<TKey, TValue>|TValue $value
     * @return ($value is null ? array{} : ($value is array ? array<TKey, TValue> : array{TValue}))
     */
    public static function wrap(mixed $value): array
    {
        if (is_null($value)) {
            return [];
        }

        if (is_array($value)) {
            /** @var array<TKey, TValue> $value */
            return $value;
        }

        return [$value];
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
