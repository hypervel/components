<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Validation\Rules\Concerns\FormatsMembershipRule;
use UnitEnum;

use function array_map;
use function array_values;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function is_array;

class ArrayKeys implements ParameterizedRule
{
    use FormatsMembershipRule;

    /**
     * The accepted keys.
     *
     * @var array<array-key, mixed>
     */
    protected array $keys;

    /**
     * Create a new array keys rule instance.
     *
     * @param array<array-key, int|string|UnitEnum>|Arrayable<array<array-key, mixed>>|int|string|UnitEnum $keys
     */
    public function __construct(array|Arrayable|UnitEnum|int|string $keys)
    {
        if ($keys instanceof Arrayable) {
            $keys = $keys->toArray();
        }

        $this->keys = is_array($keys) ? $keys : func_get_args();
    }

    /**
     * Get the rule name followed by its parameters.
     */
    public function toArray(): array
    {
        return ['array_keys', ...array_map(
            static fn (mixed $value): string => (string) enum_value($value),
            array_values($this->keys),
        )];
    }
}
