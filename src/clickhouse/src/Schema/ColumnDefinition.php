<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Schema\ColumnDefinition as BaseColumnDefinition;

class ColumnDefinition extends BaseColumnDefinition
{
    /**
     * Store the column using a dictionary-encoded type.
     */
    public function lowCardinality(bool $value = true): static
    {
        return $this->set('lowCardinality', $value);
    }

    /**
     * Compute and store the column's value at insertion.
     */
    public function materialized(Expression|string $expression): static
    {
        return $this->set('storedAs', $expression);
    }

    /**
     * Compute the column's value when reading it.
     */
    public function alias(Expression|string $expression): static
    {
        return $this->set('virtualAs', $expression);
    }

    /**
     * Accept an input column without storing its value.
     */
    public function ephemeral(Expression|string|null $expression = null): static
    {
        return $this->set('ephemeral', $expression);
    }

    /**
     * Set the native compression codec chain.
     */
    public function codec(string ...$codecs): static
    {
        return $this->set('codec', $codecs);
    }

    /**
     * Set the expression that expires the column's values.
     */
    public function ttl(Expression|string $expression): static
    {
        return $this->set('ttl', $expression);
    }
}
