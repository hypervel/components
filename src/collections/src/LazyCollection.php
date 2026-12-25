<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ArgumentCountError;
use ArrayAccess;
use ArrayIterator;
use BackedEnum;
use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Generator;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\CanBeEscapedWhenCastToString;
use Hypervel\Support\Traits\EnumeratesValues;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use Iterator;
use IteratorAggregate;
use IteratorIterator;
use Override;
use ReflectionMethod;
use SortDirection;
use stdClass;
use Stringable as BaseStringable;
use Traversable;
use UnitEnum;
use ValueError;

use function abs;
use function array_all;
use function array_combine;
use function array_fill_keys;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace;
use function array_slice;
use function array_values;
use function ceil;
use function class_exists;
use function count;
use function explode;
use function func_get_args;
use function func_num_args;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_float;
use function is_infinite;
use function is_int;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function is_subclass_of;
use function iterator_count;
use function iterator_to_array;
use function key;
use function method_exists;
use function microtime;
use function min;
use function reset;
use function time;
use function usleep;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 *
 * @implements Enumerable<TKey, TValue>
 */
class LazyCollection implements CanBeEscapedWhenCastToString, Enumerable, Transient
{
    /**
     * @use EnumeratesValues<TKey, TValue>
     */
    use EnumeratesValues;

    use Macroable;

    /**
     * The source from which to generate items.
     *
     * @var array<TKey, TValue>|(Closure(): iterable<TKey, TValue>)|self<TKey, TValue>
     */
    public Closure|self|array $source;

    /**
     * Whether each lazy collection class inherits the value retriever unique() does without.
     *
     * @var array<class-string<self<*, *>>, bool>
     */
    protected static array $defaultValueRetrieval = [];

    /**
     * Create a new lazy collection instance.
     *
     * @template TObject of object = object
     *
     * @param null|Arrayable<array<TKey, TValue>>|(Closure(): iterable<TKey, TValue>)|iterable<TKey, TValue>|scalar|self<TKey, TValue>|TObject $source
     *
     * @throws InvalidArgumentException
     */
    public function __construct(mixed $source = null)
    {
        if ($source instanceof Closure || $source instanceof self) {
            $this->source = $source;
        } elseif (is_null($source)) {
            $this->source = static::empty();
        } elseif ($source instanceof Generator) {
            throw new InvalidArgumentException(
                'Generators should not be passed directly to LazyCollection. Instead, pass a generator function.'
            );
        } else {
            $this->source = $this->getArrayableItems($source);
        }
    }

    /**
     * Create a new instance of the collection.
     *
     * @template TNewKey of array-key = int
     * @template TNewValue = mixed
     *
     * @param null|array<TNewKey, TNewValue>|Arrayable<array<TNewKey, TNewValue>>|(Closure(): iterable<TNewKey, TNewValue>)|iterable<TNewKey, TNewValue>|self<TNewKey, TNewValue> $items
     * @return static<TNewKey, TNewValue>
     */
    protected function newInstance(mixed $items = []): static
    {
        return new static($items);
    }

    /**
     * Create a new collection instance if the value isn't one already.
     *
     * @template TMakeKey of array-key = array-key
     * @template TMakeValue = mixed
     * @template TObject of object = object
     *
     * @param null|Arrayable<array<TMakeKey, TMakeValue>>|(Closure(): iterable<TMakeKey, TMakeValue>)|iterable<TMakeKey, TMakeValue>|scalar|self<TMakeKey, TMakeValue>|TObject $items
     * @return static<TMakeKey, TMakeValue>
     */
    public static function make(mixed $items = [], mixed ...$args): static
    {
        return new static($items, ...$args);
    }

    /**
     * Create a collection with the given range.
     *
     * @return ($step is 0 ? never : static<int, int>)
     *
     * @throws InvalidArgumentException
     */
    public static function range(int $from, int $to, int $step = 1, mixed ...$args): static
    {
        if ($step === 0) {
            throw new InvalidArgumentException('Step value cannot be zero.');
        }

        return new static(function () use ($from, $to, $step) {
            if ($from <= $to) {
                for (; $from <= $to; $from += abs($step)) {
                    yield $from;
                }
            } else {
                for (; $from >= $to; $from -= abs($step)) {
                    yield $from;
                }
            }
        }, ...$args);
    }

    /**
     * Create a new collection by invoking the callback a given amount of times.
     *
     * @template TTimesValue
     *
     * @param null|(callable(int): TTimesValue) $callback
     * @return ($callback is null ? static<int, int> : static<int, TTimesValue>)
     */
    public static function times(int|float $number, ?callable $callback = null, mixed ...$args): static
    {
        if ($number < 1) {
            return new static([], ...$args);
        }

        $collection = new static(function () use ($number) {
            if (is_infinite($number)) {
                for ($i = 1;; ++$i) {
                    yield $i;
                }
            }

            for ($i = 1; $i <= $number; ++$i) {
                yield $i;
            }
        }, ...$args);

        return $callback === null ? $collection : $collection->map($callback);
    }

    /**
     * Get all items in the enumerable.
     *
     * @return array<TKey, TValue>
     */
    public function all(): array
    {
        if (is_array($this->source)) {
            return $this->source;
        }

        return iterator_to_array($this->getIterator());
    }

    /**
     * Eager load all items into a new lazy collection backed by an array.
     *
     * @return static<TKey, TValue>
     */
    public function eager(): static
    {
        return $this->newInstance($this->all());
    }

    /**
     * Cache values as they're enumerated.
     *
     * @return static<TKey, TValue>
     */
    public function remember(): static
    {
        $iterator = $this->getIterator();

        $iteratorIndex = 0;

        $cache = [];

        return $this->newInstance(function () use ($iterator, &$iteratorIndex, &$cache) {
            for ($index = 0; true; ++$index) {
                if (array_key_exists($index, $cache)) {
                    yield $cache[$index][0] => $cache[$index][1];

                    continue;
                }

                if ($iteratorIndex < $index) {
                    $iterator->next();

                    ++$iteratorIndex;
                }

                if (! $iterator->valid()) {
                    break;
                }

                $cache[$index] = [$iterator->key(), $iterator->current()];

                yield $cache[$index][0] => $cache[$index][1];
            }
        });
    }

    /**
     * Get the median of a given key.
     *
     * @param null|array<array-key, int|string>|int|string $key
     */
    public function median(string|int|array|null $key = null): float|int|null
    {
        return (new Collection($this->bufferValues()))->median($key);
    }

    /**
     * Get the mode of a given key.
     *
     * @param null|array<int|string>|int|string $key
     * @return null|array<int, float|int|string>
     */
    public function mode(string|int|array|null $key = null): ?array
    {
        return (new Collection($this->bufferValues()))->mode($key);
    }

    /**
     * Collapse the collection of items into a single array.
     *
     * @return static<int, mixed>
     */
    public function collapse(): static
    {
        return $this->newInstance(function () {
            foreach ($this as $values) {
                if (is_array($values) || $values instanceof Enumerable) {
                    foreach ($values as $value) {
                        yield $value;
                    }
                }
            }
        });
    }

    /**
     * Collapse the collection of items into a single array while preserving its keys.
     *
     * @return static<array-key, mixed>
     */
    public function collapseWithKeys(): static
    {
        return $this->newInstance(function () {
            foreach ($this as $values) {
                if (is_array($values) || $values instanceof Enumerable) {
                    foreach ($values as $key => $value) {
                        yield $key => $value;
                    }
                }
            }
        });
    }

    /**
     * Determine if an item exists in the enumerable.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     */
    public function contains(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        if (func_num_args() === 1 && $this->useAsCallable($key)) {
            $placeholder = new stdClass;

            /** @var callable(TValue, TKey): bool $key */
            return $this->first($key, $placeholder) !== $placeholder;
        }

        if (func_num_args() === 1) {
            $needle = $key;

            foreach ($this as $value) {
                if ($value == $needle) {
                    return true;
                }
            }

            return false;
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
            $placeholder = new stdClass;

            /** @var callable(TValue, TKey): bool $key */
            return $this->first($key, $placeholder) !== $placeholder;
        }

        foreach ($this as $item) {
            if ($item === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if an item is not contained in the enumerable.
     */
    public function doesntContain(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        return ! $this->contains(...func_get_args());
    }

    /**
     * Cross join with the given lists, returning all possible permutations.
     *
     * @TODO Remove repeated generic tags once PHPStan correctly inherits method templates.
     * @template TCrossJoinValue
     *
     * @param Arrayable<array<array-key, TCrossJoinValue>>|iterable<array-key, TCrossJoinValue> ...$arrays
     * @return static<int, array<array-key, TCrossJoinValue|TValue>>
     */
    #[Override]
    public function crossJoin(Arrayable|iterable ...$arrays): static
    {
        // @phpstan-ignore return.type (passthru loses generic type info)
        return $this->passthruValues(fn (Collection $values) => $values->crossJoin(...$arrays));
    }

    /**
     * Count the number of items in the collection by a field or using a callback.
     *
     * @return static<array-key, int>
     */
    #[Override]
    public function countBy(callable|int|string|null $countBy = null): static
    {
        $countBy = is_null($countBy)
            ? $this->identity()
            : $this->valueRetriever($countBy);

        return $this->newInstance(function () use ($countBy) {
            $counts = [];

            foreach ($this as $key => $value) {
                $group = enum_value($countBy($value, $key));

                if (empty($counts[$group])) {
                    $counts[$group] = 0;
                }

                ++$counts[$group];
            }

            yield from $counts;
        });
    }

    #[Override]
    public function diff(mixed $items): static
    {
        return $this->passthruItems(fn (Collection $values) => $values->diff($items));
    }

    #[Override]
    public function diffUsing(mixed $items, callable $callback): static
    {
        return $this->passthruItems(fn (Collection $values) => $values->diffUsing($items, $callback));
    }

    #[Override]
    public function diffAssoc(Arrayable|iterable $items): static
    {
        if (is_array($this->source)) {
            return $this->passthru(__FUNCTION__, func_get_args());
        }

        return $this->newInstance(fn () => $this->filterByKeyAndValue($this, $items, keepMatches: false));
    }

    #[Override]
    public function diffAssocUsing(Arrayable|iterable $items, callable $callback): static
    {
        return $this->comparePairsUsing($items, $callback, keepMatches: false);
    }

    #[Override]
    public function diffKeys(Arrayable|iterable $items): static
    {
        if (is_array($this->source)) {
            return $this->passthru(__FUNCTION__, func_get_args());
        }

        return $this->newInstance(function () use ($items) {
            $items = $this->getArrayableItems($items);

            foreach ($this as $key => $value) {
                if (! array_key_exists($key, $items)) {
                    yield $key => $value;
                }
            }
        });
    }

    #[Override]
    public function diffKeysUsing(Arrayable|iterable $items, callable $callback): static
    {
        return $this->newInstance(function () use ($items, $callback) {
            [$values, $keys] = $this->bufferItems();
            $keyed = $keys === null ? $values : array_combine($keys, $values);
            $kept = (new Collection($keyed))->diffKeysUsing($items, $callback)->all();

            if ($keys === null) {
                yield from $kept;

                return;
            }

            foreach ($keys as $position => $key) {
                if (array_key_exists($key, $kept)) {
                    yield $key => $values[$position];
                }
            }
        });
    }

    /**
     * Retrieve duplicate items from the collection.
     */
    #[Override]
    public function duplicates(callable|int|string|null $callback = null, bool $strict = false): static
    {
        // @phpstan-ignore return.type (passthru loses generic type info)
        return $this->passthruItems(function (Collection $items, ?array $keys) use ($callback, $strict) {
            if ($keys !== null && $this->useAsCallable($callback)) {
                /** @var list<TValue> $values */
                $values = $items->all();
                $items = new Collection($this->mapWithOriginalKeys($values, $keys, $callback));
                $callback = null;
            }

            return $items->duplicates($callback, $strict);
        });
    }

    /**
     * Retrieve duplicate items from the collection using strict comparison.
     */
    #[Override]
    public function duplicatesStrict(callable|int|string|null $callback = null): static
    {
        return $this->duplicates($callback, true);
    }

    #[Override]
    public function except(mixed $keys): static
    {
        if (! is_null($keys) && ! is_array($keys) && ! $keys instanceof Enumerable) {
            $keys = func_get_args();
        }

        return $this->newInstance(function () use ($keys) {
            [$items, $itemKeys] = $this->bufferItems();

            if ($keys instanceof Enumerable) {
                $keys = $this->getArrayableValues($keys);
            }

            if ($itemKeys === null) {
                yield from (new Collection($items))->except($keys)->all();

                return;
            }

            $positions = [];

            foreach ($itemKeys as $position => $key) {
                $positions[$key][] = $position;
            }

            foreach ((array) $keys as $key) {
                if (is_float($key) || $key === null) {
                    $key = (string) $key;
                }

                if (isset($positions[$key])) {
                    foreach ($positions[$key] as $position) {
                        unset($items[$position]);
                    }

                    unset($positions[$key]);

                    continue;
                }

                // Apply paths before later exclusions can remove a reference to a shared object.
                $root = explode('.', (string) $key, 2)[0];

                foreach ($positions[$root] ?? [] as $position) {
                    $row = [$root => $items[$position]];
                    Arr::forget($row, $key);
                    $items[$position] = $row[$root];
                }
            }

            yield from static::originalKeys($items, $itemKeys);
        });
    }

    /**
     * Run a filter over each of the items.
     *
     * @param null|(callable(TValue, TKey): bool) $callback
     */
    public function filter(?callable $callback = null): static
    {
        $callback ??= fn ($value) => (bool) $value;

        return $this->newInstance(function () use ($callback) {
            foreach ($this as $key => $value) {
                if ($callback($value, $key)) {
                    yield $key => $value;
                }
            }
        });
    }

    /**
     * Get the first item from the enumerable passing the given truth test.
     *
     * @template TFirstDefault
     *
     * @param null|(callable(TValue, TKey): bool) $callback
     * @param (Closure(): TFirstDefault)|TFirstDefault $default
     * @return TFirstDefault|TValue
     */
    public function first(?callable $callback = null, mixed $default = null): mixed
    {
        $iterator = $this->getIterator();

        if (is_null($callback)) {
            if (! $iterator->valid()) {
                return value($default);
            }

            return $iterator->current();
        }

        foreach ($iterator as $key => $value) {
            if ($callback($value, $key)) {
                return $value;
            }
        }

        return value($default);
    }

    /**
     * Get a flattened list of the items in the collection.
     *
     * @return static<int, mixed>
     */
    public function flatten(int|float $depth = INF): static
    {
        $instance = $this->newInstance(function () use ($depth) {
            foreach ($this as $item) {
                if (! is_array($item) && ! $item instanceof Enumerable) {
                    yield $item;
                } elseif ((float) $depth === 1.0) {
                    yield from $item;
                } else {
                    yield from $this->newInstance($item)->flatten($depth - 1);
                }
            }
        });

        return $instance->values();
    }

    /**
     * Flip the items in the collection.
     *
     * @return static<array-key, TKey>
     */
    public function flip(): static
    {
        return $this->newInstance(function () {
            foreach ($this as $key => $value) {
                if (is_string($value) || is_int($value)) {
                    yield $value => $key;
                }
            }
        });
    }

    /**
     * Get an item by key.
     *
     * @template TGetDefault
     *
     * @param null|TKey $key
     * @param (Closure(): TGetDefault)|TGetDefault $default
     * @return TGetDefault|TValue
     */
    public function get(mixed $key, mixed $default = null): mixed
    {
        if (is_null($key)) {
            return value($default);
        }

        $lookup = $this->keyLookup([$key]);

        foreach ($this as $outerKey => $outerValue) {
            if (isset($lookup[$outerKey])) {
                return $outerValue;
            }
        }

        return value($default);
    }

    /**
     * Group an associative array by a field or using a callback.
     *
     * @template TGroupKey of array-key|bool|null|UnitEnum|BaseStringable
     *
     * @param array<array-key, (callable(TValue, TKey): (array<array-key, TGroupKey>|TGroupKey))|int|string>|(callable(TValue, TKey): (array<array-key, TGroupKey>|TGroupKey))|int|string $groupBy
     * @return ($groupBy is array
     *  ? static<array-key, Collection<array-key, mixed>>
     *  : static<
     *      ($groupBy is (int|string)
     *          ? array-key
     *          : (TGroupKey is array-key ? TGroupKey : (TGroupKey is bool ? int : (TGroupKey is (BaseStringable|null) ? string : array-key)))),
     *      Collection<($preserveKeys is true ? TKey : int), TValue>
     *  >)
     */
    #[Override]
    public function groupBy(callable|array|int|string $groupBy, bool $preserveKeys = false): static
    {
        // Collecting the source before grouping would discard items whose keys repeat.
        return $this->newInstance(fn () => $this->groupItems(
            $this->arraySource() ?? $this,
            $groupBy,
            $preserveKeys,
            Collection::make(...),
        )->all());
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
        return $this->newInstance(function () use ($keyBy) {
            $keyBy = $this->valueRetriever($keyBy);

            foreach ($this as $key => $item) {
                /** @var null|array-key|BaseStringable|UnitEnum $resolvedKey */
                $resolvedKey = $keyBy($item, $key);

                if (is_object($resolvedKey) || is_null($resolvedKey)) {
                    $resolvedKey = $resolvedKey instanceof UnitEnum
                        ? enum_value($resolvedKey)
                        : (string) $resolvedKey;
                }

                yield $resolvedKey => $item;
            }
        });
    }

    /**
     * Determine if an item exists in the collection by key.
     */
    public function has(mixed $key): bool
    {
        $keys = $this->keyLookup(is_array($key) ? $key : func_get_args());

        if ($keys === []) {
            return true;
        }

        foreach ($this as $key => $value) {
            unset($keys[$key]);

            if ($keys === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if any of the keys exist in the collection.
     */
    public function hasAny(mixed $key): bool
    {
        $keys = $this->keyLookup(is_array($key) ? $key : func_get_args());

        if ($keys === []) {
            return false;
        }

        foreach ($this as $key => $value) {
            if (array_key_exists($key, $keys)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Index the requested keys using the same offsets as an eager collection.
     *
     * @param array<array-key, mixed> $keys
     * @return array<array-key, true>
     */
    protected function keyLookup(array $keys): array
    {
        $lookup = [];

        foreach ($keys as $key) {
            $lookup[$key ?? ''] = true;
        }

        return $lookup;
    }

    /**
     * Concatenate values of a given key as a string.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $value
     */
    public function implode(callable|int|string|null $value, ?string $glue = null): string
    {
        if (! $this->useAsCallable($value)) {
            return (new Collection($this->bufferValues()))->implode(...func_get_args());
        }

        [$items, $keys] = $this->bufferItems();

        return $keys === null
            ? (new Collection($items))->implode($value, $glue)
            : implode($glue ?? '', $this->mapWithOriginalKeys($items, $keys, $value));
    }

    #[Override]
    public function intersect(mixed $items): static
    {
        return $this->passthruItems(fn (Collection $values) => $values->intersect($items));
    }

    #[Override]
    public function intersectUsing(mixed $items, callable $callback): static
    {
        return $this->passthruItems(fn (Collection $values) => $values->intersectUsing($items, $callback));
    }

    #[Override]
    public function intersectAssoc(mixed $items): static
    {
        if (is_array($this->source)) {
            return $this->passthru(__FUNCTION__, func_get_args());
        }

        return $this->newInstance(fn () => $this->filterByKeyAndValue($this, $items, keepMatches: true));
    }

    #[Override]
    public function intersectAssocUsing(mixed $items, callable $callback): static
    {
        return $this->comparePairsUsing($items, $callback, keepMatches: true);
    }

    #[Override]
    public function intersectByKeys(mixed $items): static
    {
        if (is_array($this->source)) {
            return $this->passthru(__FUNCTION__, func_get_args());
        }

        return $this->newInstance(function () use ($items) {
            $items = $this->getArrayableItems($items);

            foreach ($this as $key => $value) {
                if (array_key_exists($key, $items)) {
                    yield $key => $value;
                }
            }
        });
    }

    /**
     * Determine if the items are empty or not.
     */
    public function isEmpty(): bool
    {
        return ! $this->getIterator()->valid();
    }

    // REMOVED: Laravel's deprecated containsOneItem() and containsManyItems(); use hasSole() and hasMany().

    /**
     * Join all items from the collection using a string. The final items can use a separate glue string.
     */
    public function join(string $glue, string $finalGlue = ''): string
    {
        return (new Collection($this->bufferValues()))->join(...func_get_args());
    }

    /**
     * Get the keys of the collection items.
     *
     * @return static<int, TKey>
     */
    public function keys(): static
    {
        return $this->newInstance(function () {
            foreach ($this as $key => $value) {
                yield $key;
            }
        });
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
        $needle = $placeholder = new stdClass;

        foreach ($this as $key => $value) {
            if (is_null($callback) || $callback($value, $key)) {
                $needle = $value;
            }
        }

        // @phpstan-ignore return.type (the identity check excludes the placeholder)
        return $needle === $placeholder ? value($default) : $needle;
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
    public function pluck(Closure|string|int|array|null $value, Closure|string|int|array|null $key = null): static
    {
        return $this->newInstance(function () use ($value, $key) {
            [$value, $key] = $this->explodePluckParameters($value, $key);

            foreach ($this as $item) {
                $itemValue = $value instanceof Closure
                    ? $value($item)
                    : data_get($item, $value);

                if (is_null($key)) {
                    yield $itemValue;
                } else {
                    $itemKey = $key instanceof Closure
                        ? $key($item)
                        : data_get($item, $key);

                    if (is_object($itemKey) && method_exists($itemKey, '__toString')) {
                        $itemKey = (string) $itemKey;
                    }

                    yield $itemKey => $itemValue;
                }
            }
        });
    }

    /**
     * Run a map over each of the items.
     *
     * @template TMapValue
     *
     * @param callable(TValue, TKey): TMapValue $callback
     * @return static<TKey, TMapValue>
     */
    public function map(callable $callback): static
    {
        return $this->newInstance(function () use ($callback) {
            foreach ($this as $key => $value) {
                yield $key => $callback($value, $key);
            }
        });
    }

    /**
     * Run a map over each nested chunk of items.
     *
     * @return static<TKey, mixed>
     */
    public function mapSpread(callable $callback): static
    {
        return $this->map(function ($chunk, $key) use ($callback) {
            return $callback(...[...$chunk, $key]);
        });
    }

    /**
     * Run a dictionary map over the items.
     *
     * The callback should return an associative array with a single key/value pair.
     *
     * @TODO Remove repeated generic tags once PHPStan correctly inherits method templates.
     * @template TMapToDictionaryKey of array-key
     * @template TMapToDictionaryValue
     *
     * @param callable(TValue, TKey): non-empty-array<TMapToDictionaryKey, TMapToDictionaryValue> $callback
     * @return static<TMapToDictionaryKey, array<int, TMapToDictionaryValue>>
     */
    #[Override]
    public function mapToDictionary(callable $callback): static
    {
        return $this->newInstance(function () use ($callback) {
            $dictionary = [];

            foreach ($this as $key => $item) {
                $pair = $callback($item, is_int($key) ? $key : array_key_first([$key => null]));

                $key = key($pair);

                $value = reset($pair);

                $dictionary[$key][] = $value;
            }

            yield from $dictionary;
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
     * @return static<TMapToGroupsKey, static<int, TMapToGroupsValue>>
     */
    public function mapToGroups(callable $callback): static
    {
        $groups = $this->mapToDictionary($callback);

        return $groups->map($this->make(...));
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
    public function mapWithKeys(callable $callback): static
    {
        return $this->newInstance(function () use ($callback) {
            foreach ($this as $key => $value) {
                yield from $callback($value, $key);
            }
        });
    }

    /**
     * Map a collection and flatten the result by a single level.
     *
     * @template TFlatMapKey of array-key
     * @template TFlatMapValue
     *
     * @param callable(TValue, TKey): (array<TFlatMapKey, TFlatMapValue>|Enumerable<TFlatMapKey, TFlatMapValue>) $callback
     * @return static<int, TFlatMapValue>
     */
    public function flatMap(callable $callback): static
    {
        return $this->map($callback)->collapse();
    }

    /**
     * Map the values into a new class.
     *
     * @template TMapIntoValue
     *
     * @param class-string<TMapIntoValue> $class
     * @return static<TKey, TMapIntoValue>
     */
    public function mapInto(string $class): static
    {
        if (is_subclass_of($class, BackedEnum::class)) {
            return $this->map(fn ($value, $key) => enum_from($class, $value));
        }

        return $this->map(fn ($value, $key) => new $class($value, $key));
    }

    /**
     * Merge the collection with the given items.
     *
     * @TODO Remove repeated generic tags once PHPStan correctly inherits method templates.
     * @template TMergeValue
     *
     * @param Arrayable<array<TKey, TMergeValue>>|iterable<TKey, TMergeValue> $items
     * @return static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TMergeValue|TValue>
     */
    #[Override]
    public function merge(mixed $items): static
    {
        return $this->newInstance(function () use ($items) {
            yield from array_merge($this->getItemsForMerge($this), $this->getItemsForMerge($items));
        });
    }

    /**
     * Recursively merge the collection with the given items.
     *
     * @TODO Remove repeated generic tags once PHPStan correctly inherits method templates.
     * @template TMergeRecursiveValue
     *
     * @param Arrayable<array<TKey, TMergeRecursiveValue>>|iterable<TKey, TMergeRecursiveValue> $items
     * @return static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), (TKey is int ? TMergeRecursiveValue|TValue : array<array-key, mixed>|TMergeRecursiveValue|TValue)>
     */
    #[Override]
    public function mergeRecursive(mixed $items): static
    {
        // @phpstan-ignore return.type (passthru loses generic type info)
        return $this->passthru(__FUNCTION__, func_get_args());
    }

    /**
     * Multiply the items in the collection by the multiplier.
     *
     * @return static<int, TValue>
     */
    public function multiply(int $multiplier): static
    {
        // @phpstan-ignore return.type (passthru loses generic type info)
        return $this->passthruValues(fn (Collection $values) => $values->multiply($multiplier));
    }

    /**
     * Create a collection by using this collection for keys and another for its values.
     *
     * @template TCombineValue = mixed
     *
     * @param Arrayable<array<array-key, TCombineValue>>|(callable(): iterable<array-key, TCombineValue>)|iterable<array-key, TCombineValue> $values
     * @return static<(TValue is array-key ? TValue : array-key), TCombineValue>
     */
    public function combine(Arrayable|iterable|callable $values): static
    {
        return $this->newInstance(function () use ($values) {
            if ($values instanceof Arrayable && ! $values instanceof IteratorAggregate) {
                $values = $values->toArray();
            }

            $values = $this->makeIterator($values);

            $errorMessage = 'Both parameters should have an equal number of elements';

            foreach ($this as $key) {
                if (! $values->valid()) {
                    throw new ValueError($errorMessage);
                }

                yield $key => $values->current();

                $values->next();
            }

            if ($values->valid()) {
                throw new ValueError($errorMessage);
            }
        });
    }

    #[Override]
    public function union(mixed $items): static
    {
        return $this->passthru(__FUNCTION__, func_get_args());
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

        return $this->newInstance(function () use ($step, $offset) {
            $position = 0;

            foreach ($this->slice($offset) as $item) {
                if ($position % $step === 0) {
                    yield $item;
                }

                ++$position;
            }
        });
    }

    /**
     * Get the items with the specified keys.
     *
     * @param null|array<array-key, float|TKey>|Enumerable<array-key, float|TKey>|float|int|string $keys
     */
    public function only(mixed $keys): static
    {
        if ($keys instanceof Enumerable) {
            $keys = $this->getArrayableValues($keys);
        } elseif (! is_null($keys)) {
            $keys = is_array($keys) ? $keys : func_get_args();
        }

        return $this->newInstance(function () use ($keys) {
            if (is_null($keys)) {
                yield from $this;

                return;
            }

            if ($keys === []) {
                return;
            }

            $keys = array_fill_keys($keys, true);

            foreach ($this as $key => $value) {
                if (array_key_exists($key, $keys)) {
                    yield $key => $value;

                    unset($keys[$key]);

                    if (empty($keys)) {
                        break;
                    }
                }
            }
        });
    }

    /**
     * Select specific values from the items within the collection.
     *
     * @param null|array<array-key, array-key|float>|Enumerable<array-key, array-key|float>|float|int|string $keys
     */
    public function select(mixed $keys): static
    {
        if ($keys instanceof Enumerable) {
            $keys = $this->getArrayableValues($keys);
        } elseif (! is_null($keys)) {
            $keys = is_array($keys) ? $keys : func_get_args();
        }

        return $this->newInstance(function () use ($keys) {
            if (is_null($keys)) {
                yield from $this;

                return;
            }

            foreach ($this as $itemKey => $item) {
                $result = [];

                foreach ($keys as $key) {
                    if (is_float($key) || is_null($key)) {
                        $key = (string) $key;
                    }

                    if (Arr::accessible($item) && Arr::exists($item, $key)) {
                        /** @var array<array-key, mixed>|ArrayAccess<array-key, *> $item */
                        $result[$key] = $item[$key];
                    } elseif (is_object($item) && isset($item->{$key})) {
                        $result[$key] = $item->{$key};
                    }
                }

                yield $itemKey => $result;
            }
        });
    }

    /**
     * Partition the collection into two arrays using the given callback or key.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     * @return static<int<0, 1>, static<TKey, TValue>>
     */
    public function partition(mixed $key, mixed $operator = null, mixed $value = null): static
    {
        $callback = func_num_args() === 1
            ? $this->valueRetriever($key)
            : $this->operatorForWhere(...func_get_args());

        [$passed, $failed] = Arr::partition($this->getIterator(), $callback);

        // @phpstan-ignore return.type (returns exactly 2 elements with keys 0,1 but PHPStan infers int)
        return $this->newInstance([$this->newInstance($passed), $this->newInstance($failed)]);
    }

    /**
     * Push all of the given items onto the collection.
     *
     * @template TConcatValue
     *
     * @param iterable<array-key, TConcatValue> $source
     * @return static<int, TConcatValue|TValue>
     */
    public function concat(iterable $source): static
    {
        return $this->newInstance(function () use ($source) {
            yield from $this;
            yield from $source;
        })->values();
    }

    /**
     * Get one or a specified number of items randomly from the collection.
     *
     * @return ($number is null ? TValue : ($preserveKeys is true ? static<TKey, TValue> : static<int, TValue>))
     *
     * @throws InvalidArgumentException
     */
    public function random(callable|int|string|null $number = null, bool $preserveKeys = false): mixed
    {
        if (is_null($number)) {
            return Arr::random($this->bufferValues());
        }

        if (! $preserveKeys && ! $this->useAsCallable($number)) {
            /** @var int|string $number */
            return $this->newInstance(Arr::random($this->bufferValues(), $number));
        }

        [$items, $keys] = $this->bufferItems();

        if ($keys === null) {
            return $this->newInstance((new Collection($items))->random($number, $preserveKeys));
        }

        if ($this->useAsCallable($number)) {
            // The callback receives the keyed collection, as with eager collections.
            $number = $number(new Collection(array_combine($keys, $items)));
        }

        /** @var int|string $number */
        $sample = Arr::random($items, $number, $preserveKeys);

        if (! $preserveKeys) {
            return $this->newInstance($sample);
        }

        return $this->newWindow(
            array_map(fn (int $position) => $keys[$position], array_keys($sample)),
            array_values($sample),
        );
    }

    /**
     * Replace the collection items with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function replace(mixed $items): static
    {
        return $this->newInstance(function () use ($items) {
            $items = $this->getArrayableItems($items);

            foreach ($this as $key => $value) {
                if (array_key_exists($key, $items)) {
                    yield $key => $items[$key];

                    unset($items[$key]);
                } else {
                    yield $key => $value;
                }
            }

            foreach ($items as $key => $value) {
                yield $key => $value;
            }
        });
    }

    #[Override]
    public function replaceRecursive(mixed $items): static
    {
        return $this->passthru(__FUNCTION__, func_get_args());
    }

    #[Override]
    public function reverse(): static
    {
        return $this->passthruItems(fn (Collection $items) => $items->reverse());
    }

    /**
     * Search the collection for a given value and return the corresponding key if successful.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return false|TKey
     */
    public function search(mixed $value, bool $strict = false): mixed
    {
        /** @var (callable(TValue,TKey): bool) $predicate */
        $predicate = $this->useAsCallable($value)
            ? $value
            : function ($item) use ($value, $strict) {
                return $strict ? $item === $value : $item == $value;
            };

        foreach ($this as $key => $item) {
            if ($predicate($item, $key)) {
                return $key;
            }
        }

        return false;
    }

    /**
     * Get the item before the given item.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return null|TValue
     */
    public function before(mixed $value, bool $strict = false): mixed
    {
        $previous = null;

        /** @var (callable(TValue,TKey): bool) $predicate */
        $predicate = $this->useAsCallable($value)
            ? $value
            : function ($item) use ($value, $strict) {
                return $strict ? $item === $value : $item == $value;
            };

        foreach ($this as $key => $item) {
            if ($predicate($item, $key)) {
                return $previous;
            }

            $previous = $item;
        }

        return null;
    }

    /**
     * Get the item after the given item.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return null|TValue
     */
    public function after(mixed $value, bool $strict = false): mixed
    {
        $found = false;

        /** @var (callable(TValue,TKey): bool) $predicate */
        $predicate = $this->useAsCallable($value)
            ? $value
            : function ($item) use ($value, $strict) {
                return $strict ? $item === $value : $item == $value;
            };

        foreach ($this as $key => $item) {
            if ($found) {
                return $item;
            }

            if ($predicate($item, $key)) {
                $found = true;
            }
        }

        return null;
    }

    #[Override]
    public function shuffle(): static
    {
        // @phpstan-ignore return.type (passthru loses generic type info)
        return $this->passthruValues(fn (Collection $values) => $values->shuffle());
    }

    /**
     * Create chunks representing a "sliding window" view of the items in the collection.
     *
     * @param positive-int $size
     * @param positive-int $step
     * @return static<int, static>
     *
     * @throws InvalidArgumentException
     */
    public function sliding(int $size = 2, int $step = 1): static
    {
        if ($size < 1) {
            throw new InvalidArgumentException('Size value must be at least 1.');
        }
        if ($step < 1) {
            throw new InvalidArgumentException('Step value must be at least 1.');
        }

        return $this->newInstance(function () use ($size, $step) {
            $iterator = $this->getIterator();

            // Count items rather than keys, since lazy sources may repeat keys.
            $keys = [];
            $values = [];

            while ($iterator->valid()) {
                $key = $iterator->key();
                $keys[] = is_int($key) ? $key : array_key_first([$key => null]);
                $values[] = $iterator->current();

                if (count($keys) === $size) {
                    yield $this->newWindow($keys, $values);

                    $keys = array_slice($keys, $step);
                    $values = array_slice($values, $step);

                    // If the $step between chunks is bigger than each chunk's $size
                    // we will skip the extra items (which should never be in any
                    // chunk) before we continue to the next chunk in the loop.
                    if ($step > $size) {
                        $skip = $step - $size;

                        for ($i = 0; $i < $skip && $iterator->valid(); ++$i) {
                            $iterator->next();
                        }
                    }
                }

                $iterator->next();
            }
        });
    }

    /**
     * Skip the first {$count} items.
     */
    public function skip(int $count): static
    {
        return $this->newInstance(function () use ($count) {
            $iterator = $this->getIterator();

            while ($iterator->valid() && $count--) {
                $iterator->next();
            }

            while ($iterator->valid()) {
                yield $iterator->key() => $iterator->current();

                $iterator->next();
            }
        });
    }

    /**
     * Skip items in the collection until the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     */
    public function skipUntil(mixed $value): static
    {
        $callback = $this->useAsCallable($value) ? $value : $this->equality($value);

        return $this->skipWhile($this->negate($callback(...)));
    }

    /**
     * Skip items in the collection while the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     */
    public function skipWhile(mixed $value): static
    {
        $callback = $this->useAsCallable($value) ? $value : $this->equality($value);

        return $this->newInstance(function () use ($callback) {
            $iterator = $this->getIterator();

            while ($iterator->valid() && $callback($iterator->current(), $iterator->key())) {
                $iterator->next();
            }

            while ($iterator->valid()) {
                yield $iterator->key() => $iterator->current();

                $iterator->next();
            }
        });
    }

    #[Override]
    public function slice(int $offset, ?int $length = null): static
    {
        if ($offset < 0 || $length < 0) {
            return $this->passthruItems(fn (Collection $items) => $items->slice($offset, $length));
        }

        $instance = $this->skip($offset);

        return is_null($length) ? $instance : $instance->take($length);
    }

    /**
     * Split a collection into a certain number of groups.
     *
     * @return ($numberOfGroups is positive-int ? static<int, Collection<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TValue>> : never)
     *
     * @throws InvalidArgumentException
     */
    #[Override]
    public function split(int $numberOfGroups): static
    {
        if ($numberOfGroups < 1) {
            throw new InvalidArgumentException('Number of groups must be at least 1.');
        }

        return $this->newInstance(function () use ($numberOfGroups) {
            [$items, $keys] = $this->bufferItems();

            if ($keys === null) {
                yield from (new Collection($items))->split($numberOfGroups);

                return;
            }

            // Size the groups by every item, as Collection::split() does. A repeated string key inside one
            // eager group still collapses there.
            $count = count($items);
            $groupSize = intdiv($count, $numberOfGroups);
            $remain = $count % $numberOfGroups;
            $position = 0;

            for ($index = 0; $index < $numberOfGroups && $position < $count; ++$index) {
                $end = $position + $groupSize + ($index < $remain ? 1 : 0);
                $group = [];

                for (; $position < $end; ++$position) {
                    if (is_int($keys[$position])) {
                        $group[] = $items[$position];
                    } else {
                        $group[$keys[$position]] = $items[$position];
                    }
                }

                yield new Collection($group);
            }
        });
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

        return $this
            ->unless($filter === null)
            ->filter($filter)
            ->take(2)
            ->values()
            ->collect()
            ->sole();
    }

    /**
     * Determine if the collection contains a single item or a single item matching the given criteria.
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
            ->take(2)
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

        return $this
            ->unless($filter === null)
            ->filter($filter)
            ->take(1)
            ->collect()
            ->firstOrFail();
    }

    /**
     * Chunk the collection into chunks of the given size.
     *
     * @return ($preserveKeys is true ? static<int, static> : static<int, static<int, TValue>>)
     */
    public function chunk(int $size, bool $preserveKeys = true): static
    {
        if ($size <= 0) {
            return static::empty();
        }

        return $this->newInstance(function () use ($size, $preserveKeys) {
            $iterator = $this->getIterator();

            while ($iterator->valid()) {
                // Count items rather than keys, since lazy sources may repeat keys.
                $keys = [];
                $values = [];

                while (true) {
                    if ($preserveKeys) {
                        $key = $iterator->key();
                        $keys[] = is_int($key) ? $key : array_key_first([$key => null]);
                    }

                    $values[] = $iterator->current();

                    if (count($values) === $size) {
                        break;
                    }

                    $iterator->next();

                    if (! $iterator->valid()) {
                        break;
                    }
                }

                yield $preserveKeys ? $this->newWindow($keys, $values) : $this->newInstance($values);

                $iterator->next();
            }
        });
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
     * Chunk the collection into chunks with a callback.
     *
     * @param callable(TValue, TKey, Collection<TKey, TValue>): bool $callback
     * @return static<int, static<TKey, TValue>>
     */
    public function chunkWhile(callable $callback): static
    {
        return $this->newInstance(function () use ($callback) {
            $iterator = $this->getIterator();

            $mayRepeatKeys = $this->mayRepeatKeys($this);
            /** @var Collection<TKey, TValue> $chunk */
            $chunk = new Collection;
            $positions = $displaced = $deletedBefore = [];
            $position = 0;

            while ($iterator->valid()) {
                $key = $iterator->key();
                $value = $iterator->current();

                if ($position > 0 && ! $callback($value, $key, $chunk)) {
                    yield $this->chunkWhileWindow($chunk->all(), $positions, $displaced, $deletedBefore);

                    /** @var Collection<TKey, TValue> $chunk */
                    $chunk = new Collection;
                    $positions = $displaced = $deletedBefore = [];
                    $position = 0;
                }

                if ($mayRepeatKeys) {
                    if (isset($positions[$key])) {
                        if (array_key_exists($key, $chunk->all())) {
                            // The predicate can edit a value before a later row displaces it.
                            $displaced[$positions[$key]] = [is_int($key) ? $key : array_key_first([$key => null]), $chunk[$key]];
                            $chunk->offsetUnset($key);
                        } else {
                            $deletedBefore[$key] = $position;
                        }
                    }

                    $positions[$key] = $position;
                }

                $chunk->put($key, $value);
                ++$position;

                $iterator->next();
            }

            if ($chunk->isNotEmpty()) {
                yield $this->chunkWhileWindow($chunk->all(), $positions, $displaced, $deletedBefore);
            }
        });
    }

    /**
     * Put displaced rows back in source order around the callback's final chunk.
     *
     * @param array<array-key, TValue> $items
     * @param array<array-key, int> $positions
     * @param array<int, array{array-key, TValue}> $displaced
     * @param array<array-key, int> $deletedBefore
     */
    protected function chunkWhileWindow(array $items, array $positions, array $displaced, array $deletedBefore): static
    {
        if ($displaced === []) {
            return $this->newInstance($items);
        }

        return $this->newInstance(static function () use ($items, $positions, $displaced, $deletedBefore) {
            $position = 0;

            foreach ($items as $key => $value) {
                $last = $positions[$key] ?? 0;

                for (; $position < $last; ++$position) {
                    if (isset($displaced[$position])) {
                        [$oldKey, $oldValue] = $displaced[$position];

                        if (array_key_exists($oldKey, $items) && $position >= ($deletedBefore[$oldKey] ?? 0)) {
                            yield $oldKey => $oldValue;
                        }
                    }
                }

                yield $key => $value;
            }
        });
    }

    #[Override]
    public function sort(callable|int|null $callback = null): static
    {
        return $this->passthruItems(fn (Collection $items) => $items->sort($callback));
    }

    #[Override]
    public function sortDesc(int $options = SORT_REGULAR): static
    {
        return $this->passthruItems(fn (Collection $items) => $items->sortDesc($options));
    }

    #[Override]
    public function sortBy(callable|array|int|string $callback, int $options = SORT_REGULAR, SortDirection|bool $descending = false): static
    {
        return $this->passthruItems(fn (Collection $items, ?array $keys) => $items->sortBy($this->withOriginalKeys($callback, $keys), $options, $descending));
    }

    #[Override]
    public function sortByDesc(callable|array|int|string $callback, int $options = SORT_REGULAR): static
    {
        return $this->passthruItems(fn (Collection $items, ?array $keys) => $items->sortByDesc($this->withOriginalKeys($callback, $keys), $options));
    }

    #[Override]
    public function sortKeys(int $options = SORT_REGULAR, SortDirection|bool $descending = false): static
    {
        return $this->passthruItems(function (Collection $items, ?array $keys) use ($options, $descending) {
            if ($keys === null) {
                return $items->sortKeys($options, $descending);
            }

            $keys = new Collection($keys);

            $sorted = match ($descending) {
                false, SortDirection::Ascending => $keys->sort($options),
                true, SortDirection::Descending => $keys->sortDesc($options),
            };

            // Sort the keys with their positions, then put each position's value back in that order.
            /** @var array<int, TValue> $values */
            $values = array_replace($sorted->all(), $items->all());

            return new Collection($values);
        });
    }

    #[Override]
    public function sortKeysDesc(int $options = SORT_REGULAR): static
    {
        return $this->sortKeys($options, SortDirection::Descending);
    }

    #[Override]
    public function sortKeysUsing(callable $callback): static
    {
        return $this->passthruItems(function (Collection $items, ?array $keys) use ($callback) {
            if ($keys === null) {
                /** @var Collection<TKey, TValue> $items */
                return $items->sortKeysUsing($callback);
            }

            /** @var array<int, TValue> $values */
            $values = array_replace((new Collection($keys))->sort($callback)->all(), $items->all());

            return new Collection($values);
        });
    }

    /**
     * Take the first or last {$limit} items.
     *
     * @return static<TKey, TValue>
     */
    public function take(int $limit): static
    {
        if ($limit < 0) {
            return $this->newInstance(function () use ($limit) {
                $limit = abs($limit);
                $ringBuffer = [];
                $position = 0;

                foreach ($this as $key => $value) {
                    $ringBuffer[$position] = [$key, $value];
                    $position = ($position + 1) % $limit;
                }

                $ringBufferCount = count($ringBuffer);

                for ($i = 0, $end = min($limit, $ringBufferCount); $i < $end; ++$i) {
                    $pointer = $ringBufferCount < $limit ? $i : ($position + $i) % $limit;
                    yield $ringBuffer[$pointer][0] => $ringBuffer[$pointer][1];
                }
            });
        }

        return $this->newInstance(function () use ($limit) {
            $iterator = $this->getIterator();

            while ($limit--) {
                if (! $iterator->valid()) {
                    break;
                }

                yield $iterator->key() => $iterator->current();

                if ($limit) {
                    $iterator->next();
                }
            }
        });
    }

    /**
     * Take items in the collection until the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     * @return static<TKey, TValue>
     */
    public function takeUntil(mixed $value): static
    {
        /** @var callable(TValue, TKey): bool $callback */
        $callback = $this->useAsCallable($value) ? $value : $this->equality($value);

        return $this->newInstance(function () use ($callback) {
            foreach ($this as $key => $item) {
                if ($callback($item, $key)) {
                    break;
                }

                yield $key => $item;
            }
        });
    }

    /**
     * Take items in the collection until a given point in time, with an optional callback on timeout.
     *
     * @param null|callable(null|TValue, null|TKey): mixed $callback
     * @return static<TKey, TValue>
     */
    public function takeUntilTimeout(DateTimeInterface $timeout, ?callable $callback = null): static
    {
        $timeout = $timeout->getTimestamp();

        return $this->newInstance(function () use ($timeout, $callback) {
            if ($this->now() >= $timeout) {
                if ($callback) {
                    $callback(null, null);
                }

                return;
            }

            foreach ($this as $key => $value) {
                yield $key => $value;

                if ($this->now() >= $timeout) {
                    if ($callback) {
                        $callback($value, $key);
                    }

                    break;
                }
            }
        });
    }

    /**
     * Take items in the collection while the given condition is met.
     *
     * @param callable(TValue,TKey): bool|TValue $value
     * @return static<TKey, TValue>
     */
    public function takeWhile(mixed $value): static
    {
        /** @var callable(TValue, TKey): bool $callback */
        $callback = $this->useAsCallable($value) ? $value : $this->equality($value);

        return $this->takeUntil(fn ($item, $key) => ! $callback($item, $key));
    }

    /**
     * Pass each item in the collection to the given callback, lazily.
     *
     * @param callable(TValue, TKey): mixed $callback
     * @return static<TKey, TValue>
     */
    public function tapEach(callable $callback): static
    {
        return $this->newInstance(function () use ($callback) {
            foreach ($this as $key => $value) {
                $callback($value, $key);

                yield $key => $value;
            }
        });
    }

    /**
     * Throttle the values, releasing them at most once per the given seconds.
     *
     * @return static<TKey, TValue>
     */
    public function throttle(float $seconds): static
    {
        return $this->newInstance(function () use ($seconds) {
            $microseconds = $seconds * 1_000_000;

            foreach ($this as $key => $value) {
                $fetchedAt = $this->preciseNow();

                yield $key => $value;

                $sleep = $microseconds - ($this->preciseNow() - $fetchedAt);

                $this->usleep((int) $sleep);
            }
        });
    }

    /**
     * Flatten a multi-dimensional associative array with dots.
     */
    #[Override]
    public function dot(int|float $depth = INF): static
    {
        return $this->passthru(__FUNCTION__, [$depth]);
    }

    #[Override]
    public function undot(): static
    {
        return $this->passthru(__FUNCTION__, []);
    }

    /**
     * Return only unique items from the collection array.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $key
     * @return static<TKey, TValue>
     */
    public function unique(callable|int|string|null $key = null, bool $strict = false): static
    {
        // Without a key each item is its own id. A class that customizes the retriever still has it called.
        $callback = is_null($key) && (static::$defaultValueRetrieval[static::class] ??= array_all(
            ['useAsCallable', 'valueRetriever'],
            static fn (string $method): bool => (new ReflectionMethod(static::class, $method))->class === self::class,
        )) ? null : $this->valueRetriever($key);

        return $this->newInstance(function () use ($callback, $strict) {
            $integers = $strings = $seen = $others = [];
            $exact = true;

            // The same loop as Collection::unique(), which explains each branch.
            foreach ($this as $itemKey => $item) {
                $id = $callback === null ? $item : $callback($item, $itemKey);

                if ($strict) {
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
                    if (isset($seen[$id])) {
                        continue;
                    }

                    $seen[$id] = $id;
                } else {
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

                yield $itemKey => $item;
            }
        });
    }

    /**
     * Reset the keys on the underlying array.
     *
     * @return static<int, TValue>
     */
    public function values(): static
    {
        return $this->newInstance(function () {
            foreach ($this as $item) {
                yield $item;
            }
        });
    }

    /**
     * Run the given callback every time the interval has passed.
     *
     * @return static<TKey, TValue>
     */
    public function withHeartbeat(DateInterval|int $interval, callable $callback): static
    {
        $seconds = is_int($interval) ? $interval : $this->intervalSeconds($interval);

        return $this->newInstance(function () use ($seconds, $callback) {
            $start = $this->now();

            foreach ($this as $key => $value) {
                $now = $this->now();

                if (($now - $start) >= $seconds) {
                    $callback();

                    $start = $now;
                }

                yield $key => $value;
            }
        });
    }

    /**
     * Get the total seconds from the given interval.
     */
    protected function intervalSeconds(DateInterval $interval): int
    {
        $start = new DateTimeImmutable;

        return $start->add($interval)->getTimestamp() - $start->getTimestamp();
    }

    /**
     * Zip the collection together with one or more arrays.
     *
     * e.g. new LazyCollection([1, 2, 3])->zip([4, 5, 6]);
     *      => [[1, 4], [2, 5], [3, 6]]
     *
     * @template TZipValue
     *
     * @param Arrayable<array<array-key, TZipValue>>|iterable<array-key, TZipValue> ...$items
     * @return static<int, static<int, null|TValue|TZipValue>>
     */
    public function zip(Arrayable|iterable ...$items): static
    {
        return $this->newInstance(function () use ($items) {
            $iterators = (new Collection(array_values($items)))
                ->map(fn ($iterable) => $this->makeIterator(
                    $iterable instanceof Arrayable && ! $iterable instanceof Traversable ? $iterable->toArray() : $iterable
                ))
                ->prepend($this->getIterator());

            while ($iterators->contains->valid()) {
                yield $this->newInstance($iterators->map->current());

                $iterators->each->next();
            }
        });
    }

    /**
     * Pad collection to the specified length with a value.
     *
     * @template TPadValue
     *
     * @param TPadValue $value
     * @return static<int|TKey, TPadValue|TValue>
     */
    #[Override]
    public function pad(int $size, mixed $value): static
    {
        if ($size < 0) {
            return $this->newInstance(function () use ($size, $value) {
                [$items, $keys] = $this->bufferItems();
                $rows = $keys === null ? $items : static::originalKeys($items, $keys);
                $missing = -($size + count($items));

                if ($missing <= 0) {
                    yield from $rows;

                    return;
                }

                for ($i = 0; $i < $missing; ++$i) {
                    yield $value;
                }

                // Left padding renumbers integer keys and keeps string keys.
                foreach ($rows as $key => $item) {
                    if (is_int($key)) {
                        yield $item;
                    } else {
                        yield $key => $item;
                    }
                }
            });
        }

        return $this->newInstance(function () use ($size, $value) {
            $iterator = $this->getIterator();
            // A caller-owned iterator can change size between yields. Only our array snapshot has a fixed count.
            $source = $this->arraySource();
            $knownCount = $source === null ? null : count($source);

            if ($knownCount !== null && $knownCount >= $size) {
                yield from $iterator;

                return;
            }

            $remaining = $size;
            $nextIndex = 0;
            $bufferedKeys = $bufferedItems = [];

            foreach ($iterator as $key => $item) {
                if (--$remaining <= 0) {
                    if ($bufferedItems !== []) {
                        yield from static::originalKeys($bufferedItems, $bufferedKeys);
                        $bufferedKeys = $bufferedItems = [];
                    }

                    yield $key => $item;
                    continue;
                }

                // array_pad() renumbers integer keys only when padding is needed.
                // Stream until the first key whose output depends on the final count.
                if ($bufferedItems === []) {
                    if ($key === $nextIndex) {
                        ++$nextIndex;
                        yield $key => $item;
                        continue;
                    }

                    if (! is_int($key) && ! is_int(array_key_first([$key => null]))) {
                        yield $key => $item;
                        continue;
                    }

                    if ($knownCount !== null) {
                        yield $nextIndex++ => $item;
                        continue;
                    }
                }

                $bufferedKeys[] = $key;
                $bufferedItems[] = $item;
            }

            foreach ($bufferedItems as $position => $item) {
                $key = $bufferedKeys[$position];

                if (is_int($key) || is_int(array_key_first([$key => null]))) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
            }

            while ($remaining-- > 0) {
                yield $value;
            }
        });
    }

    /**
     * Get the values iterator.
     *
     * @return Iterator<TKey, TValue>
     */
    public function getIterator(): Iterator
    {
        return $this->makeIterator($this->source);
    }

    /**
     * Count the number of items in the collection.
     */
    public function count(): int
    {
        if (is_array($this->source)) {
            return count($this->source);
        }

        return iterator_count($this->getIterator());
    }

    /**
     * Make an iterator from the given source.
     *
     * @template TIteratorKey of array-key
     * @template TIteratorValue
     *
     * @param (callable(): mixed)|iterable<TIteratorKey, TIteratorValue> $source
     * @return Iterator<TIteratorKey, TIteratorValue>
     */
    protected function makeIterator(iterable|callable $source): Iterator
    {
        if ($source instanceof Traversable) {
            /** @var Traversable<TIteratorKey, TIteratorValue> $iterator */
            $iterator = $source instanceof IteratorAggregate ? $source->getIterator() : $source;

            return $iterator instanceof Iterator ? $iterator : new IteratorIterator($iterator);
        }

        if (is_array($source)) {
            /** @var array<TIteratorKey, TIteratorValue> $source */
            return new ArrayIterator($source);
        }

        // Only callable remains at this point
        $maybeTraversable = $source();

        if ($maybeTraversable instanceof Iterator) {
            return $maybeTraversable;
        }

        if ($maybeTraversable instanceof Traversable) {
            /** @var Traversable<TIteratorKey, TIteratorValue> $maybeTraversable */
            return new IteratorIterator($maybeTraversable);
        }

        return new ArrayIterator(Arr::wrap($maybeTraversable));
    }

    /**
     * Explode the "value" and "key" arguments passed to "pluck".
     *
     * @param null|array<array-key, int|string>|Closure|int|string $value
     * @param null|array<array-key, int|string>|Closure|int|string $key
     * @return array{null|array<array-key, int|string>|Closure|int, null|array<array-key, int|string>|Closure|int}
     */
    protected function explodePluckParameters(Closure|string|int|array|null $value, Closure|string|int|array|null $key): array
    {
        $value = is_string($value) ? explode('.', $value) : $value;

        $key = is_null($key) || is_array($key) || is_int($key) || $key instanceof Closure ? $key : explode('.', $key);

        return [$value, $key];
    }

    /**
     * Pass this lazy collection through a method on the collection class.
     *
     * @param array<mixed> $params
     */
    protected function passthru(string $method, array $params): static
    {
        return $this->newInstance(function () use ($method, $params) {
            yield from $this->collect()->{$method}(...$params);
        });
    }

    /**
     * Get the backing array when direct access preserves the collection's iteration behavior.
     *
     * @return null|array<TKey, TValue>
     */
    protected function arraySource(): ?array
    {
        return $this::class === self::class && is_array($this->source) ? $this->source : null;
    }

    /**
     * Read every item, keeping a keyed array until a key repeats and value and key lists from then on.
     *
     * Lazy sources may yield a key more than once, so a keyed array alone could silently drop items.
     *
     * @return array{array<TKey, TValue>, null}|array{list<TValue>, list<TKey>}
     */
    protected function bufferItems(): array
    {
        $source = $this->arraySource();

        return $source === null ? $this->bufferKeyedItems($this->getIterator()) : [$source, null];
    }

    /**
     * Get every value, keeping values whose keys repeat.
     *
     * @return array<array-key, TValue>
     */
    protected function bufferValues(): array
    {
        return $this->arraySource() ?? iterator_to_array($this->getIterator(), false);
    }

    /**
     * Create a repeatable window from parallel key and value lists.
     *
     * @param list<TKey> $keys
     * @param list<TValue> $values
     * @return static<TKey, TValue>
     */
    protected function newWindow(array $keys, array $values): static
    {
        $items = array_combine($keys, $values);

        if (count($items) === count($values)) {
            return $this->newInstance($items);
        }

        // A static closure keeps only the window's items alive, not the source collection.
        return $this->newInstance(static fn () => static::originalKeys($values, $keys));
    }

    /**
     * Pass every item through a collection operation that keeps or reorders items, restoring their keys.
     *
     * @param Closure(Collection<array-key, TValue>, null|list<TKey>): Collection<array-key, mixed> $operation
     */
    protected function passthruItems(Closure $operation): static
    {
        return $this->newInstance(function () use ($operation) {
            [$items, $keys] = $this->bufferItems();

            $result = $operation(new Collection($items), $keys)->all();

            yield from $keys === null ? $result : static::originalKeys($result, $keys);
        });
    }

    /**
     * Pass every value through a collection operation whose result ignores the keys.
     *
     * @param Closure(Collection<array-key, TValue>): Collection<array-key, mixed> $operation
     */
    protected function passthruValues(Closure $operation): static
    {
        return $this->newInstance(function () use ($operation) {
            yield from $operation(new Collection($this->bufferValues()))->all();
        });
    }

    /**
     * Compare pairs using the original keys of every buffered row.
     */
    protected function comparePairsUsing(mixed $items, callable $callback, bool $keepMatches): static
    {
        return $this->newInstance(function () use ($items, $callback, $keepMatches) {
            [$values, $keys] = $this->bufferItems();
            $result = $this->filterByKeyAndValueUsing($values, $keys, $items, $callback, $keepMatches);

            yield from $keys === null ? $result : static::originalKeys($result, $keys);
        });
    }

    /**
     * Yield a buffered result under the original keys of the positions it holds.
     *
     * @param iterable<int, mixed> $result
     * @param list<array-key> $keys
     * @return Generator<array-key, mixed>
     */
    protected static function originalKeys(iterable $result, array $keys): Generator
    {
        foreach ($result as $position => $value) {
            yield $keys[$position] => $value;
        }
    }

    /**
     * Pass the original key, rather than the buffered position, to a callback that receives keys.
     *
     * @param null|list<TKey> $keys
     */
    protected function withOriginalKeys(mixed $callback, ?array $keys): mixed
    {
        return $keys !== null && $this->useAsCallable($callback)
            ? fn ($value, $position) => $callback($value, $keys[$position])
            : $callback;
    }

    /**
     * Map buffered rows with their source keys, using the same unary fallback as Arr::map().
     *
     * @param list<mixed> $values
     * @param list<array-key> $keys
     * @return list<mixed>
     */
    protected function mapWithOriginalKeys(array $values, array $keys, callable $callback): array
    {
        try {
            return array_map($callback, $values, $keys);
        } catch (ArgumentCountError $exception) {
            if (! is_unary_internal_callable($callback)) {
                throw $exception;
            }

            unset($exception);

            return array_map($callback, $values);
        }
    }

    /**
     * Get the current time.
     */
    protected function now(): int
    {
        return class_exists(CarbonImmutable::class)
            ? CarbonImmutable::now()->getTimestamp()
            : time();
    }

    /**
     * Get the precise current time.
     */
    protected function preciseNow(): float
    {
        return class_exists(CarbonImmutable::class)
            ? CarbonImmutable::now()->getPreciseTimestamp()
            : microtime(true) * 1_000_000;
    }

    /**
     * Sleep for the given amount of microseconds.
     */
    protected function usleep(int $microseconds): void
    {
        if ($microseconds <= 0) {
            return;
        }

        class_exists(Sleep::class)
            ? Sleep::usleep($microseconds)
            // @phpstan-ignore hypervel.rawSleep (fallback when collections is installed without hypervel/support)
            : usleep($microseconds);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
        static::flushProxies();
        static::$defaultValueRetrieval = [];
    }
}
