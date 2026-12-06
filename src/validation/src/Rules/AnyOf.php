<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\Validator as ValidatorContract;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Validator;

use function is_array;

// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class AnyOf implements Rule, ValidatorAwareRule, Transient
{
    /**
     * The rules to match against.
     */
    protected array $rules = [];

    /**
     * The validator performing the validation.
     */
    protected ?ValidatorContract $validator = null;

    /**
     * Sets the validation rules to match against.
     */
    public function __construct(array $rules)
    {
        $this->rules = $rules;
    }

    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool
    {
        foreach ($this->rules as $rule) {
            $keyed = Arr::isAssoc(Arr::wrap($rule));

            // Keyed rules read the value's own fields, including list items matched by wildcards.
            $validator = Validator::make(
                $keyed && is_array($value) ? $value : [$value],
                $keyed ? $rule : [$rule],
                $this->validator->customMessages, // @phpstan-ignore property.notFound (public property of the framework Validator)
                $this->validator->customAttributes // @phpstan-ignore property.notFound (public property of the framework Validator)
            );

            if ($validator->passes()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the validation error messages.
     */
    public function message(): array|string
    {
        $message = $this->validator->getTranslator()->get('validation.any_of');

        return $message === 'validation.any_of'
            ? ['The :attribute field is invalid.']
            : $message;
    }

    /**
     * Set the current validator.
     *
     * @return $this
     */
    public function setValidator(ValidatorContract $validator): static
    {
        $this->validator = $validator;

        return $this;
    }
}
