<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules\Concerns;

use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Support\Number;
use Stringable;

use function array_map;
use function array_shift;
use function array_values;
use function implode;
use function is_float;
use function is_null;
use function str_contains;
use function str_replace;

/**
 * @phpstan-require-implements ParameterizedRule
 */
trait FormatsParameters
{
    /**
     * Convert the rule to a validation string.
     */
    public function __toString(): string
    {
        $parameters = $this->toArray();
        $rule = array_shift($parameters);

        return $rule . ($parameters ? ':' . $this->formatParameters($parameters) : '');
    }

    /**
     * Format conditional comparison values without rounding floats.
     *
     * @param array<array-key, null|bool|float|int|string> $values
     * @return list<string>
     */
    protected function formatConditionalValues(array $values): array
    {
        return array_map(static fn (string|int|float|bool|null $value): string => match (true) {
            is_null($value) => 'null',
            $value === true => 'true',
            $value === false => 'false',
            is_float($value) => Number::toString($value),
            default => (string) $value,
        }, array_values($values));
    }

    /**
     * Format parameters for a legacy validation rule string.
     *
     * @param array<array-key, null|bool|float|int|string|Stringable> $parameters
     */
    protected function formatParameters(array $parameters): string
    {
        return implode(',', array_map(static function (mixed $parameter): string {
            $parameter = (string) $parameter;

            return str_contains($parameter, ',') || str_contains($parameter, '"')
                ? '"' . str_replace('"', '""', $parameter) . '"'
                : $parameter;
        }, $parameters));
    }
}
