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
use Hypervel\Foundation\Http\Attributes\ErrorBag;
use Hypervel\Foundation\Http\Attributes\FailOnUnknownFields;
use Hypervel\Foundation\Http\Attributes\RedirectTo;
use Hypervel\Foundation\Http\Attributes\RedirectToRoute;
use Hypervel\Foundation\Http\Attributes\StopOnFirstFailure;
use Hypervel\Foundation\Http\Concerns\HasCasts;
use Hypervel\Foundation\Http\Concerns\InteractsWithModels;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\ValidatedInput;
use Hypervel\Validation\UnknownFields;
use Hypervel\Validation\ValidatesWhenResolvedTrait;
use Hypervel\Validation\ValidationException;
use ReflectionClass;

use function array_key_exists;
use function array_keys;
use function is_array;
use function method_exists;

class FormRequest extends Request implements SelfBuilding, ValidatesWhenResolved
{
    use HasCasts;
    use InteractsWithModels;
    use ValidatesWhenResolvedTrait;

    /**
     * The cached attribute configuration for each form request class.
     *
     * @var array<class-string, array<string, mixed>>
     */
    protected static array $attributeConfiguration = [];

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

        $this->setValidator($validator);

        return $this->validator;
    }

    /**
     * Configure the form request from class attributes.
     */
    protected function configureFromAttributes(): void
    {
        $class = static::class;

        if (! isset(static::$attributeConfiguration[$class])) {
            $config = [];

            if ($this->nearestClassWithAttribute([StopOnFirstFailure::class], ['stopOnFirstFailure'])) {
                $config['stopOnFirstFailure'] = true;
            }

            if ($reflection = $this->nearestClassWithAttribute([FailOnUnknownFields::class])) {
                $config['failOnUnknownFields'] = $reflection->getAttributes(FailOnUnknownFields::class)[0]->newInstance()->value;
            }

            if ($reflection = $this->nearestClassWithAttribute([ErrorBag::class], ['errorBag'])) {
                $config['errorBag'] = $reflection->getAttributes(ErrorBag::class)[0]->newInstance()->name;
            }

            $reflection = $this->nearestClassWithAttribute(
                [RedirectTo::class, RedirectToRoute::class],
                ['redirect', 'redirectRoute', 'redirectAction']
            );

            if ($reflection) {
                $redirectTo = $reflection->getAttributes(RedirectTo::class);

                // A null URI stops an inherited $redirect from outranking a nearer route attribute.
                $config['redirect'] = $redirectTo !== [] ? $redirectTo[0]->newInstance()->url : null;

                $redirectToRoute = $reflection->getAttributes(RedirectToRoute::class);

                if ($redirectToRoute !== []) {
                    $config['redirectRoute'] = $redirectToRoute[0]->newInstance()->route;
                }
            }

            // @phpstan-ignore hypervel.staticStateMutation (per-class attribute metadata, the same for every request and bounded by the form request classes)
            static::$attributeConfiguration[$class] = $config;
        }

        $config = static::$attributeConfiguration[$class];

        if (isset($config['stopOnFirstFailure'])) {
            $this->stopOnFirstFailure = true;
        }

        if (isset($config['errorBag'])) {
            $this->errorBag = $config['errorBag'];
        }

        if (array_key_exists('redirect', $config)) {
            $this->redirect = $config['redirect'];
        }

        if (isset($config['redirectRoute'])) {
            $this->redirectRoute = $config['redirectRoute'];
        }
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
        $config = static::$attributeConfiguration[static::class];

        return array_key_exists('failOnUnknownFields', $config)
            ? $config['failOnUnknownFields'] === true
            : static::$globalFailOnUnknownFields;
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

        throw (new $exception($validator))
            ->errorBag($this->errorBag)
            ->redirectTo($this->getRedirectUrl());
    }

    /**
     * Get the URL to redirect to on a validation error.
     */
    protected function getRedirectUrl(): string
    {
        $url = $this->redirector->getUrlGenerator();

        return match (true) {
            ! empty($this->redirect) => $url->to($this->redirect),
            ! empty($this->redirectRoute) => $url->route($this->redirectRoute),
            ! empty($this->redirectAction) => $url->action($this->redirectAction),
            default => $url->previous(),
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
     * Get the nearest class in the request's hierarchy that applies any of the given attributes.
     *
     * @param array<int, class-string> $attributes
     * @param array<int, string> $properties
     * @return null|ReflectionClass<FormRequest>
     */
    protected function nearestClassWithAttribute(array $attributes, array $properties = []): ?ReflectionClass
    {
        $reflection = new ReflectionClass($this);

        do {
            foreach ($attributes as $attribute) {
                if ($reflection->getAttributes($attribute) !== []) {
                    return $reflection;
                }
            }

            foreach ($properties as $property) {
                if ($reflection->hasProperty($property)
                    && $reflection->getProperty($property)->class === $reflection->name) {
                    return null;
                }
            }
        } while (($reflection = $reflection->getParentClass()) && $reflection->name !== self::class);

        return null;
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
        static::$attributeConfiguration = [];
        static::$globalFailOnUnknownFields = false;
    }
}
