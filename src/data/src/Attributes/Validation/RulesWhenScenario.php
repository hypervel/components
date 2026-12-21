<?php

declare(strict_types=1);

namespace Hypervel\Data\Attributes\Validation;

use Attribute;
use BackedEnum;
use Closure;
use Hypervel\Contracts\Validation\CompilableRules;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Contracts\Validation\ValidationRule as ValidationRuleContract;
use Hypervel\Data\Support\Validation\ValidationRule;
use Hypervel\Validation\ConditionalRules;
use Stringable;
use UnitEnum;

use function array_map;
use function in_array;
use function is_array;

/** @phpstan-import-type RuleDeclaration from Rule */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
class RulesWhenScenario extends ValidationRule
{
    /** @var array<string> */
    public array $scenarios;

    /** @var array<array-key, RuleDeclaration> */
    public array $rules;

    /**
     * Create a scenario-scoped validation rule attribute.
     *
     * @param array<string|UnitEnum>|string|UnitEnum $scenarios
     * @param RuleDeclaration ...$rules
     */
    public function __construct(
        string|UnitEnum|array $scenarios,
        string|array|Closure|Stringable|CompilableRules|ConditionalRules|ValidationRule|RuleContract|ValidationRuleContract ...$rules,
    ) {
        $this->scenarios = array_map(
            fn (string|UnitEnum $scenario): string => $this->normalizeScenario($scenario),
            is_array($scenarios) ? $scenarios : [$scenarios],
        );

        $this->rules = $rules;
    }

    /**
     * Determine whether these rules apply to the active scenario.
     */
    public function appliesTo(string|UnitEnum|null $scenario): bool
    {
        if ($scenario === null) {
            return false;
        }

        return in_array($this->normalizeScenario($scenario), $this->scenarios, true);
    }

    /**
     * Normalize a scenario identifier to its string form.
     */
    protected function normalizeScenario(string|UnitEnum $scenario): string
    {
        return match (true) {
            $scenario instanceof BackedEnum => (string) $scenario->value,
            $scenario instanceof UnitEnum => $scenario->name,
            default => $scenario,
        };
    }
}
