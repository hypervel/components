<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Support\Arr;
use Hypervel\Support\Number;
use Hypervel\Support\Traits\Conditionable;
use Stringable;

use function array_merge;
use function array_unique;
use function array_values;
use function implode;
use function str_replace;

class Numeric implements Stringable, Transient
{
    use Conditionable;

    /**
     * The constraints for the number rule.
     *
     * @var list<string>
     */
    protected array $constraints = [];

    /**
     * Create a numeric rule instance.
     */
    public function __construct(bool $strict = false)
    {
        $this->addRule($strict ? 'numeric:strict' : 'numeric');
    }

    /**
     * The field under validation must have a size between the given min and max (inclusive).
     *
     * @return $this
     */
    public function between(float|int $min, float|int $max): static
    {
        return $this->addRule('between:' . Number::toString($min) . ',' . Number::toString($max));
    }

    /**
     * The field under validation must contain the specified number of decimal places.
     *
     * @return $this
     */
    public function decimal(int $min, ?int $max = null): static
    {
        $rule = 'decimal:' . $min;

        if ($max !== null) {
            $rule .= ',' . $max;
        }

        return $this->addRule($rule);
    }

    /**
     * The field under validation must have a different value than field.
     *
     * @return $this
     */
    public function different(string $field): static
    {
        return $this->addRule('different:"' . str_replace('"', '""', $field) . '"');
    }

    /**
     * The integer under validation must have an exact number of digits.
     *
     * @return $this
     */
    public function digits(int $length): static
    {
        return $this->integer()->addRule('digits:' . $length);
    }

    /**
     * The integer under validation must between the given min and max number of digits.
     *
     * @return $this
     */
    public function digitsBetween(int $min, int $max): static
    {
        return $this->integer()->addRule('digits_between:' . $min . ',' . $max);
    }

    /**
     * The field under validation must be greater than the given field or value.
     *
     * @return $this
     */
    public function greaterThan(string $field): static
    {
        return $this->addRule('gt:"' . str_replace('"', '""', $field) . '"');
    }

    /**
     * The field under validation must be greater than or equal to the given field or value.
     *
     * @return $this
     */
    public function greaterThanOrEqualTo(string $field): static
    {
        return $this->addRule('gte:"' . str_replace('"', '""', $field) . '"');
    }

    /**
     * The field under validation must be an integer.
     *
     * @return $this
     */
    public function integer(bool $strict = false): static
    {
        return $this->addRule($strict ? 'integer:strict' : 'integer');
    }

    /**
     * The field under validation must be less than the given field.
     *
     * @return $this
     */
    public function lessThan(string $field): static
    {
        return $this->addRule('lt:"' . str_replace('"', '""', $field) . '"');
    }

    /**
     * The field under validation must be less than or equal to the given field.
     *
     * @return $this
     */
    public function lessThanOrEqualTo(string $field): static
    {
        return $this->addRule('lte:"' . str_replace('"', '""', $field) . '"');
    }

    /**
     * The field under validation must be less than or equal to a maximum value.
     *
     * @return $this
     */
    public function max(float|int $value): static
    {
        return $this->addRule('max:' . Number::toString($value));
    }

    /**
     * The integer under validation must have a maximum number of digits.
     *
     * @return $this
     */
    public function maxDigits(int $value): static
    {
        return $this->addRule('max_digits:' . $value);
    }

    /**
     * The field under validation must have a minimum value.
     *
     * @return $this
     */
    public function min(float|int $value): static
    {
        return $this->addRule('min:' . Number::toString($value));
    }

    /**
     * The integer under validation must have a minimum number of digits.
     *
     * @return $this
     */
    public function minDigits(int $value): static
    {
        return $this->addRule('min_digits:' . $value);
    }

    /**
     * The field under validation must be a multiple of the given value.
     *
     * @return $this
     */
    public function multipleOf(float|int $value): static
    {
        return $this->addRule('multiple_of:' . Number::toString($value));
    }

    /**
     * The given field must match the field under validation.
     *
     * @return $this
     */
    public function same(string $field): static
    {
        return $this->addRule('same:"' . str_replace('"', '""', $field) . '"');
    }

    /**
     * The field under validation must match the given value.
     *
     * @return $this
     */
    public function exactly(int $value): static
    {
        return $this->integer()->addRule('size:' . $value);
    }

    /**
     * Convert the rule to a validation string.
     */
    public function __toString(): string
    {
        return implode('|', $this->toArray());
    }

    /**
     * Convert the rule to an array of validation rules.
     *
     * @return list<string>
     */
    public function toArray(): array
    {
        return array_values(array_unique($this->constraints));
    }

    /**
     * Add custom rules to the validation rules array.
     *
     * @param array<int, string>|string $rules
     * @return $this
     */
    protected function addRule(array|string $rules): static
    {
        $this->constraints = array_merge($this->constraints, Arr::wrap($rules));

        return $this;
    }
}
