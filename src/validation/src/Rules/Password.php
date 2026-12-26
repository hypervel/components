<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use ArrayIterator;
use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Validation\DataAwareRule;
use Hypervel\Contracts\Validation\ImplicitRule;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\UncompromisedVerifier;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Validation\Rules\Concerns\ClonesCustomRules;
use Hypervel\Validation\Validator as ValidationValidator;
use InvalidArgumentException;
use IteratorAggregate;
use Traversable;

use function array_merge;
use function implode;
use function is_callable;
use function is_null;
use function is_string;
use function max;
use function preg_match;

/**
 * @implements IteratorAggregate<int, mixed>
 */
// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.), class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class Password implements DataAwareRule, ImplicitRule, IteratorAggregate, Rule, ValidatorAwareRule, Transient
{
    use Conditionable;
    use ClonesCustomRules;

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
     * The minimum size of the password.
     */
    protected int $min = 8;

    /**
     * The maximum size of the password.
     */
    protected ?int $max = null;

    /**
     * If the password is required.
     */
    protected bool $required = false;

    /**
     * If the password should only be validated when present.
     */
    protected bool $sometimes = false;

    /**
     * If the password requires at least one uppercase and one lowercase letter.
     */
    protected bool $mixedCase = false;

    /**
     * If the password requires at least one letter.
     */
    protected bool $letters = false;

    /**
     * If the password requires at least one number.
     */
    protected bool $numbers = false;

    /**
     * If the password requires at least one symbol.
     */
    protected bool $symbols = false;

    /**
     * If the password should not have been compromised in data leaks.
     */
    protected bool $uncompromised = false;

    /**
     * The number of times a password can appear in data leaks before being considered compromised.
     */
    protected int $compromisedThreshold = 0;

    /**
     * Additional validation rules that should be merged into the default rules during validation.
     *
     * @var array<int, mixed>
     */
    protected array $customRules = [];

    /**
     * The failure messages, if any.
     *
     * @var list<string>
     */
    protected array $messages = [];

    /**
     * The callback that will generate the "default" version of the password rule.
     *
     * @var null|callable|self
     */
    public static $defaultCallback;

    /**
     * Create a new rule instance.
     */
    public function __construct(int $min)
    {
        $this->min = max($min, 1);
    }

    /**
     * Set the default callback to be used for determining a password's default rules.
     *
     * If no arguments are passed, the default password rule configuration will be returned.
     *
     * A given callback persists in a static property for the worker lifetime
     * and is used by every Password::default() call across all coroutines.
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
     * Get the default configuration of the password rule.
     */
    public static function default(): static
    {
        $password = static::$defaultCallback;

        if (is_callable($password)) {
            $password = $password();
        }

        if ($password === null) {
            return static::min(8);
        }

        if (! $password instanceof static) {
            throw new InvalidArgumentException('The default callback must return an instance of ' . static::class . ' or null.');
        }

        return clone $password;
    }

    /**
     * Get the default configuration of the password rule and mark the field as required.
     */
    public static function required(): static
    {
        $password = static::default();

        $password->required = true;

        return $password;
    }

    /**
     * Get the default configuration of the password rule and mark the field as sometimes being required.
     */
    public static function sometimes(): static
    {
        $password = static::default();

        $password->sometimes = true;

        return $password;
    }

    /**
     * Set the performing validator.
     *
     * @return $this
     */
    public function setValidator(ValidationValidator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /**
     * Set the data under validation.
     *
     * @return $this
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Set the minimum size of the password.
     */
    public static function min(int $size): static
    {
        return new static($size);
    }

    /**
     * Set the maximum size of the password.
     *
     * @return $this
     */
    public function max(int $size): static
    {
        $this->max = $size;

        return $this;
    }

    /**
     * Ensures the password has not been compromised in data leaks.
     *
     * @return $this
     */
    public function uncompromised(int $threshold = 0): static
    {
        $this->uncompromised = true;

        $this->compromisedThreshold = $threshold;

        return $this;
    }

    /**
     * Makes the password require at least one uppercase and one lowercase letter.
     *
     * @return $this
     */
    public function mixedCase(): static
    {
        $this->mixedCase = true;

        return $this;
    }

    /**
     * Makes the password require at least one letter.
     *
     * @return $this
     */
    public function letters(): static
    {
        $this->letters = true;

        return $this;
    }

    /**
     * Makes the password require at least one number.
     *
     * @return $this
     */
    public function numbers(): static
    {
        $this->numbers = true;

        return $this;
    }

    /**
     * Makes the password require at least one symbol.
     *
     * @return $this
     */
    public function symbols(): static
    {
        $this->symbols = true;

        return $this;
    }

    /**
     * Specify additional validation rules that should be merged with the default rules during validation.
     *
     * @param array<int, mixed>|Closure|Rule|string $rules
     * @return $this
     */
    public function rules(array|Closure|Rule|string $rules): static // @phpstan-ignore parameter.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.), parameter.deprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
    {
        $this->customRules = Arr::wrap($rules);

        return $this;
    }

    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool
    {
        $this->messages = [];

        if (! $this->required && ! $this->sometimes && ! Arr::has($this->data, $attribute)) {
            return true;
        }

        if (blank($value) && ! $this->required && $this->validator?->hasRule($attribute, ['Nullable'])) {
            return true;
        }

        $validator = Validator::make(
            $this->data,
            [$attribute => [...$this]],
            // @phpstan-ignore property.nonObject (the validator sets itself on the rule before validating)
            $this->validator->customMessages,
            // @phpstan-ignore property.nonObject (the validator sets itself on the rule before validating)
            $this->validator->customAttributes
        )->after(function ($validator) use ($attribute, $value) {
            if (! is_string($value)) {
                return;
            }

            if ($this->mixedCase && ! preg_match('/(\p{Ll}+.*\p{Lu})|(\p{Lu}+.*\p{Ll})/u', $value)) {
                $validator->addFailure($attribute, 'password.mixed');
            }

            if ($this->letters && ! preg_match('/\pL/u', $value)) {
                $validator->addFailure($attribute, 'password.letters');
            }

            if ($this->symbols && ! preg_match('/\p{Z}|\p{S}|\p{P}/u', $value)) {
                $validator->addFailure($attribute, 'password.symbols');
            }

            if ($this->numbers && ! preg_match('/\pN/u', $value)) {
                $validator->addFailure($attribute, 'password.numbers');
            }
        });

        if ($validator->fails()) {
            return $this->fail($validator->messages()->all());
        }

        if ($this->uncompromised && ! Container::getInstance()->make(UncompromisedVerifier::class)->verify([
            'value' => $value,
            'threshold' => $this->compromisedThreshold,
        ])) {
            $validator->addFailure($attribute, 'password.uncompromised');

            return $this->fail($validator->messages()->all());
        }

        return true;
    }

    /**
     * Get the validation error message.
     */
    public function message(): array
    {
        return $this->messages;
    }

    /**
     * Adds the given failures, and return false.
     *
     * @param array<int, string>|string $messages
     */
    protected function fail(array|string $messages): bool
    {
        $this->messages = array_merge($this->messages, Arr::wrap($messages));

        return false;
    }

    /**
     * Get information about the current state of the password validation rules.
     *
     * @return array{min: int, max: ?int, mixedCase: bool, letters: bool, numbers: bool, symbols: bool, uncompromised: bool, compromisedThreshold: int, customRules: array<int, mixed>}
     */
    public function appliedRules(): array
    {
        return [
            'min' => $this->min,
            'max' => $this->max,
            'mixedCase' => $this->mixedCase,
            'letters' => $this->letters,
            'numbers' => $this->numbers,
            'symbols' => $this->symbols,
            'uncompromised' => $this->uncompromised,
            'compromisedThreshold' => $this->compromisedThreshold,
            'customRules' => $this->customRules,
        ];
    }

    /**
     * Convert the password rule to a passwordrules HTML attribute string.
     *
     * @see https://developer.apple.com/password-rules/
     */
    public function toPasswordRulesString(): string
    {
        $rules = ['minlength: ' . $this->min];

        if ($this->max) {
            $rules[] = 'maxlength: ' . $this->max;
        }

        if ($this->mixedCase) {
            $rules[] = 'required: lower';
            $rules[] = 'required: upper';
        } elseif ($this->letters) {
            $rules[] = 'required: lower';
        }

        if ($this->numbers) {
            $rules[] = 'required: digit';
        }

        if ($this->symbols) {
            $rules[] = 'required: special';
        }

        return implode('; ', $rules) . ';';
    }

    /**
     * Get an iterator for the password validation rules.
     *
     * @return ArrayIterator<int, mixed>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator([
            ...($this->required ? ['required'] : []),
            ...($this->sometimes ? ['sometimes'] : []),
            'string',
            'min:' . $this->min,
            ...($this->max ? ['max:' . $this->max] : []),
            ...$this->customRules,
        ]);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$defaultCallback = null;
    }
}
