<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Support\Number;
use Hypervel\Validation\Enums\CheckType;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\Unique;
use WeakMap;

use function array_all;
use function array_any;
use function array_map;
use function count;
use function filter_var;
use function in_array;
use function is_array;
use function is_float;
use function is_numeric;
use function is_scalar;
use function is_string;
use function preg_match;
use function serialize;
use function str_contains;
use function trim;

/**
 * Compile pipe-string or array rules into an AttributePlan.
 *
 * Each rule part becomes either an InlineCheck (fast, match-dispatched) or a
 * DelegatedCheck (calls existing validate*() methods). The compiler resolves
 * sibling context (numeric semantics, date format, array presence) to bake
 * compile-time decisions into check params.
 *
 * @phpstan-type PreparedParameterizedRule array{export: list<mixed>, parsed: array{object|string, list<mixed>}, cacheable: bool}
 * @phpstan-type RuleDeclarations WeakMap<object, array{plan: DatabaseRulePlan, cacheData: ?array{string, list<mixed>, list<array{string, string, mixed}>}}|PreparedParameterizedRule>
 */
final class RuleCompiler
{
    /**
     * Capture declarations once and produce their plain cache key.
     *
     * @param list<mixed> $rules
     * @param RuleDeclarations $declarations
     * @return array{list<mixed>, ?string}
     */
    public static function prepare(array $rules, WeakMap $declarations): array
    {
        $key = $rules;
        $cacheable = true;

        foreach ($rules as $index => $rule) {
            if (is_string($rule)) {
                continue;
            }

            if (! $rule instanceof RuleContract && ($rule instanceof Exists || $rule instanceof Unique)) {
                if (! isset($declarations[$rule])) {
                    $plan = DatabaseRulePlan::fromRule($rule);
                    $declarations[$rule] = ['plan' => $plan, 'cacheData' => $plan->cacheData()];
                }

                // @phpstan-ignore offsetAccess.notFound (the shared map holds a plan for a database rule), offsetAccess.notFound (the shared map holds a plan for a database rule)
                ['plan' => $rule, 'cacheData' => $data] = $declarations[$rule];
                $rules[$index] = $rule;
                $cacheable = $cacheable && $data !== null;
                $key[$index] = ['database', $data];
            } elseif (ValidationRuleParser::ruleUsesParameterizedDeclaration($rule)) {
                $declaration = self::prepareParameterizedRule($rule, $declarations);
                $rules[$index] = $key[$index] = $declaration['export'];
                $cacheable = $cacheable && $declaration['cacheable'];
            } elseif (! is_array($rule)
                || ! array_all($rule, static fn (mixed $parameter): bool => is_scalar($parameter) || $parameter === null)
            ) {
                $cacheable = false;
            }
        }

        return [$rules, $cacheable ? serialize($key) : null];
    }

    /**
     * Capture a structured declaration and its parse for the current validation run.
     *
     * @param RuleDeclarations $declarations
     * @return PreparedParameterizedRule
     */
    public static function prepareParameterizedRule(ParameterizedRule $rule, WeakMap $declarations): array
    {
        if (isset($declarations[$rule])) {
            // @phpstan-ignore return.type (the shared map holds a prepared declaration for a parameterized rule)
            return $declarations[$rule];
        }

        // Custom Validators execute the captured parse without passing through compile().
        $export = array_map(static fn (mixed $parameter): mixed => $parameter, $rule->toArray());

        return $declarations[$rule] = [
            'export' => $export,
            'parsed' => ValidationRuleParser::parse($export),
            'cacheable' => array_all($export, static fn (mixed $parameter): bool => is_scalar($parameter) || $parameter === null),
        ];
    }

    /**
     * Compile a per-attribute rule array into an AttributePlan with inlining.
     *
     * Used for the base Validator class. Subclasses use compileAllDelegated().
     *
     * @param list<mixed> $rules Captured by prepare()
     * @param list<string> $numericRules Rules which activate numeric size semantics
     */
    public static function compile(array $rules, array $numericRules): AttributePlan
    {
        $plan = new AttributePlan;
        $parsedRules = [];

        foreach ($rules as $index => $rule) {
            if ($rule instanceof DatabaseRulePlan) {
                $rule = $rule->snapshot();
            } elseif (is_array($rule)) {
                // Later checks must not mutate captured parameters through caller references.
                $rule = array_map(static fn (mixed $parameter): mixed => $parameter, $rule);
            }

            $rules[$index] = $rule;
            $parsedRules[] = ValidationRuleParser::parse($rule);
        }

        foreach ($parsedRules as [, $parameters]) {
            if (array_any($parameters, static fn (mixed $parameter): bool => ! is_scalar($parameter) && $parameter !== null)) {
                foreach ($rules as $index => $rule) {
                    self::compileRuleDelegated($rule, $plan, $parsedRules[$index]);
                }

                return $plan;
            }
        }

        $context = self::collectContext($parsedRules, $numericRules);

        foreach ($rules as $index => $rule) {
            [$name, $parameters] = $parsedRules[$index];

            if (! $rule instanceof DatabaseRulePlan && ($name === 'Exists' || $name === 'Unique')) {
                $rule = DatabaseRulePlan::fromParameters($name, $parameters);
                $parsedRules[$index] = [$name, $rule->parameters];
            }

            self::compileRule($rule, $parsedRules[$index], $plan, $context);
        }

        return $plan;
    }

    /**
     * Compile all rules as DelegatedCheck (no inlining).
     *
     * Used for Validator subclasses. Retains meta flags for attribute-level
     * gating while keeping every declared rule available to delegated execution.
     *
     * @param list<mixed> $rules As produced by ValidationRuleParser::explode()
     * @param RuleDeclarations $declarations
     */
    public static function compileAllDelegated(array $rules, WeakMap $declarations): AttributePlan
    {
        $plan = new AttributePlan;

        foreach ($rules as $rule) {
            self::compileRuleDelegated(
                $rule,
                $plan,
                ValidationRuleParser::ruleUsesParameterizedDeclaration($rule)
                    ? self::prepareParameterizedRule($rule, $declarations)['parsed']
                    : null,
            );
        }

        return $plan;
    }

    /**
     * Pre-scan all rule parts to collect compile-time context.
     *
     * @param list<array{0: mixed, 1: list<mixed>}> $parsedRules
     * @param list<string> $numericRules
     * @return array{numeric: bool, dateFormat: ?string, hasSiblingArrayRule: bool, sometimes: bool}
     */
    private static function collectContext(array $parsedRules, array $numericRules): array
    {
        $numeric = false;
        $dateFormat = null;
        $hasSiblingArrayRule = false;
        $sometimes = false;

        foreach ($parsedRules as [$parsedName, $parsedParameters]) {
            if (! is_string($parsedName)) {
                continue;
            }

            if (in_array($parsedName, $numericRules, true)) {
                $numeric = true;
            }

            if ($dateFormat === null && $parsedName === 'DateFormat' && isset($parsedParameters[0])) {
                $dateFormat = (string) $parsedParameters[0];
            }

            if ($parsedName === 'Array') {
                $hasSiblingArrayRule = true;
            }

            if ($parsedName === 'Sometimes') {
                $sometimes = true;
            }
        }

        return [
            'numeric' => $numeric,
            'dateFormat' => $dateFormat,
            'hasSiblingArrayRule' => $hasSiblingArrayRule,
            'sometimes' => $sometimes,
        ];
    }

    /**
     * Compile a single rule into the plan, attempting to inline where possible.
     *
     * RuleContract objects remain intact. Other rules are parsed, flags are
     * resolved, and eligible string rules are compiled as InlineCheck.
     * Everything else becomes a DelegatedCheck.
     *
     * @param array{0: mixed, 1: list<mixed>} $parsedRule
     * @param array{numeric: bool, dateFormat: ?string, hasSiblingArrayRule: bool, sometimes: bool} $context
     */
    private static function compileRule(mixed $rule, array $parsedRule, AttributePlan $plan, array $context): void
    {
        if ($rule instanceof RuleContract) {
            $plan->checks[] = new DelegatedCheck(
                ruleName: '',
                parameters: [],
                originalRule: $rule,
            );
            return;
        }

        [$ruleName, $parameters] = $parsedRule;

        if (! is_string($ruleName) || $ruleName === '') {
            return;
        }

        // The exact base plan needs nullable/bail/sometimes only as meta-flags.
        // compileRuleDelegated() also emits them so subclass hooks still run.
        if ($ruleName === 'Nullable') {
            $plan->nullable = true;
            return;
        }
        if ($ruleName === 'Bail') {
            $plan->bail = true;
            return;
        }
        if ($ruleName === 'Sometimes') {
            $plan->sometimes = true;
            return;
        }
        if ($ruleName === 'Boolean') {
            $plan->boolean = true;
        }

        $inline = array_all($parameters, static fn (mixed $parameter): bool => is_scalar($parameter))
            ? self::tryInline($ruleName, $parameters, $context)
            : null;
        if ($inline !== null) {
            $plan->checks[] = $inline;
            return;
        }

        // Cached base plans own plain values, never a caller's mutable builder.
        // Subclass plans keep the original object for their validation hooks.
        self::appendDelegatedCheck(
            $plan,
            ruleName: $ruleName,
            parameters: $parameters,
            originalRule: is_array($rule) ? [$ruleName, ...$parameters] : $rule,
        );
    }

    /**
     * Compile a single rule as DelegatedCheck only (no inlining).
     *
     * Handles the same input forms and flag resolution as compileRule() but
     * skips tryInline() so every declared rule becomes a DelegatedCheck.
     *
     * @param null|array{0: mixed, 1: list<mixed>} $parsedRule
     */
    private static function compileRuleDelegated(mixed $rule, AttributePlan $plan, ?array $parsedRule = null): void
    {
        if ($rule instanceof RuleContract) {
            $plan->checks[] = new DelegatedCheck(
                ruleName: '',
                parameters: [],
                originalRule: $rule,
            );
            return;
        }

        [$ruleName, $parameters] = $parsedRule ?? ValidationRuleParser::parse($rule);

        if (! is_string($ruleName) || $ruleName === '') {
            return;
        }

        if ($ruleName === 'Nullable') {
            $plan->nullable = true;
        } elseif ($ruleName === 'Bail') {
            $plan->bail = true;
        } elseif ($ruleName === 'Sometimes') {
            $plan->sometimes = true;
        } elseif ($ruleName === 'Boolean') {
            $plan->boolean = true;
        }

        self::appendDelegatedCheck(
            $plan,
            ruleName: $ruleName,
            parameters: $parameters,
            originalRule: $rule,
        );
    }

    /**
     * Append a parsed delegated check to the plan.
     *
     * @param list<mixed> $parameters
     */
    private static function appendDelegatedCheck(
        AttributePlan $plan,
        string $ruleName,
        array $parameters,
        mixed $originalRule,
    ): void {
        $check = new DelegatedCheck($ruleName, $parameters, $originalRule);
        $plan->checks[] = $check;

        if (self::canConsumePrecomputedPresenceLookup($check)) {
            ++$plan->databasePresenceCheckCount;
        }
    }

    /**
     * Determine if a check can consume a precomputed database-presence lookup.
     */
    private static function canConsumePrecomputedPresenceLookup(DelegatedCheck $check): bool
    {
        if ($check->ruleName !== 'Exists' && $check->ruleName !== 'Unique') {
            return false;
        }

        if ($check->originalRule instanceof DatabaseRulePlan) {
            return $check->originalRule->cacheData() !== null;
        }

        return $check->parametersAreScalar
            && ! $check->originalRule instanceof Exists
            && ! $check->originalRule instanceof Unique;
    }

    /**
     * Attempt to compile a parsed string rule as an InlineCheck.
     *
     * Returns null if the rule is not inline-eligible (it will become a DelegatedCheck).
     *
     * @param list<mixed> $parameters
     * @param array{numeric: bool, dateFormat: ?string, hasSiblingArrayRule: bool, sometimes: bool} $context
     */
    private static function tryInline(string $ruleName, array $parameters, array $context): ?InlineCheck
    {
        return match ($ruleName) {
            // With "sometimes", a missing attribute skips the rule, which the delegated check decides.
            'Required' => $parameters === [] && ! $context['sometimes'] ? new InlineCheck(CheckType::Required) : null,

            'String' => new InlineCheck(CheckType::TypeString),
            'Numeric' => $parameters === [] ? new InlineCheck(CheckType::TypeNumeric) : null,
            'Integer' => $parameters === []
                ? new InlineCheck(CheckType::TypeInteger)
                : (isset($parameters[0]) && $parameters[0] === 'strict'
                    ? new InlineCheck(CheckType::TypeIntegerStrict, parameters: ['strict'])
                    : null),
            'Boolean' => $parameters === [] ? new InlineCheck(CheckType::TypeBoolean) : null,
            'Array' => $parameters === [] ? new InlineCheck(CheckType::TypeArray) : null,

            'Email' => $parameters === [] ? new InlineCheck(CheckType::Email) : null,
            'Url' => $parameters === [] ? new InlineCheck(CheckType::Url) : null,
            'Ip' => new InlineCheck(CheckType::Ip),
            'Ipv4' => new InlineCheck(CheckType::Ipv4),
            'Ipv6' => new InlineCheck(CheckType::Ipv6),
            'Uuid' => $parameters === [] ? new InlineCheck(CheckType::Uuid) : null,
            'Ulid' => new InlineCheck(CheckType::Ulid),
            'Json' => new InlineCheck(CheckType::Json),
            'Ascii' => new InlineCheck(CheckType::Ascii),
            'HexColor' => new InlineCheck(CheckType::HexColor),
            'MacAddress' => new InlineCheck(CheckType::MacAddress),

            'Alpha' => isset($parameters[0]) && $parameters[0] === 'ascii'
                ? new InlineCheck(CheckType::AlphaAscii, parameters: ['ascii'])
                : new InlineCheck(CheckType::Alpha),
            'AlphaDash' => isset($parameters[0]) && $parameters[0] === 'ascii'
                ? new InlineCheck(CheckType::AlphaDashAscii, parameters: ['ascii'])
                : new InlineCheck(CheckType::AlphaDash),
            'AlphaNum' => isset($parameters[0]) && $parameters[0] === 'ascii'
                ? new InlineCheck(CheckType::AlphaNumAscii, parameters: ['ascii'])
                : new InlineCheck(CheckType::AlphaNum),
            'Lowercase' => new InlineCheck(CheckType::Lowercase),
            'Uppercase' => new InlineCheck(CheckType::Uppercase),

            'Min' => self::tryInlineSize(CheckType::SizeMin, $parameters, $context),
            'Max' => self::tryInlineSize(CheckType::SizeMax, $parameters, $context),
            'Size' => self::tryInlineSize(CheckType::SizeExact, $parameters, $context),
            'Between' => self::tryInlineSizeBetween($parameters, $context),
            'Digits' => self::hasExactIntegerParameters($parameters, 1)
                ? new InlineCheck(CheckType::Digits, (int) $parameters[0], parameters: $parameters)
                : null,
            'DigitsBetween' => self::hasExactIntegerParameters($parameters, 2)
                ? new InlineCheck(CheckType::DigitsBetween, [(int) $parameters[0], (int) $parameters[1]], parameters: $parameters)
                : null,
            'MinDigits' => self::hasExactIntegerParameters($parameters, 1)
                ? new InlineCheck(CheckType::MinDigits, (int) $parameters[0], parameters: $parameters)
                : null,
            'MaxDigits' => self::hasExactIntegerParameters($parameters, 1)
                ? new InlineCheck(CheckType::MaxDigits, (int) $parameters[0], parameters: $parameters)
                : null,

            'Regex' => isset($parameters[0])
                ? new InlineCheck(CheckType::Regex, $parameters[0], parameters: $parameters)
                : null,
            'NotRegex' => isset($parameters[0])
                ? new InlineCheck(CheckType::NotRegex, $parameters[0], parameters: $parameters)
                : null,
            'StartsWith' => new InlineCheck(CheckType::StartsWith, $parameters, parameters: $parameters),
            'EndsWith' => new InlineCheck(CheckType::EndsWith, $parameters, parameters: $parameters),
            'DoesntStartWith' => new InlineCheck(CheckType::DoesntStartWith, $parameters, parameters: $parameters),
            'DoesntEndWith' => new InlineCheck(CheckType::DoesntEndWith, $parameters, parameters: $parameters),

            'In' => $context['hasSiblingArrayRule']
                ? null
                : new InlineCheck(
                    CheckType::In,
                    Membership::lookup($parameters)[0],
                    parameters: $parameters,
                ),
            'NotIn' => new InlineCheck(CheckType::NotIn, Membership::exclusionLookup($parameters), parameters: $parameters),

            'Date' => new InlineCheck(CheckType::IsDate),
            'DateFormat' => isset($parameters[0])
                ? new InlineCheck(CheckType::DateFormat, $parameters, parameters: $parameters)
                : null,
            'After' => self::tryInlineDate(CheckType::DateAfter, $parameters, $context),
            'Before' => self::tryInlineDate(CheckType::DateBefore, $parameters, $context),
            'AfterOrEqual' => self::tryInlineDate(CheckType::DateAfterOrEq, $parameters, $context),
            'BeforeOrEqual' => self::tryInlineDate(CheckType::DateBeforeOrEq, $parameters, $context),
            'DateEquals' => self::tryInlineDate(CheckType::DateEquals, $parameters, $context),

            'MultipleOf' => isset($parameters[0]) && is_numeric($parameters[0])
                ? new InlineCheck(CheckType::MultipleOf, $parameters[0], parameters: $parameters)
                : null,

            default => null,
        };
    }

    /**
     * Try to inline a min/max/size rule as a size check.
     *
     * Returns null when there's no numeric parameter.
     *
     * @param list<mixed> $parameters
     * @param array{numeric: bool, dateFormat: ?string, hasSiblingArrayRule: bool, sometimes: bool} $context
     */
    private static function tryInlineSize(CheckType $type, array $parameters, array $context): ?InlineCheck
    {
        if (! isset($parameters[0]) || ! is_numeric($parameters[0])) {
            return null;
        }

        return new InlineCheck(
            $type,
            [
                'numeric' => $context['numeric'],
                'threshold' => self::compileSizeThreshold($parameters[0]),
            ],
            parameters: $parameters,
        );
    }

    /**
     * Try to inline a between rule as a size-between check.
     *
     * Returns null when the parameter count is wrong or bounds aren't numeric.
     *
     * @param list<mixed> $parameters
     * @param array{numeric: bool, dateFormat: ?string, hasSiblingArrayRule: bool, sometimes: bool} $context
     */
    private static function tryInlineSizeBetween(array $parameters, array $context): ?InlineCheck
    {
        if (count($parameters) !== 2
            || ! is_numeric($parameters[0])
            || ! is_numeric($parameters[1])
        ) {
            return null;
        }

        return new InlineCheck(
            CheckType::SizeBetween,
            [
                'numeric' => $context['numeric'],
                'minimum' => self::compileSizeThreshold($parameters[0]),
                'maximum' => self::compileSizeThreshold($parameters[1]),
            ],
            parameters: $parameters,
        );
    }

    /**
     * Normalize and classify a size threshold for execution.
     *
     * @return array{raw: string, integer: ?int}
     */
    private static function compileSizeThreshold(mixed $threshold): array
    {
        $rawThreshold = trim(is_float($threshold) ? Number::toString($threshold) : (string) $threshold);
        $integerThreshold = filter_var($rawThreshold, FILTER_VALIDATE_INT);

        return [
            'raw' => $rawThreshold,
            'integer' => $integerThreshold === false ? null : $integerThreshold,
        ];
    }

    /**
     * Determine if the parameters are exact integer strings.
     *
     * @param list<mixed> $parameters
     */
    private static function hasExactIntegerParameters(array $parameters, int $count): bool
    {
        return count($parameters) === $count
            && array_all(
                $parameters,
                static fn (mixed $parameter): bool => is_string($parameter)
                    && preg_match('/^[+-]?\d+$/D', $parameter) === 1,
            );
    }

    /**
     * Try to inline a date comparison rule.
     *
     * Bakes the literal target string and sibling date_format (if any) into
     * the check. Returns null when the target looks like a field reference —
     * those must go through DelegatedCheck where compareDates() resolves the
     * referenced attribute's value.
     *
     * @param list<mixed> $parameters
     * @param array{numeric: bool, dateFormat: ?string, hasSiblingArrayRule: bool, sometimes: bool} $context
     */
    private static function tryInlineDate(CheckType $type, array $parameters, array $context): ?InlineCheck
    {
        if (! isset($parameters[0])) {
            return null;
        }

        if (ValidationRuleParser::looksLikeDateFieldReference($parameters[0])
            || (is_string($parameters[0]) && str_contains($parameters[0], '*'))
        ) {
            return null;
        }

        return new InlineCheck(
            $type,
            ['target' => $parameters[0], 'format' => $context['dateFormat']],
            parameters: $parameters,
        );
    }
}
