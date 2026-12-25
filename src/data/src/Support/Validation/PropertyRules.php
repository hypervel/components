<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Validation;

use function array_filter;
use function array_push;
use function array_unshift;
use function array_values;
use function in_array;

class PropertyRules
{
    /**
     * Create a property rule set.
     *
     * @param list<ValidationRule> $rules
     */
    public function __construct(
        protected array $rules = []
    ) {
    }

    /**
     * Create a property rule set from the given rules.
     */
    public static function create(ValidationRule ...$rules): self
    {
        return (new self)->add(...$rules);
    }

    /**
     * Append rules.
     *
     * @return $this
     */
    public function add(ValidationRule ...$rules): static
    {
        array_push($this->rules, ...$rules);

        return $this;
    }

    /**
     * Prepend rules.
     *
     * @return $this
     */
    public function prepend(ValidationRule ...$rules): static
    {
        array_unshift($this->rules, ...$rules);

        return $this;
    }

    /**
     * Remove rules of the given types.
     *
     * @param class-string<ValidationRule>|ValidationRule ...$classes
     * @return $this
     */
    public function removeType(string|ValidationRule ...$classes): static
    {
        $rules = $this->rules;

        foreach ($rules as $i => $rule) {
            foreach ($classes as $class) {
                if ($rule instanceof $class) {
                    unset($rules[$i]);

                    continue 2;
                }
            }
        }

        $this->rules = array_values($rules);

        return $this;
    }

    /**
     * Remove specific rule instances.
     *
     * @return $this
     */
    public function remove(ValidationRule ...$rules): static
    {
        $this->rules = array_values(array_filter(
            $this->rules,
            static fn (ValidationRule $rule): bool => ! in_array($rule, $rules, true),
        ));

        return $this;
    }

    /**
     * Determine if a rule of the given type is present.
     *
     * @param class-string $class
     */
    public function hasType(string $class): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get every rule in order.
     *
     * @return list<ValidationRule>
     */
    public function all(): array
    {
        return $this->rules;
    }
}
