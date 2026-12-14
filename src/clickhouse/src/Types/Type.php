<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Types;

use InvalidArgumentException;
use Stringable;

use function array_is_list;
use function array_keys;
use function array_map;
use function array_pop;
use function array_values;
use function chr;
use function count;
use function ctype_digit;
use function hexdec;
use function implode;
use function in_array;
use function preg_match;
use function preg_replace_callback;
use function strlen;
use function strspn;
use function strtolower;
use function strtr;
use function substr;
use function trim;
use function ucfirst;

readonly class Type implements Stringable
{
    /**
     * Create a type from validated children or structurally safe SQL fragments.
     *
     * @param list<string|Type> $arguments
     * @param list<string> $fieldNames
     */
    protected function __construct(
        public string $name,
        public array $arguments = [],
        public array $fieldNames = [],
        protected bool $raw = false,
    ) {
    }

    /**
     * Parse a server type declaration without interpreting server-owned expressions.
     */
    public static function parse(string $declaration): self
    {
        $offset = 0;
        $type = self::parseType($declaration, $offset);
        self::skipWhitespace($declaration, $offset);

        if ($offset !== strlen($declaration)) {
            throw new InvalidArgumentException('Unexpected content after the ClickHouse type declaration.');
        }

        return $type;
    }

    /**
     * Preserve opaque server syntax while enforcing the parameter type boundary.
     */
    public static function raw(string $declaration): self
    {
        self::validateFragment($declaration);

        return new self($declaration, raw: true);
    }

    /**
     * Create an Int8 type.
     */
    public static function int8(): self
    {
        return new self('Int8');
    }

    /**
     * Create an Int16 type.
     */
    public static function int16(): self
    {
        return new self('Int16');
    }

    /**
     * Create an Int32 type.
     */
    public static function int32(): self
    {
        return new self('Int32');
    }

    /**
     * Create an Int64 type.
     */
    public static function int64(): self
    {
        static $type = new self('Int64');

        return $type;
    }

    /**
     * Create an Int128 type.
     */
    public static function int128(): self
    {
        return new self('Int128');
    }

    /**
     * Create an Int256 type.
     */
    public static function int256(): self
    {
        return new self('Int256');
    }

    /**
     * Create a UInt8 type.
     */
    public static function uint8(): self
    {
        return new self('UInt8');
    }

    /**
     * Create a UInt16 type.
     */
    public static function uint16(): self
    {
        return new self('UInt16');
    }

    /**
     * Create a UInt32 type.
     */
    public static function uint32(): self
    {
        return new self('UInt32');
    }

    /**
     * Create a UInt64 type.
     */
    public static function uint64(): self
    {
        return new self('UInt64');
    }

    /**
     * Create a UInt128 type.
     */
    public static function uint128(): self
    {
        return new self('UInt128');
    }

    /**
     * Create a UInt256 type.
     */
    public static function uint256(): self
    {
        return new self('UInt256');
    }

    /**
     * Create a Float32 type.
     */
    public static function float32(): self
    {
        return new self('Float32');
    }

    /**
     * Create a Float64 type.
     */
    public static function float64(): self
    {
        static $type = new self('Float64');

        return $type;
    }

    /**
     * Create a BFloat16 type.
     */
    public static function bfloat16(): self
    {
        return new self('BFloat16');
    }

    /**
     * Create a Decimal type with the given precision and scale.
     */
    public static function decimal(int $precision, int $scale): self
    {
        self::validateRange($precision, 1, 76, 'Decimal precision');
        self::validateRange($scale, 0, $precision, 'Decimal scale');

        return new self('Decimal', [(string) $precision, (string) $scale]);
    }

    /**
     * Create a Decimal32 type.
     */
    public static function decimal32(int $scale): self
    {
        self::validateRange($scale, 0, 9, 'Decimal32 scale');

        return new self('Decimal32', [(string) $scale]);
    }

    /**
     * Create a Decimal64 type.
     */
    public static function decimal64(int $scale): self
    {
        self::validateRange($scale, 0, 18, 'Decimal64 scale');

        return new self('Decimal64', [(string) $scale]);
    }

    /**
     * Create a Decimal128 type.
     */
    public static function decimal128(int $scale): self
    {
        self::validateRange($scale, 0, 38, 'Decimal128 scale');

        return new self('Decimal128', [(string) $scale]);
    }

    /**
     * Create a Decimal256 type.
     */
    public static function decimal256(int $scale): self
    {
        self::validateRange($scale, 0, 76, 'Decimal256 scale');

        return new self('Decimal256', [(string) $scale]);
    }

    /**
     * Create a Bool type.
     */
    public static function bool(): self
    {
        static $type = new self('Bool');

        return $type;
    }

    /**
     * Create a String type.
     */
    public static function string(): self
    {
        static $type = new self('String');

        return $type;
    }

    /**
     * Create a fixed-length binary string type.
     */
    public static function fixedString(int $length): self
    {
        self::validateRange($length, 1, PHP_INT_MAX, 'FixedString length');

        return new self('FixedString', [(string) $length]);
    }

    /**
     * Create a UUID type.
     */
    public static function uuid(): self
    {
        return new self('UUID');
    }

    /**
     * Create a Date type.
     */
    public static function date(): self
    {
        return new self('Date');
    }

    /**
     * Create a Date32 type.
     */
    public static function date32(): self
    {
        return new self('Date32');
    }

    /**
     * Create a DateTime type with an optional server timezone.
     */
    public static function dateTime(?string $timezone = null): self
    {
        return new self('DateTime', $timezone === null ? [] : [self::quoteTimezone($timezone)]);
    }

    /**
     * Create a fractional DateTime type with an optional server timezone.
     */
    public static function dateTime64(int $precision = 6, ?string $timezone = null): self
    {
        self::validateRange($precision, 0, 9, 'DateTime64 precision');
        $arguments = [(string) $precision];

        if ($timezone !== null) {
            $arguments[] = self::quoteTimezone($timezone);
        }

        return new self('DateTime64', $arguments);
    }

    /**
     * Create a Time type.
     */
    public static function time(): self
    {
        return new self('Time');
    }

    /**
     * Create a fractional Time type.
     */
    public static function time64(int $precision = 6): self
    {
        self::validateRange($precision, 0, 9, 'Time64 precision');

        return new self('Time64', [(string) $precision]);
    }

    /**
     * Create an interval type for a native time unit.
     */
    public static function interval(string $unit): self
    {
        $unit = ucfirst(strtolower($unit));

        if (! in_array($unit, ['Nanosecond', 'Microsecond', 'Millisecond', 'Second', 'Minute', 'Hour', 'Day', 'Week', 'Month', 'Quarter', 'Year'], true)) {
            throw new InvalidArgumentException('Unknown ClickHouse interval unit.');
        }

        return new self('Interval' . $unit);
    }

    /**
     * Create an IPv4 type.
     */
    public static function ipv4(): self
    {
        return new self('IPv4');
    }

    /**
     * Create an IPv6 type.
     */
    public static function ipv6(): self
    {
        return new self('IPv6');
    }

    /**
     * Create an Enum8 type from labels and their stored values.
     *
     * @param array<array-key, int> $values
     */
    public static function enum8(array $values): self
    {
        return self::enum('Enum8', $values, -128, 127);
    }

    /**
     * Create an Enum16 type from labels and their stored values.
     *
     * @param array<array-key, int> $values
     */
    public static function enum16(array $values): self
    {
        return self::enum('Enum16', $values, -32768, 32767);
    }

    /**
     * Create an Array type.
     */
    public static function array(self $type): self
    {
        return new self('Array', [$type]);
    }

    /**
     * Create a Map type with explicit key and value types.
     */
    public static function map(self $key, self $value): self
    {
        return new self('Map', [$key, $value]);
    }

    /**
     * Create an unnamed tuple from a list or a named tuple from an associative array.
     *
     * @param array<array-key, Type> $types
     */
    public static function tuple(array $types): self
    {
        return self::fields('Tuple', $types);
    }

    /**
     * Create a Nested type from its field types.
     *
     * @param array<array-key, Type> $types
     */
    public static function nested(array $types): self
    {
        return self::fields('Nested', $types);
    }

    /**
     * Create a Nullable type.
     */
    public static function nullable(self $type): self
    {
        return new self('Nullable', [$type]);
    }

    /**
     * Create a LowCardinality type.
     */
    public static function lowCardinality(self $type): self
    {
        return new self('LowCardinality', [$type]);
    }

    /**
     * Create a JSON type, optionally retaining native path and settings clauses.
     */
    public static function json(string ...$arguments): self
    {
        foreach ($arguments as $argument) {
            self::validateFragment($argument);
        }

        return new self('JSON', array_values($arguments));
    }

    /**
     * Create a Dynamic type with an optional native type limit.
     */
    public static function dynamic(?int $maxTypes = null): self
    {
        if ($maxTypes !== null) {
            self::validateRange($maxTypes, 0, 254, 'Dynamic max_types');
        }

        return new self('Dynamic', $maxTypes === null ? [] : ['max_types=' . $maxTypes]);
    }

    /**
     * Create a Variant type from its alternatives.
     */
    public static function variant(self ...$types): self
    {
        if ($types === []) {
            throw new InvalidArgumentException('A ClickHouse Variant requires at least one alternative type.');
        }

        return new self('Variant', array_values($types));
    }

    /**
     * Create a Nothing type.
     */
    public static function nothing(): self
    {
        static $type = new self('Nothing');

        return $type;
    }

    /**
     * Create a bit-sliced vector type with the given dimension.
     */
    public static function qbit(self $type, int $dimension): self
    {
        self::validateRange($dimension, 1, PHP_INT_MAX, 'QBit dimension');

        return new self('QBit', [$type, (string) $dimension]);
    }

    /**
     * Create an aggregate-state type, preserving the native function expression.
     *
     * @param list<Type> $types
     */
    public static function aggregateFunction(string $function, array $types, ?int $version = null): self
    {
        self::validateFragment($function);
        $arguments = [];

        if ($version !== null) {
            self::validateRange($version, 0, PHP_INT_MAX, 'AggregateFunction version');
            $arguments[] = (string) $version;
        }

        return new self('AggregateFunction', [...$arguments, $function, ...self::typeArguments($types)]);
    }

    /**
     * Create a simple aggregate type that retains its underlying value types.
     *
     * @param list<Type> $types
     */
    public static function simpleAggregateFunction(string $function, array $types): self
    {
        self::validateFragment($function);

        return new self('SimpleAggregateFunction', [$function, ...self::typeArguments($types)]);
    }

    /**
     * Create a Point type.
     */
    public static function point(): self
    {
        return new self('Point');
    }

    /**
     * Create a MultiPoint type.
     */
    public static function multiPoint(): self
    {
        return new self('MultiPoint');
    }

    /**
     * Create a Ring type.
     */
    public static function ring(): self
    {
        return new self('Ring');
    }

    /**
     * Create a LineString type.
     */
    public static function lineString(): self
    {
        return new self('LineString');
    }

    /**
     * Create a MultiLineString type.
     */
    public static function multiLineString(): self
    {
        return new self('MultiLineString');
    }

    /**
     * Create a Polygon type.
     */
    public static function polygon(): self
    {
        return new self('Polygon');
    }

    /**
     * Create a MultiPolygon type.
     */
    public static function multiPolygon(): self
    {
        return new self('MultiPolygon');
    }

    /**
     * Create a Geometry type.
     */
    public static function geometry(): self
    {
        return new self('Geometry');
    }

    /**
     * Resolve text and JSON value shapes without changing the native declaration.
     */
    public function getSerializationType(): self
    {
        // Polymorphic values carry their own shape; casts still need native alternative names.
        if ($this->raw || $this->name === 'Variant') {
            return $this;
        }

        $arguments = $this->arguments;

        foreach ($arguments as $index => $argument) {
            if ($argument instanceof self) {
                $serialized = $argument->getSerializationType();

                if ($serialized !== $argument) {
                    $arguments[$index] = $serialized;
                }
            }
        }

        // Resolve the entire shape once so a collection reuses its children's types.
        return match ($this->name) {
            'Point' => self::tuple([self::float64(), self::float64()]),
            'MultiPoint', 'Ring', 'LineString' => self::array(self::point()->getSerializationType()),
            'MultiLineString', 'Polygon' => self::array(self::array(self::point()->getSerializationType())),
            'MultiPolygon' => self::array(self::array(self::array(self::point()->getSerializationType()))),
            'Nested' => self::array(new self('Tuple', $arguments, $this->fieldNames)),
            'QBit' => isset($arguments[0]) && $arguments[0] instanceof self ? self::array($arguments[0]) : $this,
            // Geometry retains the name needed for polymorphic input normalization.
            default => $arguments === $this->arguments ? $this : new self($this->name, $arguments, $this->fieldNames),
        };
    }

    /**
     * Render the declaration for schema SQL and typed parameters.
     */
    public function __toString(): string
    {
        if ($this->raw || ($this->arguments === [] && $this->name !== 'Tuple')) {
            return $this->name;
        }

        $arguments = [];

        foreach ($this->arguments as $index => $argument) {
            $name = $this->fieldNames[$index] ?? null;
            $arguments[] = ($name === null ? '' : self::quoteFieldName($name) . ' ') . $argument;
        }

        return $this->name . '(' . implode(', ', $arguments) . ')';
    }

    /**
     * Normalize field keys without confusing a tuple's children with SQL fragments.
     *
     * @param array<array-key, Type> $types
     */
    protected static function fields(string $name, array $types): self
    {
        $names = array_is_list($types) ? [] : array_map(strval(...), array_keys($types));

        if (in_array('', $names, true)) {
            throw new InvalidArgumentException('ClickHouse field names must not be empty.');
        }

        return new self($name, self::typeArguments($types), $names);
    }

    /**
     * Enforce native child types and discard caller array keys.
     *
     * @param array<array-key, Type> $types
     * @return list<Type>
     */
    protected static function typeArguments(array $types): array
    {
        return array_values(array_map(static fn (self $type): self => $type, $types));
    }

    /**
     * Quote enum labels and check the factory's integer storage range.
     *
     * @param array<array-key, int> $values
     */
    protected static function enum(string $name, array $values, int $minimum, int $maximum): self
    {
        if ($values === []) {
            throw new InvalidArgumentException('A ClickHouse enum requires at least one label.');
        }

        $arguments = [];
        $seen = [];

        foreach ($values as $label => $value) {
            self::validateRange($value, $minimum, $maximum, $name . ' value');

            if (isset($seen[$value])) {
                throw new InvalidArgumentException('ClickHouse enum values must be unique.');
            }

            $seen[$value] = true;
            $arguments[] = self::quote((string) $label) . ' = ' . $value;
        }

        return new self($name, $arguments);
    }

    /**
     * Check a factory-owned numeric argument without converting parsed SQL values.
     */
    protected static function validateRange(int $value, int $minimum, int $maximum, string $name): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException("{$name} must be between {$minimum} and {$maximum}.");
        }
    }

    /**
     * Quote a timezone while leaving server timezone availability to ClickHouse.
     */
    protected static function quoteTimezone(string $timezone): string
    {
        if ($timezone === '') {
            throw new InvalidArgumentException('A ClickHouse timezone must not be empty.');
        }

        return self::quote($timezone);
    }

    /**
     * Quote SQL string or identifier bytes without changing their value.
     */
    protected static function quote(string $value, string $quote = "'"): string
    {
        return $quote . strtr($value, [
            '\\' => '\\\\', $quote => '\\' . $quote,
            "\0" => '\0', "\n" => '\n', "\r" => '\r', "\t" => '\t',
            "\x08" => '\b', "\x0c" => '\f',
        ]) . $quote;
    }

    /**
     * Match native metadata's quoting of non-ordinary field identifiers.
     */
    protected static function quoteFieldName(string $name): string
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) ? $name : self::quote($name, '`');
    }

    /**
     * Parse child types from a shared cursor, avoiding nested substring rescans.
     */
    protected static function parseType(string $source, int &$offset): self
    {
        self::skipWhitespace($source, $offset);
        $name = self::readIdentifier($source, $offset);
        self::skipWhitespace($source, $offset);

        if (($source[$offset] ?? '') !== '(') {
            return new self($name);
        }

        ++$offset;
        self::skipWhitespace($source, $offset);
        $arguments = [];
        $fieldNames = [];
        $named = null;

        if (($source[$offset] ?? '') !== ')') {
            while (true) {
                $count = count($arguments);

                if ($name === 'Tuple' || $name === 'Nested') {
                    [$field, $type] = self::parseField($source, $offset);

                    if ($named !== null && $named !== ($field !== null)) {
                        throw new InvalidArgumentException('ClickHouse tuple fields must be either all named or all unnamed.');
                    }

                    $named = $field !== null;

                    if ($field !== null) {
                        $fieldNames[] = $field;
                    }

                    $arguments[] = $type;
                } elseif (in_array($name, ['Array', 'Map', 'Nullable', 'LowCardinality', 'Variant'], true)
                    || ($name === 'QBit' && $count === 0)
                    || ($name === 'SimpleAggregateFunction' && $count > 0)
                    || ($name === 'AggregateFunction' && $count > 0 && ! ($count === 1 && ctype_digit((string) $arguments[0])))) {
                    $arguments[] = self::parseType($source, $offset);
                } else {
                    $arguments[] = self::readFragment($source, $offset);
                }

                self::skipWhitespace($source, $offset);

                if (($source[$offset] ?? '') !== ',') {
                    break;
                }

                ++$offset;
            }
        }

        if (($source[$offset] ?? '') !== ')') {
            throw new InvalidArgumentException('Expected a closing parenthesis in the ClickHouse type declaration.');
        }

        ++$offset;

        return new self($name, $arguments, $fieldNames);
    }

    /**
     * Read an optional field name followed by its type.
     *
     * @return array{?string, Type}
     */
    protected static function parseField(string $source, int &$offset): array
    {
        self::skipWhitespace($source, $offset);
        $start = $offset;
        $quote = $source[$offset] ?? '';

        if ($quote === '`' || $quote === '"') {
            self::scanQuoted($source, $offset);
            $field = substr($source, $start + 1, $offset - $start - 2);
            $field = preg_replace_callback('/\\\(x[0-9A-Fa-f]{2}|.)|' . $quote . $quote . '/s', static function (array $match) use ($quote): string {
                if ($match[0] === $quote . $quote) {
                    return $quote;
                }

                $escaped = $match[1];

                return match ($escaped) {
                    '0' => "\0", 'a' => "\x07", 'b' => "\x08", 'e' => "\x1b", 'f' => "\x0c",
                    'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\x0b",
                    default => strlen($escaped) === 3 ? chr((int) hexdec(substr($escaped, 1))) : $escaped,
                };
            }, $field);
        } else {
            $field = self::readIdentifier($source, $offset);
            self::skipWhitespace($source, $offset);

            if (in_array($source[$offset] ?? '', ['(', ',', ')', ''], true)) {
                $offset = $start;

                return [null, self::parseType($source, $offset)];
            }
        }

        if ($field === '') {
            throw new InvalidArgumentException('ClickHouse field names must not be empty.');
        }

        return [$field, self::parseType($source, $offset)];
    }

    /**
     * Read a canonical type or unquoted field identifier.
     */
    protected static function readIdentifier(string $source, int &$offset): string
    {
        if (! preg_match('/\G[A-Za-z_$][A-Za-z0-9_$]*/', $source, $match, 0, $offset)) {
            throw new InvalidArgumentException('Expected an identifier in the ClickHouse type declaration.');
        }

        $offset += strlen($match[0]);

        return $match[0];
    }

    /**
     * Validate a complete fragment rather than accepting another type argument.
     */
    protected static function validateFragment(string $fragment): void
    {
        $offset = 0;
        self::readFragment($fragment, $offset);

        if ($offset !== strlen($fragment)) {
            throw new InvalidArgumentException('A ClickHouse type fragment must contain one balanced expression.');
        }
    }

    /**
     * Scan one SQL fragment, respecting nested expressions and quoted punctuation.
     */
    protected static function readFragment(string $source, int &$offset): string
    {
        $start = $offset;
        $stack = [];
        $length = strlen($source);

        while ($offset < $length) {
            $character = $source[$offset];

            if ($character === "'" || $character === '`' || $character === '"') {
                self::scanQuoted($source, $offset);

                continue;
            }

            if (($character === ',' || $character === ')') && $stack === []) {
                break;
            }

            if ($character === '(' || $character === '[') {
                $stack[] = $character === '(' ? ')' : ']';
            } elseif ($character === ')' || $character === ']') {
                if (array_pop($stack) !== $character) {
                    throw new InvalidArgumentException('Unbalanced delimiters in the ClickHouse type declaration.');
                }
            } elseif ($character === '{' || $character === '}' || $character === ';' || $character === '#' || $character === "\0"
                || ($character === '-' && ($source[$offset + 1] ?? '') === '-')
                || ($character === '/' && in_array($source[$offset + 1] ?? '', ['*', '/'], true))) {
                throw new InvalidArgumentException('ClickHouse types cannot contain unquoted placeholder boundaries, statement delimiters, or comments.');
            }

            ++$offset;
        }

        $fragment = trim(substr($source, $start, $offset - $start));

        if ($stack !== [] || $fragment === '') {
            throw new InvalidArgumentException('Expected a balanced, nonempty ClickHouse type argument.');
        }

        return $fragment;
    }

    /**
     * Advance past a quoted string or identifier without allocating its contents.
     */
    protected static function scanQuoted(string $source, int &$offset): void
    {
        $quote = $source[$offset++];
        $length = strlen($source);

        while ($offset < $length) {
            $character = $source[$offset++];

            if ($character === '\\') {
                ++$offset;
            } elseif ($character === $quote) {
                if (($source[$offset] ?? '') !== $quote) {
                    return;
                }

                ++$offset;
            }
        }

        throw new InvalidArgumentException('Unterminated quote in the ClickHouse type declaration.');
    }

    /**
     * Advance over SQL whitespace at the shared parser cursor.
     */
    protected static function skipWhitespace(string $source, int &$offset): void
    {
        $offset += strspn($source, " \t\r\n\v\f", $offset);
    }
}
