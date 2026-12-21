<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Validation;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Hypervel\Data\Attributes\Validation\CustomValidationAttribute;
use Hypervel\Data\Attributes\Validation\ObjectValidationAttribute;
use Hypervel\Data\Attributes\Validation\Rule;
use Hypervel\Data\Attributes\Validation\StringValidationAttribute;
use Hypervel\Data\Support\Validation\References\ExternalReference;
use Hypervel\Data\Support\Validation\References\FieldReference;
use Hypervel\Support\Arr;
use Hypervel\Support\Number;

use function array_map;
use function array_push;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_numeric;
use function is_string;
use function str_replace;
use function strpbrk;

class RuleDenormalizer
{
    /**
     * Convert one declaration into Validator rules.
     *
     * @param null|Closure(FieldReference, ValidationPath): string $resolveField
     * @return list<array<int, mixed>|object|string>
     */
    public function execute(mixed $rule, ValidationPath $path, ?Closure $resolveField = null): array
    {
        if (is_string($rule)) {
            return explode('|', $rule);
        }

        if ($rule instanceof Rule) {
            $rules = [];

            foreach ($rule->get() as $declaration) {
                array_push($rules, ...$this->execute($declaration, $path, $resolveField));
            }

            return $rules;
        }

        if (is_array($rule)) {
            $rules = [];

            // Keep Validator list entries intact. Spatie splits strings and flattens structured rules here.
            foreach ($rule as $item) {
                if ($item instanceof ValidationRule) {
                    array_push($rules, ...$this->execute($item, $path, $resolveField));
                } else {
                    $rules[] = $item;
                }
            }

            return $rules;
        }

        if ($rule instanceof StringValidationAttribute) {
            return $this->normalizeStringValidationAttribute($rule, $path, $resolveField);
        }

        if ($rule instanceof ObjectValidationAttribute) {
            return [$rule->getRule($path)];
        }

        if ($rule instanceof CustomValidationAttribute) {
            $rules = $rule->getRules($path);

            // A custom attribute may filter its rules, but compiled rules are always a list.
            return is_array($rules) ? array_values($rules) : [$rules];
        }

        return [$rule];
    }

    /**
     * Convert a string attribute into one Validator rule.
     *
     * @param null|Closure(FieldReference, ValidationPath): string $resolveField
     * @return list<string>
     */
    protected function normalizeStringValidationAttribute(
        StringValidationAttribute $rule,
        ValidationPath $path,
        ?Closure $resolveField,
    ): array {
        $parameters = [];
        $quoteParameters = ! in_array($rule->keyword(), ['regex', 'not_regex'], true);

        foreach ($rule->parameters() as $key => $value) {
            $parameter = $this->normalizeRuleParameter($value, $path, $resolveField);

            if ($parameter === null) {
                continue;
            }

            foreach (Arr::wrap($parameter) as $index => $field) {
                if (is_string($key) && $index === 0) {
                    $field = "{$key}={$field}";
                }

                // Quote after adding the name so the entire parameter remains one CSV field.
                $parameters[] = $quoteParameters && strpbrk($field, ',"') !== false
                    ? '"' . str_replace('"', '""', $field) . '"'
                    : $field;
            }
        }

        if ($parameters === []) {
            return [$rule->keyword()];
        }

        return ["{$rule->keyword()}:" . implode(',', $parameters)];
    }

    /**
     * Normalize one rule parameter while preserving its field boundaries.
     *
     * @param null|Closure(FieldReference, ValidationPath): string $resolveField
     * @return null|list<string>|string
     */
    protected function normalizeRuleParameter(
        mixed $parameter,
        ValidationPath $path,
        ?Closure $resolveField,
    ): array|string|null {
        if ($parameter === null) {
            return null;
        }

        if (is_float($parameter)) {
            return Number::toString($parameter);
        }

        if (is_string($parameter) || is_numeric($parameter)) {
            return (string) $parameter;
        }

        if (is_bool($parameter)) {
            return $parameter ? 'true' : 'false';
        }

        if (is_array($parameter) && count($parameter) === 0) {
            return null;
        }

        if (is_array($parameter)) {
            // ValidatesAttributes::convertValuesToNull() decodes list values from this literal token.
            $subParameters = array_map(
                fn (mixed $subParameter): array|string => $this->normalizeRuleParameter($subParameter, $path, $resolveField) ?? 'null',
                $parameter
            );

            return Arr::flatten($subParameters);
        }

        if ($parameter instanceof DateTimeInterface) {
            return $parameter->format(DATE_ATOM);
        }

        if ($parameter instanceof BackedEnum) {
            return (string) $parameter->value;
        }

        if ($parameter instanceof FieldReference) {
            return $resolveField === null ? $parameter->getValue($path) : $resolveField($parameter, $path);
        }

        if ($parameter instanceof ExternalReference) {
            return $this->normalizeRuleParameter($parameter->getValue(), $path, $resolveField);
        }

        return (string) $parameter;
    }
}
