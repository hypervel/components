<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use BackedEnum;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\Validator;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Traits\Conditionable;
use Stringable;
use UnitEnum;

use function array_filter;
use function array_map;
use function Hypervel\Support\enum_try_from;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_subclass_of;
use function str_replace;

// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class Enum implements Rule, Stringable, ValidatorAwareRule, Transient
{
    use Conditionable;

    /**
     * The current validator instance.
     */
    protected ?Validator $validator = null;

    /**
     * The cases that should be considered valid.
     *
     * @var array<array-key, UnitEnum>
     */
    protected array $only = [];

    /**
     * The cases that should be considered invalid.
     *
     * @var array<array-key, UnitEnum>
     */
    protected array $except = [];

    /**
     * Create a new rule instance.
     *
     * @param class-string<UnitEnum> $type the type of the enum
     */
    public function __construct(
        protected string $type
    ) {
    }

    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool
    {
        if ($value instanceof $this->type) {
            return $this->isDesirable($value);
        }

        if ($value === null || ! is_subclass_of($this->type, BackedEnum::class)) {
            return false;
        }

        $value = enum_try_from($this->type, $value);

        return $value !== null && $this->isDesirable($value);
    }

    /**
     * Specify the cases that should be considered valid.
     *
     * @param Arrayable<array<array-key, UnitEnum>>|UnitEnum|UnitEnum[] $values
     * @return $this
     */
    public function only(mixed $values): static
    {
        $this->only = $values instanceof Arrayable ? $values->toArray() : Arr::wrap($values);

        return $this;
    }

    /**
     * Specify the cases that should be considered invalid.
     *
     * @param Arrayable<array<array-key, UnitEnum>>|UnitEnum|UnitEnum[] $values
     * @return $this
     */
    public function except(mixed $values): static
    {
        $this->except = $values instanceof Arrayable ? $values->toArray() : Arr::wrap($values);

        return $this;
    }

    /**
     * Determine if the given case is a valid case based on the only / except values.
     */
    protected function isDesirable(mixed $value): bool
    {
        return match (true) {
            ! empty($this->only) => in_array(needle: $value, haystack: $this->only, strict: true),
            ! empty($this->except) => ! in_array(needle: $value, haystack: $this->except, strict: true),
            default => true,
        };
    }

    /**
     * Get the validation error message.
     */
    public function message(): array|string
    {
        // @phpstan-ignore method.nonObject (the validator sets itself on the rule before validating)
        $message = $this->validator->getTranslator()->get('validation.enum');

        return $message === 'validation.enum'
            ? ['The selected :attribute is invalid.']
            : $message;
    }

    /**
     * Set the current validator.
     *
     * @return $this
     */
    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /**
     * Convert the rule to a validation string.
     */
    public function __toString(): string
    {
        $cases = ! empty($this->only)
            ? $this->only
            : array_filter($this->type::cases(), fn ($case) => ! in_array($case, $this->except, true));

        $values = array_map(function ($case) {
            $value = enum_value($case);

            return '"' . str_replace('"', '""', (string) $value) . '"';
        }, $cases);

        return 'in:' . implode(',', $values);
    }
}
