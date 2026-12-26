<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Hypervel\Contracts\Validation\DataAwareRule;
use Hypervel\Contracts\Validation\ImplicitRule;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Translation\CreatesPotentiallyTranslatedStrings;

// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class InvokableValidationRule implements Rule, ValidatorAwareRule
{
    use CreatesPotentiallyTranslatedStrings;

    /**
     * Indicates if the validation invokable failed.
     */
    protected bool $failed = false;

    /**
     * The validation error messages.
     *
     * @var array<array-key, string>
     */
    protected array $messages = [];

    /**
     * The current validator.
     */
    protected ?Validator $validator = null;

    /**
     * The data under validation.
     *
     * @var array<array-key, mixed>
     */
    protected array $data = [];

    /**
     * Create a new explicit Invokable validation rule.
     *
     * @param ValidationRule $invokable the invokable that validates the attribute
     */
    protected function __construct(
        protected ValidationRule $invokable
    ) {
    }

    /**
     * Create a new implicit or explicit Invokable validation rule.
     */
    public static function make(ValidationRule $invokable): InvokableValidationRule
    {
        if ($invokable->implicit ?? false) {
            // @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
            return new class($invokable) extends InvokableValidationRule implements ImplicitRule {};
        }

        return new InvokableValidationRule($invokable);
    }

    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool
    {
        $this->failed = false;
        // The same rule may validate new input on a later run.
        $this->messages = [];

        if ($this->invokable instanceof DataAwareRule) {
            // @phpstan-ignore method.nonObject (the validator sets itself on the rule before validating)
            $this->invokable->setData($this->validator->getData());
        }

        if ($this->invokable instanceof ValidatorAwareRule) {
            // @phpstan-ignore argument.type (the validator sets itself on the rule before validating)
            $this->invokable->setValidator($this->validator);
        }

        $this->invokable->validate($attribute, $value, function ($attribute, $message = null) {
            $this->failed = true;

            return $this->pendingPotentiallyTranslatedString($attribute, $message);
        });

        return ! $this->failed;
    }

    /**
     * Get the underlying invokable rule.
     */
    public function invokable(): ValidationRule
    {
        return $this->invokable;
    }

    /**
     * Get the validation error messages.
     */
    public function message(): array
    {
        return $this->messages;
    }

    /**
     * Set the data under validation.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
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
