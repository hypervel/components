<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Validation\CompilableRules;
use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use Hypervel\Validation\Rules\ArrayRule;
use Hypervel\Validation\Rules\Date;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\ListRule;
use Hypervel\Validation\Rules\Numeric;
use Hypervel\Validation\Rules\StringRule;
use Hypervel\Validation\Rules\Unique;
use stdClass;
use Stringable;

use function array_filter;
use function array_merge;
use function array_merge_recursive;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function preg_match;
use function str_contains;
use function str_getcsv;
use function strtolower;
use function trim;

class ValidationRuleParser
{
    /** @var array<string, array{0: string, 1: list<?string>}> */
    private static array $parseCache = [];

    private static int $parseCacheMaxSize = 512;

    /**
     * The implicit attributes.
     *
     * @var array<string, list<string>>
     */
    public array $implicitAttributes = [];

    /**
     * Create a new validation rule parser.
     *
     * @param array<array-key, mixed> $data the data being validated
     */
    public function __construct(
        public array $data
    ) {
    }

    /**
     * Parse the human-friendly rules into a full rules array for the validator.
     *
     * @param array<array-key, mixed> $rules
     * @return object{rules: array<array-key, list<mixed>>, implicitAttributes: array<string, list<string>>}&stdClass
     */
    public function explode(array $rules): stdClass
    {
        $this->implicitAttributes = [];

        $rules = $this->explodeRules($rules);

        return (object) [
            'rules' => $rules,
            'implicitAttributes' => $this->implicitAttributes,
        ];
    }

    /**
     * Explode the rules into an array of explicit rules.
     *
     * @param array<array-key, mixed> $rules
     * @return array<array-key, list<mixed>>
     */
    protected function explodeRules(array $rules): array
    {
        foreach ($rules as $key => $rule) {
            $key = (string) $key;
            if (str_contains($key, '*')) {
                $rules = $this->explodeWildcardRules($rules, $key, [$rule]);

                unset($rules[$key]);
            } else {
                $rules[$key] = $this->explodeExplicitRule($rule, $key);
            }
        }

        return $rules;
    }

    /**
     * Explode the explicit rule into an array if necessary.
     *
     * @return list<mixed>
     */
    protected function explodeExplicitRule(mixed $rule, string $attribute): array
    {
        if (is_string($rule)) {
            return explode('|', $rule);
        }

        if (is_object($rule)) {
            if ($rule instanceof ArrayRule || $rule instanceof Date || $rule instanceof ListRule || $rule instanceof Numeric || $rule instanceof StringRule) {
                // Composite rules already separate constraints; literal parameters may contain pipes.
                return $rule->toArray();
            }

            // A custom compilable rule may return a list with gaps in its numeric keys.
            return array_values(Arr::wrap($this->prepareRule($rule, $attribute)));
        }

        $rules = [];

        foreach ($rule as $value) {
            if ($value instanceof ArrayRule || $value instanceof Date || $value instanceof ListRule || $value instanceof Numeric || $value instanceof StringRule) {
                $rules = array_merge($rules, $value->toArray());
            } else {
                $rules[] = $this->prepareRule($value, $attribute);
            }
        }

        return $rules;
    }

    /**
     * Prepare the given rule for the Validator.
     */
    protected function prepareRule(mixed $rule, string $attribute): mixed
    {
        if ($rule instanceof Closure) {
            $rule = new ClosureValidationRule($rule);
        }

        // REMOVED: Laravel's deprecated InvokableRule contract is omitted;
        // implement ValidationRule::validate() instead.
        if ($rule instanceof ValidationRule) {
            $rule = InvokableValidationRule::make($rule);
        }

        if (static::ruleReducesToString($rule)) {
            return (string) $rule;
        }

        if ($rule instanceof CompilableRules && ! $rule instanceof RuleContract) {
            $cached = CoroutineContext::get(Rule::UNDOTTED_DATA_CONTEXT_KEY);
            $dottedData = $cached !== null && $cached['result'] === $this->data
                ? $cached['dotted']
                : Arr::dot($this->data);

            return $rule->compile(
                $attribute,
                Arr::get($this->data, $attribute),
                $dottedData,
                $this->data
            )->rules[$attribute];
        }

        return $rule;
    }

    /**
     * Determine if the parser reduces a rule object to its string form.
     */
    public static function ruleReducesToString(mixed $rule): bool
    {
        if (! is_object($rule)
            || $rule instanceof Closure
            || $rule instanceof ValidationRule
            || $rule instanceof RuleContract
            || $rule instanceof ParameterizedRule
            || $rule instanceof CompilableRules
            || $rule instanceof Exists
            || $rule instanceof Unique
        ) {
            return false;
        }

        return true;
    }

    /**
     * Determine if validation uses a rule's parameter declaration.
     *
     * @phpstan-assert-if-true =ParameterizedRule $rule
     */
    public static function ruleUsesParameterizedDeclaration(mixed $rule): bool
    {
        // Custom validation takes precedence over an inherited declarative builder.
        return $rule instanceof ParameterizedRule
            && ! $rule instanceof RuleContract
            && ! $rule instanceof ValidationRule;
    }

    /**
     * Define a set of rules that apply to each element in an array attribute.
     *
     * Uses a direct tree walk instead of flattening the entire data array
     * with Arr::dot() and regex matching. This is O(n) in the number of
     * matching keys instead of O(n*m) where m is the total flattened key count.
     *
     * @param array<array-key, mixed> $results
     * @param array<array-key, mixed>|object|string $rules
     * @return array<array-key, mixed>
     */
    protected function explodeWildcardRules(array $results, string $attribute, array|object|string $rules): array
    {
        $rulesList = Arr::wrap($rules);

        if ($this->containsCompilableRules($rulesList)) {
            return $this->explodeWildcardRulesCompilable($results, $attribute, $rules);
        }

        $keys = ValidationData::expandWildcardKeys($attribute, $this->data);

        if ($keys === []) {
            return $results;
        }

        $explodedRules = [];

        foreach ($rulesList as $rule) {
            if (is_string($rule)) {
                $explodedRules = array_merge($explodedRules, explode('|', $rule));
            } else {
                $explodedRules = array_merge($explodedRules, $this->explodeExplicitRule($rule, $attribute));
            }
        }

        foreach ($keys as $key) {
            $this->implicitAttributes[$attribute][] = $key;

            $results[$key] = array_merge(
                isset($results[$key]) ? $this->explodeExplicitRule($results[$key], $key) : [],
                $explodedRules,
            );
        }

        return $results;
    }

    /**
     * Explode wildcard rules that contain compilable rules.
     *
     * Compiled rules receive the flattened data, which the tree walk does not build.
     *
     * @param array<array-key, mixed> $results
     * @param array<array-key, mixed>|object|string $rules
     * @return array<array-key, mixed>
     */
    protected function explodeWildcardRulesCompilable(array $results, string $attribute, array|object|string $rules): array
    {
        $keys = ValidationData::expandWildcardKeys($attribute, $this->data);

        if ($keys === []) {
            return $results;
        }

        $groups = $this->groupWildcardRules($rules);
        $data = ValidationData::initializeAndGatherData($attribute, $this->data);

        // Reuse both data forms across nested compilation within this coroutine.
        // Restore the enclosing scope when a nested forEach re-enters the parser.
        $contextKey = Rule::UNDOTTED_DATA_CONTEXT_KEY;
        $hadPrevious = CoroutineContext::has($contextKey);
        $previous = $hadPrevious ? CoroutineContext::get($contextKey) : null;

        $wrappedData = Arr::wrap($data);
        $undottedData = Arr::undot($wrappedData);
        $dottedData = Arr::dot($undottedData);

        // Share equal arrays so cache checks do not compare every entry for each item.
        if ($dottedData === $wrappedData) {
            $dottedData = $wrappedData;
        }

        CoroutineContext::set($contextKey, [
            'input' => $wrappedData,
            'result' => $undottedData,
            'dotted' => $dottedData,
        ]);

        $compiledImplicitAttributes = [];

        try {
            foreach ($keys as $key) {
                foreach ($groups as $group) {
                    $this->implicitAttributes[$attribute][] = $key;

                    if (! $group instanceof CompilableRules) {
                        $this->mergeRulesForAttributeInto($results, $key, $group);

                        continue;
                    }

                    $value = Arr::get($this->data, $key);
                    $context = Arr::get($this->data, Str::beforeLast($key, '.'));
                    $compiled = $group->compile($key, $value, $data, $context);

                    if ($compiled->implicitAttributes !== []) {
                        $compiledImplicitAttributes[] = $compiled->implicitAttributes;
                    }

                    foreach ($compiled->rules as $compiledAttribute => $compiledRules) {
                        $this->mergeRulesForAttributeInto($results, (string) $compiledAttribute, $compiledRules);
                    }
                }
            }

            if ($compiledImplicitAttributes !== []) {
                // Later compiled patterns must retain precedence in the validator's reverse lookup.
                $this->implicitAttributes = array_merge_recursive(
                    array_merge_recursive(...array_reverse($compiledImplicitAttributes)),
                    $this->implicitAttributes,
                );
            }
        } finally {
            if ($hadPrevious) {
                CoroutineContext::set($contextKey, $previous);
            } else {
                CoroutineContext::forget($contextKey);
            }
        }

        return $results;
    }

    /**
     * Keep adjacent rules together without moving them across a per-item callback.
     *
     * @param array<array-key, mixed>|object|string $rules
     * @return list<CompilableRules|list<mixed>>
     */
    private function groupWildcardRules(array|object|string $rules): array
    {
        $groups = [];
        $ordinary = [];

        foreach (Arr::wrap($rules) as $rule) {
            $items = is_string($rule) ? explode('|', $rule) : Arr::wrap($rule);

            foreach ($items as $item) {
                if (! $item instanceof CompilableRules) {
                    $ordinary[] = $item;
                    continue;
                }

                if ($ordinary !== []) {
                    $groups[] = $ordinary;
                    $ordinary = [];
                }

                $groups[] = $item;
            }
        }

        if ($ordinary !== []) {
            $groups[] = $ordinary;
        }

        return $groups;
    }

    /**
     * Determine if a rules array contains any CompilableRules at any nesting level.
     *
     * Checks both top-level elements and elements inside nested arrays, so
     * mixed rule arrays like ['nullable', Rule::forEach(...)] are detected.
     *
     * @param array<array-key, mixed> $rules
     */
    protected function containsCompilableRules(array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($rule instanceof CompilableRules) {
                return true;
            }

            if (is_array($rule) && $this->containsCompilableRules($rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Merge additional rules into a given attribute(s).
     *
     * @param array<array-key, mixed> $results
     * @param array<array-key, mixed>|string $attribute
     * @param array<array-key, mixed>|object|string $rules
     * @return array<array-key, mixed>
     */
    public function mergeRules(array $results, array|string $attribute, array|object|string $rules = []): array
    {
        if (is_array($attribute)) {
            foreach ($attribute as $innerAttribute => $innerRules) {
                $innerAttribute = (string) $innerAttribute;

                $results = $this->mergeRulesForAttribute($results, $innerAttribute, $innerRules);
            }

            return $results;
        }

        return $this->mergeRulesForAttribute(
            $results,
            $attribute,
            $rules
        );
    }

    /**
     * Merge additional rules into a given attribute.
     *
     * @param array<array-key, mixed> $results
     * @param array<array-key, mixed>|object|string $rules
     * @return array<array-key, mixed>
     */
    protected function mergeRulesForAttribute(array $results, string $attribute, array|object|string $rules): array
    {
        $this->mergeRulesForAttributeInto($results, $attribute, $rules);

        return $results;
    }

    /**
     * Merge additional rules into a given attribute by reference.
     *
     * @param array<array-key, mixed> $results
     * @param array<array-key, mixed>|object|string $rules
     */
    private function mergeRulesForAttributeInto(array &$results, string $attribute, array|object|string $rules): void
    {
        $merge = head($this->explodeRules([$rules]));

        $results[$attribute] = array_merge(
            isset($results[$attribute]) ? $this->explodeExplicitRule($results[$attribute], $attribute) : [],
            // @phpstan-ignore argument.type (exploding one rule set gives one result)
            $merge
        );
    }

    /**
     * Extract the rule name and parameters from a rule.
     *
     * @param array<int, mixed>|object|string $rule
     * @return array{object|string, list<mixed>}
     */
    public static function parse(array|object|string $rule): array
    {
        if ($rule instanceof RuleContract || $rule instanceof ValidationRule || $rule instanceof CompilableRules) {
            return [$rule, []];
        }

        if (static::ruleUsesParameterizedDeclaration($rule)) {
            $rule = $rule->toArray();
        }

        if ($rule instanceof DatabaseRulePlan) {
            return [$rule->name, $rule->parameters];
        }

        if ($rule instanceof Exists || $rule instanceof Unique) {
            return [$rule instanceof Exists ? 'Exists' : 'Unique', $rule->queryParameters()];
        }

        if (is_array($rule)) {
            $rule = static::parseArrayRule($rule);
        } else {
            // A subclass can change how strings are parsed or normalized.
            $cacheable = static::class === self::class && is_string($rule);

            if ($cacheable && isset(self::$parseCache[$rule])) {
                return self::$parseCache[$rule];
            }

            // @phpstan-ignore argument.type (a rule that is not a rule object is a string or Stringable)
            $parsed = static::parseStringRule($rule);
            $parsed[0] = static::normalizeRule($parsed[0]);

            if ($cacheable) {
                if (count(self::$parseCache) >= self::$parseCacheMaxSize) {
                    self::$parseCache = array_slice(self::$parseCache, (int) (self::$parseCacheMaxSize / 2), preserve_keys: true);
                }

                self::$parseCache[$rule] = $parsed;
            }

            return $parsed;
        }

        $rule[0] = static::normalizeRule($rule[0]);

        return $rule;
    }

    /**
     * Parse an array based rule.
     *
     * @param array<int, mixed> $rule
     * @return array{string, list<mixed>}
     */
    protected static function parseArrayRule(array $rule): array
    {
        return [StrCache::studly(trim(Arr::get($rule, 0, ''))), array_slice($rule, 1)];
    }

    /**
     * Parse a string based rule.
     *
     * @return array{string, list<?string>}
     */
    protected static function parseStringRule(string|Stringable $rule): array
    {
        $rule = (string) $rule;
        $parameters = [];

        // The format for specifying validation rules and parameters follows an
        // easy {rule}:{parameters} formatting convention. For instance the
        // rule "Max:3" states that the value may only be three letters.
        if (str_contains($rule, ':')) {
            [$rule, $parameter] = explode(':', $rule, 2);

            $parameters = static::parseParameters($rule, $parameter);
        }

        return [StrCache::studly(trim($rule)), $parameters];
    }

    /**
     * Parse a parameter list.
     *
     * @return list<?string>
     */
    protected static function parseParameters(string $rule, string $parameter): array
    {
        // Builders use doubled quotes; a backslash escape corrupts trailing backslashes.
        return static::ruleIsRegex($rule) ? [$parameter] : str_getcsv($parameter, escape: '');
    }

    /**
     * Determine if the rule is a regular expression.
     */
    protected static function ruleIsRegex(string $rule): bool
    {
        return in_array(strtolower($rule), ['regex', 'not_regex', 'notregex'], true);
    }

    /**
     * Normalizes a rule so that we can accept short types.
     */
    protected static function normalizeRule(string $rule): string
    {
        return match ($rule) {
            'Int' => 'Integer',
            'Bool' => 'Boolean',
            default => $rule,
        };
    }

    /**
     * Determine if a rule argument names a field rather than stating a date literal.
     *
     * Behavioral callers must attempt literal parsing first. Compiler callers may
     * conservatively delegate because false positives only select the full path.
     *
     * @phpstan-assert-if-true =string $argument
     */
    public static function looksLikeDateFieldReference(mixed $argument): bool
    {
        if (! is_string($argument)) {
            return false;
        }

        if (in_array(strtolower($argument), ['today', 'yesterday', 'tomorrow', 'now'], true)) {
            return false;
        }

        // A name or wildcard character keeps common numeric and ISO date literals inline while
        // still allowing leading wildcards, digit-leading, and hyphenated field path segments.
        return preg_match(
            '/^(?=.*[A-Za-z_*])[A-Za-z0-9_*-]+(\\\?\.[A-Za-z0-9_*-]+)*$/',
            $argument,
        ) === 1;
    }

    /**
     * Expand the conditional rules in the given array of rules.
     *
     * @param array<array-key, mixed> $rules
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function filterConditionalRules(array $rules, array $data = []): array
    {
        $filteredRules = [];

        // Every validator passes its whole rule set through here, so plain loops
        // replace upstream's collection pipeline. The result is the same, and it fills an array of its own:
        // a rule the caller holds by reference would be replaced by a write to the given array, here or in explodeRules().
        foreach ($rules as $attribute => $attributeRules) {
            if ($attributeRules instanceof ConditionalRules) {
                $filteredRules[$attribute] = $attributeRules->passes($data)
                    ? array_filter($attributeRules->rules($data))
                    : array_filter($attributeRules->defaultRules($data));

                continue;
            }

            if (! is_array($attributeRules)) {
                $filteredRules[$attribute] = $attributeRules;

                continue;
            }

            $filtered = [];

            foreach ($attributeRules as $rule) {
                if (! $rule instanceof ConditionalRules) {
                    $filtered[] = $rule;

                    continue;
                }

                foreach ($rule->passes($data) ? $rule->rules($data) : $rule->defaultRules($data) as $conditionalRule) {
                    $filtered[] = $conditionalRule;
                }
            }

            $filteredRules[$attribute] = $filtered;
        }

        return $filteredRules;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$parseCache = [];
    }
}
