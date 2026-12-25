<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Types\Type;
use stdClass;
use UnexpectedValueException;

use function count;
use function is_array;
use function str_starts_with;

/**
 * @phpstan-import-type CompositeType from Type
 * @phpstan-type Coordinates<T> array<int, T|Coordinates<T>>
 */
readonly class ValueDecoder
{
    /**
     * Decode a positional row using its previously parsed column declarations.
     *
     * @param list<mixed> $values
     * @param list<Column> $columns
     */
    public function decodeRow(array $values, array $columns): stdClass
    {
        if (count($values) !== count($columns)) {
            throw new UnexpectedValueException('The ClickHouse row does not match its column metadata.');
        }

        $row = new stdClass;

        foreach ($columns as $index => $column) {
            $row->{$column->name} = $this->decode($values[$index], $column->type);
        }

        return $row;
    }

    /**
     * Apply the PHP representation of a native ClickHouse declaration.
     */
    public function decode(mixed $value, Type $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type->name) {
            'Int8', 'Int16', 'Int32', 'Int64', 'UInt8', 'UInt16', 'UInt32' => (int) $value,
            'UInt64', 'Int128', 'Int256', 'UInt128', 'UInt256',
            'Decimal', 'Decimal32', 'Decimal64', 'Decimal128', 'Decimal256' => (string) $value,
            'Float32', 'Float64', 'BFloat16' => $this->decodeFloat($value),
            'Bool' => (bool) $value,
            'Nothing' => null,
            // @phpstan-ignore argument.type (the child type is the first argument)
            'Nullable', 'LowCardinality' => $this->decode($value, $type->arguments[0]),
            // @phpstan-ignore argument.type (the child type follows the function name)
            'SimpleAggregateFunction' => $this->decode($value, $type->arguments[1]),
            // @phpstan-ignore argument.type (the child type is the first argument)
            'Array', 'QBit' => $this->decodeArray($value, $type->arguments[0]),
            'Tuple' => $this->decodeTuple($value, $type),
            'Nested' => $this->decodeNested($value, $type),
            'Map' => $this->decodeMap($value, $type),
            'Point', 'MultiPoint', 'Ring', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon', 'Geometry' => $this->decodeCoordinates($value),
            default => str_starts_with($type->name, 'Interval') ? (int) $value : $value,
        };
    }

    /**
     * Decode array elements without reparsing their shared declaration.
     *
     * @param list<mixed> $values
     * @return list<mixed>
     */
    protected function decodeArray(array $values, Type $type): array
    {
        foreach ($values as $index => $value) {
            $values[$index] = $this->decode($value, $type);
        }

        return $values;
    }

    /**
     * Decode tuple fields while retaining named objects and positional lists.
     *
     * @param list<mixed>|stdClass $value
     * @return list<mixed>|stdClass
     */
    protected function decodeTuple(array|stdClass $value, Type $type): array|stdClass
    {
        /** @var CompositeType $type */
        if (is_array($value)) {
            $values = [];

            foreach ($type->arguments as $index => $child) {
                $values[] = $this->decode($value[$index], $child);
            }

            return $values;
        }

        $values = new stdClass;

        foreach ($type->fieldNames as $index => $name) {
            $values->{$name} = $this->decode($value->{$name}, $type->arguments[$index]);
        }

        return $values;
    }

    /**
     * Decode Nested rows from their own field definitions without synthesizing a Tuple type.
     *
     * @param list<list<mixed>|stdClass> $values
     * @return list<list<mixed>|stdClass>
     */
    protected function decodeNested(array $values, Type $type): array
    {
        foreach ($values as $index => $value) {
            $values[$index] = $this->decodeTuple($value, $type);
        }

        return $values;
    }

    /**
     * Decode ordered Map entries while retaining their native declaration for rebinding.
     *
     * @param list<stdClass> $entries
     */
    protected function decodeMap(array $entries, Type $type): MapValue
    {
        /** @var CompositeType $type */
        $pairs = [];

        foreach ($entries as $entry) {
            $pairs[] = [
                $this->decode($entry->keys, $type->arguments[0]),
                $this->decode($entry->values, $type->arguments[1]),
            ];
        }

        return MapValue::fromPairs($pairs, $type);
    }

    /**
     * Decode Float64 coordinates without guessing a geo subtype from its array nesting.
     *
     * @param Coordinates<float|int|string> $values
     * @return Coordinates<float>
     */
    protected function decodeCoordinates(array $values): array
    {
        foreach ($values as $index => $value) {
            $values[$index] = is_array($value)
                ? $this->decodeCoordinates($value)
                : $this->decodeFloat($value);
        }

        return $values;
    }

    /**
     * Restore floating-point values, including quoted non-finite values.
     */
    protected function decodeFloat(float|int|string $value): float
    {
        return match ($value) {
            'nan' => NAN,
            'inf' => INF,
            '-inf' => -INF,
            default => (float) $value,
        };
    }
}
