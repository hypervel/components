<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Validation;

use Closure;
use Hypervel\Contracts\Validation\CompilableRules;
use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Contracts\Validation\ValidationRule as ValidationRuleContract;
use Hypervel\Data\Attributes\Validation\Contains;
use Hypervel\Data\Attributes\Validation\Dimensions;
use Hypervel\Data\Attributes\Validation\DoesntContain;
use Hypervel\Data\Attributes\Validation\Enum;
use Hypervel\Data\Attributes\Validation\Exclude;
use Hypervel\Data\Attributes\Validation\Exists;
use Hypervel\Data\Attributes\Validation\In;
use Hypervel\Data\Attributes\Validation\NotIn;
use Hypervel\Data\Attributes\Validation\Password;
use Hypervel\Data\Attributes\Validation\Prohibited;
use Hypervel\Data\Attributes\Validation\Required;
use Hypervel\Data\Attributes\Validation\Rule;
use Hypervel\Data\Attributes\Validation\Unique;
use Hypervel\Data\Exceptions\CannotBuildValidationRule;
use Hypervel\Data\Exceptions\CouldNotCreateValidationRule;
use Hypervel\Validation\ConditionalRules;
use Hypervel\Validation\Rules\ArrayKeys as ArrayKeysRule;
use Hypervel\Validation\Rules\Contains as ContainsRule;
use Hypervel\Validation\Rules\Dimensions as DimensionsRule;
use Hypervel\Validation\Rules\DoesntContain as DoesntContainRule;
use Hypervel\Validation\Rules\Enum as EnumRule;
use Hypervel\Validation\Rules\ExcludeIf as ExcludeIfRule;
use Hypervel\Validation\Rules\Exists as ExistsRule;
use Hypervel\Validation\Rules\In as InRule;
use Hypervel\Validation\Rules\NotIn as NotInRule;
use Hypervel\Validation\Rules\Password as PasswordRule;
use Hypervel\Validation\Rules\ProhibitedIf as ProhibitedIfRule;
use Hypervel\Validation\Rules\RequiredIf as RequiredIfRule;
use Hypervel\Validation\Rules\Unique as UniqueRule;
use Hypervel\Validation\ValidationRuleParser;
use Stringable;
use TypeError;
use ValueError;

use function array_map;
use function array_push;
use function explode;
use function is_array;
use function is_string;

/** @phpstan-import-type RuleDeclaration from Rule */
class RuleNormalizer
{
    /**
     * Create a rule normalizer.
     */
    public function __construct(protected ValidationRuleFactory $ruleFactory)
    {
    }

    /**
     * Convert a declared rule into validation attributes, so it replaces an inferred rule of the same type.
     *
     * Validation attributes pass through unevaluated, so their references resolve only when the rules compile.
     *
     * @param RuleDeclaration $rule
     * @return list<ValidationRule>
     */
    public function execute(
        string|array|Closure|Stringable|CompilableRules|ConditionalRules|ValidationRule|RuleContract|ValidationRuleContract $rule
    ): array {
        if (is_array($rule)) {
            return $this->resolveArrayRule($rule);
        }

        if (is_string($rule)) {
            return $this->resolveStringRule($rule);
        }

        if (ValidationRuleParser::ruleUsesParameterizedDeclaration($rule)) {
            // Preserve the builder and its export overrides until validation runs.
            return [match (true) {
                $rule instanceof InRule => new In($rule),
                $rule instanceof NotInRule => new NotIn($rule),
                $rule instanceof ContainsRule => new Contains($rule),
                $rule instanceof DoesntContainRule => new DoesntContain($rule),
                $rule instanceof ArrayKeysRule => new Rule($rule),
                default => $this->resolveRule($rule),
            }];
        }

        if ($rule instanceof Rule) {
            $rules = [];

            foreach ($rule->get() as $declaration) {
                array_push($rules, ...$this->execute($declaration));
            }

            return $rules;
        }

        if ($rule instanceof ValidationRule) {
            return [$rule];
        }

        $objectRule = match (true) {
            $rule instanceof DimensionsRule => new Dimensions(rule: $rule),
            $rule instanceof EnumRule => new Enum($rule),
            $rule instanceof ExcludeIfRule => new Exclude($rule),
            $rule instanceof ExistsRule => new Exists(rule: $rule),
            $rule instanceof PasswordRule => new Password(rule: $rule),
            $rule instanceof ProhibitedIfRule => new Prohibited($rule),
            $rule instanceof RequiredIfRule => new Required($rule),
            $rule instanceof UniqueRule => new Unique(rule: $rule),
            default => null,
        };

        if ($objectRule !== null) {
            return [$objectRule];
        }

        // Closures, custom and fluent rules, and conditional or nested rules stay as given for the validator.
        return [new Rule($rule)];
    }

    /**
     * Normalize each individual rule in an explicit list.
     *
     * @param array<array-key, array<int, mixed>|object|string> $rules
     * @return list<ValidationRule>
     */
    protected function resolveArrayRule(array $rules): array
    {
        $normalized = [];

        // Unlike Spatie, keep list entries whole so nested arrays retain their rule parameters.
        foreach ($rules as $rule) {
            if (is_string($rule)) {
                $normalized[] = $this->resolveRule($rule);
            } elseif (is_array($rule)) {
                $normalized[] = new Rule([$rule]);
            } else {
                // @phpstan-ignore argument.type (a listed rule object is a rule declaration)
                array_push($normalized, ...$this->execute($rule));
            }
        }

        return $normalized;
    }

    /**
     * Normalize a string containing a set of rules.
     *
     * @return list<ValidationRule>
     */
    protected function resolveStringRule(string $rule): array
    {
        return array_map($this->resolveRule(...), explode('|', $rule));
    }

    /**
     * Convert a rule to its validation attribute, keeping it as written when no attribute can hold its parameters.
     */
    protected function resolveRule(string|ParameterizedRule $rule): ValidationRule
    {
        try {
            return $this->ruleFactory->create($rule);
        } catch (CouldNotCreateValidationRule|CannotBuildValidationRule|TypeError|ValueError) {
            return new Rule(is_string($rule) ? [$rule] : $rule);
        }
    }
}
