<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use BadMethodCallException;
use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Translation\Translator;
use Hypervel\Contracts\Validation\DataAwareRule;
use Hypervel\Contracts\Validation\ImplicitRule;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Contracts\Validation\Validator as ValidatorContract;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Fluent;
use Hypervel\Support\MessageBag;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use Hypervel\Support\ValidatedInput;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\Unique;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;
use ValueError;
use WeakMap;

use function array_all;
use function array_combine;
use function array_diff_key;
use function array_intersect;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace;
use function array_shift;
use function array_slice;
use function array_splice;
use function array_values;
use function count;
use function explode;
use function get_class;
use function in_array;
use function is_a;
use function is_array;
use function is_callable;
use function is_null;
use function is_object;
use function is_scalar;
use function is_string;
use function method_exists;
use function preg_match;
use function preg_quote;
use function serialize;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strpos;
use function strrchr;
use function strrpos;
use function substr;
use function trim;
use function vsprintf;

/**
 * @phpstan-import-type RuleDeclarations from RuleCompiler
 */
class Validator implements ValidatorContract
{
    use Concerns\FormatsMessages;
    use Concerns\ValidatesAttributes;
    use PlanExecutor;

    /**
     * The container instance.
     */
    protected ?Container $container = null;

    /**
     * The Presence Verifier implementation.
     */
    protected ?PresenceVerifierInterface $presenceVerifier = null;

    /**
     * The callbacks used to resolve additional conditions for database presence queries.
     *
     * @var list<Closure(PresenceQuery): ?DatabaseConditions>
     */
    protected array $presenceConditionsResolvers = [];

    /**
     * The failed validation rules.
     *
     * @var array<array-key, array<string, array<array-key, mixed>>>
     */
    protected array $failedRules = [];

    /**
     * Attributes that should be excluded from the validated data.
     *
     * @var array<string, string>
     */
    protected array $excludeAttributes = [];

    /**
     * The message bag instance.
     */
    protected ?MessageBag $messages = null;

    /**
     * The data under validation.
     *
     * @var array<array-key, mixed>
     */
    protected array $data = [];

    /**
     * The validator that owns this fluent file rule.
     */
    protected ?self $parentValidator = null;

    /**
     * The initial rules provided.
     *
     * @var array<array-key, mixed>
     */
    protected array $initialRules = [];

    /**
     * Structured declarations captured for the active validation run.
     *
     * @var null|RuleDeclarations
     */
    private ?WeakMap $ruleDeclarations = null;

    /**
     * The rules to be applied to the data.
     *
     * @var array<array-key, list<array<array-key, mixed>|object|string>>
     */
    protected array $rules = [];

    /**
     * The current rule that is validating.
     *
     * @var null|array<int, mixed>|object|string
     */
    protected array|object|string|null $currentRule = null;

    /**
     * The declaration available to the database check being dispatched.
     *
     * A subclass can call the parent check more than once. Each call takes this
     * declaration before running its hooks, so nested lookups use their own filters.
     */
    private DatabaseRulePlan|Exists|Unique|null $dispatchedDatabaseRule = null;

    /**
     * The conditions read from the database rule builder that is validating.
     *
     * A failure reports these instead of reading the builder a second time, and the
     * default getUniqueExtra() consults them to decide whether the shared hook applies.
     */
    private ?DatabaseConditions $currentRuleConditions = null;

    /**
     * The array of wildcard attributes with their asterisks expanded.
     *
     * @var array<string, list<string>>
     */
    protected array $implicitAttributes = [];

    /**
     * Reverse lookup from concrete expanded attribute to its wildcard pattern.
     *
     * Built lazily by getImplicitAttributeMap(). Invalidated whenever
     * the implicit attribute graph changes.
     *
     * @var null|array<string, string>
     */
    private ?array $implicitAttributeMap = null;

    /**
     * The callback that should be used to format the attribute.
     */
    protected ?Closure $implicitAttributesFormatter = null;

    private int $dataRevision = 0;

    /**
     * The cached data for the "distinct" rule.
     *
     * @var array<string, array<array-key, mixed>>
     */
    protected array $distinctValues = [];

    /**
     * Typed occurrence counts for each distinct attribute during this validation pass.
     *
     * @var array<string, array{counts: array<string, int>, looseType: null|string}>
     */
    protected array $distinctValueCounts = [];

    /**
     * The cached groups of values for the "distinct" rule.
     *
     * @var array<string, array<string, array<string, array<array-key, mixed>>>>
     */
    protected array $distinctValueGroups = [];

    /**
     * Cached strict lookups for the "in_array" rule during this validation pass.
     *
     * @var array<string, array{keys: array<string, true>, unkeyed: list<mixed>}>
     */
    protected array $inArrayValues = [];

    /**
     * The compiled execution plans for the current passes() invocation.
     *
     * @var array<string, AttributePlan>
     */
    protected array $compiledPlans = [];

    /**
     * Database-presence checks that can consume precomputed lookups during the current pass.
     */
    private int $databasePresenceCheckCount = 0;

    /**
     * Parsed presence-rule tables for the current passes() invocation.
     *
     * @var array<string, array{0: ?string, 1: string, 2: ?string}>
     */
    private array $parsedTables = [];

    /**
     * The original presence verifier, saved during batched DB checks.
     *
     * Restored after passes() completes so subsequent validate() calls
     * on the same instance aren't polluted by the precomputed verifier.
     */
    protected ?PresenceVerifierInterface $originalPresenceVerifier = null;

    /**
     * All of the registered "after" callbacks.
     *
     * @var list<callable>
     */
    protected array $after = [];

    /**
     * The array of custom error messages.
     *
     * @var array<array-key, array<string, array<string, string>|string>|string>
     */
    public array $customMessages = [];

    /**
     * The array of fallback error messages.
     *
     * @var array<string, string>
     */
    public array $fallbackMessages = [];

    /**
     * The array of custom attribute names.
     *
     * @var array<array-key, string>
     */
    public array $customAttributes = [];

    /**
     * The array of custom displayable values.
     *
     * @var array<array-key, array<array-key, string>>
     */
    public array $customValues = [];

    /**
     * Indicates if the validator should stop on the first rule failure.
     */
    protected bool $stopOnFirstFailure = false;

    /**
     * Indicates that unvalidated array keys should be excluded, even if the parent array was validated.
     */
    public bool $excludeUnvalidatedArrayKeys = false;

    /**
     * All of the custom validator extensions.
     *
     * @var array<string, Closure|string>
     */
    public array $extensions = [];

    /**
     * All of the custom replacer extensions.
     *
     * @var array<string, Closure|string>
     */
    public array $replacers = [];

    /**
     * The validation rules that may be applied to files.
     *
     * @var string[]
     */
    protected array $fileRules = [
        'Between',
        'Dimensions',
        'Encoding',
        'Extensions',
        'File',
        'Image',
        'Max',
        'Mimes',
        'Mimetypes',
        'Min',
        'Size',
    ];

    /**
     * The validation rules that imply the field is required.
     *
     * @var string[]
     */
    protected array $implicitRules = [
        'Accepted',
        'AcceptedIf',
        'Declined',
        'DeclinedIf',
        'Filled',
        'Missing',
        'MissingIf',
        'MissingUnless',
        'MissingWith',
        'MissingWithAll',
        'Present',
        'PresentIf',
        'PresentUnless',
        'PresentWith',
        'PresentWithAll',
        'Required',
        'RequiredIf',
        'RequiredIfAccepted',
        'RequiredIfDeclined',
        'RequiredUnless',
        'RequiredWith',
        'RequiredWithAll',
        'RequiredWithout',
        'RequiredWithoutAll',
    ];

    /**
     * The validation rules which depend on other fields as parameters.
     *
     * @var string[]
     */
    protected array $dependentRules = [
        'After',
        'AfterOrEqual',
        'Before',
        'BeforeOrEqual',
        'DateEquals',
        'Confirmed',
        'Different',
        'ExcludeIf',
        'ExcludeUnless',
        'ExcludeWith',
        'ExcludeWithout',
        'Gt',
        'Gte',
        'Lt',
        'Lte',
        'AcceptedIf',
        'DeclinedIf',
        'RequiredIf',
        'RequiredIfAccepted',
        'RequiredIfDeclined',
        'RequiredUnless',
        'RequiredWith',
        'RequiredWithAll',
        'RequiredWithout',
        'RequiredWithoutAll',
        'PresentIf',
        'PresentUnless',
        'PresentWith',
        'PresentWithAll',
        'Prohibited',
        'ProhibitedIf',
        'ProhibitedIfAccepted',
        'ProhibitedIfDeclined',
        'ProhibitedUnless',
        'Prohibits',
        'MissingIf',
        'MissingUnless',
        'MissingWith',
        'MissingWithAll',
        'Same',
        'Unique',
    ];

    /**
     * The position of the first literal parameter in dependent rules.
     *
     * @var array<string, int>
     */
    protected array $literalParameterOffsets = [
        'AcceptedIf' => 1,
        'DeclinedIf' => 1,
        'ExcludeIf' => 1,
        'ExcludeUnless' => 1,
        'MissingIf' => 1,
        'MissingUnless' => 1,
        'PresentIf' => 1,
        'PresentUnless' => 1,
        'ProhibitedIf' => 1,
        'ProhibitedUnless' => 1,
        'RequiredIf' => 1,
        'RequiredUnless' => 1,
        'Unique' => 4,
    ];

    /**
     * The validation rules that can exclude an attribute.
     *
     * @var string[]
     */
    protected array $excludeRules = ['Exclude', 'ExcludeIf', 'ExcludeUnless', 'ExcludeWith', 'ExcludeWithout'];

    /**
     * The size related validation rules.
     *
     * @var string[]
     */
    protected array $sizeRules = ['Size', 'Between', 'Min', 'Max', 'Gt', 'Lt', 'Gte', 'Lte'];

    /**
     * The numeric related validation rules.
     *
     * @var string[]
     */
    protected array $numericRules = ['Numeric', 'Integer', 'Decimal'];

    /**
     * The default numeric related validation rules.
     *
     * @var list<string>
     */
    protected array $defaultNumericRules = ['Numeric', 'Integer', 'Decimal'];

    /**
     * Indicates if DNS lookups performed by validation rules should be faked to always succeed.
     */
    protected static bool $fakeDnsLookups = false;

    /**
     * The lowercase names of the encodings supported by mbstring.
     *
     * @var null|array<string, true>
     */
    protected static ?array $encodingNames = null;

    /**
     * The identifiers of every timezone.
     *
     * @var null|array<string, true>
     */
    protected static ?array $timezoneIdentifiers = null;

    /**
     * The exception to throw upon failure.
     *
     * @var class-string<ValidationException>|ValidationException
     */
    protected string|ValidationException $exception = ValidationException::class;

    /**
     * The custom callback to determine if an exponent is within allowed range.
     */
    protected ?Closure $ensureExponentWithinAllowedRangeUsing = null;

    /**
     * Create a new Validator instance.
     *
     * @param Translator $translator the Translator implementation
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $rules
     * @param array<array-key, array<string, array<string, string>|string>|string> $messages
     * @param array<array-key, string> $attributes
     */
    public function __construct(
        protected Translator $translator,
        array $data,
        array $rules,
        array $messages = [],
        array $attributes = [],
    ) {
        $this->initialRules = $rules;
        $this->customMessages = $messages;
        $this->data = $this->parseData($data);
        $this->customAttributes = $attributes;

        $this->setRules($rules);
    }

    /**
     * Parse the data array, converting dots and asterisks.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public function parseData(array $data): array
    {
        return ValidationData::encodeKeys($data);
    }

    /**
     * Replace the placeholders used in data keys.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected function replacePlaceholders(array $data): array
    {
        return ValidationData::decodeKeys($data);
    }

    /**
     * Replace the placeholders in the given string.
     */
    protected function replacePlaceholderInString(string $value): string
    {
        return ValidationData::replacePlaceholderInString($value);
    }

    /**
     * Replace each field parameter key placeholder.
     *
     * @param array<int, mixed> $parameters
     * @return array<int, string>
     */
    protected function replaceDotPlaceholderInParameters(array $parameters): array
    {
        return array_map(
            static fn (mixed $field): string => ValidationData::replacePlaceholderInString((string) $field),
            $parameters,
        );
    }

    /**
     * Add an after validation callback.
     *
     * @param array<array-key, callable|object>|callable $callback
     * @return $this
     */
    public function after(array|callable $callback): static
    {
        if (is_array($callback) && ! is_callable($callback)) {
            foreach ($callback as $rule) {
                // @phpstan-ignore argument.type (a listed object without an after method is invokable)
                $this->after(is_object($rule) && method_exists($rule, 'after') ? $rule->after(...) : $rule);
            }

            return $this;
        }

        // Unlike Laravel, store the callback itself. A closure over the validator would keep it in memory until
        // PHP next collects cycles.
        $this->after[] = $callback;

        return $this;
    }

    /**
     * Determine if the data passes the validation rules.
     *
     * @phpstan-assert !null $this->messages
     */
    public function passes(): bool
    {
        $this->messages = new MessageBag;
        $this->failedRules = [];
        $this->excludeAttributes = [];
        $this->clearDataCaches();
        $this->originalPresenceVerifier = null;
        $this->parsedTables = [];

        try {
            $this->compiledPlans = $this->compileRules();
            $preExcludedAttributes = [];

            if (static::class === self::class) {
                [$preExcludedAttributes, $unresolvedExclusionAttributes] = $this->preEvaluateExclusions();

                $activeVerifier = $this->presenceVerifier;
                // A failed speculative PostgreSQL query aborts the caller's transaction
                // even when caught, so global early-stop must use ordered presence queries.
                if ($activeVerifier !== null
                    && $activeVerifier::class === DatabasePresenceVerifier::class
                    && ! $this->stopOnFirstFailure
                    && $this->databasePresenceCheckCount >= 2
                ) {
                    $this->maybeBatchDatabaseChecks(
                        $activeVerifier,
                        $preExcludedAttributes,
                        $unresolvedExclusionAttributes,
                    );
                }
            }

            if (static::class === self::class) {
                $this->executeCompiledPlans($this->compiledPlans, $preExcludedAttributes);
            } else {
                $this->executeDelegatedPlans($this->compiledPlans);
            }

            foreach ($this->rules as $attribute => $rules) {
                $attribute = (string) $attribute;
                if ($this->shouldBeExcluded($attribute)) {
                    $this->removeAttribute($attribute);
                }
            }

            foreach ($this->after as $after) {
                $after($this);
            }

            // @phpstan-ignore method.nonObject (validation starts by creating the message bag)
            return $this->messages->isEmpty();
        } finally {
            $this->ruleDeclarations = null;

            if ($this->originalPresenceVerifier !== null) {
                $this->presenceVerifier = $this->originalPresenceVerifier;
                $this->originalPresenceVerifier = null;
            }
        }
    }

    /**
     * Compile all attribute rules into AttributePlans.
     *
     * For the base Validator class, rules are compiled with inlining and
     * cached worker-lifetime. Subclasses compile everything as DelegatedCheck
     * to preserve validate*() overrides.
     *
     * @return array<string, AttributePlan>
     */
    protected function compileRules(): array
    {
        // Wildcard attributes and fluent file rules share declarations for the same validation run.
        $declarations = $this->ruleDeclarations = $this->parentValidator->ruleDeclarations ?? new WeakMap;
        $plans = [];
        $isBaseValidator = static::class === self::class;
        $this->databasePresenceCheckCount = 0;
        $previousRules = null;
        $plan = null;

        foreach ($this->rules as $attribute => $rules) {
            $attribute = (string) $attribute;

            if (! is_array($rules)) {
                $rules = [$rules];
            }

            // Wildcard siblings share rule lists; immutable plans do not depend on the attribute.
            if ($plan === null || $rules !== $previousRules) {
                $previousRules = $rules;
                $key = null;

                if ($isBaseValidator) {
                    [$rules, $key] = RuleCompiler::prepare($rules, $declarations);
                }

                $plan = $isBaseValidator ? RulePlanCache::get($key) : null;

                if ($plan === null) {
                    $plan = $isBaseValidator
                        ? RuleCompiler::compile($rules, $this->defaultNumericRules)
                        : RuleCompiler::compileAllDelegated($rules, $declarations);

                    if ($isBaseValidator) {
                        RulePlanCache::put($key, $plan);
                    }
                }
            }

            $plans[$attribute] = $plan;
            $this->databasePresenceCheckCount += $plan->databasePresenceCheckCount;
        }

        return $plans;
    }

    /**
     * Determine if any compiled check can mutate this validator's data.
     */
    protected function compiledPlansUseDataMutatingRules(): bool
    {
        foreach ($this->compiledPlans as $plan) {
            foreach ($plan->checks as $check) {
                if (! $check instanceof DelegatedCheck) {
                    continue;
                }

                $originalRule = $check->originalRule;

                if ($originalRule instanceof ClosureValidationRule) {
                    return true;
                }

                if ($originalRule instanceof InvokableValidationRule) {
                    if ($originalRule->invokable() instanceof ValidatorAwareRule) {
                        return true;
                    }

                    continue;
                }

                if ($originalRule instanceof ValidatorAwareRule) {
                    return true;
                }

                if ($this->extensions === []
                    || $check->ruleName === ''
                    || method_exists($this, 'validate' . $check->ruleName)
                ) {
                    continue;
                }

                if (isset($this->extensions[StrCache::snake($check->ruleName)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Pre-evaluate safe first-position exclusion checks.
     *
     * @return array{0: array<string, true>, 1: array<string, true>}
     * @phpstan-impure
     */
    protected function preEvaluateExclusions(): array
    {
        $preExcludedAttributes = [];
        $unresolvedAttributes = [];
        $possibleExclusionPrefixes = [];
        $dataMayDiffer = false;
        $canPreEvaluate = null;
        /** @var array<string, bool> $exclusionOutcomes */
        $exclusionOutcomes = [];

        foreach ($this->compiledPlans as $attribute => $plan) {
            $attribute = (string) $attribute;

            if ($possibleExclusionPrefixes !== []
                && $this->hasAttributeAncestorInSet($attribute, $possibleExclusionPrefixes)
            ) {
                // Laravel removes an excluded descendant at its rule-map position.
                // Each possible prefix is also pre-excluded or unresolved, so presence
                // planning already declines this plan and every deeper descendant.
                $dataMayDiffer = true;
                continue;
            }

            $firstExclusionIndex = null;
            $hasLaterExclusion = false;

            foreach ($plan->checks as $index => $check) {
                if ($check instanceof DelegatedCheck && in_array($check->ruleName, $this->excludeRules, true)) {
                    $firstExclusionIndex ??= $index;

                    if ($index !== 0) {
                        $hasLaterExclusion = true;
                    }
                }
            }

            if ($firstExclusionIndex === null) {
                continue;
            }

            if ($dataMayDiffer || $firstExclusionIndex !== 0) {
                $unresolvedAttributes[$attribute] = true;
                $possibleExclusionPrefixes[$attribute] = true;
                continue;
            }

            /** @var DelegatedCheck $firstCheck */
            $firstCheck = $plan->checks[0];

            if (! $firstCheck->parametersAreScalar) {
                $unresolvedAttributes[$attribute] = true;
                $possibleExclusionPrefixes[$attribute] = true;
                continue;
            }

            $canPreEvaluate ??= ! $this->compiledPlansUseDataMutatingRules();

            if (! $canPreEvaluate) {
                $unresolvedAttributes[$attribute] = true;
                $possibleExclusionPrefixes[$attribute] = true;
                continue;
            }

            try {
                $parameters = $firstCheck->parameters;
                $explicitKeys = [];
                $dependsOnOtherFields = $this->dependsOnOtherFields($firstCheck->ruleName);

                if ($dependsOnOtherFields) {
                    $explicitKeys = $this->getExplicitKeys($attribute);
                }

                // Built-in exclusions ignore the target attribute and value. Raw parameters
                // retain the dependent wildcard pattern; captures complete its identity.
                $outcomeKey = serialize([$firstCheck->ruleName, $parameters, $explicitKeys]);

                if (isset($exclusionOutcomes[$outcomeKey])) {
                    $passes = $exclusionOutcomes[$outcomeKey];
                } else {
                    if ($dependsOnOtherFields) {
                        $parameters = $this->replaceFieldsInParameters($firstCheck->ruleName, $parameters, $explicitKeys);
                    }

                    $passes = match ($firstCheck->ruleName) {
                        'Exclude' => $this->validateExclude(),
                        'ExcludeIf' => $this->validateExcludeIf($attribute, $this->getValue($attribute), $parameters),
                        'ExcludeUnless' => $this->validateExcludeUnless($attribute, $this->getValue($attribute), $parameters),
                        'ExcludeWith' => $this->validateExcludeWith($attribute, $this->getValue($attribute), $parameters),
                        'ExcludeWithout' => $this->validateExcludeWithout($attribute, $this->getValue($attribute), $parameters),
                        default => throw new LogicException("Unsupported exclusion rule [{$firstCheck->ruleName}]."),
                    };
                    $exclusionOutcomes[$outcomeKey] = $passes;
                }
            } catch (InvalidArgumentException|ValueError) {
                $unresolvedAttributes[$attribute] = true;
                $possibleExclusionPrefixes[$attribute] = true;
                continue;
            }

            if (! $passes) {
                $preExcludedAttributes[$attribute] = true;
                $possibleExclusionPrefixes[$attribute] = true;
                continue;
            }

            if ($hasLaterExclusion) {
                $unresolvedAttributes[$attribute] = true;
                $possibleExclusionPrefixes[$attribute] = true;
            }
        }

        return [$preExcludedAttributes, $unresolvedAttributes];
    }

    /**
     * Batch safe database-presence candidates by query shape.
     *
     * @param array<string, true> $preExcludedAttributes
     * @param array<string, true> $unresolvedExclusionAttributes
     */
    protected function maybeBatchDatabaseChecks(
        DatabasePresenceVerifier $presenceVerifier,
        array $preExcludedAttributes,
        array $unresolvedExclusionAttributes,
    ): void {
        $groups = [];

        foreach ($this->compiledPlans as $attribute => $plan) {
            $attribute = (string) $attribute;

            $firstPresenceIndex = null;

            foreach ($plan->checks as $index => $check) {
                if ($check instanceof DelegatedCheck
                    && ($check->ruleName === 'Exists' || $check->ruleName === 'Unique')
                ) {
                    $firstPresenceIndex = $index;
                    break;
                }
            }

            if ($firstPresenceIndex === null) {
                continue;
            }

            $exists = Arr::has($this->data, $attribute);

            if (isset($preExcludedAttributes[$attribute])
                || ($preExcludedAttributes !== []
                    && $this->hasAttributeAncestorInSet($attribute, $preExcludedAttributes))
                || ($plan->sometimes && ! $exists)
                || ($unresolvedExclusionAttributes !== []
                    && $this->hasAttributeAncestorInSet($attribute, $unresolvedExclusionAttributes))
            ) {
                continue;
            }

            $value = $this->getValue($attribute);

            if ($this->shouldSkipNonImplicitCheck($plan, $value, $exists)
                || $this->shouldFailInvalidUpload($attribute, $value)
            ) {
                continue;
            }

            for ($index = $firstPresenceIndex, $checkCount = count($plan->checks); $index < $checkCount; ++$index) {
                $check = $plan->checks[$index];

                if (! $check instanceof DelegatedCheck
                    || ($check->ruleName !== 'Exists' && $check->ruleName !== 'Unique')
                ) {
                    continue;
                }

                if (! $this->canBatchPresenceCandidate(
                    $plan,
                    $index,
                    $attribute,
                    $value,
                    ! isset($unresolvedExclusionAttributes[$attribute]),
                )) {
                    continue;
                }

                if (! $this->isBatchablePresenceValue($check->ruleName, $value)) {
                    continue;
                }

                $query = $this->extractPresenceQuery($check, $attribute, $presenceVerifier);

                if ($query === null) {
                    continue;
                }

                $lookupKey = PrecomputedPresenceVerifier::lookupKey($query);

                if ($lookupKey === null) {
                    continue;
                }

                $groups[$lookupKey] ??= ['query' => $query, 'values' => []];
                $groups[$lookupKey]['values'][] = $value;
            }
        }

        if ($groups === []) {
            return;
        }

        $verifier = BatchDatabaseChecker::buildVerifier($groups, $presenceVerifier);

        if ($verifier === null) {
            return;
        }

        $this->originalPresenceVerifier = $presenceVerifier;
        $this->setPresenceVerifier($verifier);
    }

    /**
     * Resolve a batchable presence query from the captured declaration.
     */
    private function extractPresenceQuery(
        DelegatedCheck $check,
        string $attribute,
        DatabasePresenceVerifier $presenceVerifier,
    ): ?PresenceQuery {
        $parameters = $check->parameters;

        if (! isset($parameters[0])
            || ! array_all($parameters, static fn (mixed $parameter): bool => is_scalar($parameter) || $parameter === null)
        ) {
            return null;
        }

        [$connection, $table, $modelIdColumn] = $this->parseTable((string) $parameters[0]);
        $column = $this->getQueryColumn($parameters, $attribute);

        if ($column === '') {
            return null;
        }

        $ignore = null;
        $idColumn = null;

        if ($check->ruleName === 'Unique' && array_key_exists(2, $parameters)) {
            $rawIgnore = (string) $parameters[2];

            // Field references need per-item runtime resolution and cannot be precomputed.
            if (str_contains($rawIgnore, '[') || str_contains($rawIgnore, '*')) {
                return null;
            }

            [$idColumn, $ignore] = $this->getUniqueIds($modelIdColumn, $parameters);
            $ignore = $ignore === null ? null : (string) $ignore;
        }

        $conditions = $check->originalRule instanceof DatabaseRulePlan
            ? $check->originalRule->conditions
            : ($check->ruleName === 'Unique'
                ? $this->getUniqueExtra($parameters)
                : $this->getExtraConditions(array_slice($parameters, 2)));

        return $this->buildPresenceQuery($presenceVerifier, $connection, $table, $column, $conditions, $ignore, $idColumn);
    }

    /**
     * Determine whether a candidate value can be served by batch precomputation.
     */
    private function isBatchablePresenceValue(string $ruleName, mixed $value): bool
    {
        if (is_array($value)) {
            return $ruleName === 'Exists'
                && $value !== []
                && array_all($value, static fn (mixed $item): bool => PrecomputedPresenceVerifier::bindingKey($item) !== null);
        }

        return PrecomputedPresenceVerifier::bindingKey($value) !== null;
    }

    /**
     * Build a presence query, merging any conditions resolved for database verifiers.
     */
    private function buildPresenceQuery(
        PresenceVerifierInterface $verifier,
        ?string $connection,
        string $table,
        string $column,
        DatabaseConditions $conditions,
        int|string|null $excludeId = null,
        ?string $idColumn = null,
    ): PresenceQuery {
        $query = new PresenceQuery($connection, $table, $column, $conditions, $excludeId, $idColumn);
        $effectiveVerifier = $this->originalPresenceVerifier ?? $verifier;

        if ($this->presenceConditionsResolvers === [] || ! $effectiveVerifier instanceof DatabasePresenceVerifier) {
            return $query;
        }

        $extra = null;

        foreach ($this->presenceConditionsResolvers as $resolver) {
            $resolved = $resolver($query);

            if ($resolved === null) {
                continue;
            }

            $extra = $extra === null ? $resolved : $extra->merge($resolved);
        }

        if ($extra === null) {
            return $query;
        }

        return new PresenceQuery(
            $connection,
            $table,
            $column,
            $extra->merge($conditions),
            $excludeId,
            $idColumn,
        );
    }

    /**
     * Determine if all checks before a presence rule are safe and pass.
     */
    private function canBatchPresenceCandidate(
        AttributePlan $plan,
        int $presenceIndex,
        string $attribute,
        mixed $value,
        bool $exclusionsResolved,
    ): bool {
        for ($checkIndex = 0; $checkIndex < $presenceIndex; ++$checkIndex) {
            $check = $plan->checks[$checkIndex];

            if ($check instanceof InlineCheck) {
                if (! $this->canPreflightInline($check, $value)
                    || ! $this->executeInline($check, $value, $attribute)
                ) {
                    return false;
                }

                continue;
            }

            if ($exclusionsResolved && in_array($check->ruleName, $this->excludeRules, true)) {
                continue;
            }

            if ($check->ruleName !== 'Required'
                || is_object($value)
                || ! $this->validateRequired($attribute, $value)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the data fails the validation rules.
     */
    public function fails(): bool
    {
        return ! $this->passes();
    }

    /**
     * Execute the callback if the data passes the validation rules.
     *
     * @template TWhenReturnType = never
     *
     * @param (callable($this): (null|TWhenReturnType|void)) $callback
     * @param null|(callable($this): (null|TWhenReturnType|void)) $default
     * @return $this|TWhenReturnType
     */
    public function whenPasses(callable $callback, ?callable $default = null): mixed
    {
        $callback = $this->passes() ? $callback : $default;

        /** @var null|TWhenReturnType $result */
        $result = $callback === null ? null : $callback($this);

        return $result ?? $this;
    }

    /**
     * Execute the callback if the data fails the validation rules.
     *
     * @template TWhenReturnType = never
     *
     * @param (callable($this): (null|TWhenReturnType|void)) $callback
     * @param null|(callable($this): (null|TWhenReturnType|void)) $default
     * @return $this|TWhenReturnType
     */
    public function whenFails(callable $callback, ?callable $default = null): mixed
    {
        $callback = $this->fails() ? $callback : $default;

        /** @var null|TWhenReturnType $result */
        $result = $callback === null ? null : $callback($this);

        return $result ?? $this;
    }

    /**
     * Determine if the attribute should be excluded.
     */
    protected function shouldBeExcluded(string $attribute): bool
    {
        // Unlike Laravel's explode() loop, this skips the ancestor walk when nothing
        // is excluded and avoids splitting every attribute into a segment array.
        return isset($this->excludeAttributes[$attribute])
            || ($this->excludeAttributes !== []
                && $this->hasAttributeAncestorInSet($attribute, $this->excludeAttributes));
    }

    /**
     * Determine if any strict ancestor of an attribute belongs to a set.
     *
     * @param array<string, string|true> $attributes
     */
    private function hasAttributeAncestorInSet(string $attribute, array $attributes): bool
    {
        $position = 0;

        while (($position = strpos($attribute, '.', $position)) !== false) {
            if (isset($attributes[substr($attribute, 0, $position)])) {
                return true;
            }
            ++$position;
        }

        return false;
    }

    /**
     * Remove the given attribute.
     */
    protected function removeAttribute(string $attribute): void
    {
        Arr::forget($this->data, $attribute);
        Arr::forget($this->rules, $attribute);
        $this->clearDataCaches();
    }

    /**
     * Run the validator's rules against its data.
     *
     * @throws ValidationException
     */
    public function validate(): array
    {
        if ($this->fails()) {
            throw is_string($this->exception) ? new $this->exception($this) : $this->exception;
        }

        return $this->validated();
    }

    /**
     * Run the validator's rules against its data.
     *
     * @throws ValidationException
     */
    public function validateWithBag(string $errorBag): array
    {
        try {
            return $this->validate();
        } catch (ValidationException $e) {
            $e->errorBag = $errorBag;

            throw $e;
        }
    }

    /**
     * Get a validated input container for the validated input.
     *
     * @throws ValidationException
     */
    public function safe(?array $keys = null): array|ValidatedInput
    {
        return is_array($keys)
            ? (new ValidatedInput($this->validated()))->only($keys)
            : new ValidatedInput($this->validated());
    }

    /**
     * Get the attributes and values that were validated.
     *
     * @throws ValidationException
     */
    public function validated(): array
    {
        if (! $this->messages) {
            $this->passes();
        }

        if ($this->messages->isNotEmpty()) {
            throw is_string($this->exception) ? new $this->exception($this) : $this->exception;
        }

        $results = [];

        $missingValue = new stdClass;

        $parentKeys = $this->excludeUnvalidatedArrayKeys ? $this->parentRuleKeys() : [];

        foreach ($this->getRules() as $key => $rules) {
            $key = (string) $key;

            $value = data_get($this->getData(), $key, $missingValue);

            // Only parent arrays need rule inspection; loose comparisons can render retained builders.
            if (
                $this->excludeUnvalidatedArrayKeys
                && $value !== null
                && isset($parentKeys[$key])
                && (in_array('array', $rules) || in_array('list', $rules))
            ) {
                continue;
            }

            if ($value !== $missingValue) {
                Arr::set($results, $key, $value);
            }
        }

        return $this->replacePlaceholders($results);
    }

    /**
     * Get the rule keys that have nested rules beneath them.
     *
     * @return array<string, true>
     */
    protected function parentRuleKeys(): array
    {
        $parentKeys = [];

        foreach ($this->getRules() as $key => $rules) {
            $key = (string) $key;

            while (($position = strrpos($key, '.')) !== false) {
                $key = substr($key, 0, $position);

                // A recorded parent has its own ancestors recorded already.
                if (isset($parentKeys[$key])) {
                    break;
                }

                $parentKeys[$key] = true;
            }
        }

        return $parentKeys;
    }

    /**
     * Validate a given attribute against a rule.
     *
     * @param array<int, mixed>|object|string $rule
     */
    protected function validateAttribute(string $attribute, array|object|string $rule): void
    {
        // Unlike Laravel, restore the enclosing rule when a subclass validates a nested attribute.
        $outerRule = $this->currentRule;
        $outerDatabaseRule = $this->dispatchedDatabaseRule;
        $outerConditions = $this->currentRuleConditions;

        $this->currentRule = $declaration = $rule;
        $this->dispatchedDatabaseRule = null;
        $this->currentRuleConditions = null;

        try {
            [$rule, $parameters] = $this->parseRuleDeclaration($rule);

            if ($rule === '') {
                return;
            }

            // First we will get the correct keys for the given attribute in case the field is nested in
            // an array. Then we determine if the given rule accepts other field names as parameters.
            // If so, resolve those field references without rewriting literal comparison values.
            if ($this->dependsOnOtherFields($rule)) {
                $parameters = $this->replaceFieldsInParameters($rule, $parameters, $this->getExplicitKeys($attribute));
            }

            $value = $this->getValue($attribute);

            // If the attribute is a file, we will verify that the file upload was actually successful
            // and if it wasn't we will add a failure for the attribute. Files may not successfully
            // upload if they are too large based on PHP's settings so we will bail in this case.
            if ($value instanceof UploadedFile && ! $value->isValid()
                && $this->hasRule($attribute, array_merge($this->fileRules, $this->implicitRules))
            ) {
                $this->addFailure($attribute, 'uploaded', []);
                return;
            }

            // If we have made it this far we will make sure the attribute is validatable and if it is
            // we will call the validation method with the attribute. If a method returns false the
            // attribute is invalid and we will add a failure message for this failing attribute.
            $validatable = $this->isValidatable($rule, $attribute, $value);

            if ($rule instanceof RuleContract) {
                if ($validatable) {
                    $this->validateUsingCustomRule($attribute, $value, $rule);
                }
                return;
            }

            // @phpstan-ignore encapsedStringPart.nonString (a rule object that is not a rule contract was wrapped or compiled before validation)
            $method = "validate{$rule}";

            $this->numericRules = $this->defaultNumericRules;

            if (! $validatable) {
                return;
            }

            if ($declaration instanceof DatabaseRulePlan || $declaration instanceof Exists || $declaration instanceof Unique) {
                $this->dispatchedDatabaseRule = $declaration;
            }

            $passes = $this->{$method}($attribute, $value, $parameters, $this);
            // Report outside the check so message code cannot inherit its declaration.
            $this->dispatchedDatabaseRule = null;

            if (! $passes) {
                // Database rules execute from their header and typed conditions, but failed()
                // and message replacers receive the complete parameter list as in Laravel.
                // @phpstan-ignore argument.type (a rule object that is not a rule contract was wrapped or compiled before validation)
                $this->addFailure($attribute, $rule, match (true) {
                    $declaration instanceof DatabaseRulePlan => $declaration->failureParameters($parameters),
                    // A check that failed before querying has not read the builder's conditions yet.
                    $declaration instanceof Exists, $declaration instanceof Unique => (new DatabaseRulePlan(
                        // @phpstan-ignore argument.type (a rule object that is not a rule contract was wrapped or compiled before validation)
                        $rule,
                        $parameters,
                        $this->currentRuleConditions ?? $declaration->queryConditions(),
                    ))->failureParameters($parameters),
                    default => $parameters,
                });
            }
        } finally {
            $this->currentRule = $outerRule;
            $this->dispatchedDatabaseRule = $outerDatabaseRule;
            $this->currentRuleConditions = $outerConditions;
        }
    }

    /**
     * Determine if the given rule depends on other fields.
     *
     * @phpstan-assert-if-true =string $rule
     */
    protected function dependsOnOtherFields(object|string $rule): bool
    {
        return in_array($rule, $this->dependentRules, true);
    }

    /**
     * Get the explicit keys from an attribute flattened with dot notation.
     *
     * E.g. 'foo.1.bar.spark.baz' -> [1, 'spark'] for 'foo.*.bar.*.baz'
     *
     * @return list<string>
     */
    protected function getExplicitKeys(string $attribute): array
    {
        $pattern = str_replace('\*', '([^\.]*)', preg_quote($this->getPrimaryAttribute($attribute), '/'));

        if (preg_match('/^' . $pattern . '/', $attribute, $keys)) {
            array_shift($keys);

            // @phpstan-ignore return.type (a pattern without named groups captures a list)
            return $keys;
        }

        return [];
    }

    /**
     * Get the primary attribute name.
     *
     * For example, if "name.0" is given, "name.*" will be returned.
     */
    protected function getPrimaryAttribute(string $attribute): string
    {
        // One reverse map answers in a single lookup; Laravel's per-pattern sets still scan every wildcard.
        return $this->getImplicitAttributeMap()[$attribute] ?? $attribute;
    }

    /**
     * Get the reverse lookup map from concrete attribute to wildcard pattern.
     *
     * @return array<string, string>
     */
    private function getImplicitAttributeMap(): array
    {
        if ($this->implicitAttributeMap === null) {
            $this->implicitAttributeMap = [];

            foreach ($this->implicitAttributes as $pattern => $concreteAttributes) {
                foreach ($concreteAttributes as $concrete) {
                    $this->implicitAttributeMap[$concrete] ??= $pattern;
                }
            }
        }

        return $this->implicitAttributeMap;
    }

    /**
     * Resolve field parameters without rewriting literal comparison or database values.
     *
     * @param list<mixed> $parameters
     * @param list<string> $keys
     * @return list<mixed>
     */
    protected function replaceFieldsInParameters(string $rule, array $parameters, array $keys): array
    {
        $literals = isset($this->literalParameterOffsets[$rule])
            ? array_splice($parameters, $this->literalParameterOffsets[$rule])
            : [];

        // Conditional comparisons use strings; database predicates retain native values.
        if ($rule !== 'Unique') {
            $literals = array_map($this->parameterToString(...), $literals);
        }

        $parameters = $this->replaceDotInParameters($parameters);

        if ($keys !== []) {
            $parameters = $this->replaceAsterisksInParameters($parameters, $keys);
        }

        return $literals === [] ? $parameters : [...$parameters, ...$literals];
    }

    /**
     * Replace each escaped field parameter separator with its placeholder.
     *
     * @param list<mixed> $parameters
     * @return list<?string>
     */
    protected function replaceDotInParameters(array $parameters): array
    {
        return array_map(function ($field) {
            // Null is a native value, not a field reference; Unique uses it for no ignored ID.
            return $field === null ? null : static::encodeAttributeWithPlaceholder($this->parameterToString($field));
        }, $parameters);
    }

    /**
     * Replace each field parameter which has asterisks with the given keys.
     *
     * @param list<?string> $parameters
     * @param list<string> $keys
     * @return list<?string>
     */
    protected function replaceAsterisksInParameters(array $parameters, array $keys): array
    {
        return array_map(function ($field) use ($keys) {
            // Escape literal percent signs before introducing the wildcard placeholders.
            return $field === null ? null : vsprintf(str_replace(['%', '*'], ['%%', '%s'], $field), $keys);
        }, $parameters);
    }

    /**
     * Determine if the attribute is validatable.
     */
    protected function isValidatable(object|string $rule, string $attribute, mixed $value): bool
    {
        if (in_array($rule, $this->excludeRules)) {
            return true;
        }

        return $this->presentOrRuleIsImplicit($rule, $attribute, $value)
            && $this->passesOptionalCheck($attribute)
            && $this->isNotNullIfMarkedAsNullable($rule, $attribute)
            && $this->hasNotFailedPreviousRuleIfPresenceRule($rule, $attribute);
    }

    /**
     * Determine if the field is present, or the rule implies required.
     */
    protected function presentOrRuleIsImplicit(object|string $rule, string $attribute, mixed $value): bool
    {
        if (is_string($value) && trim($value) === '') {
            return $this->isImplicit($rule);
        }

        if ($value !== null) {
            return true;
        }

        return $this->validatePresent($attribute, $value)
            || $this->isImplicit($rule);
    }

    /**
     * Determine if a given rule implies the attribute is required.
     */
    protected function isImplicit(object|string $rule): bool
    {
        return $rule instanceof ImplicitRule
            || in_array($rule, $this->implicitRules);
    }

    /**
     * Determine if the attribute passes any optional check.
     */
    protected function passesOptionalCheck(string $attribute): bool
    {
        if (isset($this->compiledPlans[$attribute])) {
            return ! $this->compiledPlans[$attribute]->sometimes
                || Arr::has($this->data, $attribute);
        }

        if (! $this->hasRule($attribute, ['Sometimes'])) {
            return true;
        }

        $data = ValidationData::initializeAndGatherData($attribute, $this->data);

        return array_key_exists($attribute, $data)
            || array_key_exists($attribute, $this->data);
    }

    /**
     * Determine if the attribute fails the nullable check.
     */
    protected function isNotNullIfMarkedAsNullable(object|string $rule, string $attribute): bool
    {
        if ($this->isImplicit($rule)) {
            return true;
        }

        if (isset($this->compiledPlans[$attribute])) {
            return ! $this->compiledPlans[$attribute]->nullable
                || ! is_null(Arr::get($this->data, $attribute, 0));
        }

        if (! $this->hasRule($attribute, ['Nullable'])) {
            return true;
        }

        return ! is_null(Arr::get($this->data, $attribute, 0));
    }

    /**
     * Determine if it's a necessary presence validation.
     *
     * This is to avoid possible database type comparison errors.
     */
    protected function hasNotFailedPreviousRuleIfPresenceRule(object|string $rule, string $attribute): bool
    {
        return in_array($rule, ['Unique', 'Exists'], true)
            // @phpstan-ignore method.nonObject (validation starts by creating the message bag)
            ? ! $this->messages->has($this->replacePlaceholderInString($attribute))
            : true;
    }

    /**
     * Validate an attribute using a custom rule object.
     */
    protected function validateUsingCustomRule(string $attribute, mixed $value, Rule $rule): void // @phpstan-ignore parameter.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
    {
        $attributeWithPlaceholders = $attribute;

        $originalAttribute = $this->replacePlaceholderInString($attribute);

        $attribute = match (true) {
            $rule instanceof Rules\Email => $attribute,
            $rule instanceof Rules\File => $attribute,
            $rule instanceof Rules\Password => $attribute,
            default => $originalAttribute,
        };

        $value = is_array($value) ? $this->replacePlaceholders($value) : $value;

        if ($rule instanceof ValidatorAwareRule) {
            if ($attribute !== $originalAttribute) {
                $this->addCustomAttributes([
                    $attribute => $this->customAttributes[$originalAttribute] ?? $originalAttribute,
                ]);
            }

            $rule->setValidator($this);
        }

        if ($rule instanceof DataAwareRule) {
            $rule->setData($this->data);
        }

        if (! $rule->passes($attribute, $value)) { // @phpstan-ignore method.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
            $ruleClass = $rule instanceof InvokableValidationRule
                ? get_class($rule->invokable())
                : $rule::class;

            $this->failedRules[$originalAttribute][$ruleClass] = [];

            $messages = $this->getFromLocalArray($attributeWithPlaceholders, $ruleClass) ?? $rule->message(); // @phpstan-ignore method.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)

            $messages = $messages ? (array) $messages : [$ruleClass];

            foreach ($messages as $key => $message) {
                $key = is_string($key) ? $key : $originalAttribute;

                // @phpstan-ignore method.nonObject (validation starts by creating the message bag)
                $this->messages->add($key, $this->makeReplacements(
                    $message,
                    $key === $originalAttribute ? $attributeWithPlaceholders : $key,
                    $ruleClass,
                    []
                ));
            }
        }
    }

    /**
     * Check if we should stop further validations on a given attribute.
     */
    protected function shouldStopValidating(string $attribute): bool
    {
        $cleanedAttribute = $this->replacePlaceholderInString($attribute);

        if ($this->hasRule($attribute, ['Bail'])) {
            // @phpstan-ignore method.nonObject (validation starts by creating the message bag)
            return $this->messages->has($cleanedAttribute);
        }

        if (
            isset($this->failedRules[$cleanedAttribute])
            && array_key_exists('uploaded', $this->failedRules[$cleanedAttribute])
        ) {
            return true;
        }

        // In case the attribute has any rule that indicates that the field is required
        // and that rule already failed then we should stop validation at this point
        // as now there is no point in calling other rules with this field empty.
        return $this->hasRule($attribute, $this->implicitRules)
            && isset($this->failedRules[$cleanedAttribute])
            && array_intersect(array_keys($this->failedRules[$cleanedAttribute]), $this->implicitRules);
    }

    /**
     * Add a failed rule and error message to the collection.
     *
     * @param array<int, mixed> $parameters
     */
    public function addFailure(string $attribute, string $rule, array $parameters = []): void
    {
        if (! $this->messages) {
            $this->passes();
        }

        $attributeWithPlaceholders = $attribute;

        $attribute = $this->replacePlaceholderInString($attribute);

        if (in_array($rule, $this->excludeRules, true)) {
            $this->excludeAttribute($attributeWithPlaceholders);
            return;
        }

        if ($this->dependsOnOtherFields($rule)) {
            // Inline checks may supply scalar parameters; retain their encoded field paths.
            $parameters = array_map($this->parameterToString(...), $parameters);
        }

        // Message lookups must distinguish literal dots and asterisks from path syntax.
        $this->messages->add($attribute, $this->makeReplacements(
            $this->getMessage($attributeWithPlaceholders, $rule),
            $attributeWithPlaceholders,
            $rule,
            $parameters
        ));

        $this->failedRules[$attribute][$rule] = $this->dependsOnOtherFields($rule)
            ? $this->replaceDotPlaceholderInParameters($parameters)
            : $parameters;
    }

    /**
     * Add the given attribute to the list of excluded attributes.
     */
    protected function excludeAttribute(string $attribute): void
    {
        $this->excludeAttributes[$attribute] = $attribute;
    }

    /**
     * Return the data which was valid.
     */
    public function valid(): array
    {
        if (! $this->messages) {
            $this->passes();
        }

        return array_diff_key(
            $this->data,
            $this->attributesThatHaveMessages()
        );
    }

    /**
     * Return the data which was invalid.
     */
    public function invalid(): array
    {
        if (! $this->messages) {
            $this->passes();
        }

        $invalid = array_intersect_key(
            $this->data,
            $this->attributesThatHaveMessages()
        );

        $result = [];

        $failed = Arr::only(Arr::dot($invalid), array_keys($this->failed()));

        foreach ($failed as $key => $failure) {
            Arr::set($result, $key, $failure);
        }

        return $result;
    }

    /**
     * Generate an array of all attributes that have messages.
     *
     * @return array<array-key, array-key>
     */
    protected function attributesThatHaveMessages(): array
    {
        return (new Collection($this->messages()->toArray()))
            ->map(fn ($message, $key) => explode('.', (string) $key)[0])
            ->unique()
            ->flip()
            ->all();
    }

    /**
     * Get the failed validation rules.
     */
    public function failed(): array
    {
        return $this->failedRules;
    }

    /**
     * Get the message container for the validator.
     */
    public function messages(): MessageBag
    {
        if (! $this->messages) {
            $this->passes();
        }

        return $this->messages;
    }

    /**
     * An alternative more semantic shortcut to the message container.
     */
    public function errors(): MessageBag
    {
        return $this->messages();
    }

    /**
     * Get the messages for the instance.
     */
    public function getMessageBag(): MessageBag
    {
        return $this->messages();
    }

    /**
     * Determine if the given attribute has a rule in the given set.
     */
    public function hasRule(string $attribute, array|string $rules): bool
    {
        return ! is_null($this->getRule($attribute, $rules));
    }

    /**
     * Get a rule and its parameters for a given attribute.
     *
     * @param array<int, string>|string $rules
     * @return null|array{object|string, list<mixed>}
     */
    protected function getRule(string $attribute, array|string $rules): ?array
    {
        if (! array_key_exists($attribute, $this->rules)) {
            return null;
        }

        $rules = (array) $rules;

        foreach ($this->rules[$attribute] as $rule) {
            // Unrelated metadata checks must not reread the captured presence declaration.
            if (($rule instanceof Exists || $rule instanceof Unique)
                && ! in_array($rule instanceof Exists ? 'Exists' : 'Unique', $rules, true)
            ) {
                continue;
            }

            [$rule, $parameters] = $this->parseRuleDeclaration($rule);

            if (in_array($rule, $rules)) {
                return [$rule, $parameters];
            }
        }

        return null;
    }

    /**
     * Parse a rule using its captured declaration during validation.
     *
     * @param array<int, mixed>|object|string $rule
     * @return array{object|string, list<mixed>}
     */
    private function parseRuleDeclaration(array|object|string $rule): array
    {
        if ($this->ruleDeclarations !== null && ValidationRuleParser::ruleUsesParameterizedDeclaration($rule)) {
            return RuleCompiler::prepareParameterizedRule($rule, $this->ruleDeclarations)['parsed'];
        }

        return ValidationRuleParser::parse($rule);
    }

    /**
     * Get the data under validation.
     *
     * @return array<array-key, mixed>
     */
    public function attributes(): array
    {
        return $this->getData();
    }

    /**
     * Get the data under validation.
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * Set the data under validation.
     *
     * @return $this
     */
    public function setData(array $data): static
    {
        $this->data = $this->parseData($data);
        $this->clearDataCaches();

        $this->setRules($this->initialRules);

        return $this;
    }

    /**
     * Get the value of a given attribute.
     */
    public function getValue(string $attribute): mixed
    {
        return Arr::get($this->data, $attribute);
    }

    /**
     * Set the value of a given attribute.
     */
    public function setValue(string $attribute, mixed $value): void
    {
        Arr::set($this->data, $attribute, $value);
        $this->clearDataCaches();
    }

    /**
     * Discard cached lookups derived from the previous data.
     */
    private function clearDataCaches(): void
    {
        ++$this->dataRevision;
        $this->distinctValues = [];
        $this->distinctValueCounts = [];
        $this->distinctValueGroups = [];
        $this->inArrayValues = [];
    }

    /**
     * Let a fluent file rule read its attribute's sibling rules.
     *
     * @internal
     */
    public function setParentValidator(self $validator): void
    {
        $this->parentValidator = $validator;
    }

    /**
     * Get the validation rules.
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * Get the validation rules with key placeholders removed.
     */
    public function getRulesWithoutPlaceholders(): array
    {
        return (new Collection($this->rules))
            ->mapWithKeys(fn ($value, $key) => [
                static::decodeAttributeWithPlaceholder((string) $key) => $value,
            ])
            ->all();
    }

    /**
     * Set the validation rules.
     *
     * @return $this
     */
    public function setRules(array $rules): static
    {
        $encodedRules = [];

        // A loop replaces upstream's collection pipeline, which every validator ran when it was built.
        foreach ($rules as $key => $value) {
            $encodedRules[static::encodeAttributeWithPlaceholder((string) $key)] = $value instanceof Arrayable
                ? $value->toArray()
                : $value;
        }

        $rules = $encodedRules;

        $this->initialRules = $rules;

        $this->rules = [];
        $this->implicitAttributes = [];
        $this->implicitAttributeMap = null;

        $this->addRules($rules);

        return $this;
    }

    /**
     * Retain the selected rules from the graph prepared for the current data.
     *
     * Retention applies only to the current prepared graph. Calling setData()
     * rebuilds the complete original rule graph.
     *
     * @return $this
     */
    public function retainRules(array $attributes): static
    {
        $retained = [];

        foreach ($attributes as $attribute) {
            $retained[static::encodeAttributeWithPlaceholder((string) $attribute)] = true;
        }

        $this->rules = array_intersect_key($this->rules, $retained);

        return $this;
    }

    /**
     * Append new validation rules to the validator.
     *
     * @return $this
     */
    public function appendRules(array $rules): static
    {
        $merged = $this->getRulesWithoutPlaceholders();

        foreach ($rules as $attribute => $rule) {
            $rule = is_string($rule) ? explode('|', $rule) : $rule;

            if (isset($merged[$attribute])) {
                $merged[$attribute] = array_merge($merged[$attribute], Arr::wrap($rule));
            } else {
                $merged[$attribute] = $rule;
            }
        }

        return $this->setRules($merged);
    }

    /**
     * Parse the given rules and merge them into current rules.
     *
     * @param array<array-key, mixed> $rules
     *
     * @internal
     */
    public function addRules(array $rules): void
    {
        // The primary purpose of this parser is to expand any "*" rules to all
        // of the explicit rules needed for the given data. For example the rule
        // names.* would get expanded to names.0, names.1, etc. for this data.
        $response = (new ValidationRuleParser($this->data))
            ->explode(ValidationRuleParser::filterConditionalRules($rules, $this->data));

        if ($this->rules === []) {
            $this->rules = $response->rules;
        } else {
            foreach ($response->rules as $key => $rule) {
                $this->rules[$key] = array_merge($this->rules[$key] ?? [], $rule);
            }
        }

        $this->implicitAttributes = array_merge(
            $this->implicitAttributes,
            $response->implicitAttributes
        );

        $this->implicitAttributeMap = null;
    }

    /**
     * Add conditions to a given field based on a Closure.
     *
     * @return $this
     */
    public function sometimes(array|string $attribute, array|object|string $rules, callable $callback): static
    {
        $payload = new Fluent($this->data);

        foreach ((array) $attribute as $key) {
            $response = (new ValidationRuleParser($this->data))->explode([$key => $rules]);

            $this->implicitAttributes = array_merge($response->implicitAttributes, $this->implicitAttributes);

            foreach ($response->rules as $ruleKey => $ruleValue) {
                $ruleKey = (string) $ruleKey;

                if ($callback($payload, $this->dataForSometimesIteration($ruleKey, ! str_ends_with($key, '.*')))) {
                    $this->addRules([static::encodeAttributeWithPlaceholder($ruleKey) => $ruleValue]);
                }
            }
        }

        $this->implicitAttributeMap = null;

        return $this;
    }

    /**
     * Get the data that should be injected into the iteration of a wildcard "sometimes" callback.
     *
     * @return Fluent|mixed
     */
    private function dataForSometimesIteration(string $attribute, bool $removeLastSegmentOfAttribute): mixed
    {
        $lastSegmentOfAttribute = strrchr($attribute, '.');

        $attribute = $lastSegmentOfAttribute && $removeLastSegmentOfAttribute
            ? Str::replaceLast($lastSegmentOfAttribute, '', $attribute)
            : $attribute;

        return is_array($data = data_get($this->data, $attribute))
            ? new Fluent($data)
            : $data;
    }

    /**
     * Instruct the validator to stop validating after the first rule failure.
     *
     * @return $this
     */
    public function stopOnFirstFailure(bool $stopOnFirstFailure = true): static
    {
        $this->stopOnFirstFailure = $stopOnFirstFailure;

        return $this;
    }

    /**
     * Register an array of custom validator extensions.
     *
     * @param array<string, Closure|string> $extensions
     */
    public function addExtensions(array $extensions): void
    {
        if ($extensions) {
            $keys = array_map(StrCache::snake(...), array_keys($extensions));

            $extensions = array_combine($keys, array_values($extensions));
        }

        $this->extensions = array_merge($this->extensions, $extensions);
    }

    /**
     * Register an array of custom implicit validator extensions.
     *
     * @param array<string, Closure|string> $extensions
     */
    public function addImplicitExtensions(array $extensions): void
    {
        $this->addExtensions($extensions);

        foreach ($extensions as $rule => $extension) {
            $this->implicitRules[] = StrCache::studly($rule);
        }
    }

    /**
     * Register an array of custom dependent validator extensions.
     *
     * @param array<string, Closure|string> $extensions
     */
    public function addDependentExtensions(array $extensions): void
    {
        $this->addExtensions($extensions);

        foreach ($extensions as $rule => $extension) {
            $this->dependentRules[] = StrCache::studly($rule);
        }
    }

    /**
     * Register a custom validator extension.
     */
    public function addExtension(string $rule, Closure|string $extension): void
    {
        $this->extensions[StrCache::snake($rule)] = $extension;
    }

    /**
     * Register a custom implicit validator extension.
     */
    public function addImplicitExtension(string $rule, Closure|string $extension): void
    {
        $this->addExtension($rule, $extension);

        $this->implicitRules[] = StrCache::studly($rule);
    }

    /**
     * Register a custom dependent validator extension.
     */
    public function addDependentExtension(string $rule, Closure|string $extension): void
    {
        $this->addExtension($rule, $extension);

        $this->dependentRules[] = StrCache::studly($rule);
    }

    /**
     * Register an array of custom validator message replacers.
     *
     * @param array<string, Closure|string> $replacers
     */
    public function addReplacers(array $replacers): void
    {
        if ($replacers) {
            $keys = array_map(StrCache::snake(...), array_keys($replacers));

            $replacers = array_combine($keys, array_values($replacers));
        }

        $this->replacers = array_merge($this->replacers, $replacers);
    }

    /**
     * Register a custom validator message replacer.
     */
    public function addReplacer(string $rule, Closure|string $replacer): void
    {
        $this->replacers[StrCache::snake($rule)] = $replacer;
    }

    /**
     * Set the custom messages for the validator.
     *
     * @param array<array-key, array<string, array<string, string>|string>|string> $messages
     * @return $this
     */
    public function setCustomMessages(array $messages): static
    {
        $this->customMessages = array_replace($this->customMessages, $messages);

        return $this;
    }

    /**
     * Set the custom attributes on the validator.
     *
     * @param array<array-key, string> $attributes
     * @return $this
     */
    public function setAttributeNames(array $attributes): static
    {
        $this->customAttributes = $attributes;

        return $this;
    }

    /**
     * Add custom attributes to the validator.
     *
     * @param array<array-key, string> $attributes
     * @return $this
     */
    public function addCustomAttributes(array $attributes): static
    {
        $this->customAttributes = array_replace($this->customAttributes, $attributes);

        return $this;
    }

    /**
     * Set the callback that used to format an implicit attribute.
     *
     * @return $this
     */
    public function setImplicitAttributesFormatter(?callable $formatter = null): static
    {
        $this->implicitAttributesFormatter = $formatter === null ? null : $formatter(...);

        return $this;
    }

    /**
     * Set the custom values on the validator.
     *
     * @param array<array-key, array<array-key, string>> $values
     * @return $this
     */
    public function setValueNames(array $values): static
    {
        $this->customValues = $values;

        return $this;
    }

    /**
     * Add the custom values for the validator.
     *
     * @param array<array-key, array<array-key, string>> $customValues
     * @return $this
     */
    public function addCustomValues(array $customValues): static
    {
        $this->customValues = array_replace($this->customValues, $customValues);

        return $this;
    }

    /**
     * Set the fallback messages for the validator.
     *
     * @param array<string, string> $messages
     */
    public function setFallbackMessages(array $messages): void
    {
        $this->fallbackMessages = $messages;
    }

    /**
     * Get the Presence Verifier implementation.
     *
     * @throws RuntimeException
     */
    public function getPresenceVerifier(): PresenceVerifierInterface
    {
        if (! isset($this->presenceVerifier)) {
            throw new RuntimeException('Presence verifier has not been set.');
        }

        return $this->presenceVerifier;
    }

    /**
     * Set the Presence Verifier implementation.
     */
    public function setPresenceVerifier(PresenceVerifierInterface $presenceVerifier): void
    {
        $this->presenceVerifier = $presenceVerifier;
    }

    /**
     * Set the callbacks used to resolve additional conditions for database presence queries.
     *
     * @param list<Closure(PresenceQuery): ?DatabaseConditions> $resolvers
     */
    public function setPresenceConditionsResolvers(array $resolvers): void
    {
        $this->presenceConditionsResolvers = $resolvers;
    }

    /**
     * Get the exception to throw upon failed validation.
     */
    public function getException(): string|ValidationException
    {
        return $this->exception;
    }

    /**
     * Set the exception to throw upon failed validation.
     *
     * @param class-string<ValidationException>|Throwable $exception
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function setException(string|Throwable $exception): static
    {
        if (! is_a($exception, ValidationException::class, true)) {
            throw new InvalidArgumentException(
                sprintf('Exception [%s] is invalid. It must extend [%s].', is_string($exception) ? $exception : $exception::class, ValidationException::class)
            );
        }

        $this->exception = $exception;

        return $this;
    }

    /**
     * Ensure exponents are within range using the given callback.
     *
     * @param callable(int, string, mixed): mixed $callback
     * @return $this
     */
    public function ensureExponentWithinAllowedRangeUsing(callable $callback): static
    {
        $this->ensureExponentWithinAllowedRangeUsing = $callback(...);

        return $this;
    }

    /**
     * Get the Translator implementation.
     */
    public function getTranslator(): Translator
    {
        return $this->translator;
    }

    /**
     * Set the Translator implementation.
     */
    public function setTranslator(Translator $translator): void
    {
        $this->translator = $translator;
    }

    /**
     * Set the IoC container instance.
     */
    public function setContainer(Container $container): void
    {
        $this->container = $container;
    }

    /**
     * Call a custom validator extension.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function callExtension(string $rule, array $parameters): ?bool
    {
        $callback = $this->extensions[$rule];

        if (is_callable($callback)) {
            return $callback(...array_values($parameters));
        }
        if (is_string($callback)) {
            return $this->callClassBasedExtension($callback, $parameters);
        }

        return null;
    }

    /**
     * Call a class based validator extension.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function callClassBasedExtension(string $callback, array $parameters): bool
    {
        [$class, $method] = Str::parseCallback($callback, 'validate');

        // @phpstan-ignore method.nonObject (rules that need the container run through the factory, which sets it)
        return $this->container->make($class)
            ->{$method}(...array_values($parameters));
    }

    /**
     * Encode the attribute with the placeholder hash.
     */
    protected static function encodeAttributeWithPlaceholder(string $attribute): string
    {
        return ValidationData::encodeAttribute($attribute);
    }

    /**
     * Decode an attribute with a placeholder hash.
     */
    protected static function decodeAttributeWithPlaceholder(string $attribute): string
    {
        return ValidationData::decodeAttribute($attribute);
    }

    /**
     * Fake the DNS lookups performed by validation rules so they always succeed.
     *
     * The setting persists for the worker lifetime; failing to reset it through
     * Validator::flushState() can make later tests bypass real DNS validation.
     */
    #[TestsOnly]
    public static function fakeDnsLookups(bool $value = true): void
    {
        static::$fakeDnsLookups = $value;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$fakeDnsLookups = false;
        static::$encodingNames = null;
        static::$timezoneIdentifiers = null;
    }

    /**
     * Handle dynamic calls to class methods.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        $rule = StrCache::snake(substr($method, 8));

        if (isset($this->extensions[$rule])) {
            return $this->callExtension($rule, $parameters);
        }

        throw new BadMethodCallException(sprintf(
            'Method %s::%s does not exist.',
            static::class,
            $method
        ));
    }
}
