<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Support\Fluent;

/**
 * @extends Fluent<string, mixed>
 *
 * @phpstan-type DictionaryDefault null|array<array-key, DictionaryDefault>|bool|Expression|float|int|string
 */
class DictionaryAttributeDefinition extends Fluent
{
    /**
     * Include this attribute in the declaration-ordered lookup key.
     */
    public function primary(bool $value = true): static
    {
        return $this->set('primary', $value);
    }

    /**
     * Set the literal fallback returned for a missing dictionary key.
     *
     * @param DictionaryDefault $value
     */
    public function default(array|Expression|bool|float|int|string|null $value): static
    {
        return $this->set('default', $value);
    }

    /**
     * Compute the source attribute independently of its missing-key fallback.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function expression(Expression|string $expression, array $bindings = []): static
    {
        return $this->set('expression', $expression)->set('bindings', $bindings);
    }

    /**
     * Treat this attribute as the parent key for hierarchy lookups.
     */
    public function hierarchical(bool $value = true): static
    {
        return $this->set('hierarchical', $value);
    }

    /**
     * Index both directions of a hierarchical attribute.
     */
    public function bidirectional(bool $value = true): static
    {
        return $this->set('bidirectional', $value);
    }

    /**
     * Declare that distinct keys map to distinct attribute values.
     */
    public function injective(bool $value = true): static
    {
        return $this->set('injective', $value);
    }

    /**
     * Interpret this source attribute as a MongoDB ObjectID.
     */
    public function isObjectId(bool $value = true): static
    {
        return $this->set('isObjectId', $value);
    }
}
