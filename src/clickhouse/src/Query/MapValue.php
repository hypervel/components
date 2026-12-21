<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use ArrayAccess;
use Countable;
use Generator;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Support\Attributes\Unsupported;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use LogicException;
use stdClass;

use function array_column;
use function array_is_list;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

/**
 * @implements ArrayAccess<mixed, mixed>
 * @implements Arrayable<array<array-key, mixed>>
 * @implements IteratorAggregate<mixed, mixed>
 */
class MapValue implements ArrayAccess, Arrayable, Countable, IteratorAggregate, JsonSerializable
{
    /**
     * @var null|array<array-key, int>
     */
    protected ?array $index = null;

    /**
     * Create a Map from ordered pairs and optional decoded metadata.
     *
     * @param list<array{0: mixed, 1: mixed}> $pairs
     */
    protected function __construct(
        protected readonly array $pairs,
        public readonly ?Type $type = null,
    ) {
        if ($type !== null
            && ($type->name !== 'Map'
                || count($type->arguments) !== 2
                || ! $type->arguments[0] instanceof Type
                || ! $type->arguments[1] instanceof Type)) {
            throw new InvalidArgumentException('Map metadata must declare a Map with key and value types.');
        }
    }

    /**
     * Create a Map from ordinary PHP array keys and values.
     *
     * @param array<array-key, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        $pairs = [];

        foreach ($values as $key => $value) {
            $pairs[] = [$key, $value];
        }

        return new self($pairs);
    }

    /**
     * Create a Map without coercing keys or discarding duplicate entries.
     *
     * @param iterable<mixed, array{0: mixed, 1: mixed}> $pairs
     */
    public static function fromPairs(iterable $pairs, ?Type $type = null): self
    {
        $entries = [];

        foreach ($pairs as $pair) {
            if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2) {
                throw new InvalidArgumentException('Each Map pair must be a two-element list containing its key and value.');
            }

            $entries[] = $pair;
        }

        return new self($entries, $type);
    }

    /**
     * Get the first matching value or evaluate the missing-key default.
     */
    public function get(mixed $key, mixed $default = null): mixed
    {
        $position = $this->findKey($key);

        return $position !== null ? $this->pairs[$position][1] : value($default);
    }

    /**
     * Determine whether a key exists, including an entry with a null value.
     */
    public function has(mixed $key): bool
    {
        return $this->findKey($key) !== null;
    }

    /**
     * Get the received pairs without applying PHP array-key normalization.
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    public function pairs(): array
    {
        return $this->pairs;
    }

    /**
     * Compare ordered entries independently of decoded metadata and lookup caches.
     */
    public function equals(self $other): bool
    {
        return $this === $other || self::valuesEqual($this->pairs, $other->pairs);
    }

    /**
     * Get every key in entry order, including duplicates.
     *
     * @return list<mixed>
     */
    public function keys(): array
    {
        return array_column($this->pairs, 0);
    }

    /**
     * Get every value in entry order.
     *
     * @return list<mixed>
     */
    public function values(): array
    {
        return array_column($this->pairs, 1);
    }

    /**
     * Count every entry, including duplicate keys.
     */
    public function count(): int
    {
        return count($this->pairs);
    }

    /**
     * Iterate directly over the stored keys and values without collapsing pairs.
     *
     * @return Generator<mixed, mixed>
     */
    public function getIterator(): Generator
    {
        foreach ($this->pairs as [$key, $value]) {
            yield $key => $value;
        }
    }

    /**
     * Project PHP-compatible keys to first values or retain the ordered pairs.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->arrayProjection() ?? $this->pairs;
    }

    /**
     * Serialize an associative projection as an object or retain pair-list shape.
     *
     * @return array<array-key, mixed>|stdClass
     */
    public function jsonSerialize(): array|stdClass
    {
        $values = $this->arrayProjection();

        if ($values === null) {
            return $this->pairs;
        }

        // Other associative arrays must not be cast: PHP drops NUL-prefixed object keys.
        return array_is_list($values) ? (object) $values : $values;
    }

    /**
     * Determine whether the first matching entry has a non-null value.
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->get($offset) !== null;
    }

    /**
     * Get the first matching entry through read-only array access.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->get($offset);
    }

    /**
     * Reject mutation of the stored Map entries.
     */
    #[Unsupported('MapValue is immutable; create a new MapValue instead.')]
    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new LogicException('Map entries are read-only. Create a new MapValue to change them.');
    }

    /**
     * Reject removal of a stored Map entry.
     */
    #[Unsupported('MapValue is immutable; create a new MapValue instead.')]
    public function offsetUnset(mixed $offset): never
    {
        throw new LogicException('Map entries are read-only. Create a new MapValue to change them.');
    }

    /**
     * Find the first position using PHP array-key identity or strict composite equality.
     */
    protected function findKey(mixed $key): ?int
    {
        if (is_int($key) || is_string($key)) {
            if ($this->index === null) {
                $this->index = [];

                foreach ($this->pairs as $position => [$storedKey]) {
                    if (is_int($storedKey) || is_string($storedKey)) {
                        // Store positions, not values, so a first null never yields to a duplicate.
                        $this->index[$storedKey] ??= $position;
                    }
                }
            }

            return $this->index[$key] ?? null;
        }

        foreach ($this->pairs as $position => [$storedKey]) {
            if (self::valuesEqual($storedKey, $key)) {
                return $position;
            }
        }

        return null;
    }

    /**
     * Build a first-occurrence associative projection when the key representation permits it.
     *
     * @return null|array<array-key, mixed>
     */
    protected function arrayProjection(): ?array
    {
        $type = $this->type?->arguments[0];

        while ($type instanceof Type && in_array($type->name, ['LowCardinality', 'SimpleAggregateFunction'], true)) {
            $type = $type->arguments[array_key_last($type->arguments)] ?? null;
        }

        if ($type instanceof Type && ! in_array($type->name, [
            'Int8', 'Int16', 'Int32', 'Int64', 'Int128', 'Int256',
            'UInt8', 'UInt16', 'UInt32', 'UInt64', 'UInt128', 'UInt256',
            'String', 'FixedString', 'UUID', 'IPv4', 'IPv6', 'Enum8', 'Enum16',
            'Decimal', 'Decimal32', 'Decimal64', 'Decimal128', 'Decimal256',
            'Date', 'Date32', 'DateTime', 'DateTime64', 'Time', 'Time64', 'AggregateFunction',
            'IntervalNanosecond', 'IntervalMicrosecond', 'IntervalMillisecond', 'IntervalSecond',
            'IntervalMinute', 'IntervalHour', 'IntervalDay', 'IntervalWeek', 'IntervalMonth',
            'IntervalQuarter', 'IntervalYear',
        ], true)) {
            return null;
        }

        $values = [];

        foreach ($this->pairs as [$key, $value]) {
            if (! is_int($key) && ! is_string($key)) {
                return null;
            }

            if (! array_key_exists($key, $values)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * Compare composite keys without loose scalar casts or object identity requirements.
     */
    protected static function valuesEqual(mixed $first, mixed $second): bool
    {
        if ($first === $second) {
            return true;
        }

        if ($first instanceof self && $second instanceof self) {
            return self::valuesEqual($first->pairs, $second->pairs);
        }

        if ($first instanceof stdClass && $second instanceof stdClass) {
            $first = (array) $first;
            $second = (array) $second;

            if (count($first) !== count($second)) {
                return false;
            }
        } elseif (! is_array($first) || ! is_array($second) || array_keys($first) !== array_keys($second)) {
            return false;
        }

        foreach ($first as $key => $value) {
            if (! array_key_exists($key, $second) || ! self::valuesEqual($value, $second[$key])) {
                return false;
            }
        }

        return true;
    }
}
