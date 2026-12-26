<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Brick\Math\BigNumber;
use Brick\Math\Exception\MathException as BrickMathException;
use Hypervel\Support\Arr;
use Hypervel\Support\Exceptions\MathException;
use Hypervel\Support\Number;
use Hypervel\Support\Str;
use Hypervel\Validation\Enums\CheckType;
use InvalidArgumentException;
use Stringable;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function array_intersect;
use function array_keys;
use function array_merge;
use function filter_var;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_object;
use function is_resource;
use function is_scalar;
use function is_string;
use function method_exists;
use function preg_match;
use function strlen;
use function trim;

/**
 * Execute compiled AttributePlans against validation data.
 *
 * ## Architecture overview
 *
 * Hypervel's validation uses compiled execution with a delegated subclass path:
 *
 * 1. Rules are compiled into AttributePlans by RuleCompiler — each rule
 *    becomes either an InlineCheck (fast, match-dispatched) or a DelegatedCheck
 *    (calls the existing validate*() method). Plans are cached worker-lifetime
 *    by RulePlanCache for Swoole performance.
 *
 * 2. Safe first-position exclusions are resolved before execution, and
 *    wildcard database-presence candidates are queried in ordered groups.
 *    Unknown values remain on the ordinary verifier path.
 *
 * 3. The exact Validator executes optimized plans through a branch-free loop.
 *    Subclasses use a Laravel-shaped loop over delegated checks so their
 *    validation and stopping hooks remain authoritative.
 *
 * ## Maintenance notes
 *
 * - Adding a new inline-eligible rule requires review in 4 places: CheckType
 *   (enum case + ruleName), RuleCompiler::tryInline(), executeInline() below,
 *   and canPreflightInline(). Omitting preflight support is correctness-safe
 *   but prevents presence batching across that rule.
 * - DelegatedChecks require zero changes — they call validate*() directly.
 * - executeInline() arms must match the exact behavior of their corresponding
 *   validate*() methods in ValidatesAttributes. When an upstream method
 *   changes, the inline arm must be updated to match.
 *
 * Mixed into Validator so it can call existing helpers on ValidatesAttributes
 * (sizeOf, isValidEmail, compareDates, etc.) and access validator state
 * ($this->data, $this->rules, $this->currentRule, etc.).
 */
trait PlanExecutor
{
    /**
     * Execute all compiled plans against the validation data.
     *
     * @param array<string, AttributePlan> $compiledPlans
     * @param array<string, true> $preExcludedAttributes
     */
    protected function executeCompiledPlans(array $compiledPlans, array $preExcludedAttributes): void
    {
        foreach ($compiledPlans as $attribute => $plan) {
            $attribute = (string) $attribute;

            if ($this->shouldBeExcluded($attribute)) {
                $this->removeAttribute($attribute);
                continue;
            }

            // @phpstan-ignore method.nonObject (validation starts by creating the message bag)
            if ($this->stopOnFirstFailure && $this->messages->isNotEmpty()) {
                break;
            }

            if (isset($preExcludedAttributes[$attribute])) {
                $this->excludeAttribute($attribute);
                continue;
            }

            $cleanedAttribute = $this->replacePlaceholderInString($attribute);
            $value = null;
            $exists = false;
            $readRevision = null;

            foreach ($plan->checks as $check) {
                if ($check instanceof InlineCheck) {
                    // Even an inline check can run an exponent callback or message replacer that changes the data.
                    if ($readRevision !== $this->dataRevision) {
                        $value = $this->getValue($attribute);
                        $exists = $value !== null || (! $plan->nullable && Arr::has($this->data, $attribute));
                        $readRevision = $this->dataRevision;
                    }

                    if ($this->shouldFailInvalidUpload($attribute, $value)) {
                        $this->addFailure($attribute, 'uploaded', []);
                        break;
                    }

                    if ($check->type !== CheckType::Required && $this->shouldSkipNonImplicitCheck($plan, $value, $exists)) {
                        continue;
                    }

                    $this->numericRules = $this->defaultNumericRules;

                    // A passing inline check changes nothing the stopping rules below read.
                    if ($this->executeInline($check, $value, $attribute)) {
                        continue;
                    }

                    $this->addFailure($attribute, $check->getRuleName(), $check->parameters);
                } else {
                    // Delegated checks go through the normal validateAttribute() path.
                    // This handles parsing, isValidatable gating, currentRule assignment,
                    // dependent-rule parameter rewriting, and dispatch — all in one place
                    // with zero duplication of upstream logic.
                    $this->validateAttribute($attribute, $check->originalRule);
                    $readRevision = null;
                }

                if ($this->shouldBeExcluded($attribute)) {
                    break;
                }

                // @phpstan-ignore method.nonObject (validation starts by creating the message bag)
                if ($plan->bail && $this->messages->has($cleanedAttribute)) {
                    break;
                }

                if (isset($this->failedRules[$cleanedAttribute])) {
                    $failedRuleNames = array_keys($this->failedRules[$cleanedAttribute]);

                    if (in_array('uploaded', $failedRuleNames, true)
                        || array_intersect($failedRuleNames, $this->implicitRules)
                    ) {
                        break;
                    }
                }
            }
        }
    }

    /**
     * Execute all-delegated plans for a Validator subclass.
     *
     * @param array<string, AttributePlan> $compiledPlans
     */
    protected function executeDelegatedPlans(array $compiledPlans): void
    {
        foreach ($compiledPlans as $attribute => $plan) {
            $attribute = (string) $attribute;

            if ($this->shouldBeExcluded($attribute)) {
                $this->removeAttribute($attribute);
                continue;
            }

            // @phpstan-ignore method.nonObject (validation starts by creating the message bag)
            if ($this->stopOnFirstFailure && $this->messages->isNotEmpty()) {
                break;
            }

            foreach ($plan->checks as $check) {
                /** @var DelegatedCheck $check */
                $this->validateAttribute($attribute, $check->originalRule);

                if ($this->shouldBeExcluded($attribute)
                    || $this->shouldStopValidating($attribute)
                ) {
                    break;
                }
            }
        }
    }

    /**
     * Determine if a non-implicit check should be skipped.
     */
    protected function shouldSkipNonImplicitCheck(AttributePlan $plan, mixed $value, bool $exists): bool
    {
        return ! $exists
            || (is_string($value) && trim($value) === '')
            || ($plan->nullable && $value === null);
    }

    /**
     * Determine if an invalid upload should fail before rule execution.
     */
    protected function shouldFailInvalidUpload(string $attribute, mixed $value): bool
    {
        return $value instanceof UploadedFile
            && ! $value->isValid()
            && $this->hasRule($attribute, array_merge($this->fileRules, $this->implicitRules));
    }

    /**
     * Determine if an inline check is safe to repeat during presence preflight.
     */
    protected function canPreflightInline(InlineCheck $check, mixed $value): bool
    {
        if (is_object($value) || is_resource($value)) {
            return false;
        }

        return match ($check->type) {
            CheckType::Required,
            CheckType::TypeString,
            CheckType::TypeNumeric,
            CheckType::TypeInteger,
            CheckType::TypeIntegerStrict,
            CheckType::TypeBoolean,
            CheckType::TypeArray,
            CheckType::Email,
            CheckType::Url,
            CheckType::Ip,
            CheckType::Ipv4,
            CheckType::Ipv6,
            CheckType::Uuid,
            CheckType::Ulid,
            CheckType::Json,
            CheckType::Ascii,
            CheckType::HexColor,
            CheckType::MacAddress,
            CheckType::Alpha,
            CheckType::AlphaAscii,
            CheckType::AlphaDash,
            CheckType::AlphaDashAscii,
            CheckType::AlphaNum,
            CheckType::AlphaNumAscii,
            CheckType::Lowercase,
            CheckType::Uppercase,
            CheckType::Digits,
            CheckType::DigitsBetween,
            CheckType::MinDigits,
            CheckType::MaxDigits,
            CheckType::StartsWith,
            CheckType::EndsWith,
            CheckType::DoesntStartWith,
            CheckType::DoesntEndWith,
            CheckType::In,
            CheckType::IsDate,
            CheckType::DateFormat => true,
            CheckType::NotIn => ! is_array($value),
            CheckType::SizeMin,
            CheckType::SizeMax,
            CheckType::SizeBetween,
            CheckType::SizeExact => ! ($check->param['numeric'] && $this->isNumeric($value))
                || ((! is_float($value) || is_finite($value))
                    && ! Str::contains((string) $value, 'e', ignoreCase: true)),
            default => false,
        };
    }

    /**
     * Execute an inline check against a value.
     *
     * Dispatches via exhaustive match over CheckType — no default arm. Adding
     * a CheckType case without a handler here fails PHPStan and throws
     * UnhandledMatchError at runtime. Silent passes are impossible.
     *
     * Each arm replicates the exact logic of the corresponding validate*()
     * method in ValidatesAttributes, but without parameter parsing, attribute
     * context lookups, or dynamic method dispatch.
     */
    protected function executeInline(InlineCheck $check, mixed $value, string $attribute): bool
    {
        return match ($check->type) {
            CheckType::Required => $this->validateRequired($attribute, $value),

            CheckType::TypeString => is_string($value),
            CheckType::TypeNumeric => $this->isNumeric($value),
            CheckType::TypeInteger => filter_var(is_float($value) ? Number::toString($value) : $value, FILTER_VALIDATE_INT) !== false
                && (! is_string($value) || $this->isNumeric($value)),
            CheckType::TypeIntegerStrict => is_int($value),
            CheckType::TypeBoolean => in_array($value, [true, false, 0, 1, '0', '1'], true),
            CheckType::TypeArray => is_array($value),

            CheckType::Email => (is_string($value) || (is_object($value) && method_exists($value, '__toString')))
                && $this->isValidEmail((string) $value),
            CheckType::Url => is_string($value) && Str::isUrl($value),
            CheckType::Ip => is_string($value) && $this->isValidIp($value),
            CheckType::Ipv4 => is_string($value) && $this->isValidIpv4($value),
            CheckType::Ipv6 => is_string($value) && $this->isValidIpv6($value),
            CheckType::Uuid => is_string($value) && $this->isValidUuid($value),
            CheckType::Ulid => is_string($value) && $this->isValidUlid($value),
            CheckType::Json => $this->validateJson($attribute, $value),
            CheckType::Ascii => is_string($value) && Str::isAscii($value),
            CheckType::HexColor => is_string($value)
                && preg_match('/^#(?:(?:[0-9a-f]{3}){1,2}|(?:[0-9a-f]{4}){1,2})$/i', $value) === 1,
            CheckType::MacAddress => is_string($value) && filter_var($value, FILTER_VALIDATE_MAC) !== false,

            CheckType::Alpha => is_string($value) && preg_match('/\A[\pL\pM]+\z/u', $value) === 1,
            CheckType::AlphaAscii => is_string($value) && preg_match('/\A[a-zA-Z]+\z/u', $value) === 1,
            CheckType::AlphaDash => (is_string($value) || is_numeric($value))
                && preg_match('/\A[\pL\pM\pN_-]+\z/u', is_float($value) ? Number::toString($value) : (string) $value) > 0,
            CheckType::AlphaDashAscii => (is_string($value) || is_numeric($value))
                && preg_match('/\A[a-zA-Z0-9_-]+\z/u', is_float($value) ? Number::toString($value) : (string) $value) > 0,
            CheckType::AlphaNum => (is_string($value) || is_numeric($value))
                && preg_match('/\A[\pL\pM\pN]+\z/u', is_float($value) ? Number::toString($value) : (string) $value) > 0,
            CheckType::AlphaNumAscii => (is_string($value) || is_numeric($value))
                && preg_match('/\A[a-zA-Z0-9]+\z/u', is_float($value) ? Number::toString($value) : (string) $value) > 0,
            CheckType::Lowercase => is_string($value) && Str::lower($value) === $value,
            CheckType::Uppercase => is_string($value) && Str::upper($value) === $value,

            CheckType::SizeMin => $this->compareSize(
                $attribute,
                $value,
                $check->param['threshold'],
                '>=',
                $check->param['numeric'],
            ),
            CheckType::SizeMax => $this->compareSize(
                $attribute,
                $value,
                $check->param['threshold'],
                '<=',
                $check->param['numeric'],
            ),
            CheckType::SizeExact => $this->compareSize(
                $attribute,
                $value,
                $check->param['threshold'],
                '==',
                $check->param['numeric'],
            ),
            CheckType::SizeBetween => $this->compareSizeBetween(
                $attribute,
                $value,
                $check->param['minimum'],
                $check->param['maximum'],
                $check->param['numeric'],
            ),
            CheckType::Digits => (is_string($value) || is_numeric($value))
                && ! preg_match('/[^0-9]/', $stringValue = is_float($value) ? Number::toString($value) : (string) $value)
                && strlen($stringValue) === $check->param,
            CheckType::DigitsBetween => $this->inlineDigitsBetween($value, $check->param),
            CheckType::MinDigits => (is_string($value) || is_numeric($value))
                && ! preg_match('/[^0-9]/', $stringValue = is_float($value) ? Number::toString($value) : (string) $value)
                && strlen($stringValue) >= $check->param,
            CheckType::MaxDigits => (is_string($value) || is_numeric($value))
                && ! preg_match('/[^0-9]/', $stringValue = is_float($value) ? Number::toString($value) : (string) $value)
                && strlen($stringValue) <= $check->param,

            CheckType::Regex => (is_string($value) || is_numeric($value))
                && preg_match($check->param, is_float($value) ? Number::toString($value) : (string) $value) > 0,
            CheckType::NotRegex => (is_string($value) || is_numeric($value))
                && preg_match($check->param, is_float($value) ? Number::toString($value) : (string) $value) === 0,
            CheckType::StartsWith => (is_string($value) || is_numeric($value))
                && Str::startsWith(is_float($value) ? Number::toString($value) : (string) $value, $check->param),
            CheckType::EndsWith => (is_string($value) || is_numeric($value))
                && Str::endsWith(is_float($value) ? Number::toString($value) : (string) $value, $check->param),
            CheckType::DoesntStartWith => (is_string($value) || is_numeric($value))
                && ! Str::startsWith(is_float($value) ? Number::toString($value) : (string) $value, $check->param),
            CheckType::DoesntEndWith => (is_string($value) || is_numeric($value))
                && ! Str::endsWith(is_float($value) ? Number::toString($value) : (string) $value, $check->param),

            CheckType::In => (is_scalar($value) || $value instanceof Stringable)
                && isset($check->param[Membership::normalize($value)]),
            CheckType::NotIn => ! Membership::matchesExclusion($check->param, $value),

            CheckType::IsDate => $this->isValidDate($value),
            CheckType::DateFormat => $this->inlineMatchesDateFormat($value, $check->param),
            CheckType::DateAfter => $this->inlineCompareDates($value, $check->param, '>'),
            CheckType::DateBefore => $this->inlineCompareDates($value, $check->param, '<'),
            CheckType::DateAfterOrEq => $this->inlineCompareDates($value, $check->param, '>='),
            CheckType::DateBeforeOrEq => $this->inlineCompareDates($value, $check->param, '<='),
            CheckType::DateEquals => $this->inlineCompareDates($value, $check->param, '='),

            CheckType::MultipleOf => $this->validateMultipleOf($attribute, $value, [$check->param]),
        };
    }

    /**
     * Compare a value's size against a threshold.
     *
     * @param array{raw: string, integer: ?int} $threshold
     */
    private function compareSize(
        string $attribute,
        mixed $value,
        array $threshold,
        string $operator,
        bool $numeric,
    ): bool {
        try {
            $size = $this->sizeOf($attribute, $value, $numeric);

            if (is_int($size) && $threshold['integer'] !== null) {
                return match ($operator) {
                    '>=' => $size >= $threshold['integer'],
                    '<=' => $size <= $threshold['integer'],
                    '==' => $size === $threshold['integer'],
                    default => throw new InvalidArgumentException("Unsupported size comparison operator: {$operator}"),
                };
            }

            $size = BigNumber::of(Number::toString($size));

            return match ($operator) {
                '>=' => $size->isGreaterThanOrEqualTo($threshold['raw']),
                '<=' => $size->isLessThanOrEqualTo($threshold['raw']),
                '==' => $size->isEqualTo($threshold['raw']),
                default => throw new InvalidArgumentException("Unsupported size comparison operator: {$operator}"),
            };
        } catch (MathException|BrickMathException) {
            return false;
        }
    }

    /**
     * Compare a value's size against a min/max range.
     *
     * @param array{raw: string, integer: ?int} $minimum
     * @param array{raw: string, integer: ?int} $maximum
     */
    private function compareSizeBetween(
        string $attribute,
        mixed $value,
        array $minimum,
        array $maximum,
        bool $numeric,
    ): bool {
        try {
            $size = $this->sizeOf($attribute, $value, $numeric);

            if (is_int($size)
                && $minimum['integer'] !== null
                && $maximum['integer'] !== null
            ) {
                return $size >= $minimum['integer'] && $size <= $maximum['integer'];
            }

            $size = BigNumber::of(Number::toString($size));

            return $size->isGreaterThanOrEqualTo($minimum['raw'])
                && $size->isLessThanOrEqualTo($maximum['raw']);
        } catch (MathException|BrickMathException) {
            return false;
        }
    }

    /**
     * Inline digits_between check matching validateDigitsBetween() behavior.
     *
     * @param array{0: int, 1: int} $range
     */
    private function inlineDigitsBetween(mixed $value, array $range): bool
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return false;
        }

        $length = strlen($value = is_float($value) ? Number::toString($value) : (string) $value);

        return ! preg_match('/[^0-9]/', $value)
            && $length >= $range[0] && $length <= $range[1];
    }

    /**
     * Inline date_format check matching validateDateFormat() behavior.
     *
     * Iterates over all format parameters — date_format supports multiple
     * comma-separated formats (e.g., 'date_format:Y-m-d H:i:s,H:i:s').
     *
     * @param list<string> $formats
     */
    private function inlineMatchesDateFormat(mixed $value, array $formats): bool
    {
        foreach ($formats as $format) {
            if ($this->matchesDateFormat($value, (string) $format)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inline date comparison matching compareDates() behavior.
     *
     * With format: parse both sides via getDateTimeWithOptionalFormat (as
     * in checkDateTimeOrder). Without format: parse via getDateTimestamp
     * (as in the no-format branch of compareDates).
     *
     * @param array{target: mixed, format: ?string} $param
     */
    private function inlineCompareDates(mixed $value, array $param, string $operator): bool
    {
        if ($param['format'] !== null) {
            $current = $this->getDateTimeWithOptionalFormat($param['format'], $value);
            $target = $this->getDateTimeWithOptionalFormat($param['format'], $param['target']);

            return $current !== null
                && $target !== null
                && $this->compare($current, $target, $operator);
        }

        $current = $this->getDateTimestamp($value);
        $target = $this->getDateTimestamp($param['target']);

        if ($current === null || $target === null) {
            return false;
        }

        return $this->compare($current, $target, $operator);
    }
}
