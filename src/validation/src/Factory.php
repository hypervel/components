<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Translation\Translator;
use Hypervel\Contracts\Validation\Factory as FactoryContract;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Str;

use function call_user_func;
use function is_null;

class Factory implements FactoryContract
{
    /**
     * The Presence Verifier implementation.
     */
    protected ?PresenceVerifierInterface $verifier = null;

    /**
     * All of the custom validator extensions.
     *
     * @var array<string, Closure|string>
     */
    protected array $extensions = [];

    /**
     * All of the custom implicit validator extensions.
     *
     * @var array<string, Closure|string>
     */
    protected array $implicitExtensions = [];

    /**
     * All of the custom dependent validator extensions.
     *
     * @var array<string, Closure|string>
     */
    protected array $dependentExtensions = [];

    /**
     * All of the custom validator message replacers.
     *
     * @var array<string, Closure|string>
     */
    protected array $replacers = [];

    /**
     * All of the fallback messages for custom rules.
     *
     * @var array<string, string>
     */
    protected array $fallbackMessages = [];

    /**
     * Indicates that unvalidated array keys should be excluded, even if the parent array was validated.
     */
    protected bool $excludeUnvalidatedArrayKeys = true;

    /**
     * The Validator resolver instance.
     */
    protected ?Closure $resolver = null;

    /**
     * The callbacks used to resolve additional conditions for database presence queries.
     *
     * @var list<Closure(PresenceQuery): ?DatabaseConditions>
     */
    protected array $presenceConditionsResolvers = [];

    /**
     * Create a new Validator factory instance.
     *
     * @param Translator $translator the Translator implementation
     * @param null|Container $container the IoC container instance
     */
    public function __construct(
        protected Translator $translator,
        protected ?Container $container = null
    ) {
    }

    /**
     * Create a new Validator instance.
     */
    public function make(array $data, array $rules, array $messages = [], array $attributes = []): Validator
    {
        $validator = $this->resolve(
            $data,
            $rules,
            $messages,
            $attributes
        );

        // The presence verifier is responsible for checking the unique and exists data
        // for the validator. It is behind an interface so that multiple versions of
        // it may be written besides database. We'll inject it into the validator.
        if (! is_null($this->verifier)) {
            $validator->setPresenceVerifier($this->verifier);
        }

        if ($this->presenceConditionsResolvers !== []) {
            $validator->setPresenceConditionsResolvers($this->presenceConditionsResolvers);
        }

        // Next we'll set the IoC container instance of the validator, which is used to
        // resolve out class based validator extensions. If it is not set then these
        // types of extensions will not be possible on these validation instances.
        if (! is_null($this->container)) {
            $validator->setContainer($this->container);
        }

        $validator->excludeUnvalidatedArrayKeys = $this->excludeUnvalidatedArrayKeys;

        $this->addExtensions($validator);

        return $validator;
    }

    /**
     * Validate the given data against the provided rules.
     *
     * @throws ValidationException
     */
    public function validate(array $data, array $rules, array $messages = [], array $attributes = []): array
    {
        return $this->make($data, $rules, $messages, $attributes)->validate();
    }

    /**
     * Resolve a new Validator instance.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $rules
     * @param array<array-key, array<string, array<string, string>|string>|string> $messages
     * @param array<array-key, string> $attributes
     */
    protected function resolve(array $data, array $rules, array $messages, array $attributes): Validator
    {
        if (is_null($this->resolver)) {
            return new Validator($this->translator, $data, $rules, $messages, $attributes);
        }

        return call_user_func($this->resolver, $this->translator, $data, $rules, $messages, $attributes);
    }

    /**
     * Add the extensions to a validator instance.
     */
    protected function addExtensions(Validator $validator): void
    {
        $validator->addExtensions($this->extensions);

        // Next, we will add the implicit extensions, which are similar to the required
        // and accepted rule in that they're run even if the attributes aren't in an
        // array of data which is given to a validator instance via instantiation.
        $validator->addImplicitExtensions($this->implicitExtensions);

        $validator->addDependentExtensions($this->dependentExtensions);

        $validator->addReplacers($this->replacers);

        $validator->setFallbackMessages($this->fallbackMessages);
    }

    /**
     * Register a custom validator extension.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $rule, Closure|string $extension, ?string $message = null): void
    {
        $this->extensions[$rule] = $extension;

        if ($message) {
            $this->fallbackMessages[Str::snake($rule)] = $message;
        }
    }

    /**
     * Register a custom implicit validator extension.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function extendImplicit(string $rule, Closure|string $extension, ?string $message = null): void
    {
        $this->implicitExtensions[$rule] = $extension;

        if ($message) {
            $this->fallbackMessages[Str::snake($rule)] = $message;
        }
    }

    /**
     * Register a custom dependent validator extension.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function extendDependent(string $rule, Closure|string $extension, ?string $message = null): void
    {
        $this->dependentExtensions[$rule] = $extension;

        if ($message) {
            $this->fallbackMessages[Str::snake($rule)] = $message;
        }
    }

    /**
     * Register a custom validator message replacer.
     *
     * On the shared factory, the message replacer persists for the worker
     * lifetime and applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function replacer(string $rule, Closure|string $replacer): void
    {
        $this->replacers[$rule] = $replacer;
    }

    /**
     * Indicate that unvalidated array keys should be included in validated data when the parent array is validated.
     *
     * On the shared factory, the setting persists for the worker lifetime and
     * can change validated-data shape for validators built by concurrent requests.
     */
    #[BootOnly(whenShared: true)]
    public function includeUnvalidatedArrayKeys(): void
    {
        $this->excludeUnvalidatedArrayKeys = false;
    }

    /**
     * Indicate that unvalidated array keys should be excluded from the validated data, even if the parent array was validated.
     *
     * On the shared factory, the setting persists for the worker lifetime and
     * can change validated-data shape for validators built by concurrent requests.
     */
    #[BootOnly(whenShared: true)]
    public function excludeUnvalidatedArrayKeys(): void
    {
        $this->excludeUnvalidatedArrayKeys = true;
    }

    /**
     * Fake the DNS lookups performed by validation rules so they always succeed.
     *
     * The setting persists for the worker lifetime; failing to reset it through
     * Validator::flushState() can make later tests bypass real DNS validation.
     */
    #[TestsOnly]
    public function fakeDnsLookups(bool $value = true): void
    {
        Validator::fakeDnsLookups($value);
    }

    /**
     * Set the Validator instance resolver.
     *
     * On the shared factory, the resolver persists for the worker lifetime and
     * can change the Validator class used by concurrent builds.
     */
    #[BootOnly(whenShared: true)]
    public function resolver(Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * Get the Translator implementation.
     */
    public function getTranslator(): Translator
    {
        return $this->translator;
    }

    /**
     * Get the Presence Verifier implementation.
     */
    public function getPresenceVerifier(): ?PresenceVerifierInterface
    {
        return $this->verifier;
    }

    /**
     * Set the Presence Verifier implementation.
     *
     * On the shared factory, the verifier persists for the worker lifetime and
     * can route concurrent exists and unique checks through the wrong verifier.
     */
    #[BootOnly(whenShared: true)]
    public function setPresenceVerifier(PresenceVerifierInterface $presenceVerifier): void
    {
        $this->verifier = $presenceVerifier;
    }

    /**
     * Register a callback used to resolve additional conditions for database presence queries.
     *
     * Applies when the validator uses DatabasePresenceVerifier or one of its subclasses.
     * Callbacks run in registration order and their non-null results are prepended to the
     * rule's own conditions. On the shared factory, registrations persist for the worker
     * lifetime and apply to validators built by every concurrent request.
     *
     * @param Closure(PresenceQuery): ?DatabaseConditions $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolvePresenceConditionsUsing(Closure $resolver): void
    {
        $this->presenceConditionsResolvers[] = $resolver;
    }

    /**
     * Get the container instance used by the validation factory.
     */
    public function getContainer(): ?Container
    {
        return $this->container;
    }

    /**
     * Set the container instance used by the validation factory.
     *
     * Swaps the container on the singleton validation Factory; per-request use
     * races across coroutines and breaks every concurrent validator build.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        return $this;
    }
}
