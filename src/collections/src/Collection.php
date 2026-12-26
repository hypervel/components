<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ArrayAccess;
use ArrayIterator;
use Closure;
use Collator;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\CanBeEscapedWhenCastToString;
use Hypervel\Support\Traits\EnumeratesValues;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\TransformsToResourceCollection;
use IntlException;
use InvalidArgumentException;
use Override;
use ReflectionMethod;
use SortDirection;
use Stringable as BaseStringable;
use Traversable;
use UnitEnum;

use function abs;
use function array_all;
use function array_any;
use function array_chunk;
use function array_combine;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_diff_ukey;
use function array_filter;
use function array_find_key;
use function array_first;
use function array_flip;
use function array_intersect;
use function array_intersect_assoc;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_merge_recursive;
use function array_pad;
use function array_pop;
use function array_replace;
use function array_replace_recursive;
use function array_reverse;
use function array_search;
use function array_shift;
use function array_slice;
use function array_splice;
use function array_udiff;
use function array_uintersect;
use function array_unique;
use function array_unshift;
use function array_values;
use function arsort;
use function asort;
use function ceil;
use function count;
use function floor;
use function func_get_args;
use function func_num_args;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_callable;
use function is_float;
use function is_int;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function key;
use function krsort;
use function ksort;
use function min;
use function range;
use function reset;
use function sprintf;
use function strcasecmp;
use function strcmp;
use function strcoll;
use function strnatcasecmp;
use function strnatcmp;
use function uasort;
use function uksort;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 *
 * @implements ArrayAccess<TKey, TValue>
 * @implements Enumerable<TKey, TValue>
 *
 * @phpstan-import-type SortComparison from Enumerable
 */
class Collection implements ArrayAccess, CanBeEscapedWhenCastToString, Enumerable, Transient
{
    /**
     * @use EnumeratesValues<TKey, TValue>
     */
    use EnumeratesValues {
        unique as private uniqueFromTrait;
    }

    use Macroable;
    use TransformsToResourceCollection;

    /**
     * The items contained in the collection.
     *
     * @var array<TKey, TValue>
     */
    protected array $items = [];

    /**
     * Whether each collection class inherits the methods unique() does without.
     *
     * @var array<class-string<self<*, *>>, bool>
     */
    protected static array $defaultFiltering = [];

    /**
     * Whether each collection class inherits the methods duplicates() does without when it is given no key.
     *
     * @var array<class-string<self<*, *>>, bool>
     */
    protected static array $defaultMapping = [];

    /**
     * Create a new collection.
     *
     * The object template preserves key and value inference for Arrayable inputs.
     *
     * @template TObject of object = object
     *
     * @param null|Arrayable<array<TKey, TValue>>|iterable<TKey, TValue>|scalar|TObject $items
     */
    public function __construct(mixed $items = [])
    {
        $this->items = $this->getArrayableItems($items);
    }

    /**
     * Create a new instance of the collection.
     *
     * @template TNewKey of array-key
     * @template TNewValue
     *
     * @param null|Arrayable<array<TNewKey, TNewValue>>|iterable<TNewKey, TNewValue> $items
     * @return static<TNewKey, TNewValue>
     */
    protected function newInstance(mixed $items = []): static
    {
        return new static($items);
    }

    /**
     * Create a collection with the given range.
     *
     * @return static<int, int>
     */
    public static function range(int $from, int $to, int $step = 1, mixed ...$args): static
    {
        return new static(range($from, $to, $step), ...$args);
    }

    /**
     * Get all of the items in the collection.
     *
     * @return array<TKey, TValue>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * Get a lazy collection for the items in this collection.
     *
     * @return LazyCollection<TKey, TValue>
     */
    public function lazy(): LazyCollection
    {
        return new LazyCollection($this->items);
    }

    /**
     * Get the median of a given key.
     *
     * @param null|array<array-key, int|string>|int|string $key
     */
    public function median(string|int|array|null $key = null): float|int|null
    {
        $values = (isset($key) ? $this->pluck($key) : $this)
            ->reject(fn ($item) => is_null($item))
            ->sort()->values();

        $count = $values->count();

        if ($count === 0) {
            return null;
        }

        $middle = intdiv($count, 2);

        if ($count % 2) {
            return $values->get($middle);
        }

        return $this->newInstance([
            $values->get($middle - 1), $values->get($middle),
        ])->average();
    }

    /**
     * Get the mode of a given key.
     *
     * @param null|array<array-key, int|string>|int|string $key
     * @return null|array<int, float|int|string>
     */
    public function mode(string|int|array|null $key = null): ?array
    {
        $collection = (isset($key) ? $this->pluck($key) : $this)
            ->reject(fn ($item) => is_null($item));

        if ($collection->isEmpty()) {
            return null;
        }

        $counts = [];
        $floats = [];

        foreach ($collection as $value) {
            if (is_float($value)) {
                // A string cast rounds to the precision setting, so key floats by their exact value.
                // Adding zero turns -0.0, which equals 0.0, into 0.0.
                $floats[$key = sprintf('%.17h', $value + 0.0)] = $value;
            } else {
                $key = $value;
            }

            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $sorted = $this->newInstance($counts)->sort();

        $highestValue = $sorted->last();

        // Whole-number float keys such as "2" become integer keys, so look up every key.
        return $sorted->filter(fn ($value) => $value == $highestValue)
            ->sort()->keys()->map(fn ($key) => $floats[$key] ?? $key)->all();
    }

    /**
     * Collapse the collection of items into a single array.
     *
     * @return static<int, mixed>
     */
    public function collapse(): Collection
    {
        return $this->newInstance(Arr::collapse($this->items));
    }

    /**
     * Collapse the collection of items into a single array while preserving its keys.
     *
     * @return static<array-key, mixed>
     */
    public function collapseWithKeys(): static
    {
        if (! $this->items) {
            return $this->newInstance();
        }

        $results = [];

        foreach ($this->items as $values) {
            if ($values instanceof Enumerable) {
                $values = $values->all();
            } elseif (! is_array($values)) {
                continue;
            }

            $results[] = $values;
        }

        if (! $results) {
            return $this->newInstance();
        }

        return $this->newInstance(array_replace(...$results));
    }

    /**
     * Determine if an item exists in the collection.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     */
    public function contains(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        if (func_num_args() === 1) {
            if ($this->useAsCallable($key)) {
                /** @var callable(TValue, TKey): bool $key */
                return array_any($this->items, $key);
            }

            return in_array($key, $this->items);
        }

        return $this->contains($this->operatorForWhere(...func_get_args()));
    }

    /**
     * Determine if an item exists, using strict comparison.
     *
     * @param array-key|(callable(TValue, TKey): bool)|TValue $key
     */
    public function containsStrict(mixed $key, mixed $value = null): bool
    {
        if (func_num_args() === 2) {
            /** @var null|array<array-key, null|int|string>|int|string $key */
            return $this->contains(fn ($item) => data_get($item, $key) === $value);
        }

        if ($this->useAsCallable($key)) {
            /** @var callable(TValue, TKey): bool $key */
            return array_any($this->items, $key);
        }

        return in_array($key, $this->items, true);
    }

    /**
     * Determine if an item is not contained in the collection.
     */
    public function doesntContain(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        return ! $this->contains(...func_get_args());
    }

    /**
     * Cross join with the given lists, returning all possible permutations.
     *
     * @template TCrossJoinValue
     *
     * @param Arrayable<array<array-key, TCrossJoinValue>>|iterable<array-key, TCrossJoinValue> ...$lists
     * @return static<int, array<array-key, TCrossJoinValue|TValue>>
     */
    public function crossJoin(mixed ...$lists): static
    {
        $dimensions = [];

        foreach ([$this->items, ...$lists] as $index => $list) {
            $values = $this->getArrayableValues($list);

            if ($values === []) {
                return $this->newInstance();
            }

            $dimensions[$index] = $values;
        }

        return $this->newInstance(Arr::crossJoin(...$dimensions));
    }

    /**
     * Get the items in the collection that are not present in the given items.
     *
     * @param Arrayable<array<array-key, TValue>>|iterable<array-key, TValue> $items
     */
    public function diff(mixed $items): static
    {
        return $this->newInstance(array_diff($this->items, $this->getArrayableValues($items)));
    }

    /**
     * Get the items in the collection that are not present in the given items, using the callback.
     *
     * @param Arrayable<array<array-key, TValue>>|iterable<array-key, TValue> $items
     * @param callable(TValue, TValue): int $callback
     */
    public function diffUsing(mixed $items, callable $callback): static
    {
        return $this->newInstance(array_udiff($this->items, $this->getArrayableValues($items), $callback));
    }

    /**
     * Get the items in the collection whose keys and values are not present in the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function diffAssoc(mixed $items): static
    {
        if ($this->mayRepeatKeys($items)) {
            return $this->newInstance($this->filterByKeyAndValue($this->items, $items, keepMatches: false));
        }

        return $this->newInstance(array_diff_assoc($this->items, $this->getArrayableItems($items)));
    }

    /**
     * Get the items in the collection whose keys and values are not present in the given items, using the callback.
     *
     * @template TComparedKey of array-key
     *
     * @param Arrayable<array<TComparedKey, TValue>>|iterable<TComparedKey, TValue> $items
     * @param callable(TComparedKey|TKey, TComparedKey|TKey): int $callback
     */
    public function diffAssocUsing(mixed $items, callable $callback): static
    {
        return $this->newInstance($this->filterByKeyAndValueUsing($this->items, null, $items, $callback, keepMatches: false));
    }

    /**
     * Get the items in the collection whose keys are not present in the given items.
     *
     * @param Arrayable<array<TKey, mixed>>|iterable<TKey, mixed> $items
     */
    public function diffKeys(mixed $items): static
    {
        return $this->newInstance(array_diff_key($this->items, $this->getArrayableItems($items)));
    }

    /**
     * Get the items in the collection whose keys are not present in the given items, using the callback.
     *
     * @template TComparedKey of array-key
     *
     * @param Arrayable<array<TComparedKey, mixed>>|iterable<TComparedKey, mixed> $items
     * @param callable(TComparedKey|TKey, TComparedKey|TKey): int $callback
     */
    public function diffKeysUsing(mixed $items, callable $callback): static
    {
        return $this->newInstance(array_diff_ukey($this->items, $this->getArrayableItems($items), $callback));
    }

    /**
     * Retrieve duplicate items from the collection.
     *
     * @template TMapValue
     *
     * @param null|(callable(TValue): TMapValue)|int|string $callback
     * @return static<TKey, ($callback is null ? TValue : ($callback is (int|string) ? mixed : TMapValue))>
     */
    public function duplicates(callable|int|string|null $callback = null, bool $strict = false): Collection
    {
        // Unlike Laravel, a call without a key uses the collection itself in place of an identical mapped
        // copy, for a collection class that inherits the methods that would have built the copy.
        // Known difference: an overridden unique() that changes its receiver now changes this collection.
        $class = static::class;
        $useOriginal = is_null($callback) && ($class === self::class
            || (static::$defaultMapping[$class] ??= static::inheritsCollectionMethods($class, [
                '__construct', 'getArrayableItems', 'map', 'newInstance', 'useAsCallable', 'valueRetriever',
            ])));

        $items = $useOriginal ? $this : $this->map($this->valueRetriever($callback));
        $unique = array_values($items->unique(null, $strict)->all());

        // Mapping can downgrade the collection type to match projected values, so resolve the comparator from $items.
        $compare = $items->duplicateComparator($strict);

        $duplicates = $this->newInstance();

        $count = count($unique);
        $position = 0;

        foreach ($items as $key => $value) {
            if ($position < $count && $compare($value, $unique[$position])) {
                ++$position;
            } else {
                // @phpstan-ignore offsetAssign.dimType (PHPStan rejects template keys on ArrayAccess)
                $duplicates[$key] = $value;
            }
        }

        return $duplicates;
    }

    /**
     * Retrieve duplicate items from the collection using strict comparison.
     *
     * @template TMapValue
     *
     * @param null|(callable(TValue): TMapValue)|int|string $callback
     * @return static<TKey, ($callback is null ? TValue : ($callback is (int|string) ? mixed : TMapValue))>
     */
    public function duplicatesStrict(callable|int|string|null $callback = null): Collection
    {
        return $this->duplicates($callback, true);
    }

    /**
     * Get the comparison function to detect duplicates.
     *
     * @return callable(TValue, TValue): bool
     */
    protected function duplicateComparator(bool $strict): callable
    {
        if ($strict) {
            return fn ($a, $b) => $a === $b;
        }

        return fn ($a, $b) => $a == $b;
    }

    /**
     * Determine whether the collection class inherits each given method from the base collection unchanged.
     *
     * A shortcut that does without overridable methods checks this first, so a class that customizes
     * one of them keeps Laravel's path. Each list names every method its shortcut does without.
     *
     * @param class-string<self<*, *>> $class
     * @param list<string> $methods
     */
    protected static function inheritsCollectionMethods(string $class, array $methods): bool
    {
        return array_all(
            $methods,
            static fn (string $method): bool => (new ReflectionMethod($class, $method))->class === self::class,
        );
    }

    /**
     * Get all items except for those with the specified keys.
     *
     * @param null|array<array-key, TKey>|Enumerable<array-key, TKey>|string $keys
     */
    public function except(mixed $keys): static
    {
        if (is_null($keys)) {
            return $this->newInstance($this->items);
        }

        if ($keys instanceof Enumerable) {
            $keys = $this->getArrayableValues($keys);
        } elseif (! is_array($keys)) {
            $keys = func_get_args();
        }

        return $this->newInstance(Arr::except($this->items, $keys));
    }

    /**
     * Run a filter over each of the items.
     *
     * @param null|(callable(TValue, TKey): bool) $callback
     */
    public function filter(?callable $callback = null): static
    {
        if ($callback) {
            return $this->newInstance(Arr::where($this->items, $callback));
        }

        return $this->newInstance(array_filter($this->items));
    }

    /**
     * Get the first item from the collection passing the given truth test.
     *
     * @template TFirstDefault
     *
     * @param null|(callable(TValue, TKey): bool) $callback
     * @param (Closure(): TFirstDefault)|TFirstDefault $default
     * @return TFirstDefault|TValue
     */
    public function first(?callable $callback = null, mixed $default = null): mixed
    {
        return Arr::first($this->items, $callback, $default);
    }

    /**
     * Get a flattened array of the items in the collection.
     *
     * @return static<int, mixed>
     */
    public function flatten(int|float $depth = INF): Collection
    {
        return $this->newInstance(Arr::flatten($this->items, $depth));
    }

    /**
     * Flip the items in the collection.
     *
     * @return static<array-key, TKey>
     */
    public function flip(): Collection
    {
        /** @var array<array-key, TKey> $flipped */
        $flipped = array_flip($this->items);

        return $this->newInstance($flipped);
    }

    /**
     * Remove an item from the collection by key.
     *
     * @param Arrayable<array<array-key, TKey>>|iterable<array-key, TKey>|TKey $keys
     * @return $this
     */
    public function forget(mixed $keys): static
    {
        foreach ($this->getArrayableValues($keys) as $key) {
            $this->offsetUnset($key);
        }

        return $this;
    }

    /**
     * Get an item from the collection by key.
     *
     * @template TGetDefault
     *
     * @param null|TKey $key
     * @param (Closure(): TGetDefault)|TGetDefault $default
     * @return TGetDefault|TValue
     */
    public function get(mixed $key, mixed $default = null): mixed
    {
        $key ??= '';

        if (array_key_exists($key, $this->items)) {
            return $this->items[$key];
        }

        return value($default);
    }

    /**
     * Get an item from the collection by key or add it to collection if it does not exist.
     *
     * @template TGetOrPutKey of array-key
     * @template TGetOrPutValue
     *
     * @param null|TGetOrPutKey $key
     * @param (Closure(): TGetOrPutValue)|TGetOrPutValue $value
     * @return TGetOrPutValue|TValue
     *
     * @phpstan-this-out ($key is null ? static<TKey|int, TValue|TGetOrPutValue> : static<TGetOrPutKey|TKey, TValue|TGetOrPutValue>)
     */
    public function getOrPut(mixed $key, mixed $value): mixed
    {
        if (array_key_exists($key ?? '', $this->items)) {
            return $this->items[$key ?? ''];
        }

        // @phpstan-ignore argument.type (offsetSet accepts a new key)
        $this->offsetSet($key, $value = value($value));

        return $value;
    }

    /**
     * Group an associative array by a field or using a callback.
     *
     * @template TGroupKey of array-key|bool|null|UnitEnum|BaseStringable
     *
     * @param array<array-key, (callable(TValue, TKey): (array<array-key, TGroupKey>|TGroupKey))|int|string>|(callable(TValue, TKey): (array<array-key, TGroupKey>|TGroupKey))|int|string $groupBy
     * @return ($groupBy is array
     *  ? Collection<array-key, Collection<array-key, mixed>>|static<array-key, Collection<array-key, mixed>>
     *  : static<
     *      ($groupBy is (int|string)
     *          ? array-key
     *          : (TGroupKey is array-key ? TGroupKey : (TGroupKey is bool ? int : (TGroupKey is (BaseStringable|null) ? string : array-key)))),
     *      static<($preserveKeys is true ? TKey : int), TValue>
     *  >)
     */
    #[Override]
    public function groupBy(callable|array|int|string $groupBy, bool $preserveKeys = false): Collection|static
    {
        return $this->groupItems($this->items, $groupBy, $preserveKeys, $this->newInstance(...));
    }

    /**
     * Key an associative array by a field or using a callback.
     *
     * @TODO Remove repeated generic tags once PHPStan correctly inherits method templates.
     * @template TNewKey of array-key|null|UnitEnum|BaseStringable
     *
     * @param array<array-key, int|string>|(callable(TValue, TKey): TNewKey)|int|string $keyBy
     * @return static<($keyBy is (array|int|string) ? array-key : (TNewKey is array-key ? TNewKey : (TNewKey is (null|BaseStringable) ? string : array-key))), TValue>
     */
    #[Override]
    public function keyBy(callable|array|int|string $keyBy): static
    {
        $keyBy = $this->valueRetriever($keyBy);

        $results = [];

        foreach ($this->items as $key => $item) {
            /** @var null|array-key|BaseStringable|UnitEnum $resolvedKey */
            $resolvedKey = $keyBy($item, $key);

            if (is_object($resolvedKey)) {
                $resolvedKey = $resolvedKey instanceof UnitEnum
                    ? enum_value($resolvedKey)
                    : (string) $resolvedKey;
            }

            if (is_null($resolvedKey)) {
                $resolvedKey = (string) $resolvedKey;
            }

            $results[$resolvedKey] = $item;
        }

        return $this->newInstance($results);
    }

    /**
     * Determine if an item exists in the collection by key.
     *
     * @param array<array-key, TKey>|TKey $key
     */
    public function has(mixed $key): bool
    {
        $keys = is_array($key) ? $key : func_get_args();

        return array_all($keys, fn ($key) => array_key_exists($key ?? '', $this->items));
    }

    /**
     * Determine if any of the keys exist in the collection.
     *
     * @param array<array-key, TKey>|TKey $key
     */
    public function hasAny(mixed $key): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        $keys = is_array($key) ? $key : func_get_args();

        return array_any($keys, fn ($key) => array_key_exists($key ?? '', $this->items));
    }

    /**
     * Concatenate values of a given key as a string.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $value
     */
    public function implode(callable|int|string|null $value, ?string $glue = null): string
    {
        if ($this->useAsCallable($value)) {
            return implode($glue ?? '', $this->map($value)->all());
        }

        /** @var null|int|string $value */
        $first = $this->first();

        if (is_array($first) || (is_object($first) && ! $first instanceof Stringable)) {
            return implode($glue ?? '', $this->pluck($value)->all());
        }

        return implode((string) $value, $this->items);
    }

    /**
     * Intersect the collection with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function intersect(mixed $items): static
    {
        return $this->newInstance(array_intersect($this->items, $this->getArrayableValues($items)));
    }

    /**
     * Intersect the collection with the given items, using the callback.
     *
     * @param Arrayable<array<array-key, TValue>>|iterable<array-key, TValue> $items
     * @param callable(TValue, TValue): int $callback
     */
    public function intersectUsing(mixed $items, callable $callback): static
    {
        return $this->newInstance(array_uintersect($this->items, $this->getArrayableValues($items), $callback));
    }

    /**
     * Intersect the collection with the given items with additional index check.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function intersectAssoc(mixed $items): static
    {
        if ($this->mayRepeatKeys($items)) {
            return $this->newInstance($this->filterByKeyAndValue($this->items, $items, keepMatches: true));
        }

        return $this->newInstance(array_intersect_assoc($this->items, $this->getArrayableItems($items)));
    }

    /**
     * Intersect the collection with the given items with additional index check, using the callback.
     *
     * @template TComparedKey of array-key
     *
     * @param Arrayable<array<TComparedKey, TValue>>|iterable<TComparedKey, TValue> $items
     * @param callable(TComparedKey|TKey, TComparedKey|TKey): int $callback
     */
    public function intersectAssocUsing(mixed $items, callable $callback): static
    {
        return $this->newInstance($this->filterByKeyAndValueUsing($this->items, null, $items, $callback, keepMatches: true));
    }

    /**
     * Intersect the collection with the given items by key.
     *
     * @param Arrayable<array<TKey, mixed>>|iterable<TKey, mixed> $items
     */
    public function intersectByKeys(mixed $items): static
    {
        return $this->newInstance(array_intersect_key(
            $this->items,
            $this->getArrayableItems($items)
        ));
    }

    /**
     * Determine if the collection is empty or not.
     *
     * @phpstan-assert-if-true null $this->first()
     * @phpstan-assert-if-true null $this->last()
     *
     * @phpstan-assert-if-false TValue $this->first()
     * @phpstan-assert-if-false TValue $this->last()
     */
    public function isEmpty(): bool
    {
        return empty($this->items);
    }

    // REMOVED: Laravel's deprecated containsOneItem() and containsManyItems(); use hasSole() and hasMany().

    /**
     * Join all items from the collection using a string. The final items can use a separate glue string.
     */
    public function join(string $glue, string $finalGlue = ''): string
    {
        if ($finalGlue === '') {
            return $this->implode($glue);
        }

        $count = $this->count();

        if ($count === 0) {
            return '';
        }

        if ($count === 1) {
            return (string) $this->last();
        }

        $collection = $this->newInstance($this->items);

        $finalItem = $collection->pop();

        return $collection->implode($glue) . $finalGlue . $finalItem;
    }

    /**
     * Get the keys of the collection items.
     *
     * @return static<int, TKey>
     */
    public function keys(): Collection
    {
        return $this->newInstance(array_keys($this->items));
    }

    /**
     * Get the last item from the collection.
     *
     * @template TLastDefault
     *
     * @param null|(callable(TValue, TKey): bool) $callback
     * @param (Closure(): TLastDefault)|TLastDefault $default
     * @return TLastDefault|TValue
     */
    public function last(?callable $callback = null, mixed $default = null): mixed
    {
        return Arr::last($this->items, $callback, $default);
    }

    /**
     * Get the values of a given key.
     *
     * @template TPluckValue
     * @template TPluckKey of array-key|BaseStringable
     *
     * @param null|array<array-key, int|string>|(Closure(TValue): TPluckValue)|int|string $value
     * @param null|array<array-key, int|string>|(Closure(TValue): TPluckKey)|int|string $key
     * @return static<($key is Closure ? (TPluckKey is int ? int : string) : array-key), ($value is Closure ? TPluckValue : mixed)>
     */
    public function pluck(Closure|string|int|array|null $value, Closure|string|int|array|null $key = null): Collection
    {
        return $this->newInstance(Arr::pluck($this->items, $value, $key));
    }

    /**
     * Run a map over each of the items.
     *
     * @template TMapValue
     *
     * @param callable(TValue, TKey): TMapValue $callback
     * @return static<TKey, TMapValue>
     */
    public function map(callable $callback): Collection
    {
        return $this->newInstance(Arr::map($this->items, $callback));
    }

    /**
     * Run a dictionary map over the items.
     *
     * The callback should return an associative array with a single key/value pair.
     *
     * @template TMapToDictionaryKey of array-key
     * @template TMapToDictionaryValue
     *
     * @param callable(TValue, TKey): non-empty-array<TMapToDictionaryKey, TMapToDictionaryValue> $callback
     * @return static<TMapToDictionaryKey, array<int, TMapToDictionaryValue>>
     */
    public function mapToDictionary(callable $callback): static
    {
        $dictionary = [];

        foreach ($this->items as $key => $item) {
            $pair = $callback($item, $key);

            $key = key($pair);

            $value = reset($pair);

            $dictionary[$key] ??= [];

            $dictionary[$key][] = $value;
        }

        return $this->newInstance($dictionary);
    }

    /**
     * Run an associative map over each of the items.
     *
     * The callback should return an associative array with a single key/value pair.
     *
     * @template TMapWithKeysKey of array-key
     * @template TMapWithKeysValue
     *
     * @param callable(TValue, TKey): array<TMapWithKeysKey, TMapWithKeysValue> $callback
     * @return static<TMapWithKeysKey, TMapWithKeysValue>
     */
    public function mapWithKeys(callable $callback): Collection
    {
        return $this->newInstance(Arr::mapWithKeys($this->items, $callback));
    }

    /**
     * Merge the collection with the given items.
     *
     * @template TMergeValue
     *
     * @param Arrayable<array<TKey, TMergeValue>>|iterable<TKey, TMergeValue> $items
     * @return static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TMergeValue|TValue>
     */
    public function merge(mixed $items): static
    {
        return $this->newInstance(array_merge($this->items, $this->getItemsForMerge($items)));
    }

    /**
     * Recursively merge the collection with the given items.
     *
     * @template TMergeRecursiveValue
     *
     * @param Arrayable<array<TKey, TMergeRecursiveValue>>|iterable<TKey, TMergeRecursiveValue> $items
     * @return static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), (TKey is int ? TMergeRecursiveValue|TValue : array<array-key, mixed>|TMergeRecursiveValue|TValue)>
     */
    public function mergeRecursive(mixed $items): static
    {
        return $this->newInstance(array_merge_recursive($this->items, $this->getArrayableItems($items)));
    }

    /**
     * Multiply the items in the collection by the multiplier.
     *
     * @return static<int, TValue>
     */
    public function multiply(int $multiplier): static
    {
        $new = $this->newInstance();

        for ($i = 0; $i < $multiplier; ++$i) {
            $new->push(...$this->items);
        }

        return $new;
    }

    /**
     * Create a collection by using this collection for keys and another for its values.
     *
     * @template TCombineValue
     *
     * @param Arrayable<array<array-key, TCombineValue>>|iterable<array-key, TCombineValue> $values
     * @return static<(TValue is array-key ? TValue : array-key), TCombineValue>
     */
    public function combine(mixed $values): static
    {
        /** @var array<(TValue is array-key ? TValue : array-key), TCombineValue> $combined */
        $combined = array_combine($this->all(), $this->getArrayableValues($values));

        return $this->newInstance($combined);
    }

    /**
     * Union the collection with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function union(mixed $items): static
    {
        return $this->newInstance($this->items + $this->getArrayableItems($items));
    }

    /**
     * Create a new collection consisting of every n-th element.
     *
     * @return ($step is positive-int ? static : never)
     *
     * @throws InvalidArgumentException
     */
    public function nth(int $step, int $offset = 0): static
    {
        if ($step < 1) {
            throw new InvalidArgumentException('Step value must be at least 1.');
        }

        $new = [];

        $position = 0;

        foreach ($this->slice($offset)->items as $item) {
            if ($position % $step === 0) {
                $new[] = $item;
            }

            ++$position;
        }

        return $this->newInstance($new);
    }

    /**
     * Get the items with the specified keys.
     *
     * @param null|array<array-key, float|TKey>|Enumerable<array-key, float|TKey>|float|int|string $keys
     */
    public function only(mixed $keys): static
    {
        if (is_null($keys)) {
            return $this->newInstance($this->items);
        }

        if ($keys instanceof Enumerable) {
            $keys = $this->getArrayableValues($keys);
        }

        $keys = is_array($keys) ? $keys : func_get_args();

        return $this->newInstance(Arr::only($this->items, $keys));
    }

    /**
     * Select specific values from the items within the collection.
     *
     * @param null|array<array-key, array-key|float>|Enumerable<array-key, array-key|float>|float|int|string $keys
     */
    public function select(mixed $keys): static
    {
        if (is_null($keys)) {
            return $this->newInstance($this->items);
        }

        if ($keys instanceof Enumerable) {
            $keys = $this->getArrayableValues($keys);
        }

        $keys = is_array($keys) ? $keys : func_get_args();

        return $this->newInstance(Arr::select($this->items, $keys));
    }

    /**
     * Get and remove the last N items from the collection.
     *
     * @return ($count is 1 ? null|TValue : static<int, TValue>)
     */
    public function pop(int $count = 1): mixed
    {
        if ($count < 1) {
            return $this->newInstance();
        }

        if ($count === 1) {
            return array_pop($this->items);
        }

        if ($this->isEmpty()) {
            return $this->newInstance();
        }

        $results = [];

        $collectionCount = $this->count();

        foreach (range(1, min($count, $collectionCount)) as $item) {
            $results[] = array_pop($this->items);
        }

        // @phpstan-ignore return.type (the loop pops no more items than the collection holds)
        return $this->newInstance($results);
    }

    /**
     * Push an item onto the beginning of the collection.
     *
     * @param TValue $value
     * @param null|TKey $key
     * @return $this
     *
     * @phpstan-this-out ($key is null ? static<TKey|int, TValue> : $this)
     */
    public function prepend(mixed $value, mixed $key = null): static
    {
        $this->items = Arr::prepend($this->items, ...(func_num_args() > 1 ? func_get_args() : [$value]));

        return $this;
    }

    /**
     * Push one or more items onto the end of the collection.
     *
     * @param TValue ...$values
     * @return $this
     *
     * @phpstan-this-out static<TKey|int, TValue>
     */
    public function push(mixed ...$values): static
    {
        foreach ($values as $value) {
            // @phpstan-ignore assign.propertyType (the property keeps the original key type inside the mutator)
            $this->items[] = $value;
        }

        return $this;
    }

    /**
     * Prepend one or more items to the beginning of the collection.
     *
     * @param TValue ...$values
     * @return $this
     *
     * @phpstan-this-out static<TKey|int, TValue>
     */
    public function unshift(mixed ...$values): static
    {
        // @phpstan-ignore assign.propertyType (the property keeps the original key type inside the mutator)
        array_unshift($this->items, ...$values);

        return $this;
    }

    /**
     * Push all of the given items onto the collection.
     *
     * @template TConcatValue
     *
     * @param iterable<array-key, TConcatValue> $source
     * @return static<int|TKey, TConcatValue|TValue>
     */
    public function concat(iterable $source): static
    {
        $result = $this->newInstance($this);

        foreach ($source as $item) {
            $result->push($item);
        }

        return $result;
    }

    /**
     * Get and remove an item from the collection.
     *
     * @template TPullDefault
     *
     * @param TKey $key
     * @param (Closure(): TPullDefault)|TPullDefault $default
     * @return TPullDefault|TValue
     */
    public function pull(mixed $key, mixed $default = null): mixed
    {
        return Arr::pull($this->items, $key, $default);
    }

    /**
     * Put an item in the collection by key.
     *
     * @template TPutValue
     *
     * @param null|TKey $key
     * @param TPutValue $value
     * @return $this
     *
     * @phpstan-this-out ($key is null ? static<TKey|int, TValue|TPutValue> : static<TKey, TValue|TPutValue>)
     */
    public function put(mixed $key, mixed $value): static
    {
        $this->offsetSet($key, $value);

        return $this;
    }

    /**
     * Get one or a specified number of items randomly from the collection.
     *
     * @param null|(callable(self<TKey, TValue>): int)|int|string $number
     * @return ($number is null ? TValue : ($preserveKeys is true ? static<TKey, TValue> : static<int, TValue>))
     *
     * @throws InvalidArgumentException
     */
    public function random(callable|int|string|null $number = null, bool $preserveKeys = false): mixed
    {
        if (is_null($number)) {
            return Arr::random($this->items);
        }

        if ($this->useAsCallable($number)) {
            return $this->newInstance(Arr::random($this->items, $number($this), $preserveKeys));
        }

        /** @var int|string $number */
        return $this->newInstance(Arr::random($this->items, $number, $preserveKeys));
    }

    /**
     * Replace the collection items with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function replace(mixed $items): static
    {
        return $this->newInstance(array_replace($this->items, $this->getArrayableItems($items)));
    }

    /**
     * Recursively replace the collection items with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function replaceRecursive(mixed $items): static
    {
        return $this->newInstance(array_replace_recursive($this->items, $this->getArrayableItems($items)));
    }

    /**
     * Reverse items order.
     */
    public function reverse(): static
    {
        return $this->newInstance(array_reverse($this->items, true));
    }

    /**
     * Search the collection for a given value and return the corresponding key if successful.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return false|TKey
     */
    public function search(mixed $value, bool $strict = false): mixed
    {
        if (! $this->useAsCallable($value)) {
            return array_search($value, $this->items, $strict);
        }

        /** @var callable(TValue, TKey): bool $value */
        return array_find_key($this->items, $value) ?? false;
    }

    /**
     * Get the item before the given item.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return null|TValue
     */
    public function before(mixed $value, bool $strict = false): mixed
    {
        $key = $this->search($value, $strict);

        if ($key === false) {
            return null;
        }

        $keys = array_keys($this->items);
        $position = array_search($key, $keys, true);

        if ($position === 0) {
            return null;
        }

        return $this->get($keys[$position - 1]);
    }

    /**
     * Get the item after the given item.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return null|TValue
     */
    public function after(mixed $value, bool $strict = false): mixed
    {
        $key = $this->search($value, $strict);

        if ($key === false) {
            return null;
        }

        $keys = array_keys($this->items);
        $position = array_search($key, $keys, true);

        if ($position === count($keys) - 1) {
            return null;
        }

        return $this->get($keys[$position + 1]);
    }

    /**
     * Get and remove the first N items from the collection.
     *
     * @param int<0, max> $count
     * @return ($count is 1 ? null|TValue : static<int, TValue>)
     *
     * @phpstan-this-out static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TValue>
     *
     * @throws InvalidArgumentException
     */
    public function shift(int $count = 1): mixed
    {
        if ($count < 0) {
            throw new InvalidArgumentException('Number of shifted items may not be less than zero.');
        }

        if ($count === 0) {
            return $this->newInstance();
        }

        if ($count === 1) {
            return array_shift($this->items);
        }

        if ($this->isEmpty()) {
            return $this->newInstance();
        }

        // Unlike Laravel, the items are removed with one splice. A shift per item renumbers the
        // items that remain every time, so the cost grew with the square of the count.
        // Known difference: an item held by PHP reference stays a reference in the collection returned.
        return $this->newInstance(array_values(array_splice($this->items, 0, min($count, $this->count()))));
    }

    /**
     * Shuffle the items in the collection.
     *
     * @return static<int, TValue>
     */
    public function shuffle(): static
    {
        return $this->newInstance(Arr::shuffle($this->items));
    }

    /**
     * Create chunks representing a "sliding window" view of the items in the collection.
     *
     * @param positive-int $size
     * @param positive-int $step
     * @return Collection<int, static>|static<int, static>
     *
     * @throws InvalidArgumentException
     */
    public function sliding(int $size = 2, int $step = 1): Collection|static
    {
        if ($size < 1) {
            throw new InvalidArgumentException('Size value must be at least 1.');
        }
        if ($step < 1) {
            throw new InvalidArgumentException('Step value must be at least 1.');
        }

        $chunks = (int) floor(($this->count() - $size) / $step) + 1;

        return static::times($chunks, fn ($number) => $this->slice(($number - 1) * $step, $size));
    }

    /**
     * Skip the first {$count} items.
     */
    public function skip(int $count): static
    {
        return $this->slice($count);
    }

    /**
     * Skip items in the collection until the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     */
    public function skipUntil(mixed $value): static
    {
        return $this->newInstance($this->lazy()->skipUntil($value)->all());
    }

    /**
     * Skip items in the collection while the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     */
    public function skipWhile(mixed $value): static
    {
        return $this->newInstance($this->lazy()->skipWhile($value)->all());
    }

    /**
     * Slice the underlying collection array.
     */
    public function slice(int $offset, ?int $length = null): static
    {
        return $this->newInstance(array_slice($this->items, $offset, $length, true));
    }

    /**
     * Split a collection into a certain number of groups.
     *
     * @return ($numberOfGroups is positive-int ? static<int, static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TValue>> : never)
     *
     * @throws InvalidArgumentException
     */
    public function split(int $numberOfGroups): static
    {
        if ($numberOfGroups < 1) {
            throw new InvalidArgumentException('Number of groups must be at least 1.');
        }

        if ($this->isEmpty()) {
            return $this->newInstance();
        }

        $groups = [];
        $count = $this->count();
        $numberOfGroups = min($numberOfGroups, $count);
        $groupSize = intdiv($count, $numberOfGroups);
        $remain = $count % $numberOfGroups;
        $start = 0;

        for ($i = 0; $i < $numberOfGroups; ++$i) {
            $size = $groupSize + ($i < $remain ? 1 : 0);
            $groups[] = $this->newInstance(array_slice($this->items, $start, $size));
            $start += $size;
        }

        /** @var list<static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TValue>> $groups */
        return $this->newInstance($groups);
    }

    /**
     * Split a collection into a certain number of groups, and fill the first groups completely.
     *
     * @return ($numberOfGroups is positive-int ? static<int, static> : never)
     *
     * @throws InvalidArgumentException
     */
    public function splitIn(int $numberOfGroups): static
    {
        if ($numberOfGroups < 1) {
            throw new InvalidArgumentException('Number of groups must be at least 1.');
        }

        return $this->chunk((int) ceil($this->count() / $numberOfGroups));
    }

    /**
     * Get the first item in the collection, but only if exactly one item exists. Otherwise, throw an exception.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     * @return TValue
     *
     * @throws ItemNotFoundException
     * @throws MultipleItemsFoundException
     */
    public function sole(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): mixed
    {
        /** @var null|callable(TValue, TKey): bool $filter */
        $filter = func_num_args() > 1
            ? $this->operatorForWhere(...func_get_args())
            : $key;

        $items = $this->unless($filter === null)->filter($filter);

        $count = count($items->items);

        if ($count === 0) {
            throw new ItemNotFoundException;
        }

        if ($count > 1) {
            throw new MultipleItemsFoundException($count);
        }

        return array_first($items->items);
    }

    /**
     * Determine if the collection contains a single item, optionally matching the given criteria.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     */
    public function hasSole(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): bool
    {
        /** @var null|callable(TValue, TKey): bool $filter */
        $filter = func_num_args() > 1
            ? $this->operatorForWhere(...func_get_args())
            : $key;

        return $this
            ->unless($filter === null)
            ->filter($filter)
            ->count() === 1;
    }

    /**
     * Get the first item in the collection but throw an exception if no matching items exist.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     * @return TValue
     *
     * @throws ItemNotFoundException
     */
    public function firstOrFail(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): mixed
    {
        /** @var null|callable(TValue, TKey): bool $filter */
        $filter = func_num_args() > 1
            ? $this->operatorForWhere(...func_get_args())
            : $key;

        return $this->first($filter, static fn () => throw new ItemNotFoundException);
    }

    /**
     * Chunk the collection into chunks of the given size.
     *
     * @return ($preserveKeys is true ? static<int, static> : static<int, static<int, TValue>>)
     */
    public function chunk(int $size, bool $preserveKeys = true): static
    {
        if ($size <= 0) {
            return $this->newInstance();
        }

        $chunks = [];

        foreach (array_chunk($this->items, $size, $preserveKeys) as $chunk) {
            $chunks[] = $this->newInstance($chunk);
        }

        return $this->newInstance($chunks);
    }

    /**
     * Chunk the collection into chunks with a callback.
     *
     * @param callable(TValue, TKey, static<TKey, TValue>): bool $callback
     * @return static<int, static<TKey, TValue>>
     */
    public function chunkWhile(callable $callback): static
    {
        $chunks = [];

        /** @var static<TKey, TValue> $chunk */
        $chunk = $this->newInstance();

        foreach ($this->items as $key => $value) {
            if ($chunk->isNotEmpty() && ! $callback($value, $key, $chunk)) {
                $chunks[] = $chunk;

                /** @var static<TKey, TValue> $chunk */
                $chunk = $this->newInstance();
            }

            // @phpstan-ignore offsetAssign.dimType (PHPStan rejects template keys on ArrayAccess)
            $chunk[$key] = $value;
        }

        if ($chunk->isNotEmpty()) {
            $chunks[] = $chunk;
        }

        return $this->newInstance($chunks);
    }

    /**
     * Sort through each item with a callback.
     *
     * @param null|(callable(TValue, TValue): int)|int $callback
     */
    public function sort(callable|int|null $callback = null): static
    {
        $items = $this->items;

        $callback && is_callable($callback)
            ? uasort($items, $callback)
            : asort($items, $callback ?? SORT_REGULAR);

        return $this->newInstance($items);
    }

    /**
     * Sort items in descending order.
     *
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortDesc(int $options = SORT_REGULAR): static
    {
        $items = $this->items;

        arsort($items, $options);

        return $this->newInstance($items);
    }

    /**
     * Sort the collection using the given callback.
     *
     * @param array<array-key, SortComparison<TValue>>|(callable(TValue, TKey): mixed)|int|string $callback
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortBy(callable|array|int|string $callback, int $options = SORT_REGULAR, SortDirection|bool $descending = false): static
    {
        if (is_array($callback) && ! is_callable($callback)) {
            /** @var array<array-key, SortComparison<TValue>> $callback */
            return $this->sortByMany($callback, $options);
        }

        $results = [];

        /** @var callable|int|string $callback */
        $retriever = $this->valueRetriever($callback);

        // First we will loop through the items and get the comparator from a callback
        // function which we were given. Then, we will sort the returned values and
        // grab all the corresponding values for the sorted keys from this array.
        foreach ($this->items as $key => $value) {
            $results[$key] = $retriever($value, $key);
        }

        match ($descending) {
            false, SortDirection::Ascending => asort($results, $options),
            true, SortDirection::Descending => arsort($results, $options),
        };

        // Once we have sorted all of the keys in the array, we will loop through them
        // and grab the corresponding model so we can set the underlying items list
        // to the sorted version. Then we'll just return the collection instance.
        foreach (array_keys($results) as $key) {
            $results[$key] = $this->items[$key];
        }

        return $this->newInstance($results);
    }

    /**
     * Sort the collection using multiple comparisons.
     *
     * @param array<array-key, SortComparison<TValue>> $comparisons
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    protected function sortByMany(array $comparisons = [], int $options = SORT_REGULAR): static
    {
        $items = $this->items;
        $collator = null;
        $comparisons = array_map($this->sortComparison(...), $comparisons);

        uasort($items, function ($a, $b) use ($comparisons, $options, &$collator) {
            foreach ($comparisons as [$prop, $direction]) {
                if (! is_string($prop) && is_callable($prop)) {
                    $result = $prop($a, $b);

                    if ($direction === SortDirection::Descending) {
                        $result = 0 <=> $result;
                    }
                } else {
                    $values = [data_get($a, $prop), data_get($b, $prop)];

                    if ($direction === SortDirection::Descending) {
                        $values = array_reverse($values);
                    }

                    if (($options & SORT_FLAG_CASE) === SORT_FLAG_CASE) {
                        if (($options & SORT_NATURAL) === SORT_NATURAL) {
                            $result = strnatcasecmp((string) $values[0], (string) $values[1]);
                        } else {
                            $result = strcasecmp((string) $values[0], (string) $values[1]);
                        }
                    } elseif ($options === 5 && PHP_VERSION_ID >= 80600) {
                        // PHP 8.6 deprecates SORT_LOCALE_STRING and strcoll() in favor of ICU collation.
                        $collator ??= new Collator('');
                        $result = $collator->compare((string) $values[0], (string) $values[1]);

                        if ($result === false) {
                            throw new IntlException($collator->getErrorMessage(), $collator->getErrorCode());
                        }
                    } else {
                        $result = match ($options) {
                            SORT_NUMERIC => (float) $values[0] <=> (float) $values[1],
                            SORT_STRING => strcmp((string) $values[0], (string) $values[1]),
                            SORT_NATURAL => strnatcmp((string) $values[0], (string) $values[1]),
                            // SORT_LOCALE_STRING, matched by value because PHP 8.6 deprecates the constant.
                            5 => strcoll((string) $values[0], (string) $values[1]),
                            default => $values[0] <=> $values[1],
                        };
                    }
                }

                if ($result === 0) {
                    continue;
                }

                return $result;
            }
        });

        return $this->newInstance($items);
    }

    /**
     * Distinguish a callable array from a field and direction pair.
     *
     * @param SortComparison<TValue> $comparison
     * @return array{(callable(TValue, TValue): mixed)|int|string, SortDirection}
     */
    private function sortComparison(array|callable|int|string $comparison): array
    {
        $direction = SortDirection::Ascending;

        if (is_array($comparison)) {
            $order = $comparison[1] ?? true;

            // Checking a field and direction with is_callable() can autoload the field as a class.
            $fieldSort = is_string($comparison[0]) && in_array($order, ['asc', 'desc'], true);

            if ($fieldSort || ! is_callable($comparison)) {
                $direction = match ($order) {
                    true, 'asc', SortDirection::Ascending => SortDirection::Ascending,
                    default => SortDirection::Descending,
                };
                $comparison = $comparison[0];
            }
        }

        /** @var (callable(TValue, TValue): mixed)|int|string $comparison */
        return [$comparison, $direction];
    }

    /**
     * Sort the collection in descending order using the given callback.
     *
     * @param array<array-key, SortComparison<TValue>>|(callable(TValue, TKey): mixed)|int|string $callback
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortByDesc(callable|array|int|string $callback, int $options = SORT_REGULAR): static
    {
        if (is_array($callback) && ! is_callable($callback)) {
            $comparisons = [];

            /** @var array<array-key, SortComparison<TValue>> $callback */
            foreach ($callback as $index => $key) {
                $comparisons[$index] = [$this->sortComparison($key)[0], SortDirection::Descending];
            }

            return $this->sortBy($comparisons, $options, true);
        }

        /** @var (callable(TValue, TKey): mixed)|int|string $callback */
        return $this->sortBy($callback, $options, true);
    }

    /**
     * Sort the collection keys.
     *
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortKeys(int $options = SORT_REGULAR, SortDirection|bool $descending = false): static
    {
        $items = $this->items;

        match ($descending) {
            false, SortDirection::Ascending => ksort($items, $options),
            true, SortDirection::Descending => krsort($items, $options),
        };

        return $this->newInstance($items);
    }

    /**
     * Sort the collection keys in descending order.
     *
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortKeysDesc(int $options = SORT_REGULAR): static
    {
        return $this->sortKeys($options, SortDirection::Descending);
    }

    /**
     * Sort the collection keys using a callback.
     *
     * @param callable(TKey, TKey): int $callback
     */
    public function sortKeysUsing(callable $callback): static
    {
        $items = $this->items;

        uksort($items, $callback);

        return $this->newInstance($items);
    }

    /**
     * Splice a portion of the underlying collection array.
     *
     * @return static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TValue>
     *
     * @phpstan-this-out static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TValue>
     */
    public function splice(int $offset, ?int $length = null, mixed $replacement = []): static
    {
        if (func_num_args() === 1) {
            return $this->newInstance(array_splice($this->items, $offset));
        }

        return $this->newInstance(array_splice($this->items, $offset, $length, $this->getArrayableValues($replacement)));
    }

    /**
     * Take the first or last {$limit} items.
     */
    public function take(int $limit): static
    {
        if ($limit < 0) {
            return $this->slice($limit, abs($limit));
        }

        return $this->slice(0, $limit);
    }

    /**
     * Take items in the collection until the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     */
    public function takeUntil(mixed $value): static
    {
        return $this->newInstance($this->lazy()->takeUntil($value)->all());
    }

    /**
     * Take items in the collection while the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     */
    public function takeWhile(mixed $value): static
    {
        return $this->newInstance($this->lazy()->takeWhile($value)->all());
    }

    /**
     * Transform each item in the collection using a callback.
     *
     * @template TMapValue
     *
     * @param callable(TValue, TKey): TMapValue $callback
     * @return $this
     *
     * @phpstan-this-out static<TKey, TMapValue>
     */
    public function transform(callable $callback): static
    {
        $this->items = $this->map($callback)->all();

        return $this;
    }

    /**
     * Flatten a multi-dimensional associative array with dots.
     */
    public function dot(int|float $depth = INF): static
    {
        return $this->newInstance(Arr::dot($this->all(), '', $depth));
    }

    /**
     * Convert a flatten "dot" notation array into an expanded array.
     */
    public function undot(): static
    {
        return $this->newInstance(Arr::undot($this->all()));
    }

    /**
     * Return only unique items from the collection array.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $key
     */
    public function unique(callable|int|string|null $key = null, bool $strict = false): static
    {
        if (is_null($key) && $strict === false) {
            return $this->newInstance(array_unique($this->items, SORT_REGULAR));
        }

        // A collection class that customizes a method the loop below does without keeps Laravel's path.
        $class = static::class;
        if ($class !== self::class && ! (static::$defaultFiltering[$class] ??= static::inheritsCollectionMethods($class, [
            'filter', 'reject', 'useAsCallable', 'valueRetriever',
        ]))) {
            return $this->uniqueFromTrait($key, $strict);
        }

        $callback = is_null($key) ? null : $this->valueRetriever($key);
        $unique = $integers = $strings = $seen = $others = [];
        $exact = true;

        // Unlike Laravel, ids are looked up as array keys wherever PHP compares them exactly, so the cost does
        // not grow with the square of the item count. LazyCollection::unique() holds the same loop.
        // Known difference: an item held by PHP reference is copied into the result, where filter() kept the reference.
        foreach ($this->items as $itemKey => $item) {
            $id = $callback === null ? $item : $callback($item, $itemKey);

            if ($strict) {
                // Integers and strings have a lookup each, so that 1 and '1' stay distinct.
                if (is_int($id)) {
                    if (isset($integers[$id])) {
                        continue;
                    }

                    $integers[$id] = true;
                } elseif (is_string($id)) {
                    if (isset($strings[$id])) {
                        continue;
                    }

                    $strings[$id] = true;
                } elseif (in_array($id, $others, true)) {
                    continue;
                } else {
                    $others[] = $id;
                }
            } elseif ($exact && (
                is_int($id)
                || (is_string($id) && (! is_numeric($id) || (is_int($number = $id + 0) && (string) $number === $id)))
            )) {
                // An integer, an integer string or a string that is not numeric equals only itself, except
                // that 1 equals '1', and those two are one array key.
                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = $id;
            } else {
                // Any other id, such as null, a float or a decimal string, can equal several different ids,
                // so no lookup is exact for it. From here on every id is compared with each id kept so far,
                // as Laravel does. The lookup held those in their original form: '0' is not equal to null.
                if ($exact) {
                    $others = array_values($seen);
                    $seen = [];
                    $exact = false;
                }

                if (in_array($id, $others)) {
                    continue;
                }

                $others[] = $id;
            }

            $unique[$itemKey] = $item;
        }

        return $this->newInstance($unique);
    }

    /**
     * Reset the keys on the underlying array.
     *
     * @return static<int, TValue>
     */
    public function values(): static
    {
        return $this->newInstance(array_values($this->items));
    }

    /**
     * Zip the collection together with one or more arrays.
     *
     * e.g. new Collection([1, 2, 3])->zip([4, 5, 6]);
     *      => [[1, 4], [2, 5], [3, 6]]
     *
     * @template TZipValue
     *
     * @param Arrayable<array<array-key, TZipValue>>|iterable<array-key, TZipValue> ...$items
     * @return static<int, static<int, null|TValue|TZipValue>>
     */
    public function zip(Arrayable|iterable ...$items): Collection
    {
        $arrays = [];

        foreach ($items as $input) {
            $arrays[] = $this->getArrayableValues($input);
        }

        /** @var array<int, static<int, null|TValue|TZipValue>> $rows */
        $rows = array_map(fn (...$values) => $this->newInstance($values), $this->items, ...$arrays);

        return $this->newInstance($rows);
    }

    /**
     * Pad collection to the specified length with a value.
     *
     * @template TPadValue
     *
     * @param TPadValue $value
     * @return static<int|TKey, TPadValue|TValue>
     */
    public function pad(int $size, mixed $value): Collection
    {
        return $this->newInstance(array_pad($this->items, $size, $value));
    }

    /**
     * Get an iterator for the items.
     *
     * @return ArrayIterator<TKey, TValue>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    /**
     * Count the number of items in the collection.
     *
     * @return int<0, max>
     */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * Count the number of items in the collection by a field or using a callback.
     *
     * @return static<array-key, int>
     */
    #[Override]
    public function countBy(callable|int|string|null $countBy = null): Collection
    {
        return $this->newInstance($this->lazy()->countBy($countBy)->all());
    }

    /**
     * Add an item to the collection.
     *
     * @param TValue $item
     * @return $this
     *
     * @phpstan-this-out static<TKey|int, TValue>
     */
    public function add(mixed $item): static
    {
        // @phpstan-ignore assign.propertyType (the property keeps the original key type inside the mutator)
        $this->items[] = $item;

        return $this;
    }

    /**
     * Get a base Support collection instance from this collection.
     *
     * @return Collection<TKey, TValue>
     */
    public function toBase(): Collection
    {
        return new self($this);
    }

    /**
     * Get the collection of items as a plain array.
     *
     * @return array<TKey, mixed>
     */
    public function toArray(): array
    {
        // Unlike Laravel, the items are converted without mapping them into a second collection first.
        return array_map(static fn ($value) => $value instanceof Arrayable ? $value->toArray() : $value, $this->all());
    }

    /**
     * Determine if an item exists at an offset.
     *
     * @param TKey $offset
     */
    public function offsetExists($offset): bool
    {
        return isset($this->items[$offset]);
    }

    /**
     * Get an item at a given offset.
     *
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet($offset): mixed
    {
        return $this->items[$offset];
    }

    /**
     * Set the item at a given offset.
     *
     * @param null|TKey $offset
     * @param TValue $value
     */
    public function offsetSet($offset, $value): void
    {
        if (is_null($offset)) {
            // @phpstan-ignore assign.propertyType (the property keeps the original key type inside the mutator)
            $this->items[] = $value;
        } else {
            $this->items[$offset] = $value;
        }
    }

    /**
     * Unset the item at a given offset.
     *
     * @param TKey $offset
     */
    public function offsetUnset($offset): void
    {
        unset($this->items[$offset]);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
        static::flushProxies();
        static::flushResolvedResources();
        static::$defaultFiltering = [];
        static::$defaultMapping = [];
    }
}
