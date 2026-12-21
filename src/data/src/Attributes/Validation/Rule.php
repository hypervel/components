<?php

declare(strict_types=1);

namespace Hypervel\Data\Attributes\Validation;

use Attribute;
use Closure;
use Hypervel\Contracts\Validation\CompilableRules;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Contracts\Validation\ValidationRule as ValidationRuleContract;
use Hypervel\Data\Support\Validation\ValidationRule;
use Hypervel\Validation\ConditionalRules;
use Stringable;

/**
 * @phpstan-type RuleDeclaration array<array-key, array<int, mixed>|object|string>|Closure|CompilableRules|ConditionalRules|RuleContract|string|Stringable|ValidationRule|ValidationRuleContract
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Rule extends ValidationRule
{
    /** @var array<array-key, RuleDeclaration> */
    protected array $rules = [];

    /**
     * Create a custom rule attribute.
     *
     * Each argument is a rule set. Pass individual rules in an array to preserve literal pipes in their parameters.
     *
     * @param RuleDeclaration ...$rules
     */
    public function __construct(
        string|array|Closure|Stringable|CompilableRules|ConditionalRules|ValidationRule|RuleContract|ValidationRuleContract ...$rules
    ) {
        $this->rules = $rules;
    }

    /**
     * Get the wrapped Validator rules.
     *
     * @return array<array-key, RuleDeclaration>
     */
    // @phpstan-ignore return.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
    public function get(): array
    {
        return $this->rules;
    }
}
