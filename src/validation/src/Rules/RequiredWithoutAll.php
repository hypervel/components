<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Validation\Rules\Concerns\FormatsParameters;

use function array_values;
use function func_get_args;
use function is_array;

class RequiredWithoutAll implements ParameterizedRule
{
    use FormatsParameters;

    /**
     * @var array<array-key, string>
     */
    protected array $fields;

    /**
     * Create a new required_without_all rule instance.
     *
     * @param array<array-key, string>|string $fields
     */
    public function __construct(array|string $fields)
    {
        $this->fields = is_array($fields) ? $fields : func_get_args();
    }

    /**
     * Get the rule name followed by its parameters.
     */
    public function toArray(): array
    {
        return ['required_without_all', ...array_values($this->fields)];
    }
}
