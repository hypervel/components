<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use BackedEnum;
use DateTimeInterface;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Support\Enumerable;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use stdClass;
use Stringable;
use UnitEnum;

use function array_is_list;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_nan;
use function is_object;
use function is_scalar;
use function is_string;
use function json_encode;
use function strtr;

readonly class BinaryJsonEncoder
{
    protected const int MAX_DEPTH = 512;

    protected const array STRING_ESCAPES = [
        '"' => '\"', '\\' => '\\\\',
        "\x00" => '\u0000', "\x01" => '\u0001', "\x02" => '\u0002', "\x03" => '\u0003',
        "\x04" => '\u0004', "\x05" => '\u0005', "\x06" => '\u0006', "\x07" => '\u0007',
        "\x08" => '\b', "\x09" => '\t', "\x0a" => '\n', "\x0b" => '\u000b',
        "\x0c" => '\f', "\x0d" => '\r', "\x0e" => '\u000e', "\x0f" => '\u000f',
        "\x10" => '\u0010', "\x11" => '\u0011', "\x12" => '\u0012', "\x13" => '\u0013',
        "\x14" => '\u0014', "\x15" => '\u0015', "\x16" => '\u0016', "\x17" => '\u0017',
        "\x18" => '\u0018', "\x19" => '\u0019', "\x1a" => '\u001a', "\x1b" => '\u001b',
        "\x1c" => '\u001c', "\x1d" => '\u001d', "\x1e" => '\u001e', "\x1f" => '\u001f',
    ];

    /**
     * Encode a JSON value without replacing non-UTF-8 String bytes or Map entries.
     */
    public function encode(mixed $value, bool $mapsAsPairs = false): string
    {
        $value = $this->normalizeValue($value, $mapsAsPairs, 0);

        return $this->encodeValue($value, $mapsAsPairs, 0);
    }

    /**
     * Normalize changed members without copying scalar-only arrays.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    protected function normalizeArray(array $values, bool &$mapsAsPairs, int $depth): array
    {
        // Scalar members skip normalizeValue(); native row encoding still needs its depth limit.
        if ($values !== [] && $depth + 1 >= self::MAX_DEPTH) {
            throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }

        foreach ($values as $key => $value) {
            if ($value === null || is_scalar($value)) {
                continue;
            }

            $normalized = $this->normalizeValue($value, $mapsAsPairs, $depth + 1);

            if ($normalized !== $value) {
                $values[$key] = $normalized;
            }
        }

        return $values;
    }

    /**
     * Snapshot values and select Map input mode before emitting any bytes.
     */
    protected function normalizeValue(mixed $value, bool &$mapsAsPairs, int $depth): mixed
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof Expression) {
            throw new InvalidArgumentException('SQL expressions cannot be encoded as JSON values.');
        }

        if ($value instanceof MapValue) {
            $type = $value->type?->arguments[0] ?? null;

            while ($type instanceof Type && in_array($type->name, ['Nullable', 'LowCardinality'], true)) {
                $type = $type->arguments[0] ?? null;
            }

            if ($type instanceof Type && in_array($type->name, [
                'Bool', 'Array', 'Tuple', 'Nested', 'Map', 'Variant', 'Dynamic', 'JSON', 'Object',
                'Point', 'MultiPoint', 'Ring', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon', 'Geometry', 'QBit',
            ], true)) {
                $mapsAsPairs = true;
            }

            $pairs = $value->pairs();

            foreach ($pairs as $index => [$key, $entry]) {
                $normalizedKey = $this->normalizeValue($key, $mapsAsPairs, $depth + 1);
                $normalizedEntry = $this->normalizeValue($entry, $mapsAsPairs, $depth + 1);
                $mapsAsPairs = $mapsAsPairs || (! is_string($normalizedKey) && ! is_int($normalizedKey) && ! is_float($normalizedKey));

                if ($normalizedKey !== $key || $normalizedEntry !== $entry) {
                    $pairs[$index] = [$normalizedKey, $normalizedEntry];
                }
            }

            return $pairs === $value->pairs() ? $value : MapValue::fromPairs($pairs, $value->type);
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        // Collection conversions otherwise project nested Maps before we see them.
        if ($value instanceof Enumerable) {
            return $this->normalizeArray($value->all(), $mapsAsPairs, $depth);
        }

        if ($value instanceof JsonSerializable) {
            $serialized = $value->jsonSerialize();

            return $serialized === $value
                ? (object) $this->normalizeArray(get_object_vars($value), $mapsAsPairs, $depth)
                : $this->normalizeValue($serialized, $mapsAsPairs, $depth + 1);
        }

        if ($value instanceof Arrayable) {
            return $this->normalizeArray($value->toArray(), $mapsAsPairs, $depth);
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_array($value)) {
            return $this->normalizeArray($value, $mapsAsPairs, $depth);
        }

        if (is_object($value)) {
            return $value instanceof JsonNumber
                ? $value
                : (object) $this->normalizeArray(get_object_vars($value), $mapsAsPairs, $depth);
        }

        throw new JsonException('Type is not supported', JSON_ERROR_UNSUPPORTED_TYPE);
    }

    /**
     * Encode prepared scalar and composite values without repeating conversions.
     */
    protected function encodeValue(mixed $value, bool $mapsAsPairs, int $depth): string
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }

        if (is_string($value)) {
            return $this->encodeString($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if ($value instanceof MapValue) {
            $entries = [];

            foreach ($value->pairs() as [$key, $entry]) {
                if ($mapsAsPairs) {
                    // Native Map entries are named tuples under our JSON input settings.
                    $entries[] = '{"keys":' . $this->encodeValue($key, $mapsAsPairs, $depth + 1)
                        . ',"values":' . $this->encodeValue($entry, $mapsAsPairs, $depth + 1) . '}';
                } else {
                    $key = $this->encodeValue($key, $mapsAsPairs, $depth + 1);
                    $entries[] = ($key[0] === '"' ? $key : $this->encodeString($key)) . ':' . $this->encodeValue($entry, $mapsAsPairs, $depth + 1);
                }
            }

            return $mapsAsPairs ? '[' . implode(',', $entries) . ']' : '{' . implode(',', $entries) . '}';
        }

        if (is_array($value) || $value instanceof stdClass) {
            $object = $value instanceof stdClass || ! array_is_list($value);
            $entries = [];

            // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
            foreach ($value as $key => $entry) {
                $encoded = $this->encodeValue($entry, $mapsAsPairs, $depth + 1);
                $entries[] = $object ? $this->encodeString((string) $key) . ':' . $encoded : $encoded;
            }

            return $object ? '{' . implode(',', $entries) . '}' : '[' . implode(',', $entries) . ']';
        }

        if ($value instanceof JsonNumber) {
            return $value->value;
        }

        if (is_float($value) && ! is_finite($value)) {
            return $this->encodeString(is_nan($value) ? 'nan' : ($value > 0 ? 'inf' : '-inf'));
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Escape JSON syntax and controls without replacing binary String bytes.
     */
    protected function encodeString(string $value): string
    {
        return '"' . strtr($value, self::STRING_ESCAPES) . '"';
    }
}
