<?php

declare(strict_types=1);

namespace Hypervel\Validation\Concerns;

use Hypervel\Support\Arr;
use Hypervel\Support\Exceptions\MathException;
use Hypervel\Support\Number;
use Hypervel\Support\Str;

use function array_diff_key;
use function array_keys;
use function array_map;
use function array_reduce;
use function array_slice;
use function array_values;
use function implode;
use function is_array;
use function is_float;
use function is_null;
use function str_replace;
use function strtotime;

trait ReplacesAttributes
{
    /**
     * Replace all place-holders for the accepted_if rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceAcceptedIf(string $message, string $attribute, string $rule, array $parameters): string
    {
        $parameters[1] = $this->getDisplayableValue($parameters[0], Arr::get($this->data, $parameters[0]));

        $parameters[0] = $this->getDisplayableAttribute($parameters[0]);

        return $this->replaceWhileKeepingCase($message, ['other' => $parameters[0], 'value' => $parameters[1]]);
    }

    /**
     * Replace all place-holders for the declined_if rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceDeclinedIf(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceAcceptedIf($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the between rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceBetween(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace([':min', ':max'], array_map($this->parameterToString(...), $parameters), $message);
    }

    /**
     * Replace all place-holders for the date_format rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceDateFormat(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':format', (string) $parameters[0], $message);
    }

    /**
     * Replace all place-holders for the decimal rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceDecimal(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(
            ':decimal',
            isset($parameters[1])
                ? $parameters[0] . '-' . $parameters[1]
                : (string) $parameters[0],
            $message
        );
    }

    /**
     * Replace all place-holders for the different rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceDifferent(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceSame($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the digits rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceDigits(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':digits', (string) $parameters[0], $message);
    }

    /**
     * Replace all place-holders for the digits (between) rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceDigitsBetween(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceBetween($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the encoding rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceEncoding(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':encoding', $parameters[0], $message);
    }

    /**
     * Replace all place-holders for the extensions rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceExtensions(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceMimes($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the min rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceMin(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':min', $this->parameterToString($parameters[0]), $message);
    }

    /**
     * Replace all place-holders for the min digits rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceMinDigits(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':min', (string) $parameters[0], $message);
    }

    /**
     * Replace all place-holders for the max rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceMax(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':max', $this->parameterToString($parameters[0]), $message);
    }

    /**
     * Replace all place-holders for the max digits rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceMaxDigits(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':max', (string) $parameters[0], $message);
    }

    /**
     * Replace all place-holders for the missing_if rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceMissingIf(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceAcceptedIf($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the missing_unless rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceMissingUnless(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceWhileKeepingCase($message, [
            'other' => $this->getDisplayableAttribute($parameters[0]),
            'value' => $this->getDisplayableValue($parameters[0], $parameters[1]),
        ]);
    }

    /**
     * Replace all place-holders for the missing_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceMissingWith(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(
            [':values', ':VALUES', ':Values'],
            [
                implode(' / ', $this->getAttributeList($parameters)),
                Str::upper(implode(' / ', $this->getAttributeList($parameters))),
                implode(' / ', array_map(Str::ucfirst(...), $this->getAttributeList($parameters))),
            ],
            $message
        );
    }

    /**
     * Replace all place-holders for the missing_with_all rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceMissingWithAll(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceMissingWith($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the multiple_of rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceMultipleOf(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':value', $this->parameterToString($parameters[0] ?? ''), $message);
    }

    /**
     * Replace all place-holders for the in rule.
     *
     * @param array<int, mixed> $parameters
     */
    protected function replaceIn(string $message, string $attribute, string $rule, array $parameters): string
    {
        foreach ($parameters as &$parameter) {
            $parameter = $this->getDisplayableValue($attribute, $parameter);
        }

        return str_replace(
            [':values', ':VALUES', ':Values'],
            [
                implode(', ', $parameters),
                Str::upper(implode(', ', $parameters)),
                implode(', ', array_map(Str::ucfirst(...), $parameters)),
            ],
            $message,
        );
    }

    /**
     * Replace all place-holders for the not_in rule.
     *
     * @param array<int, mixed> $parameters
     */
    protected function replaceNotIn(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the in_array rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceInArray(string $message, string $attribute, string $rule, array $parameters): string
    {
        $value = $this->getDisplayableAttribute($parameters[0]);

        return $this->replaceWhileKeepingCase($message, ['other' => $value]);
    }

    /**
     * Replace all place-holders for the in_array_keys rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceInArrayKeys(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the array_keys rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceArrayKeys(string $message, string $attribute, string $rule, array $parameters): string
    {
        $message = $this->replaceIn($message, $attribute, $rule, $parameters);

        $value = $this->getValue($attribute);

        $unexpected = is_array($value)
            ? array_keys(array_diff_key($value, $this->acceptedArrayKeys($parameters)))
            : [];

        $unexpected = array_map(
            fn (int|string $key): string => $this->getDisplayableValue($attribute, $this->replacePlaceholderInString((string) $key)),
            $unexpected,
        );

        return $this->replaceWhileKeepingCase($message, ['unexpected' => implode(', ', $unexpected)]);
    }

    /**
     * Replace all place-holders for the required_array_keys rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredArrayKeys(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the mimetypes rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceMimetypes(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceMimes($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the mimes rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceMimes(string $message, string $attribute, string $rule, array $parameters): string
    {
        // MIME types and extensions are shown literally, without custom display values.
        return str_replace(
            [':values', ':VALUES', ':Values'],
            [
                implode(', ', $parameters),
                Str::upper(implode(', ', $parameters)),
                implode(', ', array_map(Str::ucfirst(...), $parameters)),
            ],
            $message,
        );
    }

    /**
     * Replace all place-holders for the present_if rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replacePresentIf(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceAcceptedIf($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the present_unless rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replacePresentUnless(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceMissingUnless($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the present_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replacePresentWith(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(
            [':values', ':VALUES', ':Values'],
            [
                implode(' / ', $this->getAttributeList($parameters)),
                Str::upper(implode(' / ', $this->getAttributeList($parameters))),
                implode(' / ', array_map(Str::ucfirst(...), $this->getAttributeList($parameters))),
            ],
            $message,
        );
    }

    /**
     * Replace all place-holders for the present_with_all rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replacePresentWithAll(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replacePresentWith($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the required_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredWith(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(
            [':values', ':VALUES', ':Values'],
            [
                implode(' / ', $this->getAttributeList($parameters)),
                Str::upper(implode(' / ', $this->getAttributeList($parameters))),
                implode(' / ', array_map(Str::ucfirst(...), $this->getAttributeList($parameters))),
            ],
            $message,
        );
    }

    /**
     * Replace all place-holders for the required_with_all rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredWithAll(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceRequiredWith($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the required_without rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredWithout(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceRequiredWith($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the required_without_all rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredWithoutAll(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceRequiredWith($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the size rule.
     *
     * @param array<int, int|string> $parameters
     */
    protected function replaceSize(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(':size', $this->parameterToString($parameters[0]), $message);
    }

    /**
     * Convert a rule parameter or message value to text without rounding floats.
     */
    private function parameterToString(mixed $value): string
    {
        return is_float($value) ? Number::toString($value) : (string) $value;
    }

    /**
     * Replace all place-holders for the gt rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceGt(string $message, string $attribute, string $rule, array $parameters): string
    {
        if ($this->isLiteralComparison($parameters)) {
            return str_replace(':value', $this->parameterToString($parameters[0]), $message);
        }

        if (is_null($value = $this->getValue($parameters[0]))) {
            return str_replace(':value', $this->getDisplayableAttribute($parameters[0]), $message);
        }

        try {
            $size = $this->getSize($attribute, $value);
        } catch (MathException) {
            // A numeric limit can reject the comparison value while its message is being rendered.
            $size = $this->trim($value);
        }

        return str_replace(':value', $this->parameterToString($size), $message);
    }

    /**
     * Replace all place-holders for the lt rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceLt(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceGt($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the gte rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceGte(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceGt($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the lte rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceLte(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceGt($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the required_if rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredIf(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceAcceptedIf($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the required_if_accepted rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredIfAccepted(string $message, string $attribute, string $rule, array $parameters): string
    {
        $value = $this->getDisplayableAttribute($parameters[0]);

        return $this->replaceWhileKeepingCase($message, ['other' => $value]);
    }

    /**
     * Replace all place-holders for the required_if_declined rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredIfDeclined(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceRequiredIfAccepted($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the required_unless rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceRequiredUnless(string $message, string $attribute, string $rule, array $parameters): string
    {
        $other = $this->getDisplayableAttribute($parameters[0]);

        $values = [];

        foreach (array_slice($parameters, 1) as $value) {
            $values[] = $this->getDisplayableValue($parameters[0], $value);
        }

        return str_replace(
            [':other', ':OTHER', ':Other', ':values', ':VALUES', ':Values'],
            [
                $other,
                Str::upper($other),
                Str::ucfirst($other),
                implode(', ', $values),
                Str::upper(implode(', ', $values)),
                implode(', ', array_map(Str::ucfirst(...), $values)),
            ],
            $message
        );
    }

    /**
     * Replace all place-holders for the prohibited_if rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceProhibitedIf(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceAcceptedIf($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the prohibited_if_accepted rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceProhibitedIfAccepted(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceRequiredIfAccepted($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the prohibited_if_declined rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceProhibitedIfDeclined(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceRequiredIfAccepted($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the prohibited_unless rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceProhibitedUnless(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceRequiredUnless($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the prohibited_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceProhibits(string $message, string $attribute, string $rule, array $parameters): string
    {
        return str_replace(
            [':other', ':OTHER', ':Other'],
            [
                implode(' / ', $this->getAttributeList($parameters)),
                Str::upper(implode(' / ', $this->getAttributeList($parameters))),
                implode(' / ', array_map(Str::ucfirst(...), $this->getAttributeList($parameters))),
            ],
            $message
        );
    }

    /**
     * Replace all place-holders for the same rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceSame(string $message, string $attribute, string $rule, array $parameters): string
    {
        $value = $this->getDisplayableAttribute($parameters[0]);

        return $this->replaceWhileKeepingCase($message, ['other' => $value]);
    }

    /**
     * Replace all place-holders for the before rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceBefore(string $message, string $attribute, string $rule, array $parameters): string
    {
        if (! strtotime($parameters[0])) {
            return str_replace(':date', $this->getDisplayableAttribute($parameters[0]), $message);
        }

        return str_replace(':date', $this->getDisplayableValue($attribute, $parameters[0]), $message);
    }

    /**
     * Replace all place-holders for the before_or_equal rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceBeforeOrEqual(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceBefore($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the after rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceAfter(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceBefore($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the after_or_equal rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceAfterOrEqual(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceBefore($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the date_equals rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceDateEquals(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceBefore($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the dimensions rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceDimensions(string $message, string $attribute, string $rule, array $parameters): string
    {
        $parameters = $this->parseNamedParameters($parameters);

        if (is_array($parameters)) {
            foreach ($parameters as $key => $value) {
                $message = str_replace(':' . $key, $value, $message);
            }
        }

        return $message;
    }

    /**
     * Replace all place-holders for the ends_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceEndsWith(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the doesnt_end_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceDoesntEndWith(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the starts_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceStartsWith(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the doesnt_start_with rule.
     *
     * @param array<int,string> $parameters
     */
    protected function replaceDoesntStartWith(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace all place-holders for the doesnt_contain rule.
     *
     * @param array<int, mixed> $parameters
     */
    protected function replaceDoesntContain(string $message, string $attribute, string $rule, array $parameters): string
    {
        return $this->replaceIn($message, $attribute, $rule, $parameters);
    }

    /**
     * Replace the given string while maintaining different casing variants.
     *
     * @param array<string, string> $mapping
     */
    private function replaceWhileKeepingCase(string $message, array $mapping): string
    {
        $fn = [fn ($v) => $v, Str::upper(...), Str::ucfirst(...)];

        $cases = array_reduce(
            array_keys($mapping),
            fn (array $carry, string $placeholder) => [...$carry, ...array_map(fn (callable $fn) => ':' . $fn($placeholder), $fn)],
            [],
        );

        $replacements = array_reduce(
            array_values($mapping),
            fn (array $carry, string $parameter) => [...$carry, ...array_map(fn (callable $fn) => $fn($parameter), $fn)],
            [],
        );

        return str_replace($cases, $replacements, $message);
    }
}
