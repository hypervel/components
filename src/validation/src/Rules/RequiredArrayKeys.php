<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Validation\Rules\Concerns\FormatsParameters;

use function array_values;
use function func_get_args;
use function is_array;

class RequiredArrayKeys implements ParameterizedRule
{
    use FormatsParameters;

    /**
     * @var array<array-key, int|string>
     */
    protected array $keys;

    /**
     * Create a new required_array_keys rule instance.
     *
     * @param array<array-key, int|string>|string $keys
     */
    public function __construct(array|string $keys)
    {
        $this->keys = is_array($keys) ? $keys : func_get_args();
    }

    /**
     * Get the rule name followed by its parameters.
     */
    public function toArray(): array
    {
        return ['required_array_keys', ...array_values($this->keys)];
    }
}
