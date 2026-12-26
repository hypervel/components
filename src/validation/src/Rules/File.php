<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Validation\DataAwareRule;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Validator as ValidatorFacade;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable as FluentString;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Validation\Rules\Concerns\ClonesCustomRules;
use Hypervel\Validation\Validator;
use InvalidArgumentException;
use ReflectionClass;
use Stringable;

use function array_diff;
use function array_filter;
use function array_map;
use function array_merge;
use function count;
use function implode;
use function is_callable;
use function is_null;
use function is_object;
use function is_string;
use function property_exists;
use function round;
use function str_contains;
use function trim;

// @phpstan-ignore class.implementsDeprecatedInterface (Laravel's validation Rule/ImplicitRule contracts are deprecated but still supported.)
class File implements Rule, DataAwareRule, ValidatorAwareRule, Transient
{
    use Conditionable;
    use ClonesCustomRules;
    use Macroable;

    /**
     * The MIME types that the given file should match. This array may also contain file extensions.
     *
     * @var array<int, string>
     */
    protected array $allowedMimetypes = [];

    /**
     * The extensions that the given file should match.
     *
     * @var array<int, string>
     */
    protected array $allowedExtensions = [];

    /**
     * The minimum size in kilobytes that the file can be.
     */
    protected ?int $minimumFileSize = null;

    /**
     * The maximum size in kilobytes that the file can be.
     */
    protected ?int $maximumFileSize = null;

    /**
     * The required file encoding.
     */
    protected ?string $encoding = null;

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
     * The data under validation.
     *
     * @var array<array-key, mixed>
     */
    protected array $data = [];

    /**
     * The validator performing the validation.
     */
    protected ?Validator $validator = null;

    /**
     * The callback that will generate the "default" version of the file rule.
     *
     * @var null|callable|self
     */
    public static $defaultCallback;

    /**
     * Set the default callback to be used for determining the file default rules.
     *
     * If no arguments are passed, the default file rule configuration will be returned.
     *
     * A given callback persists in a static property for the worker lifetime
     * and is used by every File::default() call across all coroutines.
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
     * Get the default configuration of the file rule.
     */
    public static function default(): static
    {
        $file = static::$defaultCallback;

        if (is_callable($file)) {
            $file = $file();
        }

        if ($file === null) {
            return new static;
        }

        if (! $file instanceof static) {
            throw new InvalidArgumentException('The default callback must return an instance of ' . static::class . ' or null.');
        }

        return clone $file;
    }

    /**
     * Limit the uploaded file to only image types.
     */
    public static function image(bool $allowSvg = false): ImageFile
    {
        return new ImageFile($allowSvg);
    }

    /**
     * Limit the uploaded file to the given MIME types or file extensions.
     *
     * @param array<int, string>|string $mimetypes
     */
    public static function types(array|string $mimetypes): static
    {
        return tap(new static, fn ($file) => $file->allowedMimetypes = (array) $mimetypes);
    }

    /**
     * Limit the uploaded file to the given file extensions.
     *
     * @param array<int, string>|string $extensions
     * @return $this
     */
    public function extensions(array|string $extensions): static
    {
        $this->allowedExtensions = (array) $extensions;

        return $this;
    }

    /**
     * Indicate that the uploaded file should be exactly a certain size in kilobytes.
     *
     * @return $this
     */
    public function size(int|string $size): static
    {
        $this->minimumFileSize = (int) $this->toKilobytes($size);
        $this->maximumFileSize = $this->minimumFileSize;

        return $this;
    }

    /**
     * Indicate that the uploaded file should be between a minimum and maximum size in kilobytes.
     *
     * @return $this
     */
    public function between(int|string $minSize, int|string $maxSize): static
    {
        $this->minimumFileSize = (int) $this->toKilobytes($minSize);
        $this->maximumFileSize = (int) $this->toKilobytes($maxSize);

        return $this;
    }

    /**
     * Indicate that the uploaded file should be no less than the given number of kilobytes.
     *
     * @return $this
     */
    public function min(int|string $size): static
    {
        $this->minimumFileSize = (int) $this->toKilobytes($size);

        return $this;
    }

    /**
     * Indicate that the uploaded file should be no more than the given number of kilobytes.
     *
     * @return $this
     */
    public function max(int|string $size): static
    {
        $this->maximumFileSize = (int) $this->toKilobytes($size);

        return $this;
    }

    /**
     * Indicate that the uploaded file should be in the given encoding.
     *
     * @return $this
     */
    public function encoding(string $encoding): static
    {
        $this->encoding = $encoding;

        return $this;
    }

    /**
     * Convert a potentially human-friendly file size to kilobytes.
     *
     * @return ($size is int ? int : float|int)
     *
     * @throws InvalidArgumentException
     */
    protected function toKilobytes(int|string $size): int|float
    {
        if (! is_string($size)) {
            return $size;
        }

        $size = \strtolower(trim($size));

        $value = (float) $size;

        return round(match (true) {
            Str::endsWith($size, 'kb') => $value * 1,
            Str::endsWith($size, 'mb') => $value * 1_000,
            Str::endsWith($size, 'gb') => $value * 1_000_000,
            Str::endsWith($size, 'tb') => $value * 1_000_000_000,
            default => throw new InvalidArgumentException('Invalid file size suffix.'),
        });
    }

    /**
     * Specify additional validation rules that should be merged with the default rules during validation.
     *
     * @param array<int, mixed>|string|Stringable $rules
     * @return $this
     */
    public function rules(array|string|Stringable $rules): static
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

        $validator = ValidatorFacade::make(
            $this->data,
            [$attribute => $this->buildValidationRules()],
            // @phpstan-ignore property.nonObject (the validator sets itself on the rule before validating)
            $this->validator->customMessages,
            // @phpstan-ignore property.nonObject (the validator sets itself on the rule before validating)
            $this->validator->customAttributes
        );

        if ($validator instanceof Validator) {
            // @phpstan-ignore argument.type (the validator sets itself on the rule before validating)
            $validator->setParentValidator($this->validator);
        }

        if ($validator->fails()) {
            return $this->fail($validator->messages()->all());
        }

        return true;
    }

    /**
     * Include the declarations of built-in file rules when inspecting sibling rules.
     *
     * @param array<int, mixed> $rules
     * @return iterable<int, mixed>
     *
     * @internal
     */
    public static function expandRules(array $rules): iterable
    {
        foreach ($rules as $rule) {
            if ($rule instanceof self && $rule->usesBuiltInValidation()) {
                yield from self::expandRules($rule->buildValidationRules());
            } elseif (is_object($rule) && $rule::class === FluentString::class) {
                yield (string) $rule;
            } else {
                yield $rule;
            }
        }
    }

    /**
     * Determine whether sibling rules can inspect this preset before validation supplies its data.
     */
    private function usesBuiltInValidation(): bool
    {
        if ($this::class === self::class || $this::class === ImageFile::class) {
            return true;
        }

        if ($this instanceof ValidationRule) {
            return false;
        }

        $class = new ReflectionClass($this);

        foreach (['passes', 'buildValidationRules', 'buildMimetypes', 'setData', 'setValidator'] as $method) {
            if ($class->getMethod($method)->getDeclaringClass()->getName() !== self::class) {
                return false;
            }
        }

        foreach ($class->getProperties() as $property) {
            if ($property->hasHooks() && property_exists(self::class, $property->getName())) {
                return false;
            }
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
        $rules = ['file'];

        $rules = array_merge($rules, $this->buildMimetypes());

        if (! empty($this->allowedExtensions)) {
            $rules[] = 'extensions:' . implode(',', array_map(strtolower(...), $this->allowedExtensions));
        }

        $rules[] = match (true) {
            is_null($this->minimumFileSize) && is_null($this->maximumFileSize) => null,
            is_null($this->maximumFileSize) => "min:{$this->minimumFileSize}",
            is_null($this->minimumFileSize) => "max:{$this->maximumFileSize}",
            $this->minimumFileSize !== $this->maximumFileSize => "between:{$this->minimumFileSize},{$this->maximumFileSize}",
            default => "size:{$this->minimumFileSize}",
        };

        if ($this->encoding) {
            $rules[] = 'encoding:' . $this->encoding;
        }

        return array_merge(array_filter($rules), $this->customRules);
    }

    /**
     * Separate the given MIME types from extensions and return an array of correct rules to validate against.
     *
     * @return list<string>
     */
    protected function buildMimetypes(): array
    {
        if (count($this->allowedMimetypes) === 0) {
            return [];
        }

        $rules = [];

        $mimetypes = array_filter(
            $this->allowedMimetypes,
            fn ($type) => str_contains($type, '/')
        );

        $mimes = array_diff($this->allowedMimetypes, $mimetypes);

        if ($mimetypes !== []) {
            $rules[] = 'mimetypes:' . implode(',', $mimetypes);
        }

        if ($mimes !== []) {
            $rules[] = 'mimes:' . implode(',', $mimes);
        }

        return $rules;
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
    public function setValidator(Validator $validator): static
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
