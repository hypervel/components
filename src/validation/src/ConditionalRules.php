<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Closure;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Fluent;
use Stringable;

use function call_user_func;
use function explode;
use function is_bool;
use function is_callable;
use function is_string;

class ConditionalRules
{
    /**
     * The boolean condition indicating if the rules should be added to the attribute.
     */
    protected bool|Closure $condition;

    /**
     * Create a new conditional rules instance.
     *
     * @param bool|callable $condition the boolean condition indicating if the rules should be added to the attribute
     * @param array<array-key, mixed>|Closure|Rule|string|Stringable|ValidationRule $rules the rules to be added to the attribute
     * @param array<array-key, mixed>|Closure|Rule|string|Stringable|ValidationRule $defaultRules the rules to be added to the attribute if the condition fails
     */
    public function __construct(
        bool|callable $condition,
        // @phpstan-ignore parameter.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.), parameter.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
        protected array|Closure|Rule|string|Stringable|ValidationRule $rules,
        // @phpstan-ignore parameter.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.), parameter.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
        protected array|Closure|Rule|string|Stringable|ValidationRule $defaultRules = []
    ) {
        $this->condition = is_bool($condition) ? $condition : $condition(...);
    }

    /**
     * Determine if the conditional rules should be added.
     *
     * @param array<array-key, mixed> $data
     */
    public function passes(array $data = []): bool
    {
        return is_callable($this->condition)
            ? call_user_func($this->condition, new Fluent($data))
            : $this->condition;
    }

    /**
     * Get the rules.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public function rules(array $data = []): array
    {
        $rules = $this->rules instanceof Closure ? ($this->rules)(new Fluent($data)) : $this->rules;

        return is_string($rules) ? explode('|', $rules) : Arr::wrap($rules);
    }

    /**
     * Get the default rules.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public function defaultRules(array $data = []): array
    {
        $rules = $this->defaultRules instanceof Closure ? ($this->defaultRules)(new Fluent($data)) : $this->defaultRules;

        return is_string($rules) ? explode('|', $rules) : Arr::wrap($rules);
    }
}
