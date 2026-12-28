<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http;

use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\Access\Response;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Container\SelfBuilding;
use Hypervel\Contracts\Validation\Factory as ValidationFactory;
use Hypervel\Contracts\Validation\ValidatesWhenResolved;
use Hypervel\Contracts\Validation\Validator;
use Hypervel\Foundation\Http\Attributes\FailOnUnknownFields;
use Hypervel\Foundation\Http\Concerns\HasCasts;
use Hypervel\Foundation\Http\Concerns\InteractsWithModels;
use Hypervel\Foundation\Validation\InputFileCollisions;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\ValidatedInput;
use Hypervel\Validation\UnknownFields;
use Hypervel\Validation\ValidatesWhenResolvedTrait;
use Hypervel\Validation\ValidationException;
use LogicException;
use ReflectionClass;

use function array_key_exists;
use function array_keys;
use function is_array;
use function is_string;
use function method_exists;
use function sprintf;

class FormRequest extends Request implements SelfBuilding, ValidatesWhenResolved
{
    use HasCasts;
    use InteractsWithModels;
    use ValidatesWhenResolvedTrait;

    /**
     * The request properties that replace validation attributes.
     * Include Data's matching names so a wrong import cannot silently bypass validation settings.
     */
    private const array UNSUPPORTED_ATTRIBUTES = [
        'Hypervel\Foundation\Http\Attributes\StopOnFirstFailure' => '$stopOnFirstFailure',
        'Hypervel\Foundation\Http\Attributes\ErrorBag' => '$errorBag',
        'Hypervel\Foundation\Http\Attributes\RedirectTo' => '$redirect',
        'Hypervel\Foundation\Http\Attributes\RedirectToRoute' => '$redirectRoute',
        'Hypervel\Data\Attributes\StopOnFirstFailure' => '$stopOnFirstFailure',
        'Hypervel\Data\Attributes\ErrorBag' => '$errorBag',
        'Hypervel\Data\Attributes\RedirectTo' => '$redirect',
        'Hypervel\Data\Attributes\RedirectToRoute' => '$redirectRoute',
    ];

    /**
     * Whether each request rejects unknown fields, or null to use the global setting.
     *
     * @var array<class-string, null|bool>
     */
    protected static array $failOnUnknownFieldsByClass = [];

    /**
     * The container instance.
     */
    protected Container $container;

    /**
     * The redirector instance.
     */
    protected Redirector $redirector;

    /**
     * The URI to redirect to if validation fails.
     */
    protected ?string $redirect = null;

    /**
     * The route to redirect to if validation fails.
     */
    protected ?string $redirectRoute = null;

    /**
     * The controller action to redirect to if validation fails.
     */
    protected ?string $redirectAction = null;

    /**
     * The key to be used for the view error bag.
     */
    protected string $errorBag = 'default';

    /**
     * Indicates whether validation should stop after the first rule failure.
     */
    protected bool $stopOnFirstFailure = false;

    /**
     * The validator instance.
     */
    protected ?Validator $validator = null;

    /**
     * The unfiltered validation rules for precognitive requests.
     *
     * @var null|array<array-key, array<int, array<array-key, mixed>|object|string>>
     */
    protected ?array $unfilteredValidationRules = null;

    /**
     * Indicates if unknown fields should be rejected for all form requests.
     */
    protected static bool $globalFailOnUnknownFields = false;

    /**
     * Build a fresh form request hydrated from the current request.
     *
     * Invoked by the container's SelfBuilding path. Each resolution returns a
     * new instance so per-request data does not leak across the worker.
     */
    public static function newInstance(Request $current, Container $container, Redirector $redirector): static
    {
        return static::createFrom($current)
            ->setContainer($container)
            ->setRedirector($redirector);
    }

    /**
     * Get the validator instance for the request.
     */
    protected function getValidatorInstance(): Validator
    {
        if ($this->validator) {
            return $this->validator;
        }

        $this->configureFromAttributes();

        $factory = $this->container->make(ValidationFactory::class);

        if (method_exists($this, 'validator')) {
            $validator = $this->container->call($this->validator(...), ['factory' => $factory]);
        } else {
            $validator = $this->createDefaultValidator($factory);
        }

        if (method_exists($this, 'withValidator')) {
            $this->withValidator($validator);
        }

        if (method_exists($this, 'after')) {
            $validator->after($this->container->call(
                $this->after(...),
                ['validator' => $validator]
            ));
        }

        if ($this->shouldFailOnUnknownFields()) {
            $validator->after(function (Validator $validator): void {
                $this->validateNoUnknownFields($validator);
            });
        }

        InputFileCollisions::reject($validator, $this);

        $this->setValidator($validator);

        return $this->validator;
    }

    /**
     * Resolve the nearest FailOnUnknownFields attribute and reject unsupported settings.
     */
    protected function configureFromAttributes(): void
    {
        if (array_key_exists(static::class, static::$failOnUnknownFieldsByClass)) {
            return;
        }

        $request = new ReflectionClass($this);
        $failOnUnknownFields = null;

        do {
            foreach ($request->getAttributes() as $attribute) {
                $name = $attribute->getName();

                if (isset(self::UNSUPPORTED_ATTRIBUTES[$name])) {
                    throw new LogicException(sprintf(
                        'The #[%s] attribute on [%s] is not supported in Hypervel. Declare the request\'s %s property instead.',
                        class_basename($name),
                        $request->name,
                        self::UNSUPPORTED_ATTRIBUTES[$name],
                    ));
                }

                if ($name === FailOnUnknownFields::class) {
                    // @phpstan-ignore property.notFound (the attribute name was matched above)
                    $failOnUnknownFields ??= $attribute->newInstance()->value;
                }
            }
        } while ($request->name !== self::class && ($request = $request->getParentClass()));

        // @phpstan-ignore hypervel.staticStateMutation (immutable metadata bounded by form request classes)
        static::$failOnUnknownFieldsByClass[static::class] = $failOnUnknownFields;
    }

    /**
     * Create the default validator instance.
     */
    protected function createDefaultValidator(ValidationFactory $factory): Validator
    {
        $rules = $this->validationRules();

        $validator = $factory->make(
            $this->validationData(),
            $rules,
            $this->messages(),
            $this->attributes(),
        )->stopOnFirstFailure($this->stopOnFirstFailure);

        if ($this->isPrecognitive()) {
            $this->unfilteredValidationRules = $validator->getRulesWithoutPlaceholders();

            $validator->retainRules(array_keys(
                $this->filterPrecognitiveRules($this->unfilteredValidationRules)
            ));
        }

        return $validator;
    }

    /**
     * Get data to be validated from the request.
     *
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        return $this->all();
    }

    /**
     * Get the validation rules for this form request.
     *
     * @return array<array-key, mixed>
     */
    protected function validationRules(): array
    {
        return method_exists($this, 'rules')
            ? $this->container->call([$this, 'rules'])
            : [];
    }

    /**
     * Determine if fields not present in rules should fail validation.
     */
    protected function shouldFailOnUnknownFields(): bool
    {
        return static::$failOnUnknownFieldsByClass[static::class] ?? static::$globalFailOnUnknownFields;
    }

    /**
     * Validate that no unknown fields were sent as input.
     */
    protected function validateNoUnknownFields(Validator $validator): void
    {
        $input = $this->isJson() ? $this->json()->all() : $this->request->all();

        $input = Arr::except($input, ['_token', '_method']);

        UnknownFields::validate($validator, $input, $this->unfilteredValidationRules);
    }

    /**
     * Handle a failed validation attempt.
     *
     * @throws ValidationException
     */
    protected function failedValidation(Validator $validator): void
    {
        $exception = $validator->getException();

        $exception = is_string($exception) ? new $exception($validator) : $exception;
        $exception->errorBag($this->errorBag);

        if (($url = $this->getRedirectUrl()) !== null) {
            $exception->redirectTo($url);
        }

        throw $exception;
    }

    /**
     * Get the explicit redirect URL, leaving the default to the exception handler.
     */
    protected function getRedirectUrl(): ?string
    {
        return match (true) {
            ! empty($this->redirect) => $this->redirector->getUrlGenerator()->to($this->redirect),
            ! empty($this->redirectRoute) => $this->redirector->getUrlGenerator()->route($this->redirectRoute),
            ! empty($this->redirectAction) => $this->redirector->getUrlGenerator()->action($this->redirectAction),
            default => null,
        };
    }

    /**
     * Determine if the request passes the authorization check.
     *
     * @throws AuthorizationException
     */
    protected function passesAuthorization(): bool|Response
    {
        if (method_exists($this, 'authorize')) {
            $result = $this->container->call([$this, 'authorize']);

            return $result instanceof Response ? $result->authorize() : $result;
        }

        return true;
    }

    /**
     * Handle a failed authorization attempt.
     *
     * @throws AuthorizationException
     */
    protected function failedAuthorization(): void
    {
        throw new AuthorizationException;
    }

    /**
     * Get a validated input container for the validated input.
     *
     * @param null|array<int, string> $keys
     * @return ($keys is array ? array<array-key, mixed> : ValidatedInput)
     *
     * @throws ValidationException
     */
    public function safe(?array $keys = null): array|ValidatedInput
    {
        // @phpstan-ignore method.nonObject (the request is validated when it is resolved)
        $validated = new ValidatedInput($this->castValidatedInput($this->validator->validated()));

        return is_array($keys)
            ? $validated->only($keys)
            : $validated;
    }

    /**
     * Get the validated data from the request.
     *
     * @param null|array<int, int|string>|int|string $key
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    public function validated(array|int|string|null $key = null, mixed $default = null): mixed
    {
        // @phpstan-ignore method.nonObject (the request is validated when it is resolved)
        return data_get($this->castValidatedInput($this->validator->validated()), $key, $default);
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<array-key, array<string, array<string, string>|string>|string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [];
    }

    /**
     * Enable or disable unknown-field rejection globally for all form requests.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every subsequent request.
     */
    #[BootOnly]
    public static function failOnUnknownFields(bool $value = true): void
    {
        static::$globalFailOnUnknownFields = $value;
    }

    /**
     * Set the Validator instance.
     *
     * @return $this
     *
     * @phpstan-assert !null $this->validator
     */
    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /**
     * Set the Redirector instance.
     *
     * @return $this
     */
    public function setRedirector(Redirector $redirector): static
    {
        $this->redirector = $redirector;

        return $this;
    }

    /**
     * Set the container implementation.
     *
     * @return $this
     */
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$failOnUnknownFieldsByClass = [];
        static::$globalFailOnUnknownFields = false;
    }
}
