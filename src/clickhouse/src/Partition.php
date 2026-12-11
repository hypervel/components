<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse;

use Hypervel\Contracts\Database\Query\Expression;

readonly class Partition
{
    /**
     * Capture an explicit partition ID or trusted partition expression.
     */
    protected function __construct(public Expression|string $value)
    {
    }

    /**
     * Address a partition by its exact server identifier.
     */
    public static function id(string $id): self
    {
        return new self($id);
    }

    /**
     * Address a partition using a trusted SQL expression.
     */
    public static function expression(Expression $expression): self
    {
        return new self($expression);
    }
}
