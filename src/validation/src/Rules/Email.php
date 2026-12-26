<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Validation\DataAwareRule;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Validation\Rules\Concerns\ClonesCustomRules;
use Hypervel\Validation\Validator as ValidationValidator;
use InvalidArgumentException;

use function array_merge;
use function implode;
use function is_callable;
use function is_null;

// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class Email implements Rule, DataAwareRule, ValidatorAwareRule, Transient
{
    use Conditionable;
    use ClonesCustomRules;
    use Macroable;

    public bool $validateMxRecord = false;

    public bool $preventSpoofing = false;

    public bool $nativeValidation = false;

    public bool $nativeValidationWithUnicodeAllowed = false;

    public bool $rfcCompliant = false;

    public bool $strictRfcCompliant = false;

    /**
     * The validator performing the validation.
     */
    protected ?ValidationValidator $validator = null;

    /**
     * The data under validation.
     *
     * @var array<array-key, mixed>
     */
    protected array $data = [];

    /**
     * An array of custom rules that will be merged into the validation rules.
     *
     * @var list<mixed>
     */
    protected array $customRules = [];

    /**
     * The error message after validation, if any.
     *
     * @var list<string>
     */
    protected array $messages = [];

    /**
     * The callback that will generate the "default" version of the email rule.
     *
     * @var null|callable|self
     */
    public static $defaultCallback;

    /**
     * Set the default callback to be used for determining the email default rules.
     *
     * If no arguments are passed, the default email rule configuration will be returned.
     *
     * A given callback persists in a static property for the worker lifetime
     * and is used by every Email::default() call across all coroutines.
     *
     * @param null|callable|static $callback
     * @return ($callback is null ? static : null)
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenNotDefault: 'callback')]
    public static function defaults(mixed $callback = null): ?static
    {
        if (is_null($callback)) {
            return static::default();
        }

        if (! is_callable($callback) && ! $callback instanceof static) {
            throw new InvalidArgumentException('The given callback should be callable or an instance of ' . static::class);
        }

        static::$defaultCallback = $callback;

        return null;
    }

    /**
     * Get the default configuration of the email rule.
     */
    public static function default(): static
    {
        $email = static::$defaultCallback;

        if (is_callable($email)) {
            $email = $email();
        }

        if ($email === null) {
            return new static;
        }

        if (! $email instanceof static) {
            throw new InvalidArgumentException('The default callback must return an instance of ' . static::class . ' or null.');
        }

        return clone $email;
    }

    /**
     * Ensure that the email is an RFC compliant email address.
     *
     * @return $this
     */
    public function rfcCompliant(bool $strict = false): static
    {
        if ($strict) {
            $this->strictRfcCompliant = true;
        } else {
            $this->rfcCompliant = true;
        }

        return $this;
    }

    /**
     * Ensure that the email is a strictly enforced RFC compliant email address.
     *
     * @return $this
     */
    public function strict(): static
    {
        return $this->rfcCompliant(true);
    }

    /**
     * Check the email domain's MX records, with A or AAAA records as a fallback.
     *
     * Requires the PHP intl extension.
     *
     * @return $this
     */
    public function validateMxRecord(): static
    {
        $this->validateMxRecord = true;

        return $this;
    }

    /**
     * Ensure that the email address is not attempting to spoof another email address using invalid unicode characters.
     *
     * @return $this
     */
    public function preventSpoofing(): static
    {
        $this->preventSpoofing = true;

        return $this;
    }

    /**
     * Ensure the email address is valid using PHP's native email validation functions.
     *
     * @return $this
     */
    public function withNativeValidation(bool $allowUnicode = false): static
    {
        if ($allowUnicode) {
            $this->nativeValidationWithUnicodeAllowed = true;
        } else {
            $this->nativeValidation = true;
        }

        return $this;
    }

    /**
     * Specify additional validation rules that should be merged with the default rules during validation.
     *
     * @param array<int, mixed>|string $rules
     * @return $this
     */
    public function rules(array|string $rules): static
    {
        $this->customRules = array_merge($this->customRules, Arr::wrap($rules));

        return $this;
    }

    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool
    {
        $this->messages = [];

        $validator = Validator::make(
            $this->data,
            [$attribute => $this->buildValidationRules()],
            // @phpstan-ignore property.nonObject (the validator sets itself on the rule before validating)
            $this->validator->customMessages,
            // @phpstan-ignore property.nonObject (the validator sets itself on the rule before validating)
            $this->validator->customAttributes
        );

        if ($validator->fails()) {
            $this->messages = array_merge($this->messages, $validator->messages()->all());

            return false;
        }

        return true;
    }

    /**
     * Build the array of underlying validation rules based on the current state.
     *
     * @return list<mixed>
     */
    protected function buildValidationRules(): array
    {
        $rules = [];

        if ($this->rfcCompliant) {
            $rules[] = 'rfc';
        }

        if ($this->strictRfcCompliant) {
            $rules[] = 'strict';
        }

        if ($this->validateMxRecord) {
            $rules[] = 'dns';
        }

        if ($this->preventSpoofing) {
            $rules[] = 'spoof';
        }

        if ($this->nativeValidation) {
            $rules[] = 'filter';
        }

        if ($this->nativeValidationWithUnicodeAllowed) {
            $rules[] = 'filter_unicode';
        }

        if ($rules) {
            $rules = ['email:' . implode(',', $rules)];
        } else {
            $rules = ['email'];
        }

        return array_merge($rules, $this->customRules);
    }

    /**
     * Get the validation error message.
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
    public function setValidator(ValidationValidator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /**
     * Set the current data under validation.
     *
     * @return $this
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$defaultCallback = null;
        static::flushMacros();
    }
}
