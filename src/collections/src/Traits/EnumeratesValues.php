<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use BackedEnum;
use CachingIterator;
use Closure;
use Exception;
use Generator;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Enumerable;
use Hypervel\Support\HigherOrderCollectionProxy;
use Hypervel\Support\LazyCollection;
use JsonException;
use JsonSerializable;
use Stringable;
use Traversable;
use UnexpectedValueException;
use UnitEnum;
use WeakMap;

use function array_combine;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_shift;
use function array_udiff;
use function array_uintersect;
use function array_values;
use function call_user_func_array;
use function end;
use function func_get_args;
use function func_num_args;
use function get_debug_type;
use function gettype;
use function Hypervel\Support\enum_from;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_int;
use function is_null;
use function is_object;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function max;
use function reset;
use function round;
use function sprintf;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 *
 * @property-read HigherOrderCollectionProxy<'average', TValue, static> $average
 * @property-read HigherOrderCollectionProxy<'avg', TValue, static> $avg
 * @property-read HigherOrderCollectionProxy<'contains', TValue, static> $contains
 * @property-read HigherOrderCollectionProxy<'doesntContain', TValue, static> $doesntContain
 * @property-read HigherOrderCollectionProxy<'each', TValue, static> $each
 * @property-read HigherOrderCollectionProxy<'every', TValue, static> $every
 * @property-read HigherOrderCollectionProxy<'filter', TValue, static> $filter
 * @property-read HigherOrderCollectionProxy<'first', TValue, static> $first
 * @property-read HigherOrderCollectionProxy<'flatMap', TValue, static> $flatMap
 * @property-read HigherOrderCollectionProxy<'groupBy', TValue, static> $groupBy
 * @property-read HigherOrderCollectionProxy<'hasMany', TValue, static> $hasMany
 * @property-read HigherOrderCollectionProxy<'hasSole', TValue, static> $hasSole
 * @property-read HigherOrderCollectionProxy<'keyBy', TValue, static> $keyBy
 * @property-read HigherOrderCollectionProxy<'last', TValue, static> $last
 * @property-read HigherOrderCollectionProxy<'map', TValue, static> $map
 * @property-read HigherOrderCollectionProxy<'max', TValue, static> $max
 * @property-read HigherOrderCollectionProxy<'min', TValue, static> $min
 * @property-read HigherOrderCollectionProxy<'partition', TValue, static> $partition
 * @property-read HigherOrderCollectionProxy<'percentage', TValue, static> $percentage
 * @property-read HigherOrderCollectionProxy<'reject', TValue, static> $reject
 * @property-read HigherOrderCollectionProxy<'skipUntil', TValue, static> $skipUntil
 * @property-read HigherOrderCollectionProxy<'skipWhile', TValue, static> $skipWhile
 * @property-read HigherOrderCollectionProxy<'sole', TValue, static> $sole
 * @property-read HigherOrderCollectionProxy<'some', TValue, static> $some
 * @property-read HigherOrderCollectionProxy<'sortBy', TValue, static> $sortBy
 * @property-read HigherOrderCollectionProxy<'sortByDesc', TValue, static> $sortByDesc
 * @property-read HigherOrderCollectionProxy<'sum', TValue, static> $sum
 * @property-read HigherOrderCollectionProxy<'takeUntil', TValue, static> $takeUntil
 * @property-read HigherOrderCollectionProxy<'takeWhile', TValue, static> $takeWhile
 * @property-read HigherOrderCollectionProxy<'unique', TValue, static> $unique
 * @property-read HigherOrderCollectionProxy<'unless', TValue, static> $unless
 * @property-read HigherOrderCollectionProxy<'when', TValue, static> $when
 */
trait EnumeratesValues
{
    use Conditionable;

    /**
     * Indicates that the object's string representation should be escaped when __toString is invoked.
     */
    protected bool $escapeWhenCastingToString = false;

    /**
     * The default methods that can be proxied.
     */
    protected const array DEFAULT_PROXIES = [
        'average',
        'avg',
        'contains',
        'doesntContain',
        'each',
        'every',
        'filter',
        'first',
        'flatMap',
        'groupBy',
        'hasMany',
        'hasSole',
        'keyBy',
        'last',
        'map',
        'max',
        'min',
        'partition',
        'percentage',
        'reject',
        'skipUntil',
        'skipWhile',
        'sole',
        'some',
        'sortBy',
        'sortByDesc',
        'sum',
        'takeUntil',
        'takeWhile',
        'unique',
        'unless',
        'when',
    ];

    /**
     * The methods that can be proxied.
     *
     * @var array<int, string>
     */
    protected static array $proxies = self::DEFAULT_PROXIES;

    /**
     * Create a new collection instance if the value isn't one already.
     *
     * @template TMakeKey of array-key = array-key
     * @template TMakeValue = mixed
     * @template TObject of object = object
     *
     * @param null|Arrayable<array<TMakeKey, TMakeValue>>|iterable<TMakeKey, TMakeValue>|scalar|TObject $items
     * @return static<TMakeKey, TMakeValue>
     */
    public static function make(mixed $items = [], mixed ...$args): static
    {
        return new static($items, ...$args);
    }

    /**
     * Wrap the given value in a collection if applicable.
     *
     * @template TWrapValue
     *
     * @param iterable<array-key, TWrapValue>|TWrapValue $value
     * @return static<array-key, TWrapValue>
     */
    public static function wrap(mixed $value, mixed ...$args): static
    {
        return $value instanceof Enumerable
            ? new static($value, ...$args)
            : new static(Arr::wrap($value), ...$args);
    }

    /**
     * Get the underlying items from the given collection if applicable.
     *
     * @template TUnwrapKey of array-key = array-key
     * @template TUnwrapValue = mixed
     * @template TUnwrapInput = mixed
     *
     * @param array<TUnwrapKey, TUnwrapValue>|Enumerable<TUnwrapKey, TUnwrapValue>|TUnwrapInput $value
     * @return ($value is array<array-key, mixed>|Enumerable<array-key, mixed> ? array<TUnwrapKey, TUnwrapValue> : TUnwrapInput)
     */
    public static function unwrap(mixed $value): mixed
    {
        // @phpstan-ignore return.type (The fallback template also accepts enumerables, so PHPStan loses their key and value types.)
        return $value instanceof Enumerable ? $value->all() : $value;
    }

    /**
     * Create a new instance with no items.
     */
    public static function empty(mixed ...$args): static
    {
        return new static([], ...$args);
    }

    /**
     * Create a new collection by invoking the callback a given amount of times.
     *
     * @template TTimesValue
     *
     * @param null|(callable(int): TTimesValue) $callback
     * @return ($callback is null ? static<int, int> : Collection<int, TTimesValue>|static<int, TTimesValue>)
     */
    public static function times(int $number, ?callable $callback = null, mixed ...$args): Collection|static
    {
        if ($number < 1) {
            return new static([], ...$args);
        }

        $range = static::range(1, $number, 1, ...$args);

        return $callback === null ? $range : $range->map($callback);
    }

    /**
     * Create a new collection by decoding a JSON string.
     *
     * Differs from Laravel's `@return static<TKey, TValue>`, which references
     * class templates that do not exist on a static factory method.
     *
     * @param positive-int $depth
     * @return static<array-key, mixed>
     */
    public static function fromJson(string $json, int $depth = 513, int $flags = 0, mixed ...$args): static
    {
        // Support depends on Collections, so this native depth cannot reference Support\Json; 513 reads 512 containers.
        return new static(json_decode($json, true, $depth, $flags), ...$args);
    }

    /**
     * Get the average value of a given key.
     *
     * @param null|(callable(TValue): (float|int))|int|string $callback
     */
    public function avg(callable|int|string|null $callback = null): float|int|null
    {
        $callback = $this->valueRetriever($callback);

        /** @var array{float|int, int} $reduced */
        $reduced = $this->reduce(static function (&$reduce, $value) use ($callback) {
            if (! is_null($resolved = $callback($value))) {
                $reduce[0] += $resolved;
                ++$reduce[1];
            }

            return $reduce;
        }, [0, 0]);

        return $reduced[1] ? $reduced[0] / $reduced[1] : null;
    }

    /**
     * Alias for the "avg" method.
     *
     * @param null|(callable(TValue): (float|int))|int|string $callback
     */
    public function average(callable|int|string|null $callback = null): float|int|null
    {
        return $this->avg($callback);
    }

    /**
     * Alias for the "contains" method.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     */
    public function some(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        return $this->contains(...func_get_args());
    }

    /**
     * Determine if an item is not contained in the enumerable, using strict comparison.
     */
    public function doesntContainStrict(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        if (func_num_args() < 3) {
            return ! $this->containsStrict(...func_get_args());
        }

        // Forwarding all three arguments to containsStrict() would discard the comparison.
        return match ($operator) {
            null, '=', '==', '===' => ! $this->containsStrict($key, $value),
            '!=', '<>', '!==' => $this->doesntContain(static fn ($item) => data_get($item, $key) !== $value),
            default => $this->doesntContain($key, $operator, $value),
        };
    }

    /**
     * Dump the given arguments and terminate execution.
     */
    public function dd(mixed ...$args): never
    {
        dd($this->all(), ...$args);
    }

    /**
     * Dump the items.
     *
     * @return $this
     */
    public function dump(mixed ...$args): static
    {
        dump($this->all(), ...$args);

        return $this;
    }

    /**
     * Execute a callback over each item.
     *
     * @param callable(TValue, TKey): mixed $callback
     * @return $this
     */
    public function each(callable $callback): static
    {
        foreach ($this as $key => $item) {
            if ($callback($item, $key) === false) {
                break;
            }
        }

        return $this;
    }

    /**
     * Execute a callback over each nested chunk of items.
     */
    public function eachSpread(callable $callback): static
    {
        return $this->each(function ($chunk, $key) use ($callback) {
            return $callback(...[...$chunk, $key]);
        });
    }

    /**
     * Determine if all items pass the given truth test.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     */
    public function every(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        if (func_num_args() === 1) {
            $callback = $this->valueRetriever($key);

            foreach ($this as $k => $v) {
                if (! $callback($v, $k)) {
                    return false;
                }
            }

            return true;
        }

        return $this->every($this->operatorForWhere(...func_get_args()));
    }

    /**
     * Get the first item by the given key value pair.
     *
     * @return null|TValue
     */
    public function firstWhere(callable|int|string $key, mixed $operator = null, mixed $value = null): mixed
    {
        return $this->first($this->operatorForWhere(...func_get_args()));
    }

    /**
     * Determine if the collection contains multiple items, optionally matching the given criteria.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     */
    public function hasMany(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): bool
    {
        /** @var null|callable(TValue, TKey): bool $filter */
        $filter = func_num_args() > 1
            ? $this->operatorForWhere(...func_get_args())
            : $key;

        return $this
            ->unless($filter === null)
            ->filter($filter)
            ->take(2)
            ->count() === 2;
    }

    /**
     * Get a single key's value from the first matching item in the collection.
     *
     * Differs from Laravel's `@return TValue|TValueDefault`: `data_get()` returns the
     * nested key value rather than the collection item itself, so the type is mixed.
     */
    public function value(int|string $key, mixed $default = null): mixed
    {
        $value = $this->first(function ($target) use ($key) {
            return data_has($target, $key);
        });

        return data_get($value, $key, $default);
    }

    /**
     * Ensure that every item in the collection is of the expected type.
     *
     * Differs from Laravel's unbounded `@template TEnsureOfType` with `class-string<TEnsureOfType>`,
     * which lets PHPStan collapse the built-in type-name literals into `class-string` and treat
     * `'int'` as an object class name. Bounding `TEnsureOfType of object` preserves the literals,
     * checking `class-string` first resolves generic `class-string<T>` callers cleanly, and the
     * `array{}` branch keeps empty lists from matching the first conditional branch as `never`.
     *
     * @template TEnsureOfType of object
     * @template TEnsureTypeName of 'array'|'bool'|'float'|'int'|'null'|'string'|class-string<TEnsureOfType>
     *
     * @param array<array-key, TEnsureTypeName>|TEnsureTypeName $type
     * @return ($type is array{} ? static<TKey, never> : static<TKey, (
     *     TEnsureTypeName is class-string ? TEnsureOfType : (
     *     TEnsureTypeName is 'array' ? array<array-key, mixed> : (
     *     TEnsureTypeName is 'bool' ? bool : (
     *     TEnsureTypeName is 'float' ? float : (
     *     TEnsureTypeName is 'int' ? int : (
     *     TEnsureTypeName is 'null' ? null : string
     * ))))))>)
     *
     * @throws UnexpectedValueException
     */
    public function ensure(string|array $type): static
    {
        $allowedTypes = is_array($type) ? $type : [$type];

        // @phpstan-ignore return.type (type narrowing: throws if items don't match, but PHPStan can't track this)
        return $this->each(function ($item, $index) use ($allowedTypes) {
            $itemType = get_debug_type($item);

            foreach ($allowedTypes as $allowedType) {
                if ($itemType === $allowedType || $item instanceof $allowedType) {
                    return true;
                }
            }

            throw new UnexpectedValueException(
                sprintf("Collection should only include [%s] items, but '%s' found at position %d.", implode(', ', $allowedTypes), $itemType, $index)
            );
        });
    }

    /**
     * Determine if the collection is not empty.
     *
     * @phpstan-assert-if-true TValue $this->first()
     * @phpstan-assert-if-true TValue $this->last()
     *
     * @phpstan-assert-if-false null $this->first()
     * @phpstan-assert-if-false null $this->last()
     */
    public function isNotEmpty(): bool
    {
        return ! $this->isEmpty();
    }

    /**
     * Run a map over each nested chunk of items.
     *
     * @return Collection<TKey, mixed>|static<TKey, mixed>
     */
    public function mapSpread(callable $callback): Collection|static
    {
        return $this->map(function ($chunk, $key) use ($callback) {
            return $callback(...[...$chunk, $key]);
        });
    }

    /**
     * Run a grouping map over the items.
     *
     * The callback should return an associative array with a single key/value pair.
     *
     * @template TMapToGroupsKey of array-key
     * @template TMapToGroupsValue
     *
     * @param callable(TValue, TKey): non-empty-array<TMapToGroupsKey, TMapToGroupsValue> $callback
     * @return Collection<TMapToGroupsKey, static<int, TMapToGroupsValue>>|static<TMapToGroupsKey, static<int, TMapToGroupsValue>>
     */
    public function mapToGroups(callable $callback): Collection|static
    {
        $groups = $this->mapToDictionary($callback);

        return $groups->map($this->make(...));
    }

    /**
     * Map a collection and flatten the result by a single level.
     *
     * @template TFlatMapKey of array-key
     * @template TFlatMapValue
     *
     * @param callable(TValue, TKey): (array<TFlatMapKey, TFlatMapValue>|Enumerable<TFlatMapKey, TFlatMapValue>) $callback
     * @return Collection<(array<TFlatMapKey, mixed> is array<int, mixed> ? int : TFlatMapKey), TFlatMapValue>|static<(array<TFlatMapKey, mixed> is array<int, mixed> ? int : TFlatMapKey), TFlatMapValue>
     */
    public function flatMap(callable $callback): Collection|static
    {
        return $this->map($callback)->collapse();
    }

    /**
     * Map the values into a new class.
     *
     * @template TMapIntoValue
     *
     * @param class-string<TMapIntoValue> $class
     * @return Collection<TKey, TMapIntoValue>|static<TKey, TMapIntoValue>
     */
    public function mapInto(string $class): Collection|static
    {
        if (is_subclass_of($class, BackedEnum::class)) {
            return $this->map(fn ($value, $key) => enum_from($class, $value));
        }

        return $this->map(fn ($value, $key) => new $class($value, $key));
    }

    /**
     * Get the min value of a given key.
     *
     * @template TMinResult = mixed
     *
     * @param null|(callable(TValue): TMinResult)|int|string $callback
     * @return ($callback is callable ? ?TMinResult : ($callback is null ? ?TValue : mixed))
     */
    public function min(callable|int|string|null $callback = null): mixed
    {
        $callback = $this->valueRetriever($callback);

        return $this->map(fn ($value) => $callback($value))
            ->reject(fn ($value) => is_null($value))
            ->reduce(fn ($result, $value) => is_null($result) || $value < $result ? $value : $result);
    }

    /**
     * Get the max value of a given key.
     *
     * @template TMaxResult = mixed
     *
     * @param null|(callable(TValue): TMaxResult)|int|string $callback
     * @return ($callback is callable ? ?TMaxResult : ($callback is null ? ?TValue : mixed))
     */
    public function max(callable|int|string|null $callback = null): mixed
    {
        $callback = $this->valueRetriever($callback);

        return $this->reject(fn ($value) => is_null($value))->reduce(function ($result, $item) use ($callback) {
            $value = $callback($item);

            return is_null($result) || $value > $result ? $value : $result;
        });
    }

    /**
     * "Paginate" the collection by slicing it into a smaller collection.
     */
    public function forPage(int $page, int $perPage): static
    {
        $offset = max(0, ($page - 1) * $perPage);

        return $this->slice($offset, $perPage);
    }

    /**
     * Partition the collection into two arrays using the given callback or key.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     * @return static<int<0, 1>, static<TKey, TValue>>
     */
    public function partition(mixed $key, mixed $operator = null, mixed $value = null): Collection|static
    {
        $callback = func_num_args() === 1
            ? $this->valueRetriever($key)
            : $this->operatorForWhere(...func_get_args());

        [$passed, $failed] = Arr::partition($this->getIterator(), $callback);

        // @phpstan-ignore return.type (returns exactly 2 elements with keys 0,1 but PHPStan infers int)
        return $this->newInstance([$this->newInstance($passed), $this->newInstance($failed)]);
    }

    /**
     * Calculate the percentage of items that pass a given truth test.
     *
     * @param (callable(TValue, TKey): bool) $callback
     */
    public function percentage(callable $callback, int $precision = 2): ?float
    {
        if ($this->isEmpty()) {
            return null;
        }

        return round(
            $this->filter($callback)->count() / $this->count() * 100,
            $precision
        );
    }

    /**
     * Get the sum of the given values.
     *
     * @template TReturnType
     *
     * @param null|(callable(TValue, TKey): TReturnType)|int|string $callback
     * @return ($callback is (int|string) ? mixed : ($callback is callable ? float|int|TReturnType : mixed))
     */
    public function sum(callable|int|string|null $callback = null): mixed
    {
        $callback = is_null($callback)
            ? $this->identity()
            : $this->valueRetriever($callback);

        return $this->reduce(fn ($result, $item, $key) => $result + $callback($item, $key), 0);
    }

    /**
     * Apply the callback if the collection is empty.
     *
     * @template TWhenEmptyReturnType = never
     *
     * @param (callable($this): (null|TWhenEmptyReturnType|void)) $callback
     * @param null|(callable($this): (null|TWhenEmptyReturnType|void)) $default
     * @return $this|TWhenEmptyReturnType
     */
    public function whenEmpty(callable $callback, ?callable $default = null): mixed
    {
        return $this->when($this->isEmpty(), $callback, $default);
    }

    /**
     * Apply the callback if the collection is not empty.
     *
     * @template TWhenNotEmptyReturnType = never
     *
     * @param callable($this): (null|TWhenNotEmptyReturnType|void) $callback
     * @param null|(callable($this): (null|TWhenNotEmptyReturnType|void)) $default
     * @return $this|TWhenNotEmptyReturnType
     */
    public function whenNotEmpty(callable $callback, ?callable $default = null): mixed
    {
        return $this->when($this->isNotEmpty(), $callback, $default);
    }

    /**
     * Apply the callback unless the collection is empty.
     *
     * @template TUnlessEmptyReturnType = never
     *
     * @param callable($this): (null|TUnlessEmptyReturnType|void) $callback
     * @param null|(callable($this): (null|TUnlessEmptyReturnType|void)) $default
     * @return $this|TUnlessEmptyReturnType
     */
    public function unlessEmpty(callable $callback, ?callable $default = null): mixed
    {
        return $this->whenNotEmpty($callback, $default);
    }

    /**
     * Apply the callback unless the collection is not empty.
     *
     * @template TUnlessNotEmptyReturnType = never
     *
     * @param callable($this): (null|TUnlessNotEmptyReturnType|void) $callback
     * @param null|(callable($this): (null|TUnlessNotEmptyReturnType|void)) $default
     * @return $this|TUnlessNotEmptyReturnType
     */
    public function unlessNotEmpty(callable $callback, ?callable $default = null): mixed
    {
        return $this->whenEmpty($callback, $default);
    }

    /**
     * Filter items by the given key value pair.
     */
    public function where(callable|int|string|null $key, mixed $operator = null, mixed $value = null): static
    {
        return $this->filter($this->operatorForWhere(...func_get_args()));
    }

    /**
     * Filter items where the value for the given key is null.
     */
    public function whereNull(int|string|null $key = null): static
    {
        return $this->whereStrict($key, null);
    }

    /**
     * Filter items where the value for the given key is not null.
     */
    public function whereNotNull(int|string|null $key = null): static
    {
        return $this->where($key, '!==', null);
    }

    /**
     * Filter items by the given key value pair using strict comparison.
     */
    public function whereStrict(callable|int|string|null $key, mixed $value): static
    {
        return $this->where($key, '===', $value);
    }

    /**
     * Filter items by the given key value pair.
     */
    public function whereIn(int|string $key, Arrayable|iterable $values, bool $strict = false): static
    {
        $values = $this->getArrayableValues($values);

        return $this->filter(fn ($item) => in_array(data_get($item, $key), $values, $strict));
    }

    /**
     * Filter items by the given key value pair using strict comparison.
     */
    public function whereInStrict(int|string $key, Arrayable|iterable $values): static
    {
        return $this->whereIn($key, $values, true);
    }

    /**
     * Filter items such that the value of the given key is between the given values.
     */
    public function whereBetween(int|string $key, Arrayable|iterable $values): static
    {
        $values = $this->getArrayableValues($values);

        return $this->where($key, '>=', reset($values))->where($key, '<=', end($values));
    }

    /**
     * Filter items such that the value of the given key is not between the given values.
     */
    public function whereNotBetween(int|string $key, Arrayable|iterable $values): static
    {
        $values = $this->getArrayableValues($values);
        $minimum = reset($values);
        $maximum = end($values);

        return $this->filter(function ($item) use ($key, $minimum, $maximum) {
            $retrieved = data_get($item, $key);

            return $retrieved < $minimum || $retrieved > $maximum;
        });
    }

    /**
     * Filter items by the given key value pair.
     */
    public function whereNotIn(int|string $key, Arrayable|iterable $values, bool $strict = false): static
    {
        $values = $this->getArrayableValues($values);

        return $this->reject(fn ($item) => in_array(data_get($item, $key), $values, $strict));
    }

    /**
     * Filter items by the given key value pair using strict comparison.
     */
    public function whereNotInStrict(int|string $key, Arrayable|iterable $values): static
    {
        return $this->whereNotIn($key, $values, true);
    }

    /**
     * Filter the items, removing any items that don't match the given type(s).
     *
     * @template TWhereInstanceOf
     *
     * @param array<array-key, class-string<TWhereInstanceOf>>|class-string<TWhereInstanceOf> $type
     * @return static<TKey, TWhereInstanceOf>
     */
    public function whereInstanceOf(string|array $type): static
    {
        // @phpstan-ignore return.type (type narrowing: filter only keeps matching instances, but PHPStan can't track this)
        return $this->filter(function ($value) use ($type) {
            if (is_array($type)) {
                // Keep this loop to avoid an extra callback per item.
                foreach ($type as $classType) {
                    if ($value instanceof $classType) {
                        return true;
                    }
                }

                return false;
            }

            return $value instanceof $type;
        });
    }

    /**
     * Pass the collection to the given callback and return the result.
     *
     * @template TPipeReturnType
     *
     * @param callable($this): TPipeReturnType $callback
     * @return TPipeReturnType
     */
    public function pipe(callable $callback): mixed
    {
        return $callback($this);
    }

    /**
     * Pass the collection into a new class.
     *
     * @template TPipeIntoValue
     *
     * @param class-string<TPipeIntoValue> $class
     * @return TPipeIntoValue
     */
    public function pipeInto(string $class): mixed
    {
        return new $class($this);
    }

    /**
     * Pass the collection through a series of callable pipes and return the result.
     *
     * @param array<callable> $callbacks
     */
    public function pipeThrough(array $callbacks): mixed
    {
        return (new Collection($callbacks))->reduce(
            fn ($carry, $callback) => $callback($carry),
            $this,
        );
    }

    /**
     * Reduce the collection to a single value.
     *
     * @template TReduceInitial
     * @template TReduceReturnType
     *
     * @param callable(TReduceInitial|TReduceReturnType, TValue, TKey): TReduceReturnType $callback
     * @param TReduceInitial $initial
     * @return TReduceInitial|TReduceReturnType
     */
    public function reduce(callable $callback, mixed $initial = null): mixed
    {
        $result = $initial;

        foreach ($this as $key => $value) {
            $result = $callback($result, $value, $key);
        }

        return $result;
    }

    /**
     * Reduce the collection to a single value by mutating an initial value.
     *
     * @template TReduceIntoInitial
     *
     * @param TReduceIntoInitial $initial
     * @param callable(TReduceIntoInitial, TValue, TKey): void $callback
     * @return TReduceIntoInitial
     */
    public function reduceInto(mixed $initial, callable $callback): mixed
    {
        foreach ($this as $key => $value) {
            $callback($initial, $value, $key);
        }

        return $initial;
    }

    /**
     * Reduce the collection to multiple aggregate values.
     *
     * @throws UnexpectedValueException
     */
    public function reduceSpread(callable $callback, mixed ...$initial): array
    {
        $result = $initial;

        foreach ($this as $key => $value) {
            $result = call_user_func_array($callback, array_merge($result, [$value, $key]));

            if (! is_array($result)) {
                throw new UnexpectedValueException(sprintf(
                    "%s::reduceSpread expects reducer to return an array, but got a '%s' instead.",
                    class_basename(static::class),
                    gettype($result)
                ));
            }
        }

        return $result;
    }

    /**
     * Reduce an associative collection to a single value.
     *
     * @template TReduceWithKeysInitial
     * @template TReduceWithKeysReturnType
     *
     * @param callable(TReduceWithKeysInitial|TReduceWithKeysReturnType, TValue, TKey): TReduceWithKeysReturnType $callback
     * @param TReduceWithKeysInitial $initial
     * @return TReduceWithKeysInitial|TReduceWithKeysReturnType
     */
    public function reduceWithKeys(callable $callback, mixed $initial = null): mixed
    {
        return $this->reduce($callback, $initial);
    }

    /**
     * Create a collection of all elements that do not pass a given truth test.
     *
     * @param bool|(callable(TValue, TKey): bool)|TValue $callback
     */
    public function reject(mixed $callback = true): static
    {
        $useAsCallable = $this->useAsCallable($callback);

        return $this->filter(function ($value, $key) use ($callback, $useAsCallable) {
            return $useAsCallable
                ? ! $callback($value, $key)
                : $value != $callback;
        });
    }

    /**
     * Chunk the collection into chunks by comparing adjacent values using the given key or callback.
     *
     * @param (callable(TValue, TKey): mixed)|int|string $key
     * @return static<int, static<TKey, TValue>>
     */
    public function chunkBy(callable|int|string $key): static
    {
        $callback = $this->valueRetriever($key);

        // Read the last key without rebuilding the growing chunk's entire key list.
        return $this->chunkWhile(
            fn ($value, $key, $chunk) => $callback($value, $key) == $callback($chunk->last(), array_key_last($chunk->all()))
        );
    }

    /**
     * Pass the collection to the given callback and then return it.
     *
     * @param callable($this): mixed $callback
     * @return $this
     */
    public function tap(callable $callback): static
    {
        $callback($this);

        return $this;
    }

    /**
     * Return only unique items from the collection array.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $key
     */
    public function unique(callable|int|string|null $key = null, bool $strict = false): static
    {
        $callback = $this->valueRetriever($key);

        $exists = [];

        return $this->reject(function ($item, $key) use ($callback, $strict, &$exists) {
            if (in_array($id = $callback($item, $key), $exists, $strict)) {
                return true;
            }

            $exists[] = $id;
        });
    }

    /**
     * Return only unique items from the collection array using strict comparison.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $key
     */
    public function uniqueStrict(callable|int|string|null $key = null): static
    {
        return $this->unique($key, true);
    }

    /**
     * Collect the values into a collection.
     *
     * @return Collection<TKey, TValue>
     */
    public function collect(): Collection
    {
        return new Collection($this->all());
    }

    /**
     * Get the collection of items as a plain array.
     *
     * @return array<TKey, mixed>
     */
    public function toArray(): array
    {
        return $this->map(fn ($value) => $value instanceof Arrayable ? $value->toArray() : $value)->all();
    }

    /**
     * Convert the object into something JSON serializable.
     *
     * @return array<TKey, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_map(function ($value) {
            return match (true) {
                $value instanceof JsonSerializable => $value->jsonSerialize(),
                // Support depends on Collections, so this native depth cannot reference Support\Json; 513 reads 512 containers.
                $value instanceof Jsonable => json_decode($value->toJson(), true, 513),
                $value instanceof Arrayable => $value->toArray(),
                default => $value,
            };
        }, $this->all());
    }

    /**
     * Get the collection of items as JSON.
     *
     * @throws JsonException
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * Get the collection of items as pretty print formatted JSON.
     *
     * @throws JsonException
     */
    public function toPrettyJson(int $options = 0): string
    {
        return $this->toJson(JSON_PRETTY_PRINT | $options);
    }

    /**
     * Get a CachingIterator instance.
     */
    public function getCachingIterator(int $flags = CachingIterator::CALL_TOSTRING): CachingIterator
    {
        // @phpstan-ignore argument.type (PHP accepts any int for flags and masks it)
        return new CachingIterator($this->getIterator(), $flags);
    }

    /**
     * Convert the collection to its string representation.
     */
    public function __toString(): string
    {
        return $this->escapeWhenCastingToString
            ? e($this->toJson())
            : $this->toJson();
    }

    /**
     * Indicate that the model's string representation should be escaped when __toString is invoked.
     *
     * @return $this
     */
    public function escapeWhenCastingToString(bool $escape = true): static
    {
        $this->escapeWhenCastingToString = $escape;

        return $this;
    }

    /**
     * Add a method to the list of proxied methods.
     *
     * The method is registered on a worker-wide static and applies to every
     * subsequent collection access; per-request use races across coroutines.
     */
    #[BootOrTestsOnly]
    public static function proxy(string $method): void
    {
        static::$proxies[] = $method;
    }

    /**
     * Flush the registered proxies, restoring the default list.
     *
     * Resets the worker-wide proxy registry; concurrent coroutines may
     * resolve different proxies depending on timing.
     */
    #[BootOrTestsOnly]
    public static function flushProxies(): void
    {
        static::$proxies = self::DEFAULT_PROXIES;
    }

    /**
     * Dynamically access collection proxies.
     *
     * @throws Exception
     */
    public function __get(string $key): mixed
    {
        if (! in_array($key, static::$proxies)) {
            throw new Exception("Property [{$key}] does not exist on this collection instance.");
        }

        return new HigherOrderCollectionProxy($this, $key);
    }

    /**
     * Results array of items from Collection or Arrayable.
     *
     * @template TItemKey of array-key = array-key
     * @template TItem = mixed
     * @template TObject of object = object
     *
     * @param null|Arrayable<array<TItemKey, TItem>>|iterable<TItemKey, TItem>|scalar|TObject $items
     * @return array<TItemKey, TItem>
     */
    protected function getArrayableItems(mixed $items): array
    {
        if (is_array($items)) {
            return $items;
        }

        return is_null($items) || is_scalar($items) || $items instanceof UnitEnum
            ? Arr::wrap($items)
            : Arr::from($items);
    }

    /**
     * Results array of values from Collection, Arrayable, or another iterable whose keys are irrelevant.
     *
     * Lazy sources may repeat keys, so traversables keep every value instead of overwriting repeated keys.
     *
     * @template TItem = mixed
     * @template TObject of object = object
     *
     * @param null|Arrayable<array<array-key, TItem>>|iterable<array-key, TItem>|scalar|TObject $items
     * @return array<array-key, TItem>
     */
    protected function getArrayableValues(mixed $items): array
    {
        return $this->mayRepeatKeys($items)
            ? iterator_to_array($items, false)
            : $this->getArrayableItems($items);
    }

    /**
     * Prepare items for array_merge(), appending every integer-keyed row in a stream.
     *
     * @template TMergeValue
     *
     * @param Arrayable<array<TKey, TMergeValue>>|iterable<TKey, TMergeValue> $items
     * @return array<int|TKey, TMergeValue>
     */
    protected function getItemsForMerge(mixed $items): array
    {
        if (! $this->mayRepeatKeys($items)) {
            return $this->getArrayableItems($items);
        }

        /** @var Traversable<TKey, TMergeValue> $items */
        $result = [];

        foreach ($items as $key => $value) {
            $key = is_int($key) ? $key : array_key_first([$key => null]);

            if (is_int($key)) {
                $result[] = $value;
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Filter the source by key and string value, retaining every pair from a traversable argument.
     *
     * @param iterable<TKey, TValue> $source
     * @return Generator<TKey, TValue>
     */
    protected function filterByKeyAndValue(iterable $source, mixed $items, bool $keepMatches): Generator
    {
        $repeated = [];

        if ($this->mayRepeatKeys($items)) {
            $compared = [];

            foreach ($items as $key => $value) {
                if (array_key_exists($key, $compared)) {
                    $repeated[$key][] = $value;
                } else {
                    $compared[$key] = $value;
                }
            }
        } else {
            $compared = $this->getArrayableItems($items);
        }

        $sets = [];

        foreach ($source as $key => $value) {
            // Only matching keys require string conversion. Index repeated values once per key.
            if (isset($repeated[$key])) {
                $sets[$key] = [(string) $compared[$key] => true];

                foreach ($repeated[$key] as $other) {
                    $sets[$key][(string) $other] = true;
                }

                unset($repeated[$key]);
            }

            $matches = isset($sets[$key])
                ? isset($sets[$key][(string) $value])
                : array_key_exists($key, $compared) && (string) $compared[$key] === (string) $value;

            if ($matches === $keepMatches) {
                yield $key => $value;
            }
        }
    }

    /**
     * Buffer items without losing rows when a source yields the same key more than once.
     *
     * @template TItemKey of array-key
     * @template TItem
     *
     * @param iterable<TItemKey, TItem> $source
     * @return array{array<TItemKey, TItem>, null}|array{list<TItem>, list<TItemKey>}
     */
    protected function bufferKeyedItems(iterable $source): array
    {
        $items = [];
        $keys = null;

        foreach ($source as $key => $value) {
            if ($keys === null) {
                if (! array_key_exists($key, $items)) {
                    $items[$key] = $value;

                    continue;
                }

                $keys = array_keys($items);
                $items = array_values($items);
            }

            $keys[] = is_int($key) ? $key : array_key_first([$key => null]);
            $items[] = $value;
        }

        // @phpstan-ignore return.type (The first repeated key switches both arrays to parallel lists.)
        return [$items, $keys];
    }

    /**
     * Filter pairs by their string value and the caller's key comparison.
     *
     * @param array<array-key, TValue> $source
     * @param null|list<TKey> $sourceKeys
     * @return array<array-key, TValue>
     */
    protected function filterByKeyAndValueUsing(array $source, ?array $sourceKeys, mixed $items, callable $callback, bool $keepMatches): array
    {
        [$compared, $comparedKeys] = $this->mayRepeatKeys($items)
            ? $this->bufferKeyedItems($items)
            : [$this->getArrayableItems($items), null];

        if ($source === [] || $compared === []) {
            return $keepMatches ? [] : $source;
        }

        $firstKeys = [];
        $additionalKeys = [];

        foreach ($this->comparableItems($compared, $comparedKeys, $source, $sourceKeys, $callback) as $position => $value) {
            $key = $comparedKeys[$position] ?? $position;
            $value = (string) $value;

            if (isset($firstKeys[$value])) {
                $additionalKeys[$value][] = $key;
            } else {
                $firstKeys[$value] = $key;
            }
        }

        $eligible = $this->comparableItems($source, $sourceKeys, $compared, $comparedKeys, $callback);
        $result = $keepMatches ? $eligible : $source;
        $groups = [];

        foreach ($eligible as $position => $value) {
            $key = $sourceKeys[$position] ?? $position;
            $value = (string) $value;

            if (isset($additionalKeys[$value])) {
                if ($sourceKeys === null) {
                    $groups[$value][] = $key;
                } else {
                    $groups[$value][$position] = $key;
                }

                continue;
            }

            // Native set comparisons also preserve PHP's argument coercion for key callbacks.
            $matches = isset($firstKeys[$value]) && array_uintersect([$key], [$firstKeys[$value]], $callback) !== [];

            if ($matches !== $keepMatches) {
                unset($result[$position]);
            }
        }

        // Compare all keys sharing a value together so a common value never requires a scan per row.
        foreach ($groups as $value => $keys) {
            $additionalKeys[$value][] = $firstKeys[$value];
            $remove = $keepMatches
                ? array_udiff($keys, $additionalKeys[$value], $callback)
                : array_uintersect($keys, $additionalKeys[$value], $callback);

            foreach ($remove as $position => $key) {
                unset($result[$sourceKeys === null ? $key : $position]);
            }
        }

        return $result;
    }

    /**
     * Exclude non-scalar values whose keys cannot match before casting them to strings.
     *
     * @template TItem
     *
     * @param array<array-key, TItem> $items
     * @param null|list<array-key> $keys
     * @param array<array-key, mixed> $other
     * @param null|list<array-key> $otherKeys
     * @return array<array-key, TItem>
     */
    protected function comparableItems(array $items, ?array $keys, array $other, ?array $otherKeys, callable $callback): array
    {
        $nonScalar = array_filter($items, static fn ($value) => $value !== null && ! is_scalar($value));

        if ($nonScalar === []) {
            return $items;
        }

        if ($keys === null) {
            $positions = array_keys($nonScalar);
            $keysToCheck = array_combine($positions, $positions);
        } else {
            $keysToCheck = array_intersect_key($keys, $nonScalar);
        }

        $missing = array_udiff($keysToCheck, $otherKeys ?? array_keys($other), $callback);

        return $missing === [] ? $items : array_diff_key($items, $missing);
    }

    /**
     * Determine if the given items are traversed lazily and so may yield the same key more than once.
     *
     * @phpstan-assert-if-true =Traversable<array-key, mixed> $items
     */
    protected function mayRepeatKeys(mixed $items): bool
    {
        if ($items instanceof LazyCollection) {
            return $items::class !== LazyCollection::class || ! is_array($items->source);
        }

        // WeakMap keys are objects, so Arr::from() already takes its values.
        return $items instanceof Traversable && ! $items instanceof Arrayable && ! $items instanceof WeakMap;
    }

    /**
     * Get an operator checker callback.
     */
    protected function operatorForWhere(callable|int|string|null $key, mixed $operator = null, mixed $value = null): callable
    {
        if ($this->useAsCallable($key)) {
            return $key;
        }

        if (func_num_args() === 1) {
            $value = true;

            $operator = '=';
        }

        if (func_num_args() === 2) {
            $value = $operator;

            $operator = '=';
        }

        $value = enum_value($value);

        /** @var null|int|string $key */
        return static function ($item) use ($key, $operator, $value) {
            $retrieved = data_get($item, $key);

            if ($retrieved instanceof UnitEnum) {
                $retrieved = $retrieved instanceof BackedEnum ? $retrieved->value : $retrieved->name;
            }

            // Avoid PHP's object-to-scalar coercion while allowing string comparisons with Stringable.
            if (is_object($retrieved) !== is_object($value)
                && ! ($retrieved instanceof Stringable && is_string($value))
                && ! ($value instanceof Stringable && is_string($retrieved))) {
                return in_array($operator, ['!=', '<>', '!==']);
            }

            switch ($operator) {
                default:
                case '=':
                case '==':  return $retrieved == $value;
                case '!=':
                case '<>':  return $retrieved != $value;
                case '<':   return $retrieved < $value;
                case '>':   return $retrieved > $value;
                case '<=':  return $retrieved <= $value;
                case '>=':  return $retrieved >= $value;
                case '===': return $retrieved === $value;
                case '!==': return $retrieved !== $value;
                case '<=>': return $retrieved <=> $value;
            }
        };
    }

    /**
     * Determine if the given value is callable, but not a string.
     *
     * @phpstan-assert-if-true =callable $value
     */
    protected function useAsCallable(mixed $value): bool
    {
        return ! is_string($value) && is_callable($value);
    }

    /**
     * Get a value retrieving callback.
     *
     * @param null|array<array-key, int|string>|callable|int|string $value
     */
    protected function valueRetriever(array|callable|int|string|null $value): callable
    {
        if ($this->useAsCallable($value)) {
            return $value;
        }

        /** @var null|array<array-key, int|string>|int|string $value */
        return fn ($item) => data_get($item, $value);
    }

    /**
     * Group items from an array or a lazy source using the caller's collection factory.
     *
     * @param iterable<array-key, mixed> $items
     * @param array<array-key, callable|int|string>|callable|int|string $groupBy
     * @param Closure(array<array-key, mixed>=): Collection<array-key, mixed> $newCollection
     * @param null|list<array-key> $originalKeys
     * @return Collection<array-key, mixed>
     */
    protected function groupItems(iterable $items, callable|array|int|string $groupBy, bool $preserveKeys, Closure $newCollection, ?array $originalKeys = null): Collection
    {
        if (! $this->useAsCallable($groupBy) && is_array($groupBy)) {
            /** @var array<array-key, callable|int|string> $nextGroups */
            $nextGroups = $groupBy;

            $groupBy = array_shift($nextGroups);
        }

        $nested = ! empty($nextGroups);
        $recordKeys = $nested && $preserveKeys && ! is_array($items);
        $normalizeKeys = ! is_array($items) && ($recordKeys || $this->useAsCallable($groupBy));
        $groupBy = $this->valueRetriever($groupBy);

        $results = [];
        $nextPosition = 0;

        foreach ($items as $position => $value) {
            $key = $normalizeKeys && ! is_int($position) ? array_key_first([$position => null]) : $position;

            if ($recordKeys) {
                // Intermediate groups need distinct positions until every grouping criterion has run.
                $originalKeys[] = $key;
                $position = $nextPosition++;
            } elseif ($originalKeys !== null) {
                $key = $originalKeys[$position];
            }

            $groupItemKey = $nested && $originalKeys !== null ? $position : $key;
            $groupKeys = $groupBy($value, $key);

            if (! is_array($groupKeys)) {
                $groupKeys = [$groupKeys];
            }

            foreach ($groupKeys as $groupKey) {
                $groupKey = match (true) {
                    is_bool($groupKey) => (int) $groupKey,
                    $groupKey instanceof UnitEnum => enum_value($groupKey),
                    $groupKey instanceof Stringable => (string) $groupKey,
                    is_null($groupKey) => (string) $groupKey,
                    default => $groupKey,
                };

                if (! array_key_exists($groupKey, $results)) {
                    $results[$groupKey] = $newCollection();
                }

                $results[$groupKey]->offsetSet($preserveKeys ? $groupItemKey : null, $value);
            }
        }

        $result = $newCollection($results);

        if ($nested && $originalKeys !== null) {
            return $result->map(fn (Collection $group) => $this->groupItems($group->all(), $nextGroups, true, $newCollection, $originalKeys));
        }

        if ($nested) {
            return $result->map->groupBy($nextGroups, $preserveKeys);
        }

        return $result;
    }

    /**
     * Make a function to check an item's equality.
     *
     * @return Closure(mixed): bool
     */
    protected function equality(mixed $value): Closure
    {
        return fn ($item) => $item === $value;
    }

    /**
     * Make a function using another function, by negating its result.
     */
    protected function negate(Closure $callback): Closure
    {
        return fn (...$params) => ! $callback(...$params);
    }

    /**
     * Make a function that returns what's passed to it.
     *
     * @return Closure(TValue): TValue
     */
    protected function identity(): Closure
    {
        return fn ($value) => $value;
    }
}
