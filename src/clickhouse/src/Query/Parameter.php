<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Hypervel\ClickHouse\Types\Type;

readonly class Parameter
{
    /**
     * Create a parameter with its declared type and original value.
     */
    protected function __construct(
        public Type $type,
        public mixed $value,
    ) {
    }

    /**
     * Bind a value using an explicit ClickHouse type.
     */
    public static function of(Type $type, mixed $value): self
    {
        return new self($type, $value);
    }

    /**
     * Bind a single identifier component.
     */
    public static function identifier(string $value): self
    {
        return new self(Type::parse('Identifier'), $value);
    }
}
