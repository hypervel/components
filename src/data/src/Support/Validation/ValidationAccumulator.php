<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Validation;

use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Contracts\Validation\ValidationRule as ValidationRuleContract;
use Hypervel\Validation\Rules\Enum;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\Unique;
use Hypervel\Validation\ValidationRuleParser;

use function array_keys;
use function array_push;
use function count;
use function is_array;

class ValidationAccumulator
{
    /** @var array<array-key, list<array<int, mixed>|object|string>> */
    public array $rules = [];

    /** @var array<array-key, true> */
    public array $inferredRequiredPaths = [];

    /** @var array<array-key, array<string, array<string, string>|string>|string> */
    public array $messages = [];

    /** @var array<array-key, string> */
    public array $attributes = [];

    /** @var list<ValidationPath> */
    public array $preservedPaths = [];

    /**
     * Observed Data containers whose empty array shells must survive validation filtering.
     *
     * @var list<ValidationPath>
     */
    public array $containerPaths = [];

    /**
     * Constructor inputs that are preserved unless a compiled rule governs them.
     *
     * @var list<ValidationPath>
     */
    public array $constructorInputPaths = [];

    /** @var list<string> */
    public array $additionalFields = [];

    /** @var list<string> */
    public array $allowedSubtrees = [];

    /** @var array<array-key, true> */
    public array $finishedStructuralPaths = [];

    /** @var array<string, array<string, true>> */
    public array $markerCandidates = [];

    /**
     * Determine if another accumulator has the same compiled output.
     */
    public function equals(self $other): bool
    {
        if (! $this->rulesEqual($this->rules, $other->rules)
            || $this->inferredRequiredPaths !== $other->inferredRequiredPaths
            || $this->messages !== $other->messages
            || $this->attributes !== $other->attributes
        ) {
            return false;
        }

        foreach ($this->preservedPaths as $index => $path) {
            if (! isset($other->preservedPaths[$index])
                || $path->get() !== $other->preservedPaths[$index]->get()
            ) {
                return false;
            }
        }

        foreach ($this->containerPaths as $index => $path) {
            if (! isset($other->containerPaths[$index])
                || $path->get() !== $other->containerPaths[$index]->get()
            ) {
                return false;
            }
        }

        foreach ($this->constructorInputPaths as $index => $path) {
            if (! isset($other->constructorInputPaths[$index])
                || $path->get() !== $other->constructorInputPaths[$index]->get()
            ) {
                return false;
            }
        }

        return count($this->preservedPaths) === count($other->preservedPaths)
            && count($this->containerPaths) === count($other->containerPaths)
            && count($this->constructorInputPaths) === count($other->constructorInputPaths)
            && $this->additionalFields === $other->additionalFields
            && $this->allowedSubtrees === $other->allowedSubtrees
            && $this->finishedStructuralPaths === $other->finishedStructuralPaths
            && $this->markerCandidates === $other->markerCandidates;
    }

    /**
     * Merge another compilation result into this result.
     */
    public function merge(self $other): void
    {
        foreach ($other->rules as $path => $rules) {
            $this->rules[$path] = $rules;
        }

        foreach ($other->inferredRequiredPaths as $path => $required) {
            $this->inferredRequiredPaths[$path] = $required;
        }

        foreach ($other->messages as $key => $message) {
            $this->messages[$key] = $message;
        }

        foreach ($other->attributes as $key => $attribute) {
            $this->attributes[$key] = $attribute;
        }

        array_push($this->preservedPaths, ...$other->preservedPaths);
        array_push($this->containerPaths, ...$other->containerPaths);
        array_push($this->constructorInputPaths, ...$other->constructorInputPaths);
        array_push($this->additionalFields, ...$other->additionalFields);
        array_push($this->allowedSubtrees, ...$other->allowedSubtrees);
        $this->finishedStructuralPaths += $other->finishedStructuralPaths;

        foreach ($other->markerCandidates as $path => $rulePaths) {
            $this->markerCandidates[$path] ??= [];
            $this->markerCandidates[$path] += $rulePaths;
        }
    }

    /**
     * Record a structural marker candidate.
     */
    public function addMarkerCandidate(
        ValidationPath $path,
        ValidationPath $rulePath,
    ): void {
        $key = $path->get();
        $this->markerCandidates[$key] ??= [];
        $this->markerCandidates[$key][$rulePath->get()] = true;
    }

    /**
     * Determine if two ordered rule maps compile to the same Validator input.
     *
     * @param array<array-key, mixed> $rules
     * @param array<array-key, mixed> $otherRules
     */
    protected function rulesEqual(array $rules, array $otherRules): bool
    {
        if (array_keys($rules) !== array_keys($otherRules)) {
            return false;
        }

        foreach ($rules as $key => $rule) {
            if (! $this->ruleValueEquals($rule, $otherRules[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if two rule values have the same Validator semantics.
     */
    protected function ruleValueEquals(mixed $rule, mixed $otherRule): bool
    {
        if ($rule === $otherRule) {
            return true;
        }

        if (is_array($rule) || is_array($otherRule)) {
            return is_array($rule)
                && is_array($otherRule)
                && $this->rulesEqual($rule, $otherRule);
        }

        if (ValidationRuleParser::ruleUsesParameterizedDeclaration($rule)) {
            return ValidationRuleParser::ruleUsesParameterizedDeclaration($otherRule) && $rule->toArray() === $otherRule->toArray();
        }

        // Each item compiles its own inferred enum rule, so equal rules compare by their type and case restrictions.
        if ($rule instanceof Enum) {
            return $otherRule instanceof Enum && $rule == $otherRule;
        }

        if (($rule instanceof Exists || $rule instanceof Unique)
            && ! $rule instanceof RuleContract
            && ! $rule instanceof ValidationRuleContract
        ) {
            return ($otherRule instanceof Exists || $otherRule instanceof Unique)
                && $otherRule::class === $rule::class
                && $rule->queryParameters() === $otherRule->queryParameters()
                && $rule->queryConditions()->toArray() === $otherRule->queryConditions()->toArray();
        }

        if (ValidationRuleParser::ruleReducesToString($rule)) {
            $rule = (string) $rule;
        }

        if (ValidationRuleParser::ruleReducesToString($otherRule)) {
            $otherRule = (string) $otherRule;
        }

        return $rule === $otherRule;
    }
}
