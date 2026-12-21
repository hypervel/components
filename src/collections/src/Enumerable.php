<?php

declare(strict_types=1);

namespace Hypervel\Support;

use CachingIterator;
use Closure;
use Countable;
use Exception;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\CanBeEscapedWhenCastToString;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;
use Iterator;
use IteratorAggregate;
use JsonException;
use JsonSerializable;
use SortDirection;
use Stringable as BaseStringable;
use Traversable;
use UnexpectedValueException;
use UnitEnum;

/**
 * Some transformations may return a base collection when an implementation
 * cannot preserve its concrete item contract.
 *
 * @template TKey of array-key
 *
 * @template-covariant TValue
 *
 * @extends Arrayable<array<TKey, TValue>>
 * @extends IteratorAggregate<TKey, TValue>
 *
 * @phpstan-type SortComparison<T> int|string|(callable(T, T): mixed)|array{int|string|(callable(T, T): mixed), 'asc'|'desc'|bool|SortDirection}
 */
interface Enumerable extends Arrayable, CanBeEscapedWhenCastToString, Countable, IteratorAggregate, Jsonable, JsonSerializable
{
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
    public static function make(mixed $items = []): static;

    /**
     * Create a new instance by invoking the callback a given amount of times.
     *
     * @template TTimesValue
     *
     * @param null|(callable(int): TTimesValue) $callback
     * @return ($callback is null ? static<int, int> : Collection<int, TTimesValue>|static<int, TTimesValue>)
     */
    public static function times(int $number, ?callable $callback = null): Collection|static;

    /**
     * Create a collection with the given range.
     *
     * @return static<int, int>
     */
    public static function range(int $from, int $to, int $step = 1): static;

    /**
     * Wrap the given value in a collection if applicable.
     *
     * @template TWrapValue
     *
     * @param iterable<array-key, TWrapValue>|TWrapValue $value
     * @return static<array-key, TWrapValue>
     */
    public static function wrap(mixed $value): static;

    /**
     * Get the underlying items from the given collection if applicable.
     */
    public static function unwrap(mixed $value): mixed;

    /**
     * Create a new instance with no items.
     */
    public static function empty(): static;

    /**
     * Create a new collection by decoding a JSON string.
     *
     * Differs from Laravel's `@return static<TKey, TValue>`, which references
     * class templates that do not exist on a static factory method.
     *
     * @param positive-int $depth
     * @return static<array-key, mixed>
     */
    public static function fromJson(string $json, int $depth = 513, int $flags = 0): static;

    /**
     * Get all items in the enumerable.
     *
     * @return array<TKey, TValue>
     */
    public function all(): array;

    /**
     * Alias for the "avg" method.
     *
     * @param null|(callable(TValue): (float|int))|int|string $callback
     */
    public function average(callable|int|string|null $callback = null): float|int|null;

    /**
     * Get the median of a given key.
     *
     * @param null|array<array-key, int|string>|int|string $key
     */
    public function median(string|int|array|null $key = null): float|int|null;

    /**
     * Get the mode of a given key.
     *
     * @param null|array<array-key, int|string>|int|string $key
     * @return null|array<int, float|int|string>
     */
    public function mode(string|int|array|null $key = null): ?array;

    /**
     * Collapse the items into a single enumerable.
     *
     * @return Collection<int, mixed>|static<int, mixed>
     */
    public function collapse(): Collection|static;

    /**
     * Collapse the collection of items into a single array while preserving its keys.
     *
     * @return static<array-key, mixed>
     */
    public function collapseWithKeys(): static;

    /**
     * Alias for the "contains" method.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     */
    public function some(mixed $key, mixed $operator = null, mixed $value = null): bool;

    /**
     * Determine if an item exists, using strict comparison.
     *
     * @param array-key|(callable(TValue, TKey): bool)|TValue $key
     */
    public function containsStrict(mixed $key, mixed $value = null): bool;

    /**
     * Get the average value of a given key.
     *
     * @param null|(callable(TValue): (float|int))|int|string $callback
     */
    public function avg(callable|int|string|null $callback = null): float|int|null;

    /**
     * Determine if an item exists in the enumerable.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     */
    public function contains(mixed $key, mixed $operator = null, mixed $value = null): bool;

    /**
     * Determine if an item is not contained in the collection.
     */
    public function doesntContain(mixed $key, mixed $operator = null, mixed $value = null): bool;

    /**
     * Determine if an item is not contained in the enumerable, using strict comparison.
     */
    public function doesntContainStrict(mixed $key, mixed $operator = null, mixed $value = null): bool;

    /**
     * Cross join with the given lists, returning all possible permutations.
     *
     * @template TCrossJoinValue
     *
     * @param Arrayable<array<array-key, TCrossJoinValue>>|iterable<array-key, TCrossJoinValue> ...$lists
     * @return static<int, array<array-key, TCrossJoinValue|TValue>>
     */
    public function crossJoin(Arrayable|iterable ...$lists): static;

    /**
     * Dump the collection and end the script.
     */
    public function dd(mixed ...$args): never;

    /**
     * Dump the collection.
     *
     * @return $this
     */
    public function dump(mixed ...$args): static;

    /**
     * Get the items that are not present in the given items.
     *
     * @param Arrayable<array<array-key, TValue>>|iterable<array-key, TValue> $items
     */
    public function diff(mixed $items): static;

    /**
     * Get the items that are not present in the given items, using the callback.
     *
     * @param Arrayable<array<array-key, TValue>>|iterable<array-key, TValue> $items
     * @param callable(TValue, TValue): int $callback
     */
    public function diffUsing(mixed $items, callable $callback): static;

    /**
     * Get the items whose keys and values are not present in the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function diffAssoc(Arrayable|iterable $items): static;

    /**
     * Get the items whose keys and values are not present in the given items, using the callback.
     *
     * @template TComparedKey of array-key
     *
     * @param Arrayable<array<TComparedKey, TValue>>|iterable<TComparedKey, TValue> $items
     * @param callable(TComparedKey|TKey, TComparedKey|TKey): int $callback
     */
    public function diffAssocUsing(Arrayable|iterable $items, callable $callback): static;

    /**
     * Get the items whose keys are not present in the given items.
     *
     * @param Arrayable<array<TKey, mixed>>|iterable<TKey, mixed> $items
     */
    public function diffKeys(Arrayable|iterable $items): static;

    /**
     * Get the items whose keys are not present in the given items, using the callback.
     *
     * @template TComparedKey of array-key
     *
     * @param Arrayable<array<TComparedKey, mixed>>|iterable<TComparedKey, mixed> $items
     * @param callable(TComparedKey|TKey, TComparedKey|TKey): int $callback
     */
    public function diffKeysUsing(Arrayable|iterable $items, callable $callback): static;

    /**
     * Retrieve duplicate items.
     *
     * @template TMapValue
     *
     * @param null|(callable(TValue): TMapValue)|int|string $callback
     * @return Collection<TKey, ($callback is null ? TValue : ($callback is (int|string) ? mixed : TMapValue))>|static<TKey, ($callback is null ? TValue : ($callback is (int|string) ? mixed : TMapValue))>
     */
    public function duplicates(callable|int|string|null $callback = null, bool $strict = false): Collection|static;

    /**
     * Retrieve duplicate items using strict comparison.
     *
     * @template TMapValue
     *
     * @param null|(callable(TValue): TMapValue)|int|string $callback
     * @return Collection<TKey, ($callback is null ? TValue : ($callback is (int|string) ? mixed : TMapValue))>|static<TKey, ($callback is null ? TValue : ($callback is (int|string) ? mixed : TMapValue))>
     */
    public function duplicatesStrict(callable|int|string|null $callback = null): Collection|static;

    /**
     * Execute a callback over each item.
     *
     * @param callable(TValue, TKey): mixed $callback
     * @return $this
     */
    public function each(callable $callback): static;

    /**
     * Execute a callback over each nested chunk of items.
     */
    public function eachSpread(callable $callback): static;

    /**
     * Determine if all items pass the given truth test.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     */
    public function every(mixed $key, mixed $operator = null, mixed $value = null): bool;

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
    public function ensure(string|array $type): static;

    /**
     * Get all items except for those with the specified keys.
     *
     * @param array<array-key, TKey>|Enumerable<array-key, TKey> $keys
     */
    public function except(mixed $keys): static;

    /**
     * Run a filter over each of the items.
     *
     * @param null|(callable(TValue): bool) $callback
     */
    public function filter(?callable $callback = null): static;

    /**
     * Apply the callback if the given "value" is (or resolves to) truthy.
     *
     * @template TWhenParameter
     * @template TWhenReturnType = never
     *
     * @param (Closure($this): TWhenParameter)|TWhenParameter $value
     * @param null|(callable($this, TWhenParameter): (null|TWhenReturnType|void)) $callback
     * @param null|(callable($this, TWhenParameter): (null|TWhenReturnType|void)) $default
     * @return $this|TWhenReturnType
     */
    public function when(mixed $value, ?callable $callback = null, ?callable $default = null): mixed;

    /**
     * Apply the callback if the collection is empty.
     *
     * @template TWhenEmptyReturnType = never
     *
     * @param (callable($this): (null|TWhenEmptyReturnType|void)) $callback
     * @param null|(callable($this): (null|TWhenEmptyReturnType|void)) $default
     * @return $this|TWhenEmptyReturnType
     */
    public function whenEmpty(callable $callback, ?callable $default = null): mixed;

    /**
     * Apply the callback if the collection is not empty.
     *
     * @template TWhenNotEmptyReturnType = never
     *
     * @param callable($this): (null|TWhenNotEmptyReturnType|void) $callback
     * @param null|(callable($this): (null|TWhenNotEmptyReturnType|void)) $default
     * @return $this|TWhenNotEmptyReturnType
     */
    public function whenNotEmpty(callable $callback, ?callable $default = null): mixed;

    /**
     * Apply the callback if the given "value" is (or resolves to) falsy.
     *
     * @template TUnlessParameter
     * @template TUnlessReturnType = never
     *
     * @param (Closure($this): TUnlessParameter)|TUnlessParameter $value
     * @param (callable($this, TUnlessParameter): (null|TUnlessReturnType|void)) $callback
     * @param null|(callable($this, TUnlessParameter): (null|TUnlessReturnType|void)) $default
     * @return $this|TUnlessReturnType
     */
    public function unless(mixed $value, callable $callback, ?callable $default = null): mixed;

    /**
     * Apply the callback unless the collection is empty.
     *
     * @template TUnlessEmptyReturnType = never
     *
     * @param callable($this): (null|TUnlessEmptyReturnType|void) $callback
     * @param null|(callable($this): (null|TUnlessEmptyReturnType|void)) $default
     * @return $this|TUnlessEmptyReturnType
     */
    public function unlessEmpty(callable $callback, ?callable $default = null): mixed;

    /**
     * Apply the callback unless the collection is not empty.
     *
     * @template TUnlessNotEmptyReturnType = never
     *
     * @param callable($this): (null|TUnlessNotEmptyReturnType|void) $callback
     * @param null|(callable($this): (null|TUnlessNotEmptyReturnType|void)) $default
     * @return $this|TUnlessNotEmptyReturnType
     */
    public function unlessNotEmpty(callable $callback, ?callable $default = null): mixed;

    /**
     * Filter items by the given key value pair.
     */
    public function where(callable|int|string|null $key, mixed $operator = null, mixed $value = null): static;

    /**
     * Filter items where the value for the given key is null.
     */
    public function whereNull(int|string|null $key = null): static;

    /**
     * Filter items where the value for the given key is not null.
     */
    public function whereNotNull(int|string|null $key = null): static;

    /**
     * Filter items by the given key value pair using strict comparison.
     */
    public function whereStrict(callable|int|string|null $key, mixed $value): static;

    /**
     * Filter items by the given key value pair.
     *
     * @param Arrayable<array<array-key, mixed>>|iterable<array-key, mixed> $values
     */
    public function whereIn(int|string $key, Arrayable|iterable $values, bool $strict = false): static;

    /**
     * Filter items by the given key value pair using strict comparison.
     *
     * @param Arrayable<array<array-key, mixed>>|iterable<array-key, mixed> $values
     */
    public function whereInStrict(int|string $key, Arrayable|iterable $values): static;

    /**
     * Filter items such that the value of the given key is between the given values.
     *
     * @param Arrayable<array<array-key, mixed>>|iterable<array-key, mixed> $values
     */
    public function whereBetween(int|string $key, Arrayable|iterable $values): static;

    /**
     * Filter items such that the value of the given key is not between the given values.
     *
     * @param Arrayable<array<array-key, mixed>>|iterable<array-key, mixed> $values
     */
    public function whereNotBetween(int|string $key, Arrayable|iterable $values): static;

    /**
     * Filter items by the given key value pair.
     *
     * @param Arrayable<array<array-key, mixed>>|iterable<array-key, mixed> $values
     */
    public function whereNotIn(int|string $key, Arrayable|iterable $values, bool $strict = false): static;

    /**
     * Filter items by the given key value pair using strict comparison.
     *
     * @param Arrayable<array<array-key, mixed>>|iterable<array-key, mixed> $values
     */
    public function whereNotInStrict(int|string $key, Arrayable|iterable $values): static;

    /**
     * Filter the items, removing any items that don't match the given type(s).
     *
     * @template TWhereInstanceOf
     *
     * @param array<array-key, class-string<TWhereInstanceOf>>|class-string<TWhereInstanceOf> $type
     * @return static<TKey, TWhereInstanceOf>
     */
    public function whereInstanceOf(string|array $type): static;

    /**
     * Get the first item from the enumerable passing the given truth test.
     *
     * @template TFirstDefault
     *
     * @param null|(callable(TValue,TKey): bool) $callback
     * @param (Closure(): TFirstDefault)|TFirstDefault $default
     * @return TFirstDefault|TValue
     */
    public function first(?callable $callback = null, mixed $default = null): mixed;

    /**
     * Get the first item by the given key value pair.
     *
     * @return null|TValue
     */
    public function firstWhere(callable|int|string $key, mixed $operator = null, mixed $value = null): mixed;

    /**
     * Get a single key's value from the first matching item in the collection.
     *
     * Differs from Laravel's `@return TValue|TValueDefault`: `data_get()` returns the
     * nested key value rather than the collection item itself, so the type is mixed.
     */
    public function value(int|string $key, mixed $default = null): mixed;

    /**
     * Get a flattened array of the items in the collection.
     *
     * @return Collection<int, mixed>|static<int, mixed>
     */
    public function flatten(int|float $depth = INF): Collection|static;

    /**
     * Flip the values with their keys.
     *
     * @return Collection<array-key, TKey>|static<array-key, TKey>
     */
    public function flip(): Collection|static;

    /**
     * Get an item from the collection by key.
     *
     * @template TGetDefault
     *
     * @param TKey $key
     * @param (Closure(): TGetDefault)|TGetDefault $default
     * @return TGetDefault|TValue
     */
    public function get(mixed $key, mixed $default = null): mixed;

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
     *      Collection<($preserveKeys is true ? TKey : int), TValue>
     *  >)
     */
    public function groupBy(callable|array|int|string $groupBy, bool $preserveKeys = false): Collection|static;

    /**
     * Key an associative array by a field or using a callback.
     *
     * @template TNewKey of array-key|null|UnitEnum|BaseStringable
     *
     * @param array<array-key, int|string>|(callable(TValue, TKey): TNewKey)|int|string $keyBy
     * @return static<($keyBy is (array|int|string) ? array-key : (TNewKey is array-key ? TNewKey : (TNewKey is (null|BaseStringable) ? string : array-key))), TValue>
     */
    public function keyBy(callable|array|int|string $keyBy): static;

    /**
     * Determine if an item exists in the collection by key.
     *
     * @param array<array-key, TKey>|TKey $key
     */
    public function has(mixed $key): bool;

    /**
     * Determine if any of the keys exist in the collection.
     */
    public function hasAny(mixed $key): bool;

    /**
     * Concatenate values of a given key as a string.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $value
     */
    public function implode(callable|int|string|null $value, ?string $glue = null): string;

    /**
     * Intersect the collection with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function intersect(mixed $items): static;

    /**
     * Intersect the collection with the given items, using the callback.
     *
     * @param Arrayable<array<array-key, TValue>>|iterable<array-key, TValue> $items
     * @param callable(TValue, TValue): int $callback
     */
    public function intersectUsing(mixed $items, callable $callback): static;

    /**
     * Intersect the collection with the given items with additional index check.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function intersectAssoc(mixed $items): static;

    /**
     * Intersect the collection with the given items with additional index check, using the callback.
     *
     * @template TComparedKey of array-key
     *
     * @param Arrayable<array<TComparedKey, TValue>>|iterable<TComparedKey, TValue> $items
     * @param callable(TComparedKey|TKey, TComparedKey|TKey): int $callback
     */
    public function intersectAssocUsing(mixed $items, callable $callback): static;

    /**
     * Intersect the collection with the given items by key.
     *
     * @param Arrayable<array<TKey, mixed>>|iterable<TKey, mixed> $items
     */
    public function intersectByKeys(mixed $items): static;

    /**
     * Determine if the collection is empty or not.
     */
    public function isEmpty(): bool;

    /**
     * Determine if the collection is not empty.
     */
    public function isNotEmpty(): bool;

    // REMOVED: Laravel's deprecated containsOneItem() and containsManyItems(); use hasSole() and hasMany().

    /**
     * Determine if the collection contains a single item, optionally matching the given criteria.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     */
    public function hasSole(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): bool;

    /**
     * Determine if the collection contains multiple items, optionally matching the given criteria.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     */
    public function hasMany(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): bool;

    /**
     * Join all items from the collection using a string. The final items can use a separate glue string.
     */
    public function join(string $glue, string $finalGlue = ''): string;

    /**
     * Get the keys of the collection items.
     *
     * @return Collection<int, TKey>|static<int, TKey>
     */
    public function keys(): Collection|static;

    /**
     * Get the last item from the collection.
     *
     * @template TLastDefault
     *
     * @param null|(callable(TValue, TKey): bool) $callback
     * @param (Closure(): TLastDefault)|TLastDefault $default
     * @return TLastDefault|TValue
     */
    public function last(?callable $callback = null, mixed $default = null): mixed;

    /**
     * Run a map over each of the items.
     *
     * @template TMapValue
     *
     * @param callable(TValue, TKey): TMapValue $callback
     * @return Collection<TKey, TMapValue>|static<TKey, TMapValue>
     */
    public function map(callable $callback): Collection|static;

    /**
     * Run a map over each nested chunk of items.
     *
     * @return Collection<TKey, mixed>|static<TKey, mixed>
     */
    public function mapSpread(callable $callback): Collection|static;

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
    public function mapToDictionary(callable $callback): static;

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
    public function mapToGroups(callable $callback): Collection|static;

    /**
     * Run an associative map over each of the items.
     *
     * The callback should return an associative array with a single key/value pair.
     *
     * @template TMapWithKeysKey of array-key
     * @template TMapWithKeysValue
     *
     * @param callable(TValue, TKey): array<TMapWithKeysKey, TMapWithKeysValue> $callback
     * @return Collection<TMapWithKeysKey, TMapWithKeysValue>|static<TMapWithKeysKey, TMapWithKeysValue>
     */
    public function mapWithKeys(callable $callback): Collection|static;

    /**
     * Map a collection and flatten the result by a single level.
     *
     * @template TFlatMapKey of array-key
     * @template TFlatMapValue
     *
     * @param callable(TValue, TKey): (array<TFlatMapKey, TFlatMapValue>|Enumerable<TFlatMapKey, TFlatMapValue>) $callback
     * @return Collection<int|TFlatMapKey, TFlatMapValue>|static<int|TFlatMapKey, TFlatMapValue>
     */
    public function flatMap(callable $callback): Collection|static;

    /**
     * Map the values into a new class.
     *
     * @template TMapIntoValue
     *
     * @param class-string<TMapIntoValue> $class
     * @return Collection<TKey, TMapIntoValue>|static<TKey, TMapIntoValue>
     */
    public function mapInto(string $class): Collection|static;

    /**
     * Merge the collection with the given items.
     *
     * @template TMergeValue
     *
     * @param Arrayable<array<TKey, TMergeValue>>|iterable<TKey, TMergeValue> $items
     * @return static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TMergeValue|TValue>
     */
    public function merge(mixed $items): static;

    /**
     * Recursively merge the collection with the given items.
     *
     * @template TMergeRecursiveValue
     *
     * @param Arrayable<array<TKey, TMergeRecursiveValue>>|iterable<TKey, TMergeRecursiveValue> $items
     * @return static<(array<TKey, mixed> is array<int, mixed> ? int : TKey), (TKey is int ? TMergeRecursiveValue|TValue : array<array-key, mixed>|TMergeRecursiveValue|TValue)>
     */
    public function mergeRecursive(mixed $items): static;

    /**
     * Multiply the items in the collection by the multiplier.
     *
     * @return static<int, TValue>
     */
    public function multiply(int $multiplier): static;

    /**
     * Create a collection by using this collection for keys and another for its values.
     *
     * @template TCombineValue
     *
     * @param Arrayable<array<array-key, TCombineValue>>|iterable<array-key, TCombineValue> $values
     * @return static<(TValue is array-key ? TValue : array-key), TCombineValue>
     */
    public function combine(Arrayable|iterable $values): static;

    /**
     * Union the collection with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function union(mixed $items): static;

    /**
     * Get the min value of a given key.
     *
     * @template TMinResult = mixed
     *
     * @param null|(callable(TValue): TMinResult)|int|string $callback
     * @return ($callback is callable ? ?TMinResult : ($callback is null ? ?TValue : mixed))
     */
    public function min(callable|int|string|null $callback = null): mixed;

    /**
     * Get the max value of a given key.
     *
     * @template TMaxResult = mixed
     *
     * @param null|(callable(TValue): TMaxResult)|int|string $callback
     * @return ($callback is callable ? ?TMaxResult : ($callback is null ? ?TValue : mixed))
     */
    public function max(callable|int|string|null $callback = null): mixed;

    /**
     * Create a new collection consisting of every n-th element.
     */
    public function nth(int $step, int $offset = 0): static;

    /**
     * Get the items with the specified keys.
     *
     * @param null|array<array-key, float|TKey>|Enumerable<array-key, float|TKey>|float|int|string $keys
     */
    public function only(mixed $keys): static;

    /**
     * Select specific values from the items within the collection.
     *
     * @param null|array<array-key, array-key|float>|Enumerable<array-key, array-key|float>|float|int|string $keys
     * @return ($keys is null ? static<TKey, TValue> : static<TKey, array<array-key, mixed>>)
     */
    public function select(mixed $keys): static;

    /**
     * "Paginate" the collection by slicing it into a smaller collection.
     */
    public function forPage(int $page, int $perPage): static;

    /**
     * Partition the collection into two arrays using the given callback or key.
     *
     * @param (callable(TValue, TKey): bool)|int|string|TValue $key
     * @return Collection<int<0, 1>, static<TKey, TValue>>|static<int<0, 1>, static<TKey, TValue>>
     */
    public function partition(mixed $key, mixed $operator = null, mixed $value = null): Collection|static;

    /**
     * Calculate the percentage of items that pass a given truth test.
     *
     * @param (callable(TValue, TKey): bool) $callback
     */
    public function percentage(callable $callback, int $precision = 2): ?float;

    /**
     * Push all of the given items onto the collection.
     *
     * @template TConcatValue
     *
     * @param iterable<array-key, TConcatValue> $source
     * @return static<int|TKey, TConcatValue|TValue>
     */
    public function concat(iterable $source): static;

    /**
     * Get one or a specified number of items randomly from the collection.
     *
     * @return ($number is null ? TValue : ($preserveKeys is true ? static<TKey, TValue> : static<int, TValue>))
     *
     * @throws InvalidArgumentException
     */
    public function random(callable|int|string|null $number = null, bool $preserveKeys = false): mixed;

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
    public function reduce(callable $callback, mixed $initial = null): mixed;

    /**
     * Reduce the collection to a single value by mutating an initial value.
     *
     * @template TReduceIntoInitial
     *
     * @param TReduceIntoInitial $initial
     * @param callable(TReduceIntoInitial, TValue, TKey): void $callback
     * @return TReduceIntoInitial
     */
    public function reduceInto(mixed $initial, callable $callback): mixed;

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
    public function reduceWithKeys(callable $callback, mixed $initial = null): mixed;

    /**
     * Reduce the collection to multiple aggregate values.
     *
     * @return array<array-key, mixed>
     *
     * @throws UnexpectedValueException
     */
    public function reduceSpread(callable $callback, mixed ...$initial): array;

    /**
     * Replace the collection items with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function replace(mixed $items): static;

    /**
     * Recursively replace the collection items with the given items.
     *
     * @param Arrayable<array<TKey, TValue>>|iterable<TKey, TValue> $items
     */
    public function replaceRecursive(mixed $items): static;

    /**
     * Reverse items order.
     */
    public function reverse(): static;

    /**
     * Search the collection for a given value and return the corresponding key if successful.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return false|TKey
     */
    public function search(mixed $value, bool $strict = false): mixed;

    /**
     * Get the item before the given item.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return null|TValue
     */
    public function before(mixed $value, bool $strict = false): mixed;

    /**
     * Get the item after the given item.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     * @return null|TValue
     */
    public function after(mixed $value, bool $strict = false): mixed;

    /**
     * Shuffle the items in the collection.
     *
     * @return static<int, TValue>
     */
    public function shuffle(): static;

    /**
     * Create chunks representing a "sliding window" view of the items in the collection.
     *
     * @return Collection<int, static>|static<int, static>
     */
    public function sliding(int $size = 2, int $step = 1): Collection|static;

    /**
     * Skip the first {$count} items.
     */
    public function skip(int $count): static;

    /**
     * Skip items in the collection until the given condition is met.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     */
    public function skipUntil(mixed $value): static;

    /**
     * Skip items in the collection while the given condition is met.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     */
    public function skipWhile(mixed $value): static;

    /**
     * Get a slice of items from the enumerable.
     */
    public function slice(int $offset, ?int $length = null): static;

    /**
     * Split a collection into a certain number of groups.
     *
     * @return static<int, Collection<(array<TKey, mixed> is array<int, mixed> ? int : TKey), TValue>>
     */
    public function split(int $numberOfGroups): static;

    /**
     * Get the first item in the collection, but only if exactly one item exists. Otherwise, throw an exception.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     * @return TValue
     *
     * @throws ItemNotFoundException
     * @throws MultipleItemsFoundException
     */
    public function sole(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): mixed;

    /**
     * Get the first item in the collection but throw an exception if no matching items exist.
     *
     * @param null|(callable(TValue, TKey): bool)|int|string $key
     * @return TValue
     *
     * @throws ItemNotFoundException
     */
    public function firstOrFail(callable|int|string|null $key = null, mixed $operator = null, mixed $value = null): mixed;

    /**
     * Chunk the collection into chunks of the given size.
     *
     * @return static<int, static>
     */
    public function chunk(int $size): static;

    /**
     * Chunk the collection into chunks with a callback.
     *
     * @param callable(TValue, TKey, Collection<TKey, TValue>): bool $callback
     * @return static<int, static<TKey, TValue>>
     */
    public function chunkWhile(callable $callback): static;

    /**
     * Chunk the collection into chunks by comparing adjacent values using the given key or callback.
     *
     * @param (callable(TValue, TKey): mixed)|int|string $key
     * @return static<int, static<TKey, TValue>>
     */
    public function chunkBy(callable|int|string $key): static;

    /**
     * Split a collection into a certain number of groups, and fill the first groups completely.
     *
     * @return static<int, static>
     */
    public function splitIn(int $numberOfGroups): static;

    /**
     * Sort through each item with a callback.
     *
     * @param null|(callable(TValue, TValue): int)|int $callback
     */
    public function sort(callable|int|null $callback = null): static;

    /**
     * Sort items in descending order.
     *
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortDesc(int $options = SORT_REGULAR): static;

    /**
     * Sort the collection using the given callback.
     *
     * @param array<array-key, SortComparison<TValue>>|(callable(TValue, TKey): mixed)|int|string $callback
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortBy(array|callable|int|string $callback, int $options = SORT_REGULAR, SortDirection|bool $descending = false): static;

    /**
     * Sort the collection in descending order using the given callback.
     *
     * @param array<array-key, SortComparison<TValue>>|(callable(TValue, TKey): mixed)|int|string $callback
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortByDesc(array|callable|int|string $callback, int $options = SORT_REGULAR): static;

    /**
     * Sort the collection keys.
     *
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortKeys(int $options = SORT_REGULAR, SortDirection|bool $descending = false): static;

    /**
     * Sort the collection keys in descending order.
     *
     * @param int-mask-of<SORT_FLAG_CASE|SORT_LOCALE_STRING|SORT_NATURAL|SORT_NUMERIC|SORT_REGULAR|SORT_STRING> $options
     */
    public function sortKeysDesc(int $options = SORT_REGULAR): static;

    /**
     * Sort the collection keys using a callback.
     *
     * @param callable(TKey, TKey): int $callback
     */
    public function sortKeysUsing(callable $callback): static;

    /**
     * Get the sum of the given values.
     *
     * @template TReturnType
     *
     * @param null|(callable(TValue, TKey): TReturnType)|int|string $callback
     * @return ($callback is (int|string) ? mixed : ($callback is callable ? float|int|TReturnType : mixed))
     */
    public function sum(callable|int|string|null $callback = null): mixed;

    /**
     * Take the first or last {$limit} items.
     */
    public function take(int $limit): static;

    /**
     * Take items in the collection until the given condition is met.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     */
    public function takeUntil(mixed $value): static;

    /**
     * Take items in the collection while the given condition is met.
     *
     * @param (callable(TValue,TKey): bool)|TValue $value
     */
    public function takeWhile(mixed $value): static;

    /**
     * Pass the collection to the given callback and then return it.
     *
     * @param callable($this): mixed $callback
     * @return $this
     */
    public function tap(callable $callback): static;

    /**
     * Pass the enumerable to the given callback and return the result.
     *
     * @template TPipeReturnType
     *
     * @param callable($this): TPipeReturnType $callback
     * @return TPipeReturnType
     */
    public function pipe(callable $callback): mixed;

    /**
     * Pass the collection into a new class.
     *
     * @template TPipeIntoValue
     *
     * @param class-string<TPipeIntoValue> $class
     * @return TPipeIntoValue
     */
    public function pipeInto(string $class): mixed;

    /**
     * Pass the collection through a series of callable pipes and return the result.
     *
     * @param array<callable> $pipes
     */
    public function pipeThrough(array $pipes): mixed;

    /**
     * Get the values of a given key.
     *
     * @template TPluckValue
     * @template TPluckKey of array-key|BaseStringable
     *
     * @param null|array<array-key, int|string>|(Closure(TValue): TPluckValue)|int|string $value
     * @param null|array<array-key, int|string>|(Closure(TValue): TPluckKey)|int|string $key
     * @return Collection<($key is Closure ? (TPluckKey is int ? int : string) : array-key), ($value is Closure ? TPluckValue : mixed)>|static<($key is Closure ? (TPluckKey is int ? int : string) : array-key), ($value is Closure ? TPluckValue : mixed)>
     */
    public function pluck(Closure|string|int|array|null $value, Closure|string|int|array|null $key = null): Collection|static;

    /**
     * Create a collection of all elements that do not pass a given truth test.
     *
     * @param bool|(callable(TValue, TKey): bool)|TValue $callback
     */
    public function reject(mixed $callback = true): static;

    /**
     * Flatten a multi-dimensional associative array with dots.
     */
    public function dot(int|float $depth = INF): static;

    /**
     * Convert a flatten "dot" notation array into an expanded array.
     */
    public function undot(): static;

    /**
     * Return only unique items from the collection array.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $key
     */
    public function unique(callable|int|string|null $key = null, bool $strict = false): static;

    /**
     * Return only unique items from the collection array using strict comparison.
     *
     * @param null|(callable(TValue, TKey): mixed)|int|string $key
     */
    public function uniqueStrict(callable|int|string|null $key = null): static;

    /**
     * Reset the keys on the underlying array.
     *
     * @return static<int, TValue>
     */
    public function values(): static;

    /**
     * Pad collection to the specified length with a value.
     *
     * @template TPadValue
     *
     * @param TPadValue $value
     * @return Collection<int|TKey, TPadValue|TValue>|static<int|TKey, TPadValue|TValue>
     */
    public function pad(int $size, mixed $value): Collection|static;

    /**
     * Get the values iterator.
     *
     * @return Traversable<TKey, TValue>
     */
    public function getIterator(): Traversable;

    /**
     * Count the number of items in the collection.
     */
    public function count(): int;

    /**
     * Count the number of items in the collection by a field or using a callback.
     *
     * @param null|(callable(TValue, TKey): (array-key|bool|UnitEnum))|int|string $countBy
     * @return Collection<array-key, int>|static<array-key, int>
     */
    public function countBy(callable|int|string|null $countBy = null): Collection|static;

    /**
     * Zip the collection together with one or more arrays.
     *
     * e.g. new Collection([1, 2, 3])->zip([4, 5, 6]);
     *      => [[1, 4], [2, 5], [3, 6]]
     *
     * @template TZipValue
     *
     * @param Arrayable<array<array-key, TZipValue>>|iterable<array-key, TZipValue> ...$items
     * @return Collection<int, static<int, null|TValue|TZipValue>>|static<int, static<int, null|TValue|TZipValue>>
     */
    public function zip(Arrayable|iterable ...$items): Collection|static;

    /**
     * Collect the values into a collection.
     *
     * @return Collection<TKey, TValue>
     */
    public function collect(): Collection;

    /**
     * Get the collection of items as a plain array.
     *
     * @return array<TKey, mixed>
     */
    public function toArray(): array;

    /**
     * Convert the object into something JSON serializable.
     */
    public function jsonSerialize(): mixed;

    /**
     * Get the collection of items as JSON.
     *
     * @throws JsonException
     */
    public function toJson(int $options = 0): string;

    /**
     * Get the collection of items as pretty print formatted JSON.
     *
     * @throws JsonException
     */
    public function toPrettyJson(int $options = 0): string;

    /**
     * Get a CachingIterator instance.
     *
     * @return CachingIterator<TKey, TValue, covariant Iterator<TKey, TValue>>
     */
    public function getCachingIterator(int $flags = CachingIterator::CALL_TOSTRING): CachingIterator;

    /**
     * Convert the collection to its string representation.
     */
    public function __toString(): string;

    /**
     * Indicate that the model's string representation should be escaped when __toString is invoked.
     *
     * @return $this
     */
    public function escapeWhenCastingToString(bool $escape = true): static;

    /**
     * Add a method to the list of proxied methods.
     *
     * The method is registered on a worker-wide static and applies to every
     * subsequent collection access; per-request use races across coroutines.
     */
    #[BootOrTestsOnly]
    public static function proxy(string $method): void;

    /**
     * Dynamically access collection proxies.
     *
     * @throws Exception
     */
    public function __get(string $key): mixed;
}
