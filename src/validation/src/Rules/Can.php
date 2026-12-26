<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\Validator;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Support\Facades\Gate;

use function array_values;

// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class Can implements Rule, ValidatorAwareRule, Transient
{
    /**
     * The current validator instance.
     */
    protected ?Validator $validator = null;

    /**
     * Create a new can validation rule.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __construct(
        protected string $ability,
        protected array $arguments = [],
    ) {
    }

    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool
    {
        // Keep falsey authorization data, and drop argument names so Gate receives positional values.
        return Gate::allows($this->ability, [...array_values($this->arguments), $value]);
    }

    /**
     * Get the validation error message.
     */
    public function message(): array|string
    {
        // @phpstan-ignore method.nonObject (the validator sets itself on the rule before validating)
        $message = $this->validator->getTranslator()->get('validation.can');

        return $message === 'validation.can'
            ? ['The :attribute field contains an unauthorized value.']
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
}
