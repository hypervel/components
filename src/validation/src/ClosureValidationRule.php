<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Closure;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Contracts\Validation\Validator;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Translation\CreatesPotentiallyTranslatedStrings;

// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class ClosureValidationRule implements RuleContract, ValidatorAwareRule
{
    use CreatesPotentiallyTranslatedStrings;

    /**
     * Indicates if the validation callback failed.
     */
    public bool $failed = false;

    /**
     * The validation error messages.
     *
     * @var array<array-key, string>
     */
    public array $messages = [];

    /**
     * The current validator.
     */
    protected ?Validator $validator = null;

    /**
     * Create a new Closure based validation rule.
     *
     * @param Closure $callback the callback that validates the attribute
     */
    public function __construct(
        public Closure $callback
    ) {
    }

    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool
    {
        $this->failed = false;
        // The same rule may validate new input on a later run.
        $this->messages = [];

        $this->callback->__invoke($attribute, $value, function ($attribute, $message = null) {
            $this->failed = true;

            return $this->pendingPotentiallyTranslatedString($attribute, $message);
        }, $this->validator);

        return ! $this->failed;
    }

    /**
     * Get the validation error messages.
     */
    public function message(): array
    {
        return $this->messages;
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
