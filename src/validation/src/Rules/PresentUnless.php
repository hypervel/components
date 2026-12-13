<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Validation\Rules\Concerns\FormatsParameters;

use function array_slice;
use function func_get_args;
use function is_array;

class PresentUnless implements ParameterizedRule
{
    use FormatsParameters;

    protected string $anotherField;

    /**
     * @var array<array-key, null|bool|float|int|string>
     */
    protected array $values;

    /**
     * Create a new present_unless rule instance.
     *
     * @param null|array<array-key, null|bool|float|int|string>|bool|float|int|string $values
     */
    public function __construct(string $anotherField, string|int|float|bool|array|null $values)
    {
        $this->anotherField = $anotherField;
        $this->values = is_array($values) ? $values : array_slice(func_get_args(), 1);
    }

    /**
     * Get the rule name followed by its parameters.
     */
    public function toArray(): array
    {
        return ['present_unless', $this->anotherField, ...$this->formatConditionalValues($this->values)];
    }
}
