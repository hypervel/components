<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Validation\Membership;
use Hypervel\Validation\Rules\Concerns\FormatsMembershipRule;
use UnitEnum;

use function array_map;
use function array_values;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function is_array;

class NotIn implements ParameterizedRule
{
    use FormatsMembershipRule;

    /**
     * The name of the rule.
     */
    protected string $rule = 'not_in';

    /**
     * The accepted values.
     *
     * @var array<array-key, mixed>
     */
    protected array $values;

    /**
     * Create a new "not in" rule instance.
     *
     * @param array<array-key, mixed>|Arrayable<array<array-key, mixed>>|string|UnitEnum $values
     */
    public function __construct(array|Arrayable|UnitEnum|string $values)
    {
        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        $this->values = is_array($values) ? $values : func_get_args();
    }

    /**
     * Get the rule name followed by its parameters.
     */
    public function toArray(): array
    {
        return [$this->rule, ...array_map(
            static fn (mixed $value): ?string => Membership::normalize(enum_value($value)),
            array_values($this->values),
        )];
    }
}
