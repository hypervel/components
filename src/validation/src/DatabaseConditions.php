<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Closure;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Support\Number;
use LogicException;

use function array_all;
use function array_map;
use function array_push;
use function array_values;
use function count;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_bool;
use function is_float;
use function is_object;
use function is_scalar;
use function is_string;
use function mb_substr;
use function str_starts_with;

final readonly class DatabaseConditions
{
    /** @var list<Closure|DatabaseCondition> */
    private array $conditions;

    /**
     * Create an ordered set of database predicates and query callbacks.
     */
    public function __construct(DatabaseCondition|Closure ...$conditions)
    {
        $this->conditions = array_values($conditions);
    }

    /**
     * Decode the extra column/value pairs from a legacy rule.
     *
     * @param list<mixed> $parameters
     */
    public static function fromParameters(array $parameters): self
    {
        $conditions = [];

        for ($index = 0, $count = count($parameters); $index < $count; $index += 2) {
            $value = $parameters[$index + 1];
            [$operator, $operand] = match (true) {
                $value === null || $value === 'NULL' => [DatabaseConditionOperator::IsNull, null],
                $value === 'NOT_NULL' => [DatabaseConditionOperator::IsNotNull, null],
                is_string($value) && str_starts_with($value, '!') => [DatabaseConditionOperator::NotEquals, mb_substr($value, 1)],
                default => [DatabaseConditionOperator::Equals, $value],
            };
            $conditions[] = new DatabaseCondition($parameters[$index], $operator, $operand);
        }

        return new self(...$conditions);
    }

    /**
     * Get the declared predicates and callbacks in order.
     *
     * @return list<Closure|DatabaseCondition>
     */
    public function all(): array
    {
        return $this->conditions;
    }

    /**
     * Append the given conditions, reusing either set when the other is empty.
     */
    public function merge(self $conditions): self
    {
        return match (true) {
            $conditions->conditions === [] => $this,
            $this->conditions === [] => $conditions,
            default => new self(...$this->conditions, ...$conditions->conditions),
        };
    }

    /**
     * Capture membership values and detach their references for the current run.
     */
    public function prepare(): self
    {
        $prepared = null;

        foreach ($this->conditions as $index => $condition) {
            if ($condition instanceof DatabaseCondition
                && (is_array($condition->value) || $condition->value instanceof Arrayable)
            ) {
                $values = $condition->value instanceof Arrayable ? $condition->value->toArray() : $condition->value;
                $prepared ??= $this->conditions;
                $prepared[$index] = new DatabaseCondition($condition->column, $condition->operator, array_map(enum_value(...), $values));
            }
        }

        return $prepared === null ? $this : new self(...$prepared);
    }

    /**
     * Render the predicates as the extra column/value pairs of a legacy rule.
     *
     * @param bool $omitOpaqueOperands Leave out an operand without a string form, such as a query expression, instead of throwing
     * @return list<string>
     *
     * @throws LogicException
     */
    public function toParameters(bool $omitOpaqueOperands = false): array
    {
        $parameters = [];

        foreach ($this->conditions as $condition) {
            if ($condition instanceof Closure) {
                continue;
            }

            // A rule string that silently lost this predicate would validate against more rows
            // than the rule declares, so only a failure report may leave it out.
            if (! $condition->operator->isMembership() && is_object($condition->value)) {
                if ($omitOpaqueOperands) {
                    continue;
                }

                throw new LogicException("The database rule condition on [{$condition->column}] cannot be converted to a string. Pass the rule object to the validator instead.");
            }

            $operand = match (true) {
                is_bool($condition->value) => (int) $condition->value,
                is_float($condition->value) => Number::toString($condition->value),
                default => $condition->value,
            };

            // Membership predicates, like callbacks, have no legacy string representation.
            $value = match ($condition->operator) {
                DatabaseConditionOperator::Equals => (string) $operand,
                DatabaseConditionOperator::NotEquals => '!' . $operand,
                DatabaseConditionOperator::IsNull => 'NULL',
                DatabaseConditionOperator::IsNotNull => 'NOT_NULL',
                DatabaseConditionOperator::In, DatabaseConditionOperator::NotIn => null,
            };

            if ($value !== null) {
                array_push($parameters, $condition->column, $value);
            }
        }

        return $parameters;
    }

    /**
     * Get typed condition data without invoking query callbacks.
     *
     * @return list<array{string, string, mixed}|Closure>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (DatabaseCondition|Closure $condition): array|Closure => $condition instanceof Closure
                ? $condition
                : [$condition->column, $condition->operator->value, $condition->value],
            $this->conditions,
        );
    }

    /**
     * Get a plain cache description, or null for executable or opaque operands.
     *
     * @return null|list<array{string, string, mixed}>
     */
    public function cacheData(): ?array
    {
        $conditions = [];

        foreach ($this->conditions as $condition) {
            if ($condition instanceof Closure) {
                return null;
            }

            $value = $condition->value;

            if (is_array($value)) {
                if (! array_all($value, static fn (mixed $item): bool => is_scalar($item) || $item === null)) {
                    return null;
                }
            } elseif (! is_scalar($value) && $value !== null) {
                return null;
            }

            $conditions[] = [$condition->column, $condition->operator->value, $value];
        }

        return $conditions;
    }
}
