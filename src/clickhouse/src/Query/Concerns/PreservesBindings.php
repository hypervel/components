<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query\Concerns;

use Closure;
use DatePeriod;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Arr;
use Hypervel\Support\Enumerable;
use InvalidArgumentException;

use function array_first;
use function array_last;
use function array_slice;
use function array_values;
use function compact;
use function count;
use function is_array;
use function iterator_to_array;

trait PreservesBindings
{
    /**
     * Collect clause bindings without flattening composite parameter values.
     *
     * @return list<mixed>
     */
    public function getBindings(): array
    {
        $bindings = [];

        foreach ($this->getBindingsForSelect() as $group) {
            foreach ($group as $binding) {
                $bindings[] = $binding;
            }
        }

        return $bindings;
    }

    /**
     * Preserve an array operand as one entry in the inherited binding list.
     */
    protected function flattenValue(mixed $value): mixed
    {
        return is_array($value) ? [$value] : $value;
    }

    /**
     * Add an IN predicate with Laravel's scalar-list binding semantics.
     */
    public function whereIn(ExpressionContract|string $column, mixed $values, string $boolean = 'and', bool $not = false): static
    {
        $type = $not ? 'NotIn' : 'In';

        // If the value is a query builder instance we will assume the developer wants to
        // look for any values that exist within this given query. So, we will add the
        // query accordingly so that this query is properly executed when it is run.
        if ($this->isQueryable($values)) {
            [$query, $bindings] = $this->createSubExpression($values);

            $this->wheres[] = ['type' => $type, 'column' => $column, 'values' => [$query], 'boolean' => $boolean];

            return $this->addBinding($bindings, 'where');
        }

        // Next, if the value is Arrayable we need to cast it to its raw array form so we
        // have the underlying array value instead of an Arrayable object which is not
        // able to be added as a binding, etc. We will then add to the wheres array.
        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        foreach ($values as $value) {
            if (is_array($value) || $value instanceof Enumerable) {
                foreach ($values as $key => $nested) {
                    if (is_array($nested) || $nested instanceof Enumerable) {
                        $flattened = Arr::flatten([$nested]);

                        if (count($flattened) !== 1) {
                            throw new InvalidArgumentException('Nested arrays may not be passed to whereIn method.');
                        }

                        $values[$key] = $flattened[0];
                    }
                }

                break;
            }
        }

        $this->wheres[] = compact('type', 'column', 'values', 'boolean');

        $this->addBinding($this->cleanBindings($values), 'where');

        return $this;
    }

    /**
     * Add a range predicate with each endpoint retained as one value.
     *
     * @param Closure|Builder|EloquentBuilder<*>|Relation<*, *, *>|ExpressionContract|string $column
     */
    public function whereBetween(Closure|Builder|EloquentBuilder|Relation|ExpressionContract|string $column, iterable $values, string $boolean = 'and', bool $not = false): static
    {
        if ($this->isQueryable($column)) {
            [$column, $bindings] = $this->createSubExpression($column, '(', ')');
            $this->addBinding($bindings, 'where');
        }

        if ($values instanceof DatePeriod) {
            $values = $this->resolveDatePeriodBounds($values);
        } elseif (! is_array($values)) {
            $values = iterator_to_array($values, false);
        }

        $values = array_slice(array_values($values), 0, 2);
        $type = 'between';
        $this->wheres[] = compact('type', 'column', 'values', 'boolean', 'not');
        $this->addBinding($this->cleanBindings([array_first($values), array_last($values)]), 'where');

        return $this;
    }

    /**
     * Add a having range with each endpoint retained as one value.
     */
    public function havingBetween(string $column, iterable $values, string $boolean = 'and', bool $not = false): static
    {
        if ($values instanceof DatePeriod) {
            $values = $this->resolveDatePeriodBounds($values);
        } elseif (! is_array($values)) {
            $values = iterator_to_array($values, false);
        }

        $values = array_slice(array_values($values), 0, 2);
        $type = 'between';
        $this->havings[] = compact('type', 'column', 'values', 'boolean', 'not');
        $this->addBinding($this->cleanBindings([array_first($values), array_last($values)]), 'having');

        return $this;
    }
}
