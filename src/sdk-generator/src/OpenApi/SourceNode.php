<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Hypervel\Yaml\BigInteger;
use LogicException;
use stdClass;

use function array_is_list;
use function count;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;

/**
 * @phpstan-type SourceValue null|array<array-key, SourceValue>|BigInteger|scalar|stdClass
 */
readonly class SourceNode
{
    /**
     * Retain decoded kinds and source locations without mutable parser objects.
     *
     * @param null|array<int|string, self>|BigInteger|bool|float|int|string $value
     */
    private function __construct(
        public SourceKind $kind,
        public array|BigInteger|string|int|float|bool|null $value,
        // Diagnostic provenance survives patches; it is not the current graph address.
        public SourcePointer $location,
    ) {
    }

    /**
     * Snapshot decoded values or explicitly typed patch values.
     *
     * @param SourceValue $value
     */
    public static function from(array|stdClass|BigInteger|string|int|float|bool|null $value, SourcePointer $location): self
    {
        if ($value instanceof stdClass || is_array($value)) {
            $kind = $value instanceof stdClass || ! array_is_list($value) ? SourceKind::Object : SourceKind::Array;
            $children = [];

            foreach ((array) $value as $key => $child) {
                $children[$key] = self::from($child, $location->child($key));
            }

            return new self($kind, $children, $location);
        }

        $kind = match (true) {
            is_string($value) => SourceKind::String,
            is_int($value), $value instanceof BigInteger => SourceKind::Integer,
            is_float($value) => SourceKind::Number,
            is_bool($value) => SourceKind::Boolean,
            default => SourceKind::Null,
        };

        return new self($kind, $value, $location);
    }

    /**
     * Return a child without confusing a null value with an absent member.
     */
    public function get(int|string $key): ?self
    {
        return is_array($this->value) ? $this->value[$key] ?? null : null;
    }

    /**
     * Return the members of an object.
     *
     * @return array<int|string, self>
     */
    public function members(): array
    {
        if ($this->kind !== SourceKind::Object) {
            throw $this->unexpectedKind(SourceKind::Object);
        }

        // @phpstan-ignore return.type (the kind check guarantees the container)
        return $this->value;
    }

    /**
     * Return the items of an array.
     *
     * @return list<self>
     */
    public function items(): array
    {
        if ($this->kind !== SourceKind::Array) {
            throw $this->unexpectedKind(SourceKind::Array);
        }

        // @phpstan-ignore return.type (the kind check guarantees the container and an array node holds a list)
        return $this->value;
    }

    /**
     * Return the value of a string.
     */
    public function string(): string
    {
        if (! is_string($this->value)) {
            throw $this->unexpectedKind(SourceKind::String);
        }

        return $this->value;
    }

    /**
     * Return the value of a boolean.
     */
    public function boolean(): bool
    {
        if (! is_bool($this->value)) {
            throw $this->unexpectedKind(SourceKind::Boolean);
        }

        return $this->value;
    }

    /**
     * Replace a container's children while retaining its kind and source location.
     *
     * @param array<int|string, self> $children
     */
    public function withChildren(array $children): self
    {
        return new self($this->kind, $children, $this->location);
    }

    /**
     * Locate a patched subtree after resolving an appended array index.
     */
    public function withLocation(SourcePointer $location): self
    {
        if (! is_array($this->value)) {
            return new self($this->kind, $this->value, $location);
        }

        $children = [];

        foreach ($this->value as $key => $child) {
            $children[$key] = $child->withLocation($location->child($key));
        }

        return new self($this->kind, $children, $location);
    }

    /**
     * Compare source values without treating object member order as meaningful.
     */
    public function equals(self $other): bool
    {
        if ($this->kind !== $other->kind) {
            return false;
        }

        if (! is_array($this->value)) {
            return $this->kind === SourceKind::Integer
                // @phpstan-ignore cast.string (nodes of one kind hold the same type of value)
                ? (string) $this->value === (string) $other->value
                : $this->value === $other->value;
        }

        // @phpstan-ignore argument.type (nodes of one kind hold the same type of value)
        if (count($this->value) !== count($other->value)) {
            return false;
        }

        foreach ($this->value as $key => $child) {
            $candidate = $other->get($key);

            if ($candidate === null || ! $child->equals($candidate)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Materialize editable PHP values while preserving mapping and list kinds.
     *
     * @return SourceValue
     */
    public function toNative(): array|stdClass|BigInteger|string|int|float|bool|null
    {
        if (! is_array($this->value)) {
            return $this->value;
        }

        $values = [];

        foreach ($this->value as $key => $child) {
            $values[$key] = $child->toNative();
        }

        return $this->kind === SourceKind::Object ? (object) $values : $values;
    }

    /**
     * Describe a source value without rounding integers or confusing them with strings.
     */
    public function describe(): string
    {
        if ($this->value instanceof BigInteger) {
            return $this->value->toString();
        }

        if (! is_array($this->value)) {
            return json_encode($this->value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }

        $members = [];

        foreach ($this->value as $key => $child) {
            $members[] = $this->kind === SourceKind::Object
                ? json_encode((string) $key, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . ':' . $child->describe()
                : $child->describe();
        }

        return $this->kind === SourceKind::Object
            ? '{' . implode(',', $members) . '}' : '[' . implode(',', $members) . ']';
    }

    /**
     * Create the exception for a typed read of a node of another kind.
     */
    private function unexpectedKind(SourceKind $expected): LogicException
    {
        return new LogicException("Source node [{$this->location}] is {$this->kind->name}, not {$expected->name}.");
    }
}
