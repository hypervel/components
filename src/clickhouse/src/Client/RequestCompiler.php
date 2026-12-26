<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use BackedEnum;
use DateTimeInterface;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Support\Enumerable;
use InvalidArgumentException;
use stdClass;
use Stringable;
use UnitEnum;

use function abs;
use function array_is_list;
use function array_key_exists;
use function count;
use function get_object_vars;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_scalar;
use function is_string;
use function iterator_to_array;
use function json_encode;
use function preg_match;
use function str_pad;
use function strtr;
use function substr;

/**
 * @phpstan-import-type CompositeType from Type
 * @phpstan-type ResolvedBinding array{offset: int, length: int, name: ?string, wireName: ?string, parameter: Parameter}
 */
class RequestCompiler
{
    protected const int MAX_DEPTH = 512;

    /**
     * Create a compiler with shared SQL and JSON codecs.
     */
    public function __construct(
        protected readonly SqlLexer $lexer,
        protected readonly BinaryJsonEncoder $json,
    ) {
    }

    /**
     * Compile one bound operation without interpolating its values into SQL.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function compile(string $sql, array $bindings = []): Request
    {
        $resolved = $this->resolve($sql, $bindings);
        $compiled = '';
        $parameters = [];
        $offset = 0;

        foreach ($resolved as $binding) {
            $compiled .= substr($sql, $offset, $binding['offset'] - $offset);
            $name = $binding['wireName'];
            $parameter = $binding['parameter'];

            if ($name === null) {
                $compiled .= 'NULL';
            } else {
                $compiled .= '{' . $name . ':' . $parameter->type . '}';
                $parameters[$name] ??= $this->encode($parameter->type->getSerializationType(), $parameter->value);
            }

            $offset = $binding['offset'] + $binding['length'];
        }

        return new Request($compiled . substr($sql, $offset), $sql, $parameters, $resolved);
    }

    /**
     * Resolve matched placeholders once for execution or tolerant diagnostics.
     *
     * @param array<array-key, mixed> $bindings
     * @return list<ResolvedBinding>
     */
    public function resolve(string $sql, array $bindings = [], bool $strict = true): array
    {
        if (! $strict && $bindings === []) {
            return [];
        }

        $placeholders = iterator_to_array($this->lexer->placeholders($sql), false);
        $reserved = [];

        foreach ($placeholders as $placeholder) {
            if ($placeholder['name'] !== null) {
                $reserved[$placeholder['name']] = true;
            }
        }

        $positional = [];
        $named = [];

        foreach ($bindings as $key => $value) {
            if (is_int($key)) {
                $positional[] = $value;
            } else {
                $named[$key] = $value;
            }
        }

        $resolved = [];
        $used = [];
        $position = 0;
        $nextName = 0;

        foreach ($placeholders as $placeholder) {
            $name = $placeholder['name'];
            $key = $name ?? $position++;
            $values = $name === null ? $positional : $named;

            if (! array_key_exists($key, $values)) {
                if ($strict) {
                    throw new InvalidArgumentException("Missing ClickHouse binding [{$key}].");
                }

                continue;
            }

            // Missing diagnostic declarations are deliberately never parsed.
            $type = $placeholder['type'] === null ? null : Type::parse($placeholder['type']);

            if ($name !== null && isset($used[$name])) {
                $parameter = $used[$name]['parameter'];
                $wireName = $used[$name]['wireName'];

                if ((string) $parameter->type !== (string) $type) {
                    throw new InvalidArgumentException("Conflicting ClickHouse types for binding [{$name}].");
                }
            } else {
                $parameter = $this->normalize($values[$key], $type);
                $wireName = $name;

                if ($name === null && $parameter->type->name === 'Nothing') {
                    $wireName = null;
                } elseif ($name === null || $name === '_request_body') {
                    // The server gives _request_body a different, lossy nullable parser.
                    do {
                        $wireName = 'p' . $nextName++;
                    } while (isset($reserved[$wireName]));
                }

                if ($name !== null) {
                    $used[$name] = ['wireName' => $wireName, 'parameter' => $parameter];
                }
            }

            $resolved[] = [
                'offset' => $placeholder['offset'],
                'length' => $placeholder['length'],
                'name' => $name,
                'wireName' => $wireName,
                'parameter' => $parameter,
            ];
        }

        if ($strict && ($position !== count($positional) || count($used) !== count($named))) {
            throw new InvalidArgumentException('Too many ClickHouse bindings for the query.');
        }

        return $resolved;
    }

    /**
     * Snapshot a value under its declared type or infer one without coercing unlike values.
     */
    protected function normalize(mixed $value, ?Type $type = null, int $depth = 0): Parameter
    {
        if ($value instanceof Parameter) {
            if ($type !== null && (string) $type !== (string) $value->type) {
                throw new InvalidArgumentException('The explicit parameter type conflicts with its placeholder declaration.');
            }

            $type = $value->type;
            $value = $value->value;
        }

        $normalized = $this->normalizeValue($value, $type?->getSerializationType(), $depth);

        return $type === null || $type === $normalized->type ? $normalized : Parameter::of($type, $normalized->value);
    }

    /**
     * Normalize a child wrapper against the enclosing parameter's wire shape.
     */
    protected function normalizeNestedValue(mixed $value, ?Type $type, int $depth): Parameter
    {
        if ($value instanceof Parameter) {
            if ($type !== null && (string) $type !== (string) $value->type
                && (string) $type !== (string) $value->type->getSerializationType()) {
                throw new InvalidArgumentException('The explicit child parameter type conflicts with its enclosing type.');
            }

            return $this->normalize($value, depth: $depth);
        }

        return $this->normalizeValue($value, $type, $depth);
    }

    /**
     * Normalize values while reusing the already resolved structural child types.
     */
    protected function normalizeValue(mixed $value, ?Type $type, int $depth): Parameter
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new InvalidArgumentException('Maximum ClickHouse parameter nesting depth exceeded.');
        }

        if ($type === null && is_scalar($value)) {
            return self::inferScalar($value);
        }

        if ($value instanceof Expression) {
            throw new InvalidArgumentException('SQL expressions belong in the query, not its parameter values.');
        }

        if ($type !== null && in_array($type->name, ['Nullable', 'LowCardinality', 'SimpleAggregateFunction'], true)) {
            if ($type->name === 'Nullable' && $value === null) {
                return Parameter::of($type, null);
            }

            /** @var Type $child */
            $child = $type->arguments[$type->name === 'SimpleAggregateFunction' ? 1 : 0];

            return Parameter::of($type, $this->normalizeNestedValue($value, $child, $depth + 1)->value);
        }

        if ($type?->name === 'JSON') {
            return Parameter::of($type, is_string($value) ? $value : $this->json->encode($value));
        }

        if ($type !== null && in_array($type->name, ['Variant', 'Dynamic'], true)) {
            return Parameter::of($type, $value === null ? null : $this->normalize($value, depth: $depth + 1));
        }

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        } elseif ($value instanceof UnitEnum) {
            $value = $value->name;
        } elseif ($value instanceof Enumerable) {
            $value = $value->all();
        } elseif ($value instanceof Arrayable && ! $value instanceof MapValue) {
            $value = $value->toArray();
        } elseif ($value instanceof Stringable && ! $value instanceof DateTimeInterface) {
            $value = (string) $value;
        }

        if ($type?->name === 'Geometry') {
            $shape = $value === null || $value instanceof Parameter ? null : $this->getGeometryType($value, $depth);

            return Parameter::of($type, $value === null ? null : $this->normalize($value, $shape, $depth + 1));
        }

        if ($value instanceof DateTimeInterface) {
            $type ??= Type::dateTime64(6, 'UTC');

            return Parameter::of($type, $this->normalizeDateTime($value, $type));
        }

        if ($value instanceof MapValue || $type?->name === 'Map') {
            if ($type === null && $value instanceof MapValue && $value->type !== null) {
                return $this->normalize($value, $value->type, $depth);
            }

            return $this->normalizeMap($value, $type, $depth);
        }

        if ($type?->name === 'Tuple') {
            $named = $value instanceof stdClass && $type->fieldNames !== [];

            if ($named) {
                $value = get_object_vars($value);
            }

            if (! is_array($value) || count($value) !== count($type->arguments)) {
                throw new InvalidArgumentException('A Tuple parameter requires one value for each declared field.');
            }

            $values = [];
            $named = $named || ($type->fieldNames !== [] && ! array_is_list($value));

            /** @var Type $child */
            foreach ($type->arguments as $index => $child) {
                $key = $named ? $type->fieldNames[$index] : $index;

                if (! array_key_exists($key, $value)) {
                    throw new InvalidArgumentException("Missing Tuple field [{$key}].");
                }

                $values[] = $this->normalizeNestedValue($value[$key], $child, $depth + 1)->value;
            }

            return Parameter::of($type, $values);
        }

        if (is_array($value)) {
            if (! array_is_list($value)) {
                throw new InvalidArgumentException('Use an explicit Tuple, Map, or JSON type for associative parameter values.');
            }

            if ($type !== null && $type->name !== 'Array') {
                throw new InvalidArgumentException("A {$type->name} parameter does not accept a list.");
            }

            $values = [];
            /** @var null|Type $child */
            $child = $type?->arguments[0] ?? null;
            $inferred = null;

            foreach ($value as $entry) {
                $parameter = $this->normalizeNestedValue($entry, $child, $depth + 1);
                $values[] = $parameter->value;

                if ($child === null) {
                    $inferred = $this->mergeInferredTypes($inferred, $parameter->type);
                }
            }

            return Parameter::of($type ?? Type::array($this->requireInferredType($inferred)), $values);
        }

        if ($value === null) {
            if ($type !== null && $type->name !== 'Nothing') {
                throw new InvalidArgumentException('A null parameter requires a nullable type.');
            }

            return Parameter::of($type ?? Type::nothing(), null);
        }

        if (! is_scalar($value)) {
            throw new InvalidArgumentException('Unsupported ClickHouse parameter value. Supply a scalar, collection, MapValue, or explicit type.');
        }

        if ($type === null) {
            return self::inferScalar($value);
        }

        if (in_array($type->name, ['Array', 'Tuple', 'Map', 'Nested'], true)) {
            throw new InvalidArgumentException("A {$type->name} parameter requires a composite value.");
        }

        if ($type->name === 'Identifier' && (! is_string($value) || $value === '')) {
            throw new InvalidArgumentException('An Identifier parameter requires one nonempty string component.');
        }

        return Parameter::of($type, $value);
    }

    /**
     * Infer the native parameter type for a scalar value.
     */
    private static function inferScalar(bool|float|int|string $value): Parameter
    {
        return Parameter::of(match (true) {
            is_bool($value) => Type::bool(),
            is_int($value) => Type::int64(),
            is_float($value) => Type::float64(),
            default => Type::string(),
        }, $value);
    }

    /**
     * Preserve Map pair order and duplicates while detaching their values.
     */
    protected function normalizeMap(mixed $value, ?Type $type, int $depth): Parameter
    {
        if (is_array($value)) {
            $value = MapValue::fromArray($value);
        }

        if (! $value instanceof MapValue) {
            throw new InvalidArgumentException('A Map parameter requires an array or MapValue.');
        }

        if ($type !== null && $type->name !== 'Map') {
            throw new InvalidArgumentException('A MapValue parameter requires a Map type.');
        }

        $pairs = [];
        /** @var null|CompositeType $type */
        $keyType = $type?->arguments[0] ?? null;
        $valueType = $type?->arguments[1] ?? null;
        $inferredKey = null;
        $inferredValue = null;

        foreach ($value->pairs() as [$key, $entry]) {
            $key = $this->normalizeNestedValue($key, $keyType, $depth + 1);
            $entry = $this->normalizeNestedValue($entry, $valueType, $depth + 1);
            $pairs[] = [$key->value, $entry->value];

            if ($type === null) {
                $inferredKey = $this->mergeInferredTypes($inferredKey, $key->type);
                $inferredValue = $this->mergeInferredTypes($inferredValue, $entry->type);
            }
        }

        $type ??= Type::map($this->requireInferredType($inferredKey), $this->requireInferredType($inferredValue));

        return Parameter::of($type, MapValue::fromPairs($pairs, $type));
    }

    /**
     * Infer only homogeneous types, allowing null members without guessing a common scalar.
     */
    protected function mergeInferredTypes(?Type $previous, Type $type): Type
    {
        if ($previous === null || $previous === $type || (string) $previous === (string) $type) {
            return $type;
        }

        if ($previous->name === 'Nothing') {
            return $type->name === 'Nullable' ? $type : Type::nullable($type);
        }

        if ($type->name === 'Nothing') {
            return $previous->name === 'Nullable' ? $previous : Type::nullable($previous);
        }

        if ($previous->name === 'Nullable' && (string) $previous->arguments[0] === (string) $type) {
            return $previous;
        }

        if ($type->name === 'Nullable' && (string) $type->arguments[0] === (string) $previous) {
            return $type;
        }

        throw new InvalidArgumentException('Mixed parameter values require an explicit ClickHouse type.');
    }

    /**
     * Require an explicit type when a collection cannot supply one.
     */
    protected function requireInferredType(?Type $type): Type
    {
        if ($type === null || $type->name === 'Nothing') {
            throw new InvalidArgumentException('Empty or all-null parameter values require an explicit ClickHouse type.');
        }

        return $type;
    }

    /**
     * Choose native point/list syntax without choosing the server's geometry subtype.
     */
    protected function getGeometryType(mixed $value, int $depth): Type
    {
        $levels = 0;

        while (is_array($value) && array_is_list($value)) {
            if ($depth++ >= self::MAX_DEPTH) {
                throw new InvalidArgumentException('Maximum ClickHouse parameter nesting depth exceeded.');
            }

            ++$levels;

            if ($value === []) {
                ++$levels;

                break;
            }

            $value = $value[0];
        }

        if ($levels === 0) {
            throw new InvalidArgumentException('A Geometry parameter requires a point coordinate list or nested lists of points.');
        }

        $type = Type::tuple([Type::float64(), Type::float64()]);

        for ($level = 1; $level < $levels; ++$level) {
            $type = Type::array($type);
        }

        return $type;
    }

    /**
     * Encode object instants exactly under the server's Basic parameter parser.
     */
    protected function normalizeDateTime(DateTimeInterface $value, Type $type): string
    {
        if (in_array($type->name, ['Date', 'Date32'], true)) {
            return $value->format('Y-m-d');
        }

        if ($type->name === 'DateTime') {
            return (string) $value->getTimestamp();
        }

        if ($type->name !== 'DateTime64') {
            throw new InvalidArgumentException('DateTime objects require a Date, Date32, DateTime, or DateTime64 parameter type.');
        }

        // U.u combines negative whole seconds with a positive fraction, not a signed decimal.
        $microseconds = $value->getTimestamp() * 1_000_000 + (int) $value->format('u');
        $absolute = abs($microseconds);

        return ($microseconds < 0 ? '-' : '') . intdiv($absolute, 1_000_000)
            . '.' . str_pad((string) ($absolute % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Encode normalized values using native escaped or nested quoted text.
     */
    protected function encode(Type $type, mixed $value, bool $quoted = false): string
    {
        if (in_array($type->name, ['LowCardinality', 'SimpleAggregateFunction'], true)) {
            // @phpstan-ignore argument.type (the child type is at index 1 for SimpleAggregateFunction and index 0 otherwise)
            return $this->encode($type->arguments[$type->name === 'SimpleAggregateFunction' ? 1 : 0], $value, $quoted);
        }

        if ($value === null) {
            return $quoted ? 'NULL' : '\N';
        }

        if ($type->name === 'Nullable') {
            /** @var CompositeType $type */
            return $this->encode($type->arguments[0], $value, $quoted);
        }

        if ($type->name === 'Identifier') {
            return $value;
        }

        if ($value instanceof Parameter) {
            $encoded = $this->encode($value->type->getSerializationType(), $value->value, $quoted);

            // Polymorphic types decode a field, then parse their subtype from those bytes.
            return $quoted ? $encoded : $this->escape($encoded);
        }

        if ($type->name === 'Map') {
            /** @var CompositeType $type */
            $entries = [];

            foreach ($value->pairs() as [$key, $entry]) {
                $entries[] = $this->encode($type->arguments[0], $key, true)
                    . ':' . $this->encode($type->arguments[1], $entry, true);
            }

            return '{' . implode(',', $entries) . '}';
        }

        if ($type->name === 'Array' || $type->name === 'Tuple') {
            /** @var CompositeType $type */
            $entries = [];

            foreach ($value as $index => $entry) {
                $entries[] = $this->encode($type->arguments[$type->name === 'Array' ? 0 : $index], $entry, true);
            }

            return $type->name === 'Array' ? '[' . implode(',', $entries) . ']' : '(' . implode(',', $entries) . ')';
        }

        $text = match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_float($value) => self::formatFloat($value),
            default => (string) $value,
        };

        if ($quoted) {
            if (in_array($type->name, ['String', 'FixedString', 'JSON', 'Date', 'Date32', 'DateTime', 'DateTime64', 'Time', 'Time64', 'UUID', 'IPv4', 'IPv6', 'Enum', 'Enum8', 'Enum16', 'AggregateFunction'], true)) {
                return "'" . strtr($text, ['\\' => '\\\\', "'" => "\\'"]) . "'";
            }

            if (is_string($value) && preg_match('/\A[A-Za-z0-9_.+-]+\z/', $value) !== 1) {
                throw new InvalidArgumentException("A nested ClickHouse [{$type}] parameter value contains characters that are not valid for its type.");
            }

            return $text;
        }

        return $this->escape($text);
    }

    /**
     * Format native floating-point text without losing precision or nonfinite values.
     */
    public static function formatFloat(float $value): string
    {
        return match (true) {
            is_nan($value) => 'nan',
            is_infinite($value) => $value > 0 ? 'inf' : '-inf',
            default => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        };
    }

    /**
     * Escape native field delimiters while preserving every other byte.
     */
    protected function escape(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\r" => '\r']);
    }
}
