<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Closure;
use Exception;
use Hypervel\Container\Attributes\Bind;
use Hypervel\Container\Attributes\BindWhen;
use Hypervel\Container\Attributes\Scoped;
use Hypervel\Container\Attributes\Singleton;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Container\CircularDependencyException;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Container\ContextualAttribute;
use Hypervel\Contracts\Container\ContextualBindingBuilder as ContextualBindingBuilderContract;
use Hypervel\Contracts\Container\ExecutionScopedAttribute;
use Hypervel\Contracts\Container\SelfBuilding;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Traits\ReflectsClosures;
use InvalidArgumentException;
use LogicException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionParameter;
use Swoole\Coroutine as SwooleCoroutine;
use Throwable;
use TypeError;

use function array_all;
use function array_find;
use function array_key_exists;
use function array_last;
use function array_map;
use function array_merge;
use function array_pop;
use function array_values;
use function assert;
use function call_user_func;
use function class_exists;
use function count;
use function end;
use function explode;
use function implode;
use function in_array;
use function interface_exists;
use function is_a;
use function is_array;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function is_subclass_of;
use function method_exists;
use function spl_object_id;
use function str_contains;
use function strcasecmp;
use function trait_exists;

class Container implements ContainerContract
{
    use ReflectsClosures;

    /**
     * Maximum resolution depth before assuming a circular dependency.
     *
     * Safety net for indirect cycles (e.g., through interfaces) where the
     * abstract names differ from the concretes pushed by build(), making
     * the direct in_array check insufficient.
     */
    protected const int MAX_RESOLUTION_DEPTH = 500;

    /**
     * @var array<string, string> guidance for targets the application deliberately leaves unbound
     */
    protected const array RESOLUTION_HINTS = [];

    /**
     * The current globally available container (if any).
     */
    protected static ?self $instance = null;

    /**
     * The number of context key prefixes given to containers in this worker.
     *
     * It is never reset, so no container reuses another container's prefix.
     */
    protected static int $contextKeyPrefixCount = 0;

    /**
     * An array of the types that have been resolved.
     *
     * @var bool[]
     */
    protected array $resolved = [];

    /**
     * The container's bindings.
     *
     * @var array<string, array{concrete: Closure, shared: bool}>
     */
    protected array $bindings = [];

    /**
     * The class each abstract is bound to, for the bindings registered with a class name.
     *
     * @var array<string, string>
     */
    protected array $boundConcretes = [];

    /**
     * The container's method bindings.
     *
     * @var Closure[]
     */
    protected array $methodBindings = [];

    /**
     * The container's shared instances.
     *
     * @var array<string, mixed>
     */
    protected array $instances = [];

    /**
     * Auto-singletoned instances for unbound concrete classes.
     *
     * Stored separately from $instances so that bound() doesn't report
     * auto-singletoned classes as explicitly registered. This prevents
     * resolveClass() from skipping default values for optional typed
     * parameters when the class was only implicitly cached.
     *
     * @var object[]
     */
    protected array $autoSingletons = [];

    /**
     * Resolved worker-shared instances, keyed by the name they were requested under.
     *
     * make() and get() return these without entering resolve(). An entry
     * is recorded only where resolve() returns an existing instance, and anything that can change what
     * a name resolves to clears them all. A null entry is a name that has to go through resolve() every time.
     * Known cost: a lookup this map cannot serve, such as a scoped or bound service, pays for one failed check.
     *
     * @var array<string, mixed>
     */
    protected array $sharedInstances = [];

    /**
     * The concrete each name builds fresh on every call, keyed by the kind of call and the name.
     *
     * A bind() closure, a build with parameters and an unbound Transient class are never answered from a
     * cache. An entry is recorded when a resolution ends with nothing cached, and resolve() then goes straight
     * to the build for that kind of call (with or without parameters, with or without events) without asking
     * the lifetime questions again. False is a name that has to take every step.
     * Known cost: a lookup this map cannot serve, such as a resolved singleton that a before-resolving
     * callback sends through resolve() on every call, pays for one failed check.
     *
     * @var array<int, array<string, Closure|false|string>>
     */
    protected array $freshBuilds = [];

    /**
     * Whether a typed resolving or after-resolving callback applies, keyed by the resolved name and the class of its value.
     *
     * @var array<string, array<string, bool>>
     */
    protected array $resolvingCallbackMatches = [];

    /**
     * The number of times the remembered resolutions have been forgotten.
     *
     * A resolution that started before the latest change records nothing: the code it ran may have made that change.
     */
    protected int $resolutionRevision = 0;

    /**
     * Whether this container's class inherits every method the remembered resolutions skip.
     *
     * A container class that customizes one of them keeps calling it on every resolution.
     */
    protected ?bool $usesDefaultResolution = null;

    /**
     * Cacheable first resolutions currently owned by a coroutine.
     *
     * @var array<string, SharedResolution>
     */
    protected array $sharedResolutions = [];

    /**
     * The abstract names registered as scoped bindings.
     *
     * Used by isScoped() to determine whether a resolved instance should be
     * stored in coroutine-local Context instead of process-global $instances,
     * and by forgetScopedInstances() to know which Context keys to destroy.
     *
     * Keyed by abstract name for O(1) lookup in isScoped().
     *
     * @var array<string, true>
     */
    protected array $scopedInstances = [];

    /**
     * The prefix of this container's coroutine context keys.
     *
     * Scoped instances and resolution state live in coroutine context, which
     * every container shares, so each container keys them with its own prefix.
     */
    protected ?string $contextKeyPrefix = null;

    /**
     * This container's coroutine context key for its resolution state.
     */
    protected ?string $resolutionStateContextKey = null;

    /**
     * This container's coroutine context key for each scoped abstract it has resolved.
     *
     * @var array<string, string>
     */
    protected array $scopedContextKeys = [];

    /**
     * The registered type aliases.
     *
     * @var string[]
     */
    protected array $aliases = [];

    /**
     * The registered aliases keyed by the abstract name.
     *
     * @var array<string, array<int, string>>
     */
    protected array $abstractAliases = [];

    /**
     * The extension closures for services.
     *
     * @var array<string, list<Closure>>
     */
    protected array $extenders = [];

    /**
     * All of the registered tags.
     *
     * @var array<string, list<string>>
     */
    protected array $tags = [];

    /**
     * The contextual binding map.
     *
     * Register bindings through when() or addContextualBinding() so cached lookups are invalidated.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $contextual = [];

    /**
     * Canonical names with a contextual binding for at least one consumer.
     *
     * @var null|array<string, true>
     */
    protected ?array $contextualTargets = null;

    /**
     * The contextual attribute handlers.
     *
     * @var array<string, Closure>
     */
    public array $contextualAttributes = [];

    /**
     * Whether an abstract class has already had its attributes checked for bindings.
     *
     * @var array<class-string, true>
     */
    protected array $checkedForAttributeBindings = [];

    /**
     * Whether a class has already been checked for Singleton or Scoped attributes.
     *
     * @var array<class-string, null|"scoped"|"singleton">
     */
    protected array $checkedForSingletonOrScopedAttributes = [];

    /**
     * All of the registered rebound callbacks.
     *
     * @var array<string, list<Closure>>
     */
    protected array $reboundCallbacks = [];

    /**
     * All of the global before resolving callbacks.
     *
     * @var Closure[]
     */
    protected array $globalBeforeResolvingCallbacks = [];

    /**
     * All of the global resolving callbacks.
     *
     * @var Closure[]
     */
    protected array $globalResolvingCallbacks = [];

    /**
     * All of the global after resolving callbacks.
     *
     * @var Closure[]
     */
    protected array $globalAfterResolvingCallbacks = [];

    /**
     * All of the before resolving callbacks by class type.
     *
     * @var array<string, list<Closure>>
     */
    protected array $beforeResolvingCallbacks = [];

    /**
     * The before resolving callback types that apply to each abstract.
     *
     * @var array<string, list<string>>
     */
    protected array $beforeResolvingTypes = [];

    /**
     * All of the resolving callbacks by class type.
     *
     * @var array<string, list<Closure>>
     */
    protected array $resolvingCallbacks = [];

    /**
     * All of the after resolving callbacks by class type.
     *
     * @var array<string, list<Closure>>
     */
    protected array $afterResolvingCallbacks = [];

    /**
     * All of the after resolving attribute callbacks by class type.
     *
     * @var array<string, list<Closure>>
     */
    protected array $afterResolvingAttributeCallbacks = [];

    /**
     * The callback used to determine the container's environment.
     *
     * @var null|(callable(array<int, string>|string): (bool|string))
     */
    protected $environmentResolver;

    /**
     * Cache of computed build recipes.
     *
     * Stores the result of constructor analysis per class, keyed by class name.
     * Persists for the worker lifetime (static), avoiding repeated reflection.
     * Cleared in flush() for test isolation.
     *
     * @var array<string, BuildRecipe>
     */
    protected static array $buildRecipes = [];

    /**
     * Define a contextual binding.
     *
     * Contextual bindings persist on the worker-lifetime container; runtime use
     * races across coroutines and changes resolution for every later build.
     * Marked here because applications reach addContextualBinding() through
     * when()->needs()->give().
     */
    #[BootOnly(whenShared: true)]
    public function when(string|array $concrete): ContextualBindingBuilderContract
    {
        $aliases = [];

        foreach (Util::arrayWrap($concrete) as $c) {
            $aliases[] = $this->getAlias($c);
        }

        return new ContextualBindingBuilder($this, $aliases);
    }

    /**
     * Define a contextual binding based on an attribute.
     *
     * Attribute handlers persist on the worker-lifetime container; runtime use
     * races across coroutines and changes resolution for every subsequent build.
     */
    #[BootOnly(whenShared: true)]
    public function whenHasAttribute(string $attribute, Closure $handler): void
    {
        $this->contextualAttributes[$attribute] = $handler;
    }

    /**
     * Determine if the given abstract type has been bound.
     */
    public function bound(string $abstract): bool
    {
        return isset($this->bindings[$abstract])
               || array_key_exists($abstract, $this->instances)
               || $this->isAlias($abstract);
    }

    public function has(string $id): bool
    {
        return $this->bound($id);
    }

    /**
     * Determine whether a binding takes precedence over a parameter's default value.
     *
     * @internal
     */
    public function hasBindingFor(string $abstract): bool
    {
        return $this->bound($abstract)
            || (($this->contextual !== [] || $this->usesDefaultResolution !== true)
                && $this->getContextualConcrete($abstract) !== null);
    }

    /**
     * Determine if the given abstract type has been resolved.
     */
    public function resolved(string $abstract): bool
    {
        if ($this->isAlias($abstract)) {
            $abstract = $this->getAlias($abstract);
        }

        return isset($this->resolved[$abstract])
               || array_key_exists($abstract, $this->instances);
    }

    /**
     * Determine if a given type is shared.
     */
    public function isShared(string $abstract): bool
    {
        if ($this->isExplicitlyShared($abstract)) {
            return true;
        }

        // The default explicit lifetime check already ruled out both class attributes.
        if (isset($this->bindings[$abstract])
            || ! class_exists($abstract)
            || ($this->usesDefaultResolution !== true && $this->getScopedType($abstract) !== null)
            || ! $this->getBuildRecipe($abstract)->executionScoped
        ) {
            return false;
        }

        $this->scopedInstances[$abstract] = true;

        return true;
    }

    /**
     * Determine if a given type has an explicit shared lifetime.
     */
    protected function isExplicitlyShared(string $abstract): bool
    {
        if (array_key_exists($abstract, $this->instances)) {
            return true;
        }

        if (isset($this->bindings[$abstract])) {
            return $this->bindings[$abstract]['shared'] === true;
        }

        if (! class_exists($abstract)) {
            return false;
        }

        $scopedType = $this->getScopedType($abstract);

        if ($scopedType === 'scoped') {
            $this->scopedInstances[$abstract] = true;
        }

        return $scopedType !== null;
    }

    /**
     * Determine if a given abstract is a scoped binding.
     */
    public function isScoped(string $abstract): bool
    {
        // Internal resolution usually supplies an already canonical name.
        if (isset($this->aliases[$abstract])) {
            $abstract = $this->getAlias($abstract);
        }

        if (isset($this->scopedInstances[$abstract])) {
            return true;
        }

        if (isset($this->bindings[$abstract]) || ! class_exists($abstract)) {
            return false;
        }

        $scopedType = $this->getScopedType($abstract);

        if ($scopedType === 'scoped'
            || ($scopedType === null && $this->getBuildRecipe($abstract)->executionScoped)
        ) {
            $this->scopedInstances[$abstract] = true;

            return true;
        }

        return false;
    }

    /**
     * Determine if the object is a resolved scoped instance in this coroutine.
     */
    public function isScopedInstance(mixed $instance): bool
    {
        if (! is_object($instance)) {
            return false;
        }

        foreach ($this->scopedInstances as $abstract => $_) {
            if (CoroutineContext::get($this->contextKey('scoped.' . $abstract)) === $instance) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a scoped binding has already been resolved in this coroutine.
     *
     * Scoped instances live in coroutine-local context, so this is false at the
     * start of every request even for a binding resolved many times before.
     * Callers that would only inspect an instance can use this to avoid paying
     * for a full resolution — and the construction it implies — when nothing in
     * the request asked for one.
     *
     * Only the scoped resolution path writes this context key, so its presence
     * already implies the binding is scoped; singletons, auto-singletons and
     * transient bindings never produce one. An instance() registration that
     * replaced a scoped binding also counts: it supersedes the scoped lifetime
     * during resolution — tests swap scoped services this way — so an existing
     * instance must be reported as resolved rather than skipped.
     */
    public function resolvedScoped(string $abstract): bool
    {
        $abstract = $this->getAlias($abstract);

        return CoroutineContext::has($this->scopedContextKeys[$abstract] ?? $this->contextKey('scoped.' . $abstract))
            || (array_key_exists($abstract, $this->instances) && $this->isScoped($abstract));
    }

    /**
     * Determine if the container holds a worker-shared instance for the given type.
     */
    public function resolvedShared(string $abstract): bool
    {
        $abstract = $this->getAlias($abstract);

        return array_key_exists($abstract, $this->instances)
            || isset($this->autoSingletons[$abstract]);
    }

    /**
     * Determine whether the caller can reuse this result until the resolution revision changes.
     *
     * @internal
     */
    public function canReuseSharedInstance(string $abstract, object $instance): bool
    {
        // The first build publishes the instance before make() has remembered a shortcut.
        if (! array_key_exists($abstract, $this->sharedInstances)) {
            $name = $this->getAlias($abstract);

            if (($this->instances[$name] ?? $this->autoSingletons[$name] ?? null) !== $instance) {
                return false;
            }

            $this->rememberSharedInstance($abstract, $name, $instance);
        }

        return ($this->sharedInstances[$abstract] ?? null) === $instance;
    }

    /**
     * Get the revision of the container's remembered resolutions.
     *
     * @internal
     */
    public function resolutionRevision(): int
    {
        return $this->resolutionRevision;
    }

    /**
     * Determine if a ReflectionClass has scoping attributes applied.
     *
     * @param class-string|ReflectionClass<object> $reflection
     * @return null|"scoped"|"singleton"
     */
    protected function getScopedType(ReflectionClass|string $reflection): ?string
    {
        $className = $reflection instanceof ReflectionClass
            ? $reflection->getName()
            : $reflection;

        if (array_key_exists($className, $this->checkedForSingletonOrScopedAttributes)) {
            return $this->checkedForSingletonOrScopedAttributes[$className];
        }

        try {
            $reflection = $reflection instanceof ReflectionClass
                ? $reflection
                : ClassMetadataCache::reflectClass($reflection);
        } catch (ReflectionException) {
            return null;
        }

        $type = null;

        if (! empty($reflection->getAttributes(Singleton::class))) {
            $type = 'singleton';
        } elseif (! empty($reflection->getAttributes(Scoped::class))) {
            $type = 'scoped';
        }

        return $this->checkedForSingletonOrScopedAttributes[$className] = $type;
    }

    /**
     * Determine if a given string is an alias.
     */
    public function isAlias(string $name): bool
    {
        return isset($this->aliases[$name]);
    }

    /**
     * Register a binding with the container.
     *
     * Bindings persist on the worker-lifetime container; runtime use races
     * across coroutines and changes resolution for every subsequent request.
     *
     * @throws TypeError
     * @throws ReflectionException
     */
    #[BootOnly(whenShared: true)]
    public function bind(Closure|string $abstract, Closure|string|null $concrete = null, bool $shared = false): void
    {
        if ($abstract instanceof Closure) {
            $this->bindBasedOnClosureReturnTypes(
                $abstract,
                $concrete,
                $shared,
            );

            return;
        }

        $this->registerBinding($abstract, $concrete, $shared, scoped: false);
    }

    /**
     * Register one binding and its lifecycle.
     */
    protected function registerBinding(string $abstract, Closure|string|null $concrete, bool $shared, bool $scoped): void
    {
        $this->dropStaleInstances($abstract);

        if ($scoped) {
            $this->scopedInstances[$abstract] = true;
        } else {
            unset($this->scopedInstances[$abstract]);
        }

        // If no concrete type was given, we will simply set the concrete type to the
        // abstract type. After that, the concrete type to be registered as shared
        // without being forced to state their classes in both of the parameters.
        $concrete ??= $abstract;

        // If the factory is not a Closure, it means it is just a class name which is
        // bound into this container to the abstract type and we will just wrap it
        // up inside its own Closure to give us more convenience when extending.
        if ($concrete instanceof Closure) {
            unset($this->boundConcretes[$abstract]);
        } else {
            $this->boundConcretes[$abstract] = $concrete;
            $concrete = $this->getClosure($abstract, $concrete);
        }

        $this->bindings[$abstract] = ['concrete' => $concrete, 'shared' => $shared];

        // If the abstract type was already resolved in this container we'll fire the
        // rebound listener so that any objects which have already gotten resolved
        // can have their copy of the object updated via the listener callbacks.
        if ($this->resolved($abstract)) {
            $this->rebound($abstract);
        }
    }

    /**
     * Get the Closure to be used when building a type.
     */
    protected function getClosure(string $abstract, string $concrete): Closure
    {
        return static function ($container, $parameters = []) use ($abstract, $concrete) {
            // A build with parameters is never kept, so only the instance a singleton keeps is checked.
            if ($parameters === []
                && ($container->bindings[$abstract]['shared'] ?? false)
                && ! isset($container->scopedInstances[$abstract])
            ) {
                $container->ensureSingletonConcreteIsWorkerShared($abstract, $concrete);
            }

            if ($abstract === $concrete) {
                return $container->buildForResolution(
                    $concrete,
                    $container->getOrCreateResolutionState(),
                );
            }

            return $container->resolve(
                $concrete,
                $parameters,
                raiseEvents: false
            );
        };
    }

    /**
     * Ensure the class behind a singleton binding can be kept for the lifetime of the worker.
     *
     * @throws BindingResolutionException
     */
    protected function ensureSingletonConcreteIsWorkerShared(string $abstract, string $concrete): void
    {
        if ($abstract !== $concrete && $this->resolvesScopedInstance($concrete)) {
            throw new BindingResolutionException(
                "[{$abstract}] is registered as a singleton, but its concrete [{$concrete}] is scoped to one request or job. "
                . "Register [{$abstract}] with scoped() instead."
            );
        }

        // Anything registered for the concrete builds it under that registration's own rules.
        if ($abstract === $concrete || ! $this->bound($concrete)) {
            $this->ensureNoExecutionScopedDependencies($concrete);
        }
    }

    /**
     * Ensure a class kept for the lifetime of the worker takes no constructor dependency scoped to one execution.
     *
     * A worker-shared object that holds a scoped object keeps the first request's
     * copy and hands it to every later request.
     *
     * @throws BindingResolutionException
     */
    protected function ensureNoExecutionScopedDependencies(string $concrete): void
    {
        // A name that is not a class fails in the build with the usual error.
        if (! class_exists($concrete)) {
            return;
        }

        $recipe = $this->getBuildRecipe($concrete);

        if (! $recipe->isInstantiable || $recipe->selfBuilding || $recipe->parameters === []) {
            return;
        }

        $scopedParameter = $recipe->executionScopedParameter;

        if ($scopedParameter === null) {
            // Contextual bindings are looked up for the class at the top of the build stack.
            $resolutionState = $this->getOrCreateResolutionState();
            $resolutionState->buildStack[] = $concrete;

            try {
                $scopedParameter = array_find(
                    $recipe->parameters,
                    fn (ParameterRecipe $parameter): bool => $this->resolvesScopedClass($parameter),
                )?->name;
            } finally {
                array_pop($resolutionState->buildStack);
            }
        }

        if ($scopedParameter !== null) {
            throw new BindingResolutionException(
                "[{$concrete}] is shared for the lifetime of the worker, but its constructor parameter [\${$scopedParameter}] is scoped to one request or job. "
                . "Mark [{$concrete}] with #[Scoped], register it with scoped(), or resolve the dependency when it is used."
            );
        }
    }

    /**
     * Determine whether a class-typed constructor parameter resolves to a scoped instance.
     */
    protected function resolvesScopedClass(ParameterRecipe $parameter): bool
    {
        // A contextual attribute supplies the value itself, and the build recipe has already classified it.
        if ($parameter->className === null || $parameter->contextualAttribute !== null) {
            return false;
        }

        $abstract = $this->getAlias($parameter->className);
        $given = $this->getContextualConcrete($abstract);

        // A contextual class is resolved by name. A closure or an array supplies its own values.
        if ($given !== null) {
            return is_string($given) && $this->resolvesScopedInstance($given);
        }

        if (array_key_exists($abstract, $this->instances)
            || ($parameter->hasDefault && ! $this->bound($parameter->className))
        ) {
            return false;
        }

        // A bind() to a class name keeps that class's own lifetime. An interface bound by its
        // attributes is registered as scoped only once it is first resolved.
        return $this->isScoped($abstract)
            || (isset($this->boundConcretes[$abstract])
                && ! $this->bindings[$abstract]['shared']
                && $this->resolvesScopedInstance($this->boundConcretes[$abstract]))
            || (! isset($this->bindings[$abstract])
                && interface_exists($abstract)
                && $this->getScopedType($abstract) === 'scoped');
    }

    /**
     * Check a concrete's lifetime after accounting for an explicit instance replacement.
     */
    private function resolvesScopedInstance(string $concrete): bool
    {
        $abstract = $this->getAlias($concrete);

        return ! array_key_exists($abstract, $this->instances) && $this->isScoped($abstract);
    }

    /**
     * Reject a scoped dependency reached indirectly during construction.
     */
    private function rejectScopedDependency(string $service, string $dependency): never
    {
        throw new BindingResolutionException(
            "[{$service}] is shared for the lifetime of the worker, but [{$dependency}] is scoped to one request or job. "
            . "Register [{$service}] with scoped() or resolve the dependency when it is used."
        );
    }

    /**
     * Determine if the container has a method binding.
     */
    public function hasMethodBinding(string $method): bool
    {
        return isset($this->methodBindings[$method]);
    }

    /**
     * Bind a callback to resolve with Container::call.
     *
     * Method bindings persist on the worker-lifetime container and affect
     * every subsequent Container::call() for the bound method.
     */
    #[BootOnly(whenShared: true)]
    public function bindMethod(array|string $method, Closure $callback): void
    {
        $this->methodBindings[$this->parseBindMethod($method)] = $callback;
    }

    /**
     * Get the method to be bound in class@method format.
     *
     * @param array{string, string}|string $method
     */
    protected function parseBindMethod(array|string $method): string
    {
        if (is_array($method)) {
            return $method[0] . '@' . $method[1];
        }

        return $method;
    }

    /**
     * Get the method binding for the given method.
     */
    public function callMethodBinding(string $method, mixed $instance): mixed
    {
        return $this->methodBindings[$method]($instance, $this);
    }

    /**
     * Add a contextual binding to the container.
     *
     * Contextual bindings persist on the worker-lifetime container; runtime use
     * races across coroutines and changes dependency resolution for every
     * subsequent build of the concrete.
     */
    #[BootOnly(whenShared: true)]
    public function addContextualBinding(string $concrete, string $abstract, mixed $implementation): void
    {
        $this->forgetRememberedResolutions();

        $this->contextual[$concrete][$this->getAlias($abstract)] = $implementation;
    }

    /**
     * Register a binding if it hasn't already been registered.
     *
     * Conditional bindings mutate the worker-lifetime container for every
     * subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function bindIf(Closure|string $abstract, Closure|string|null $concrete = null, bool $shared = false): void
    {
        if ($abstract instanceof Closure) {
            $this->bindBasedOnClosureReturnTypes(
                $abstract,
                $concrete,
                $shared,
                onlyIfUnbound: true,
            );

            return;
        }

        if (! $this->bound($abstract)) {
            $this->bind($abstract, $concrete, $shared);
        }
    }

    /**
     * Register a shared binding in the container.
     *
     * Singleton bindings persist on the worker-lifetime container; runtime
     * use races across coroutines and changes shared resolution for every
     * subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function singleton(Closure|string $abstract, Closure|string|null $concrete = null): void
    {
        $this->bind($abstract, $concrete, true);
    }

    /**
     * Register a shared binding if it hasn't already been registered.
     *
     * Conditional singleton bindings mutate the worker-lifetime container
     * for every subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function singletonIf(Closure|string $abstract, Closure|string|null $concrete = null): void
    {
        $this->bindIf($abstract, $concrete, true);
    }

    /**
     * Register a scoped binding in the container.
     *
     * Scoped binding definitions persist on the worker-lifetime container;
     * only their resolved instances are coroutine-scoped.
     */
    #[BootOnly(whenShared: true)]
    public function scoped(Closure|string $abstract, Closure|string|null $concrete = null): void
    {
        if ($abstract instanceof Closure) {
            $this->bindBasedOnClosureReturnTypes($abstract, $concrete, shared: true, scoped: true);

            return;
        }

        $this->registerBinding($abstract, $concrete, shared: true, scoped: true);
    }

    /**
     * Register a scoped binding if it hasn't already been registered.
     *
     * Conditional scoped bindings mutate the worker-lifetime container
     * for every subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function scopedIf(Closure|string $abstract, Closure|string|null $concrete = null): void
    {
        if ($abstract instanceof Closure) {
            $this->bindBasedOnClosureReturnTypes(
                $abstract,
                $concrete,
                shared: true,
                scoped: true,
                onlyIfUnbound: true,
            );

            return;
        }

        if (! $this->bound($abstract)) {
            $this->scoped($abstract, $concrete);
        }
    }

    /**
     * Register a binding with the container based on the given Closure's return types.
     */
    protected function bindBasedOnClosureReturnTypes(
        Closure $abstract,
        Closure|string|null $concrete = null,
        bool $shared = false,
        bool $scoped = false,
        bool $onlyIfUnbound = false,
    ): void {
        $abstracts = $this->closureReturnTypes($abstract);

        $concrete = $abstract;

        foreach ($abstracts as $abstract) {
            if ($onlyIfUnbound && $this->bound($abstract)) {
                continue;
            }

            $this->registerBinding($abstract, $concrete, $shared, $scoped);
        }
    }

    /**
     * "Extend" an abstract type in the container.
     *
     * The extender persists in the container's $extenders array for the worker
     * lifetime and runs on every subsequent resolution of $abstract.
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $abstract, Closure $closure): void
    {
        $abstract = $this->getAlias($abstract);

        if (array_key_exists($abstract, $this->instances) || isset($this->autoSingletons[$abstract])) {
            $state = $this->getOrCreateResolutionState();
            $previous = $state->workerBuild;
            $state->workerBuild = $workerBuild = new WorkerServiceBuild($abstract, $previous);

            try {
                if (array_key_exists($abstract, $this->instances)) {
                    $this->instances[$abstract] = $closure($this->instances[$abstract], $this);
                } else {
                    $this->autoSingletons[$abstract] = $closure($this->autoSingletons[$abstract], $this);
                }
            } finally {
                $workerBuild->service = null;
                $state->workerBuild = $previous;
            }

            // Forgotten once the extender has run: it may have looked the service up.
            $this->forgetRememberedResolutions();
            $this->rebound($abstract);
        } elseif ($this->isScoped($abstract)
            && ($instance = CoroutineContext::get($this->contextKey('scoped.' . $abstract))) !== null
        ) {
            // Apply the extender to the current cached scoped instance immediately.
            // Also queue it in $this->extenders for future resolutions — unlike singletons
            // (which persist for the worker lifetime), scoped instances are destroyed each
            // request by forgetScopedInstances() and must re-apply extenders on rebuild.
            CoroutineContext::set($this->contextKey('scoped.' . $abstract), $closure($instance, $this));

            $this->extenders[$abstract][] = $closure;
            $this->forgetRememberedResolutions();

            $this->rebound($abstract);
        } else {
            $this->extenders[$abstract][] = $closure;
            $this->forgetRememberedResolutions();

            if ($this->resolved($abstract)) {
                $this->rebound($abstract);
            }
        }
    }

    /**
     * Register an existing instance as shared in the container.
     *
     * Replaces a worker-lifetime shared instance; runtime use races across
     * coroutines and changes the object returned to every subsequent
     * resolver.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function instance(string $abstract, mixed $instance): mixed
    {
        $this->removeAbstractAlias($abstract);

        $isBound = $this->bound($abstract);

        unset($this->aliases[$abstract]);

        $this->forgetCachedInstances($abstract);

        // We'll check to determine if this type has been bound before, and if it has
        // we will fire the rebound callbacks registered with the container and it
        // can be updated with consuming classes that have gotten resolved here.
        $this->instances[$abstract] = $instance;

        if ($isBound) {
            $this->rebound($abstract);
        }

        return $instance;
    }

    /**
     * Remove an alias from the contextual binding alias cache.
     */
    protected function removeAbstractAlias(string $searched): void
    {
        if (! isset($this->aliases[$searched])) {
            return;
        }

        $abstract = $this->aliases[$searched];

        foreach ($this->abstractAliases[$abstract] as $index => $alias) {
            if ($alias === $searched) {
                unset($this->abstractAliases[$abstract][$index]);

                if ($this->abstractAliases[$abstract] === []) {
                    unset($this->abstractAliases[$abstract]);
                }

                return;
            }
        }
    }

    /**
     * Assign a set of tags to a given binding.
     *
     * Tags persist on the worker-lifetime container and affect every subsequent
     * tagged() resolution.
     */
    #[BootOnly(whenShared: true)]
    public function tag(array|string $abstracts, array|string $tags, string ...$moreTags): void
    {
        $tags = is_array($tags) ? $tags : [$tags, ...$moreTags];

        foreach ($tags as $tag) {
            $this->tags[$tag] ??= [];

            foreach ((array) $abstracts as $abstract) {
                $this->tags[$tag][] = $abstract;
            }
        }
    }

    /**
     * Resolve all of the bindings for a given tag.
     */
    public function tagged(string $tag): iterable
    {
        if (! isset($this->tags[$tag])) {
            return [];
        }

        return new RewindableGenerator(function () use ($tag) {
            foreach ($this->tags[$tag] as $abstract) {
                yield $this->make($abstract);
            }
        }, count($this->tags[$tag]));
    }

    /**
     * Alias a type to a different name.
     *
     * Aliases persist on the worker-lifetime container; runtime use races
     * across coroutines and changes resolution for every subsequent request.
     *
     * @throws LogicException
     */
    #[BootOnly(whenShared: true)]
    public function alias(string $abstract, string $alias): void
    {
        if ($alias === $abstract) {
            throw new LogicException("[{$abstract}] is aliased to itself.");
        }

        $target = $abstract;

        while ($target !== $alias && isset($this->aliases[$target])) {
            $target = $this->aliases[$target];
        }

        if ($target === $alias) {
            throw new LogicException("Alias [{$alias}] would create a circular alias chain.");
        }

        $this->removeAbstractAlias($alias);

        $this->forgetRememberedResolutions();
        $this->aliases[$alias] = $abstract;

        $this->abstractAliases[$abstract][] = $alias;
    }

    /**
     * Bind a new callback to an abstract's rebind event.
     *
     * Rebinding callbacks persist on the worker-lifetime container and run
     * whenever the abstract is rebound later in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function rebinding(string $abstract, Closure $callback): mixed
    {
        $this->reboundCallbacks[$abstract = $this->getAlias($abstract)][] = $callback;

        if ($this->bound($abstract)) {
            return $this->make($abstract);
        }

        return null;
    }

    /**
     * Refresh an instance on the given target and method.
     *
     * Registers a rebinding callback on the worker-lifetime container;
     * runtime use leaks the callback across later rebindings.
     */
    #[BootOnly(whenShared: true)]
    public function refresh(string $abstract, mixed $target, string $method): mixed
    {
        return $this->rebinding($abstract, static function ($app, $instance) use ($target, $method) {
            $target->{$method}($instance);
        });
    }

    /**
     * Fire the "rebound" callbacks for the given abstract type.
     */
    protected function rebound(string $abstract): void
    {
        if (! $callbacks = $this->getReboundCallbacks($abstract)) {
            return;
        }

        $instance = $this->make($abstract);

        foreach ($callbacks as $callback) {
            $callback($this, $instance);
        }
    }

    /**
     * Get the rebound callbacks for a given type.
     *
     * @return list<Closure>
     */
    protected function getReboundCallbacks(string $abstract): array
    {
        return $this->reboundCallbacks[$abstract] ?? [];
    }

    /**
     * Wrap the given closure such that its dependencies will be injected when executed.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function wrap(Closure $callback, array $parameters = []): Closure
    {
        return fn () => $this->call($callback, $parameters);
    }

    /**
     * Call the given Closure / class@method and inject its dependencies.
     *
     * @throws InvalidArgumentException
     */
    public function call(callable|string $callback, array $parameters = [], ?string $defaultMethod = null): mixed
    {
        $reflection = null;

        if ($callback instanceof Closure && $defaultMethod === null) {
            $reflection = new ReflectionFunction($callback);

            // Anonymous closures never contribute their scope class to contextual bindings.
            if ($reflection->isAnonymous()) {
                // Even optional typed parameters can receive a bound dependency.
                if ($parameters === [] && $reflection->getNumberOfParameters() === 0) {
                    return $callback();
                }

                return BoundMethod::call($this, $callback, $parameters, null, $reflection);
            }

            // Inherited methods use the called class's contextual bindings.
            $className = $reflection->getClosureCalledClass()?->name;
        } else {
            $className = $this->getClassForCallable($callback);
        }

        if (! $className) {
            return BoundMethod::call($this, $callback, $parameters, $defaultMethod, $reflection);
        }

        // In A → B → A the inner call needs A's bindings again, even though A is already on the stack.
        $resolutionState = $this->getOrCreateResolutionState();
        if (end($resolutionState->buildStack) === $className) {
            return BoundMethod::call($this, $callback, $parameters, $defaultMethod, $reflection);
        }

        $resolutionState->buildStack[] = $className;

        try {
            return BoundMethod::call($this, $callback, $parameters, $defaultMethod, $reflection);
        } finally {
            array_pop($resolutionState->buildStack);
        }
    }

    /**
     * Get the class name for the given callback, if one can be determined.
     *
     * Direct closures are handled in call(), but scheduled callbacks can
     * also pass a closure as an array callable.
     */
    protected function getClassForCallable(callable|string $callback): string|false
    {
        if (is_array($callback)) {
            if (is_string($callback[0])) {
                return $callback[0];
            }

            if ($callback[0] instanceof Closure && strcasecmp($callback[1], '__invoke') === 0) {
                $reflection = new ReflectionFunction($callback[0]);

                return $reflection->isAnonymous() ? false : ($reflection->getClosureCalledClass()->name ?? false);
            }

            return $callback[0]::class;
        }

        if (is_string($callback) && str_contains($callback, '::')) {
            return explode('::', $callback, 2)[0];
        }

        if (is_object($callback)) {
            return $callback::class;
        }

        return false;
    }

    /**
     * Get a closure to resolve the given type from the container.
     */
    public function factory(string $abstract): Closure
    {
        return fn () => $this->make($abstract);
    }

    /**
     * An alias function name for make().
     *
     * @throws BindingResolutionException
     */
    public function makeWith(string $abstract, array $parameters = []): mixed
    {
        return $this->make($abstract, $parameters);
    }

    /**
     * Resolve the given type from the container.
     *
     * @throws BindingResolutionException
     */
    public function make(string $abstract, array $parameters = []): mixed
    {
        if (isset($this->sharedInstances[$abstract]) && $parameters === []) {
            return $this->sharedInstances[$abstract];
        }

        return $this->resolve($abstract, $parameters);
    }

    /**
     * Resolve the given type with a transient implicit lifetime.
     *
     * Explicit lifetimes remain authoritative.
     *
     * @throws BindingResolutionException
     */
    public function makeTransient(string $abstract): mixed
    {
        return $this->resolve($abstract, transient: true);
    }

    /**
     * Find an entry of the container by its identifier and return it.
     *
     * @throws CircularDependencyException
     * @throws EntryNotFoundException
     */
    public function get(string $id): mixed
    {
        if (isset($this->sharedInstances[$id])) {
            return $this->sharedInstances[$id];
        }

        try {
            return $this->resolve($id);
        } catch (Exception $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            if ($this->has($id) || $e instanceof CircularDependencyException) {
                throw $e;
            }

            throw new EntryNotFoundException($id, is_int($e->getCode()) ? $e->getCode() : 0, $e);
        }
    }

    /**
     * Resolve the given type from the container.
     *
     * @template TClass of object
     *
     * @param class-string<TClass>|string $abstract
     * @param array<array-key, mixed> $parameters
     * @return ($abstract is class-string<TClass> ? TClass : mixed)
     *
     * @throws BindingResolutionException
     * @throws CircularDependencyException
     */
    protected function resolve(
        string $abstract,
        array $parameters = [],
        bool $raiseEvents = true,
        bool $transient = false,
    ): mixed {
        $requested = $abstract;

        // A name that is no alias needs no lookup. A container class with its own getAlias() is always asked.
        if (isset($this->aliases[$abstract]) || $this->usesDefaultResolution !== true) {
            $abstract = $this->getAlias($abstract);
        }

        // A name remembered as built fresh on every call of this kind goes straight to its build.
        // Null is a name this kind of call has not settled yet; the end of this resolution settles it.
        $kind = $parameters === [] ? ($raiseEvents ? 0 : 2) : ($raiseEvents ? 1 : 3);
        $fresh = $transient ? false : ($this->freshBuilds[$kind][$abstract] ?? null);

        if ($fresh === null || $fresh === false) {
            // First we'll fire any event handlers which handle the "before" resolving of
            // specific types. This gives some hooks the chance to add various extends
            // calls to change the resolution of objects that they're interested in.
            if ($raiseEvents && ($this->globalBeforeResolvingCallbacks !== []
                || $this->beforeResolvingCallbacks !== []
                || $this->usesDefaultResolution !== true)
            ) {
                $this->fireBeforeResolvingCallbacks($abstract, $parameters);
            }

            $concrete = ($this->contextual !== [] || $this->usesDefaultResolution !== true)
                ? $this->getContextualConcrete($abstract)
                : null;
            $needsContextualBuild = $parameters !== [] || $concrete !== null;

            if ($needsContextualBuild) {
                // A contextual build is never cached, so no lifetime applies and no cache is read.
                $applyImplicitLifetime = false;
                $transientResolution = false;
            } else {
                // An internal concrete resolution belongs to its outer binding, so only
                // explicit lifetimes may cross that boundary.
                $applyImplicitLifetime = $raiseEvents
                    || isset($this->bindings[$abstract])
                    || array_key_exists($abstract, $this->instances)
                    || (class_exists($abstract) && $this->getScopedType($abstract) !== null);

                $knownScoped = isset($this->scopedInstances[$abstract]) && $this->usesDefaultResolution === true;

                if ($applyImplicitLifetime && ! $knownScoped) {
                    // The owner may publish its provisional instance before resolving callbacks
                    // finish so same-coroutine callbacks can re-resolve it. Other coroutines must
                    // wait for the complete resolution instead of observing that partial state.
                    if (isset($this->sharedResolutions[$abstract])
                        && $this->sharedResolutions[$abstract]->ownerId !== SwooleCoroutine::getCid()
                        && (! $transient || $this->isExplicitlyShared($abstract))
                    ) {
                        return $this->awaitSharedResolution($abstract, $this->sharedResolutions[$abstract]);
                    }

                    // Check auto-singletons before deriving scope so warmed ordinary services
                    // return without repeating immutable class-lifetime analysis.
                    // Explicit shared lifetimes never retain an auto-singleton entry, so the
                    // raw mode can skip this cache before its effective lifetime is derived.
                    if (isset($this->autoSingletons[$abstract]) && ! $transient) {
                        if (! array_key_exists($requested, $this->sharedInstances)) {
                            $this->rememberSharedInstance($requested, $abstract, $this->autoSingletons[$abstract]);
                        }

                        return $this->autoSingletons[$abstract];
                    }
                }

                $transientResolution = $transient && ! $this->isExplicitlyShared($abstract);

                // For scoped bindings, check coroutine-local Context instead of process-global $instances.
                // Every scoped slot is written after its abstract is recorded as scoped, so an unrecorded
                // instance cannot have one; skipping isScoped() spares keys such as 'config', which match
                // a class alias, its class and attribute lookups. A recorded name needs no isScoped() call
                // either, unless the container class has its own.
                if ($applyImplicitLifetime
                    && ! $transientResolution
                    && ($knownScoped
                        || ((! isset($this->instances[$abstract]) || isset($this->scopedInstances[$abstract]))
                            && $this->isScoped($abstract)))
                ) {
                    $context = CoroutineContext::getContainer();
                    $key = $this->scopedContextKeys[$abstract] ??= $this->contextKey('scoped.' . $abstract);
                    $instance = $context[$key] ?? null;

                    if ($instance !== null) {
                        $service = $knownScoped
                            ? ($context[$this->resolutionStateContextKey ??= $this->contextKey('resolution_state')]->workerBuild->service ?? null)
                            : $this->getResolutionState()?->workerBuild?->service;

                        if ($service !== null) {
                            $this->rejectScopedDependency($service, $abstract);
                        }

                        return $instance;
                    }

                    // Outside a coroutine, holding the context array would force a copy on the next write.
                    unset($context);
                }

                // If an instance of the type is currently being managed as a singleton we'll
                // just return an existing instance instead of instantiating new instances
                // so the developer can keep using the same objects instance every time.
                if (array_key_exists($abstract, $this->instances)) {
                    if (! array_key_exists($requested, $this->sharedInstances)) {
                        $this->rememberSharedInstance($requested, $abstract, $this->instances[$abstract]);
                    }

                    return $this->instances[$abstract];
                }
            }

            // Read once nothing above returned. Callbacks that ran before this make the name one that takes every step.
            $revision = $this->resolutionRevision;
        } else {
            $needsContextualBuild = $parameters !== [];
        }

        // Depth guard — safety net for indirect cycles (e.g., through interfaces)
        // where the abstract names differ from the concretes in the resolving stack.
        $resolutionState = $this->getOrCreateResolutionState();
        $depth = $resolutionState->depth;

        if ($depth >= static::MAX_RESOLUTION_DEPTH) {
            throw new CircularDependencyException(
                'Maximum resolution depth (' . static::MAX_RESOLUTION_DEPTH . ') exceeded — possible circular dependency'
            );
        }

        // Check for circular dependency — if this abstract is already being
        // resolved in the current coroutine's resolution chain, we have a cycle.
        // Uses a dedicated resolving stack (not the build stack) so that call()'s
        // contextual-binding pushes don't trigger false positives.
        // Skipped for contextual builds because contextual binding closures
        // legitimately re-resolve the same abstract through the default path
        // (e.g., when(A)->needs(B)->give(fn($c) => $c->make(B))).
        $pushedToResolvingStack = false;

        if (! $needsContextualBuild) {
            if (in_array($abstract, $resolutionState->resolvingStack, true)) {
                $e = new CircularDependencyException;
                $e->addDefinitionName($abstract);

                throw $e;
            }

            $resolutionState->resolvingStack[] = $abstract;
            $pushedToResolvingStack = true;
        }

        $resolutionState->parameterOverrides[] = $parameters;
        $resolutionState->depth = $depth + 1;
        $previousBuild = null;
        $sharedResolution = null;
        $publishedCache = null;
        $publishedValue = null;

        // try/finally ensures Context cleanup even when resolution throws — in Swoole's
        // long-running model, exceptions don't terminate the worker, so leaked overrides
        // would corrupt subsequent resolutions in the same coroutine.
        try {
            if ($fresh === null || $fresh === false) {
                if (is_null($concrete)) {
                    $concrete = $this->getConcrete($abstract);

                    // A binding attribute can establish an explicit lifetime on this very call.
                    if (! $needsContextualBuild && $this->resolutionRevision !== $revision) {
                        if (! isset($this->sharedResolutions[$abstract]) && array_key_exists($abstract, $this->instances)) {
                            return $this->instances[$abstract];
                        }

                        if ($this->isExplicitlyShared($abstract)) {
                            $applyImplicitLifetime = true;
                            $transientResolution = false;
                        }
                    }
                }

                $publishesWorkerShared = ! $needsContextualBuild
                    && ! $transientResolution
                    && $this->publishesWorkerSharedInstance($abstract, $concrete, $raiseEvents);

                // A binding attribute may have established the scope on this very resolution.
                if (! $publishesWorkerShared && $applyImplicitLifetime && ! $transientResolution
                    && ($service = $resolutionState->workerBuild?->service) !== null && $this->isScoped($abstract)
                ) {
                    $this->rejectScopedDependency($service, $abstract);
                }

                // A binding's class is checked by its own closure, which knows the class it builds.
                if ($publishesWorkerShared && is_string($concrete)) {
                    $this->ensureNoExecutionScopedDependencies($concrete);
                }

                if ($publishesWorkerShared && SwooleCoroutine::getCid() > 0) {
                    // A binding condition can yield before this coroutine claims the first build.
                    if (isset($this->sharedResolutions[$abstract])) {
                        $waitingFor = $this->sharedResolutions[$abstract];

                        return $this->awaitSharedResolution($abstract, $waitingFor);
                    }

                    if (array_key_exists($abstract, $this->instances)) {
                        return $this->instances[$abstract];
                    }

                    if (! $transient && isset($this->autoSingletons[$abstract])) {
                        return $this->autoSingletons[$abstract];
                    }

                    $sharedResolution = new SharedResolution(SwooleCoroutine::getCid());
                    $this->sharedResolutions[$abstract] = $sharedResolution;
                }

                if ($publishesWorkerShared) {
                    $previousBuild = $resolutionState->workerBuild;
                    $resolutionState->workerBuild = $workerBuild = new WorkerServiceBuild($abstract, $previousBuild);
                }

                // We're ready to instantiate an instance of the concrete type registered for
                // the binding. This will instantiate the types, as well as resolve any of
                // its "nested" dependencies recursively until all have gotten resolved.
                $object = $this->isBuildable($concrete, $abstract)
                    ? $this->buildForResolution($concrete, $resolutionState)
                    : $this->make($concrete);

                // If we defined any extenders for this type, we'll need to spin through them
                // and apply them to the object being built. This allows for the extension
                // of services, such as changing configuration or decorating the object.
                if (! empty($this->extenders)) {
                    foreach ($this->getExtenders($abstract) as $extender) {
                        $object = $extender($object, $this);
                    }
                }

                // If the requested type is registered as a singleton we'll want to cache off
                // the instances in "memory" so we can return it later without creating an
                // entirely new instance of an object on each subsequent request for it.
                if (! $needsContextualBuild) {
                    if ($applyImplicitLifetime && ! $transientResolution && $this->isShared($abstract)) {
                        if ($this->isScoped($abstract)) {
                            CoroutineContext::set(
                                $this->scopedContextKeys[$abstract] ??= $this->contextKey('scoped.' . $abstract),
                                $object
                            );
                            $publishedCache = 'scoped';
                            $publishedValue = $object;
                        } else {
                            $this->instances[$abstract] = $object;
                            $publishedCache = 'instance';
                            $publishedValue = $object;
                        }
                    } elseif ($raiseEvents && ! $transientResolution
                        && ! isset($this->bindings[$abstract]) && is_string($concrete) && class_exists($concrete)
                        && ! is_a($concrete, SelfBuilding::class, true)
                        && ! is_a($concrete, Transient::class, true)
                    ) {
                        // Auto-singleton: unbound concrete classes are cached for Swoole performance.
                        // Worker-safe services may retain service-owned initialized state; rebuilding
                        // them on every resolution wastes CPU and memory.
                        //
                        // Explicit bind() overrides this — bound classes follow their binding type.
                        // SelfBuilding classes control their own construction, while Transient
                        // classes declare that every unbound resolution requires a fresh instance.
                        // Use an explicit singleton() binding to opt either lifetime into caching.
                        //
                        // Skipped when raiseEvents is false (internal binding resolution via getClosure)
                        // so that concretes resolved as part of scoped/singleton bindings don't get
                        // independently cached, which would break forgetScopedInstances().
                        //
                        // Stored in $autoSingletons (not $instances) so bound() doesn't report
                        // these as explicitly registered, preserving resolveClass() default values.
                        $this->autoSingletons[$abstract] = $object;
                        $publishedCache = 'auto-singleton';
                        $publishedValue = $object;
                    }
                }
            } else {
                $revision = $this->resolutionRevision;
                $object = $this->buildForResolution($fresh, $resolutionState);

                if ($this->resolutionRevision !== $revision && $this->extenders !== []) {
                    foreach ($this->getExtenders($abstract) as $extender) {
                        $object = $extender($object, $this);
                    }
                }
            }

            if ($raiseEvents) {
                $this->fireResolvingCallbacks($abstract, $object);
            }

            // Before returning, we will also set the resolved flag to "true" and pop off
            // the parameter overrides for this build. After those two things are done
            // we will be ready to return back the fully constructed class instance.
            if (! $needsContextualBuild) {
                $this->resolved[$abstract] = true;
            }

            if ($sharedResolution !== null) {
                unset($this->sharedResolutions[$abstract]);
                $sharedResolution->complete($object);
            }

            // A resolution that cached nothing builds fresh every time, until the container changes.
            // One that changed the container itself says nothing about the next.
            if ($fresh === null && $this->resolutionRevision === $revision) {
                $this->freshBuilds[$kind][$abstract] = $publishedCache === null
                    && $sharedResolution === null
                    && ($concrete instanceof Closure
                        || ($concrete === $abstract && ($this->checkedForAttributeBindings[$abstract] ?? false)))
                    && ! isset($this->extenders[$abstract])
                    && ($this->usesDefaultResolution ??= $this->inheritsResolutionMethods())
                    && ! ($raiseEvents && $this->hasBeforeResolvingCallbacks($abstract))
                    && ! $this->isContextualTarget($abstract)
                        ? $concrete
                        : false;
            }

            return $object;
        } catch (Throwable $e) {
            if ($publishedCache === 'scoped') {
                $contextKey = $this->contextKey('scoped.' . $abstract);

                if ($publishedValue !== null
                    && CoroutineContext::get($contextKey) === $publishedValue
                ) {
                    CoroutineContext::forget($contextKey);
                }
            } elseif ($publishedCache === 'instance') {
                if (array_key_exists($abstract, $this->instances)
                    && $this->instances[$abstract] === $publishedValue
                ) {
                    unset($this->instances[$abstract]);
                }
            } elseif ($publishedCache === 'auto-singleton') {
                if (array_key_exists($abstract, $this->autoSingletons)
                    && $this->autoSingletons[$abstract] === $publishedValue
                ) {
                    unset($this->autoSingletons[$abstract]);
                }
            }

            // Outside a coroutine nothing marks a build as in flight, so a resolving callback
            // that resolved this service again may have recorded the instance taken back above.
            if ($publishedCache === 'instance' || $publishedCache === 'auto-singleton') {
                $this->forgetRememberedResolutions();
            }

            if ($sharedResolution !== null) {
                unset($this->sharedResolutions[$abstract]);
                $sharedResolution->fail($e);
            }

            if ($e instanceof CircularDependencyException && ! isset($waitingFor)) {
                // Enrich the exception with this level's abstract name as it bubbles up,
                // building the full dependency chain (e.g., A -> B -> C -> A).
                $e->addDefinitionName($abstract);
            }

            throw $e;
        } finally {
            if (isset($workerBuild)) {
                $workerBuild->service = null;
                $resolutionState->workerBuild = $previousBuild;
            }

            if ($pushedToResolvingStack) {
                array_pop($resolutionState->resolvingStack);
            }

            array_pop($resolutionState->parameterOverrides);
            $resolutionState->depth = $depth;
        }
    }

    /**
     * Determine whether this miss can publish a worker-shared instance.
     */
    protected function publishesWorkerSharedInstance(
        string $abstract,
        mixed $concrete,
        bool $raiseEvents,
    ): bool {
        // Scoped types are shared only within one execution. Check them before
        // the broader shared test so they never count as worker-shared.
        if ($this->isScoped($abstract)) {
            return false;
        }

        if ($this->isShared($abstract)) {
            return true;
        }

        return $raiseEvents
            && ! isset($this->bindings[$abstract])
            && is_string($concrete)
            && class_exists($concrete)
            && ! is_a($concrete, SelfBuilding::class, true)
            && ! is_a($concrete, Transient::class, true);
    }

    /**
     * Wait for a shared resolution without introducing a coordinator cycle.
     */
    protected function awaitSharedResolution(string $abstract, SharedResolution $resolution): mixed
    {
        return $resolution->await($abstract);
    }

    /**
     * Remember a resolved worker-shared instance under the name it was requested by.
     *
     * A name that could resolve differently on another lookup is remembered as null: make() and
     * get() keep sending it through resolve(), and resolve() does not ask about it again.
     */
    protected function rememberSharedInstance(string $requested, string $abstract, mixed $instance): void
    {
        // Another coroutine has to wait for a build that is still in flight. Ask again once it is done.
        if (isset($this->sharedResolutions[$abstract])) {
            return;
        }

        // A coroutine may still hold its own instance of a scoped binding an instance was set over.
        if (isset($this->scopedInstances[$abstract])
            || ! ($this->usesDefaultResolution ??= $this->inheritsResolutionMethods())
            || $this->hasBeforeResolvingCallbacks($abstract)
            || $this->isContextualTarget($abstract)
        ) {
            $instance = null;
        }

        $this->sharedInstances[$requested] = $instance;
    }

    /**
     * Forget every remembered resolution.
     *
     * Anything that can change how a name resolves, or which callbacks run for it, calls this.
     */
    protected function forgetRememberedResolutions(): void
    {
        $this->contextualTargets = null;
        $this->sharedInstances = [];
        $this->freshBuilds = [];
        $this->resolvingCallbackMatches = [];
        ++$this->resolutionRevision;
    }

    /**
     * Determine if this container's class inherits every method the remembered resolutions skip.
     */
    private function inheritsResolutionMethods(): bool
    {
        if (static::class === self::class) {
            return true;
        }

        return array_all(
            [
                'resolve', 'getAlias', 'fireBeforeResolvingCallbacks', 'fireBeforeCallbackArray',
                'getContextualConcrete', 'findInContextualBindings', 'currentBuildStack', 'getResolutionState',
                'getScopedType', 'isExplicitlyShared', 'isScoped', 'isShared', 'getConcrete',
                'publishesWorkerSharedInstance', 'isBuildable', 'build', 'getExtenders', 'resolveFromAttribute',
                'fireCallbackArray', 'fireCallbacksForType', 'fireAfterResolvingCallbacks',
            ],
            fn (string $method): bool => (new ReflectionMethod($this, $method))->class === self::class,
        );
    }

    /**
     * Get the concrete type for a given abstract.
     *
     * @return (Closure(static, array<array-key, mixed>): mixed)|string
     */
    protected function getConcrete(string $abstract): mixed
    {
        // If we don't have a registered resolver or concrete for the type, we'll just
        // assume each type is a concrete name and will attempt to resolve it as is
        // since the container should be able to resolve concretes automatically.
        if (isset($this->bindings[$abstract])) {
            return $this->bindings[$abstract]['concrete'];
        }

        if ($this->checkedForAttributeBindings[$abstract] ?? false) {
            return $abstract;
        }

        return $this->getConcreteBindingFromAttributes($abstract);
    }

    /**
     * Get the concrete binding for an abstract from the BindWhen or Bind attributes.
     *
     * @return (Closure(static, array<array-key, mixed>): mixed)|string
     */
    protected function getConcreteBindingFromAttributes(string $abstract): mixed
    {
        if (! self::isReflectable($abstract)) {
            return $abstract;
        }

        $reflected = ClassMetadataCache::reflectClass($abstract);
        $concrete = $this->resolveConcreteFromAttributes($reflected);

        // A competing lookup may have registered the binding while the condition ran.
        if (isset($this->bindings[$abstract])) {
            return $this->bindings[$abstract]['concrete'];
        }

        // An explicit instance can also be present before a parameterized build. Forward
        // the parameters through the usual factory without registering over the instance.
        if (array_key_exists($abstract, $this->instances)) {
            return $concrete === null ? $abstract : $this->getClosure($abstract, $concrete);
        }

        if ($concrete === null) {
            if ($reflected->getAttributes(BindWhen::class) === []
                && ($this->environmentResolver !== null || $reflected->getAttributes(Bind::class) === [])) {
                $this->checkedForAttributeBindings[$abstract] = true;
            }

            return $abstract;
        }

        match ($this->getScopedType($reflected)) {
            'scoped' => $this->scoped($abstract, $concrete),
            'singleton' => $this->singleton($abstract, $concrete),
            null => $this->bind($abstract, $concrete),
        };

        return $this->bindings[$abstract]['concrete'];
    }

    /**
     * Resolve the concrete from the Bind and BindWhen attributes in declaration order.
     *
     * @param ReflectionClass<object> $reflected
     * @return null|class-string
     */
    protected function resolveConcreteFromAttributes(ReflectionClass $reflected): ?string
    {
        $wildcard = null;

        foreach ($reflected->getAttributes() as $reflectedAttribute) {
            $name = $reflectedAttribute->getName();

            if ($name === BindWhen::class) {
                /** @var BindWhen $instance */
                $instance = $reflectedAttribute->newInstance();

                if (($instance->condition)($this)) {
                    return $instance->concrete;
                }

                continue;
            }

            if ($name === Bind::class && $this->environmentResolver !== null) {
                /** @var Bind $instance */
                $instance = $reflectedAttribute->newInstance();

                if ($instance->environments === ['*']) {
                    $wildcard ??= $instance->concrete;

                    continue;
                }

                if ($this->currentEnvironmentIs($instance->environments)) {
                    return $instance->concrete;
                }
            }
        }

        return $wildcard;
    }

    /**
     * Get the contextual concrete binding for the given abstract.
     */
    protected function getContextualConcrete(string $abstract): mixed
    {
        if ($this->usesDefaultResolution ??= $this->inheritsResolutionMethods()) {
            if (! $this->isContextualTarget($abstract)) {
                return null;
            }

            // All aliases use the same consumer. Read its coroutine-local stack just once.
            $consumer = array_last($this->currentBuildStack());

            if (! is_string($consumer) || ! isset($this->contextual[$consumer])) {
                return null;
            }

            $bindings = $this->contextual[$consumer];
            $binding = $bindings[$abstract] ?? null;
        } else {
            $binding = $this->findInContextualBindings($abstract);
        }

        if ($binding !== null) {
            return $binding;
        }

        // Next we need to see if a contextual binding might be bound under an alias of the
        // given abstract type. So, we will need to check if any aliases exist with this
        // type and then spin through them and check for contextual bindings on these.
        if (empty($this->abstractAliases[$abstract])) {
            return null;
        }

        foreach ($this->getAbstractAliases($abstract) as $alias) {
            $binding = isset($bindings) ? ($bindings[$alias] ?? null) : $this->findInContextualBindings($alias);

            if ($binding !== null) {
                return $binding;
            }
        }

        return null;
    }

    /**
     * Get the resolution state for the current coroutine.
     */
    protected function getResolutionState(): ?ContainerResolutionState
    {
        $resolutionState = CoroutineContext::get(
            $this->resolutionStateContextKey ??= $this->contextKey('resolution_state')
        );

        return $resolutionState instanceof ContainerResolutionState ? $resolutionState : null;
    }

    /**
     * Get or create the mutable resolution state for the current coroutine.
     */
    protected function getOrCreateResolutionState(): ContainerResolutionState
    {
        if (($resolutionState = $this->getResolutionState()) !== null) {
            return $resolutionState;
        }

        $resolutionState = new ContainerResolutionState;
        CoroutineContext::set(
            $this->resolutionStateContextKey ??= $this->contextKey('resolution_state'),
            $resolutionState
        );

        return $resolutionState;
    }

    /**
     * Get this container's coroutine context key for the given entry.
     */
    private function contextKey(string $name): string
    {
        return ($this->contextKeyPrefix ??= '__container.' . ++self::$contextKeyPrefixCount . '.') . $name;
    }

    /**
     * Get the current build stack without creating resolution state.
     *
     * @return list<int|string>
     */
    protected function currentBuildStack(): array
    {
        $resolutionState = $this->getResolutionState();

        return $resolutionState === null ? [] : $resolutionState->buildStack;
    }

    /**
     * Find the concrete binding for the given abstract in the contextual binding array.
     */
    protected function findInContextualBindings(string $abstract): mixed
    {
        if ($this->contextual === []) {
            return null;
        }

        $consumer = array_last($this->currentBuildStack());

        return is_string($consumer) ? ($this->contextual[$consumer][$abstract] ?? null) : null;
    }

    /**
     * Determine if a contextual binding gives some class its own implementation of the abstract.
     *
     * Which one applies depends on what is being built at the time, as getContextualConcrete() decides.
     */
    protected function isContextualTarget(string $abstract): bool
    {
        if ($this->contextual === []) {
            return false;
        }

        if ($this->contextualTargets === null) {
            $targets = [];

            // Aliases may have been registered or redirected since the binding was added.
            foreach ($this->contextual as $needs) {
                foreach ($needs as $name => $binding) {
                    if ($binding !== null) {
                        $target = isset($this->aliases[$name]) ? $this->getAlias((string) $name) : $name;
                        $targets[$target] = true;
                    }
                }
            }

            $this->contextualTargets = $targets;
        }

        return isset($this->contextualTargets[$abstract]);
    }

    /**
     * Determine if the given concrete is buildable.
     */
    protected function isBuildable(mixed $concrete, string $abstract): bool
    {
        return $concrete === $abstract || $concrete instanceof Closure;
    }

    /**
     * Determine whether the name can be reflected with one attempt at autoloading.
     *
     * @phpstan-assert-if-true class-string $name
     */
    private static function isReflectable(string $name): bool
    {
        return class_exists($name) || interface_exists($name, false) || trait_exists($name, false);
    }

    /**
     * Get the cached build recipe for the given concrete class.
     */
    protected function getBuildRecipe(string $concrete): BuildRecipe
    {
        return static::$buildRecipes[$concrete] ??= $this->computeBuildRecipe($concrete);
    }

    /**
     * Compute the build recipe for the given concrete class.
     *
     * Analyzes the class via reflection and caches the result as a BuildRecipe.
     * This happens once per class per worker lifetime, avoiding repeated
     * reflection on every build() call.
     */
    protected function computeBuildRecipe(string $concrete): BuildRecipe
    {
        if (! self::isReflectable($concrete)) {
            throw new BindingResolutionException("Target class [{$concrete}] does not exist." . (static::RESOLUTION_HINTS[$concrete] ?? ''));
        }

        $reflector = ClassMetadataCache::reflectClass($concrete);
        $constructor = $reflector->getConstructor();
        $classAttributes = $reflector->getAttributes();
        $selfBuilding = is_a($concrete, SelfBuilding::class, true);

        if ($constructor === null) {
            return new BuildRecipe(
                isInstantiable: $reflector->isInstantiable(),
                hasConstructor: false,
                classAttributes: $classAttributes,
                parameters: [],
                executionScoped: false,
                selfBuilding: $selfBuilding,
            );
        }

        $parameters = [];
        $executionScopedParameter = null;
        $onlyClassDependencies = true;

        foreach ($constructor->getParameters() as $index => $parameter) {
            $recipe = ParameterRecipe::fromParameter($parameter, $concrete);
            $parameters[$index] = $recipe;

            if ($recipe->className === null || $recipe->attributes !== [] || $recipe->isVariadic) {
                $onlyClassDependencies = false;
            }

            $contextualAttribute = $recipe->contextualAttribute;

            if (! $selfBuilding
                && $executionScopedParameter === null
                && $contextualAttribute !== null
                && is_a($contextualAttribute->getName(), ExecutionScopedAttribute::class, true)
            ) {
                $attribute = $contextualAttribute->newInstance();

                if ($attribute instanceof ExecutionScopedAttribute && $attribute->isExecutionScoped()) {
                    $executionScopedParameter = $recipe->name;
                }
            }
        }

        return new BuildRecipe(
            isInstantiable: $reflector->isInstantiable(),
            hasConstructor: true,
            classAttributes: $classAttributes,
            parameters: $parameters,
            executionScoped: $executionScopedParameter !== null && ! is_a($concrete, Transient::class, true),
            selfBuilding: $selfBuilding,
            onlyClassDependencies: $onlyClassDependencies,
            executionScopedParameter: $executionScopedParameter,
        );
    }

    /**
     * Instantiate a concrete instance with the given parameter overrides.
     *
     * Bypasses all binding lookups and the auto-singleton cache, so the
     * returned instance is always freshly constructed. Class-typed
     * dependencies are still resolved via the container.
     *
     * @throws BindingResolutionException
     * @throws CircularDependencyException
     */
    public function buildWith(Closure|string $concrete, array $parameters = []): mixed
    {
        $resolutionState = $this->getOrCreateResolutionState();
        $resolutionState->parameterOverrides[] = $parameters;

        try {
            return ($this->usesDefaultResolution ??= $this->inheritsResolutionMethods())
                ? $this->buildConcrete($concrete, $resolutionState)
                : $this->build($concrete);
        } finally {
            array_pop($resolutionState->parameterOverrides);
        }
    }

    /**
     * Resolve the contextual constructor parameters of a class within its build context.
     *
     * Contextual bindings for the class apply to dependencies the attributes resolve, and each
     * parameter's attribute callbacks fire here. Pass the values to buildWith() as overrides
     * so they are not resolved again. Variadic parameters are skipped, because an override
     * is passed as one argument; the container resolves them when the class is built.
     *
     * @throws BindingResolutionException
     */
    public function resolveContextualParameters(string $concrete, ?array $names = null): array
    {
        $recipe = $this->getBuildRecipe($concrete);
        $resolutionState = $this->getOrCreateResolutionState();
        $resolutionState->buildStack[] = $concrete;

        try {
            $values = [];

            foreach ($recipe->parameters as $paramRecipe) {
                if ($paramRecipe->contextualAttribute === null
                    || $paramRecipe->isVariadic
                    || ($names !== null && ! in_array($paramRecipe->name, $names, true))
                ) {
                    continue;
                }

                $value = $this->resolveAttributeValue(
                    $paramRecipe->contextualAttribute,
                    $paramRecipe->getReflectionParameter(),
                    $recipe,
                    $resolutionState,
                );

                if ($paramRecipe->attributes !== []) {
                    $this->fireAfterResolvingAttributeCallbacks($paramRecipe->attributes, $value);
                }

                $values[$paramRecipe->name] = $value;
            }

            return $values;
        } finally {
            array_pop($resolutionState->buildStack);
        }
    }

    /**
     * Instantiate a concrete instance of the given type.
     *
     * @throws BindingResolutionException
     * @throws CircularDependencyException
     */
    public function build(Closure|string $concrete): mixed
    {
        return $this->buildConcrete($concrete, $this->getOrCreateResolutionState());
    }

    /**
     * Instantiate a concrete instance of the given type within the given resolution state.
     *
     * @throws BindingResolutionException
     * @throws CircularDependencyException
     */
    private function buildConcrete(
        Closure|string $concrete,
        ContainerResolutionState $resolutionState,
        ?BuildRecipe $recipe = null,
    ): mixed {
        // If the concrete type is actually a Closure, we will just execute it and
        // hand back the results of the functions, which allows functions to be
        // used as resolvers for more fine-tuned resolution of these objects.
        if ($concrete instanceof Closure) {
            $resolutionState->buildStack[] = spl_object_id($concrete);

            try {
                return $concrete($this, array_last($resolutionState->parameterOverrides) ?? []);
            } finally {
                array_pop($resolutionState->buildStack);
            }
        }

        $recipe ??= $this->getBuildRecipe($concrete);

        // If the type is not instantiable, the developer is attempting to resolve
        // an abstract type such as an Interface or Abstract Class and there is
        // no binding registered for the abstractions so we need to bail out.
        if (! $recipe->isInstantiable) {
            return $this->notInstantiable($concrete);
        }

        $resolutionState->buildStack[] = $concrete;

        try {
            // If there are no constructors, that means there are no dependencies then
            // we can just resolve the instances of the objects right away, without
            // resolving any other types or dependencies out of these containers.
            if (! $recipe->hasConstructor) {
                $instance = new $concrete;

                if ($recipe->classAttributes !== []) {
                    $this->fireAfterResolvingAttributeCallbacks(
                        $recipe->classAttributes,
                        $instance
                    );
                }

                return $instance;
            }

            // Once we have all the constructor's parameters we can create each of the
            // dependency instances and then use them to make a new instance of this
            // class, injecting the created dependencies in.
            $instances = $this->resolveRecipeParameters($recipe, $resolutionState);
        } finally {
            array_pop($resolutionState->buildStack);
        }

        // The native invoker handles scalar coercion for string route parameters.
        /** @var class-string $concrete */
        $instance = $instances === []
            ? new $concrete
            : NativeInvoker::construct($concrete, $instances);

        if ($recipe->classAttributes !== []) {
            $this->fireAfterResolvingAttributeCallbacks(
                $recipe->classAttributes,
                $instance
            );
        }

        return $instance;
    }

    /**
     * Build a concrete as part of container resolution.
     *
     * @param (Closure(static, array<array-key, mixed>): mixed)|string $concrete
     */
    protected function buildForResolution(
        Closure|string $concrete,
        ContainerResolutionState $resolutionState,
    ): mixed {
        $useDefault = $this->usesDefaultResolution ??= $this->inheritsResolutionMethods();
        $recipe = null;

        // A custom build() can resolve names that do not refer to PHP classes.
        if (! $concrete instanceof Closure && ($useDefault || class_exists($concrete))) {
            $recipe = $this->getBuildRecipe($concrete);

            if ($recipe->selfBuilding
                && $recipe->isInstantiable
                && ! in_array($concrete, $resolutionState->buildStack, true)
            ) {
                return $this->buildSelfBuildingInstance($concrete, $recipe, $resolutionState);
            }
        }

        // build() is public, so a container class with its own version of it is called for every build.
        return $useDefault
            ? $this->buildConcrete($concrete, $resolutionState, $recipe)
            : $this->build($concrete);
    }

    /**
     * Instantiate a concrete instance of the given self building type.
     *
     * @throws BindingResolutionException
     */
    protected function buildSelfBuildingInstance(
        string $concrete,
        BuildRecipe $recipe,
        ContainerResolutionState $resolutionState,
    ): mixed {
        if (! method_exists($concrete, 'newInstance')) {
            throw new BindingResolutionException("No newInstance method exists for [{$concrete}].");
        }

        $resolutionState->buildStack[] = $concrete;

        try {
            // @phpstan-ignore argument.type (a class name and static method name form a callable)
            $instance = $this->call([$concrete, 'newInstance']);
        } finally {
            array_pop($resolutionState->buildStack);
        }

        if ($recipe->classAttributes !== []) {
            $this->fireAfterResolvingAttributeCallbacks(
                $recipe->classAttributes,
                $instance
            );
        }

        return $instance;
    }

    /**
     * Resolve all constructor parameters using cached recipe metadata.
     *
     * @return array<array-key, mixed>
     *
     * @throws BindingResolutionException
     */
    protected function resolveRecipeParameters(
        BuildRecipe $recipe,
        ContainerResolutionState $resolutionState,
    ): array {
        $results = [];
        $parameterOverrides = array_last($resolutionState->parameterOverrides) ?? [];

        if ($recipe->onlyClassDependencies && $parameterOverrides === []) {
            foreach ($recipe->parameters as $paramRecipe) {
                $results[] = $this->resolveClass($paramRecipe);
            }

            return $results;
        }

        foreach ($recipe->parameters as $paramRecipe) {
            // If the dependency has an override for this particular build we will use
            // that instead as the value. Otherwise, we will continue with this run
            // of resolutions and let the cached recipe metadata determine the result.
            if (array_key_exists($paramRecipe->name, $parameterOverrides)) {
                $results[] = $parameterOverrides[$paramRecipe->name];

                continue;
            }

            if ($paramRecipe->contextualAttribute !== null) {
                // A contextual result is authoritative even when it is null, matching
                // method injection and preventing fallback dependency construction.
                $result = $this->resolveAttributeValue(
                    $paramRecipe->contextualAttribute,
                    $paramRecipe->getReflectionParameter(),
                    $recipe,
                    $resolutionState,
                );
            } else {
                // If the class is null, it means the dependency is a string or some other
                // primitive type which we can not resolve since it is not a class and
                // we will just bomb out with an error since we have no-where to go.
                $result = ($paramRecipe->className === null)
                    ? $this->resolvePrimitive($paramRecipe)
                    : $this->resolveClass($paramRecipe);
            }

            if ($paramRecipe->attributes !== []) {
                $this->fireAfterResolvingAttributeCallbacks($paramRecipe->attributes, $result);
            }

            if ($paramRecipe->isVariadic) {
                $results = array_merge($results, is_array($result) ? $result : [$result]);
            } else {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * Resolve a non-class hinted primitive dependency.
     *
     * @throws BindingResolutionException
     */
    protected function resolvePrimitive(ParameterRecipe $param): mixed
    {
        if (($this->contextual !== [] || $this->usesDefaultResolution !== true)
            && ! is_null($concrete = $this->getContextualConcrete('$' . $param->name))
        ) {
            return Util::unwrapIfClosure($concrete, $this);
        }

        if ($param->hasDefault) {
            return $param->getDefaultValue();
        }

        if ($param->isVariadic) {
            return [];
        }

        if ($param->hasType && $param->allowsNull) {
            return null;
        }

        $this->unresolvablePrimitive($param);
    }

    /**
     * Resolve a class based dependency from the container.
     *
     * @throws BindingResolutionException
     */
    protected function resolveClass(ParameterRecipe $param): mixed
    {
        $className = $param->className;
        assert($className !== null);

        // First we will check if a default value has been defined for the parameter.
        // If it has, and no explicit binding exists, we should return it to avoid
        // overriding any of the developer specified defaults for the parameters.
        if ($param->hasDefault && ! $this->hasBindingFor($className)) {
            return $param->getDefaultValue();
        }

        if (! $param->isVariadic) {
            return $this->make($className);
        }

        return $this->resolveVariadicClass($param);
    }

    /**
     * Resolve a class based variadic dependency from the container.
     */
    protected function resolveVariadicClass(ParameterRecipe $param): mixed
    {
        $className = $param->className;

        assert($className !== null);
        $abstract = $this->getAlias($className);

        if (is_array($concrete = $this->getContextualConcrete($abstract))) {
            return array_map(fn ($abstract) => $this->resolve($abstract), $concrete);
        }

        try {
            return $this->make($className);
        } catch (NotInstantiableException $exception) {
            // Only an unbound variadic type means no arguments. A broken binding must fail.
            if ($exception->concrete !== $className || $this->hasBindingFor($className)) {
                throw $exception;
            }

            return [];
        }
    }

    /**
     * Resolve a dependency based on an attribute.
     *
     * @param ReflectionAttribute<object> $attribute
     *
     * @throws BindingResolutionException
     */
    public function resolveFromAttribute(ReflectionAttribute $attribute, ReflectionParameter $parameter): mixed
    {
        return $this->resolveAttributeValue($attribute, $parameter);
    }

    /**
     * Resolve a contextual attribute, reusing the constructor's lifetime analysis when available.
     *
     * @param ReflectionAttribute<object> $attribute
     */
    private function resolveAttributeValue(
        ReflectionAttribute $attribute,
        ReflectionParameter $parameter,
        ?BuildRecipe $recipe = null,
        ?ContainerResolutionState $state = null,
    ): mixed {
        if ($recipe !== null && ! ($this->usesDefaultResolution ??= $this->inheritsResolutionMethods())) {
            return $this->resolveFromAttribute($attribute, $parameter);
        }

        $instance = $attribute->newInstance();

        // A recipe stops at the first scoped parameter. An override can skip that one but leave another.
        if ($instance instanceof ExecutionScopedAttribute
            && ($recipe === null || $recipe->selfBuilding || $recipe->executionScopedParameter !== null)
            && ($service = ($state ?? $this->getResolutionState())?->workerBuild?->service) !== null
            && $instance->isExecutionScoped()
        ) {
            $function = $parameter->getDeclaringFunction();
            $callable = $function instanceof ReflectionMethod ? "{$function->class}::{$function->name}" : $function->getName();

            $this->rejectScopedDependency($service, "{$callable}() parameter \${$parameter->name}");
        }

        $handler = $this->contextualAttributes[$attribute->getName()] ?? null;

        if ($handler !== null) {
            return $handler($instance, $this, $parameter);
        }

        if (! method_exists($instance, 'resolve')) {
            throw new BindingResolutionException("Contextual binding attribute [{$attribute->getName()}] has no registered handler.");
        }

        return $instance->resolve($instance, $this, $parameter);
    }

    /**
     * Throw an exception that the concrete is not instantiable.
     *
     * @throws BindingResolutionException
     */
    protected function notInstantiable(string $concrete): never
    {
        $buildStack = $this->currentBuildStack();

        if (! empty($buildStack)) {
            $previous = implode(', ', $buildStack);

            $message = "Target [{$concrete}] is not instantiable while building [{$previous}].";
        } else {
            $message = "Target [{$concrete}] is not instantiable.";
        }

        throw new NotInstantiableException($concrete, $message . (static::RESOLUTION_HINTS[$concrete] ?? ''));
    }

    /**
     * Throw an exception for an unresolvable primitive.
     *
     * @throws BindingResolutionException
     */
    protected function unresolvablePrimitive(ParameterRecipe $param): never
    {
        $message = "Unresolvable dependency resolving [\${$param->name}] in class {$param->declaringClassName}";

        throw new BindingResolutionException($message);
    }

    /**
     * Register a new before resolving callback for all types.
     *
     * The callback persists on the worker-lifetime container and runs
     * before every matching future resolution.
     */
    #[BootOnly(whenShared: true)]
    public function beforeResolving(Closure|string $abstract, ?Closure $callback = null): void
    {
        if (is_string($abstract)) {
            $abstract = $this->getAlias($abstract);
        }

        $this->forgetRememberedResolutions();

        if ($abstract instanceof Closure && is_null($callback)) {
            $this->globalBeforeResolvingCallbacks[] = $abstract;
        } else {
            // @phpstan-ignore offsetAccess.invalidOffset (a closure is only given without a second callback), assign.propertyType (a type is always given with its callback)
            $this->beforeResolvingCallbacks[$abstract][] = $callback;

            $this->beforeResolvingTypes = [];
        }
    }

    /**
     * Register a new resolving callback.
     *
     * The callback persists on the worker-lifetime container and runs
     * during every matching future resolution.
     */
    #[BootOnly(whenShared: true)]
    public function resolving(Closure|string $abstract, ?Closure $callback = null): void
    {
        if (is_string($abstract)) {
            $abstract = $this->getAlias($abstract);
        }

        $this->forgetRememberedResolutions();

        if (is_null($callback) && $abstract instanceof Closure) {
            $this->globalResolvingCallbacks[] = $abstract;
        } else {
            // @phpstan-ignore offsetAccess.invalidOffset (a closure is only given without a second callback), assign.propertyType (a type is always given with its callback)
            $this->resolvingCallbacks[$abstract][] = $callback;
        }
    }

    /**
     * Register a new after resolving callback for all types.
     *
     * The callback persists on the worker-lifetime container and runs after
     * every matching future resolution.
     */
    #[BootOnly(whenShared: true)]
    public function afterResolving(Closure|string $abstract, ?Closure $callback = null): void
    {
        if (is_string($abstract)) {
            $abstract = $this->getAlias($abstract);
        }

        $this->forgetRememberedResolutions();

        if ($abstract instanceof Closure && is_null($callback)) {
            $this->globalAfterResolvingCallbacks[] = $abstract;
        } else {
            // @phpstan-ignore offsetAccess.invalidOffset (a closure is only given without a second callback), assign.propertyType (a type is always given with its callback)
            $this->afterResolvingCallbacks[$abstract][] = $callback;
        }
    }

    /**
     * Register a new after resolving attribute callback for all types.
     *
     * The callback persists on the worker-lifetime container and runs after
     * every future resolution with the matching attribute.
     */
    #[BootOnly(whenShared: true)]
    public function afterResolvingAttribute(string $attribute, Closure $callback): void
    {
        $this->afterResolvingAttributeCallbacks[$attribute][] = $callback;
    }

    /**
     * Fire all of the before resolving callbacks.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function fireBeforeResolvingCallbacks(string $abstract, array $parameters = []): void
    {
        if ($this->globalBeforeResolvingCallbacks !== []) {
            $this->fireBeforeCallbackArray($abstract, $parameters, $this->globalBeforeResolvingCallbacks);
        }

        if ($this->beforeResolvingCallbacks === []) {
            return;
        }

        $callbacksPerType = $this->beforeResolvingCallbacks;

        foreach ($this->getBeforeResolvingTypes($abstract) as $type) {
            $this->fireBeforeCallbackArray($abstract, $parameters, $callbacksPerType[$type]);
        }
    }

    /**
     * Get the before resolving callback types that apply to the given abstract.
     *
     * @return list<string>
     */
    protected function getBeforeResolvingTypes(string $abstract): array
    {
        if (isset($this->beforeResolvingTypes[$abstract])) {
            return $this->beforeResolvingTypes[$abstract];
        }

        $types = [];

        foreach ($this->beforeResolvingCallbacks as $type => $callbacks) {
            if ($type === $abstract || is_subclass_of($abstract, $type)) {
                $types[] = $type;
            }
        }

        // Names that resolve to nothing have no natural limit, so a worker must not remember them.
        if ($this->bound($abstract) || class_exists($abstract, false) || interface_exists($abstract, false)) {
            $this->beforeResolvingTypes[$abstract] = $types;
        }

        return $types;
    }

    /**
     * Determine if fireBeforeResolvingCallbacks() has a callback to run for the abstract.
     */
    protected function hasBeforeResolvingCallbacks(string $abstract): bool
    {
        if ($this->globalBeforeResolvingCallbacks !== []) {
            return true;
        }

        return $this->beforeResolvingCallbacks !== []
            && $this->getBeforeResolvingTypes($abstract) !== [];
    }

    /**
     * Fire an array of callbacks with an object.
     *
     * @param array<array-key, mixed> $parameters
     * @param array<int, Closure> $callbacks
     */
    protected function fireBeforeCallbackArray(string $abstract, array $parameters, array $callbacks): void
    {
        foreach ($callbacks as $callback) {
            $callback($abstract, $parameters, $this);
        }
    }

    /**
     * Fire all of the resolving callbacks.
     */
    protected function fireResolvingCallbacks(string $abstract, mixed $object): void
    {
        if (empty($this->globalResolvingCallbacks)
            && empty($this->resolvingCallbacks)
            && empty($this->globalAfterResolvingCallbacks)
            && empty($this->afterResolvingCallbacks)) {
            return;
        }

        // Matching each typed callback by name costs every build a class lookup per type, so whether any
        // applies is remembered per name and resolved class. With a global callback there is always one to run.
        if ($this->globalResolvingCallbacks === []
            && $this->globalAfterResolvingCallbacks === []
            && ($this->usesDefaultResolution ??= $this->inheritsResolutionMethods())
            && ! ($this->resolvingCallbackMatches[$abstract][is_object($object) ? $object::class : '']
                ??= $this->matchesTypedResolvingCallback($abstract, $object))
        ) {
            return;
        }

        $this->fireCallbackArray($object, $this->globalResolvingCallbacks);

        $this->fireCallbacksForType($abstract, $object, $this->resolvingCallbacks);

        $this->fireAfterResolvingCallbacks($abstract, $object);
    }

    /**
     * Determine if a typed resolving or after-resolving callback applies to the abstract or the object.
     */
    private function matchesTypedResolvingCallback(string $abstract, mixed $object): bool
    {
        foreach ([$this->resolvingCallbacks, $this->afterResolvingCallbacks] as $callbacksPerType) {
            foreach ($callbacksPerType as $type => $callbacks) {
                if ($type === $abstract || $object instanceof $type) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fire all of the after resolving callbacks.
     */
    protected function fireAfterResolvingCallbacks(string $abstract, mixed $object): void
    {
        $this->fireCallbackArray($object, $this->globalAfterResolvingCallbacks);

        $this->fireCallbacksForType($abstract, $object, $this->afterResolvingCallbacks);
    }

    /**
     * Fire all of the after resolving attribute callbacks.
     *
     * @param array<int, ReflectionAttribute<object>> $attributes
     */
    public function fireAfterResolvingAttributeCallbacks(array $attributes, mixed $object): void
    {
        if ($attributes === []) {
            return;
        }

        foreach ($attributes as $attribute) {
            $attributeName = $attribute->getName();

            if (is_a($attributeName, ContextualAttribute::class, true) && method_exists($attributeName, 'after')) {
                $instance = $attribute->newInstance();
                // @phpstan-ignore method.notFound (method_exists checked the attribute class)
                $instance->after($instance, $object, $this);
            }

            foreach ($this->afterResolvingAttributeCallbacks as $type => $callbacks) {
                if ($type === $attributeName || $object instanceof $type) {
                    foreach ($callbacks as $callback) {
                        $callback($attribute->newInstance(), $object, $this);
                    }
                }
            }
        }
    }

    /**
     * Fire all callbacks that match the given abstract or object type.
     *
     * @param array<string, list<Closure>> $callbacksPerType
     */
    protected function fireCallbacksForType(string $abstract, mixed $object, array $callbacksPerType): void
    {
        foreach ($callbacksPerType as $type => $callbacks) {
            if ($type === $abstract || $object instanceof $type) {
                foreach ($callbacks as $callback) {
                    $callback($object, $this);
                }
            }
        }
    }

    /**
     * Fire an array of callbacks with an object.
     *
     * @param array<int, Closure> $callbacks
     */
    protected function fireCallbackArray(mixed $object, array $callbacks): void
    {
        foreach ($callbacks as $callback) {
            $callback($object, $this);
        }
    }

    /**
     * Get the class name or closure object ID the container is currently resolving.
     */
    public function currentlyResolving(): int|string|null
    {
        return array_last($this->currentBuildStack()) ?: null;
    }

    /**
     * Get the container's bindings.
     *
     * @return array<string, array{concrete: Closure, shared: bool}>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    /**
     * Get the alias for an abstract if available.
     */
    public function getAlias(string $abstract): string
    {
        // alias() rejects cycles before registering, so this chain always terminates.
        while (isset($this->aliases[$abstract])) {
            $abstract = $this->aliases[$abstract];
        }

        return $abstract;
    }

    /**
     * Get the aliases of an abstract, keeping direct aliases ahead of indirect ones.
     *
     * @return list<string>
     */
    protected function getAbstractAliases(string $abstract): array
    {
        $aliases = array_values($this->abstractAliases[$abstract] ?? []);

        for ($index = 0; isset($aliases[$index]); ++$index) {
            foreach ($this->abstractAliases[$aliases[$index]] ?? [] as $alias) {
                $aliases[] = $alias;
            }
        }

        return $aliases;
    }

    /**
     * Get the extender callbacks for a given type.
     *
     * @return list<Closure>
     */
    protected function getExtenders(string $abstract): array
    {
        return $this->extenders[$this->getAlias($abstract)] ?? [];
    }

    /**
     * Remove all of the extender callbacks for a given type.
     *
     * Clears worker-lifetime extender callbacks; concurrent resolutions may
     * diverge depending on whether they resolved before or after the removal.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetExtenders(string $abstract): void
    {
        unset($this->extenders[$this->getAlias($abstract)]);

        $this->forgetRememberedResolutions();
    }

    /**
     * Drop all of the stale instances and aliases.
     */
    protected function dropStaleInstances(string $abstract): void
    {
        $this->removeAbstractAlias($abstract);
        unset($this->aliases[$abstract]);

        $this->forgetCachedInstances($abstract);
    }

    /**
     * Forget every cached instance for an abstract without changing its lifecycle.
     */
    protected function forgetCachedInstances(string $abstract): void
    {
        $this->forgetRememberedResolutions();

        unset($this->instances[$abstract], $this->autoSingletons[$abstract]);

        CoroutineContext::forget($this->contextKey('scoped.' . $abstract));
    }

    /**
     * Remove a resolved instance from the instance cache.
     *
     * Clears a worker-lifetime shared instance and current coroutine scoped
     * instance; concurrent coroutines may still hold references that next
     * resolution will not share.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetInstance(string $abstract): void
    {
        $this->forgetCachedInstances($this->getAlias($abstract));
    }

    /**
     * Clear all of the instances from the container.
     *
     * Clears worker-lifetime shared instances and all scoped context entries
     * known to this container; concurrent coroutines may still hold references
     * that next resolution will not share.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetInstances(): void
    {
        $this->instances = [];
        $this->autoSingletons = [];
        $this->forgetRememberedResolutions();
        $this->forgetScopedInstances();
    }

    /**
     * Clear all of the scoped instances from the container.
     *
     * Clears this container's scoped instances in the current coroutine; runtime
     * use can invalidate scoped services while the request is still using them.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetScopedInstances(): void
    {
        foreach ($this->scopedInstances as $scoped => $_) {
            CoroutineContext::forget($this->contextKey('scoped.' . $scoped));
        }
    }

    /**
     * Set the callback which determines the current container environment.
     *
     * The resolver persists on the worker-lifetime container and is used by
     * every currentEnvironmentIs() call.
     *
     * @param null|(callable(array<int, string>|string): (bool|string)) $callback
     */
    #[BootOnly(whenShared: true)]
    public function resolveEnvironmentUsing(?callable $callback): void
    {
        $this->environmentResolver = $callback;
    }

    /**
     * Determine the environment for the container.
     *
     * @param array<int, string>|string $environments
     */
    public function currentEnvironmentIs(array|string $environments): bool
    {
        // @phpstan-ignore return.type (the resolver answers whether the given environment matches)
        return $this->environmentResolver === null
            ? false
            : call_user_func($this->environmentResolver, $environments);
    }

    /**
     * Flush the container of all bindings and resolved instances.
     *
     * Clears the worker-lifetime container registry; runtime use breaks
     * every concurrent resolution in the worker.
     */
    #[TestsOnly]
    public function flush(): void
    {
        // Must clear scoped Context entries before clearing $scopedInstances,
        // since forgetScopedInstances() iterates $scopedInstances to know which keys to destroy.
        $this->forgetScopedInstances();

        $this->aliases = [];
        $this->resolved = [];
        $this->bindings = [];
        $this->boundConcretes = [];
        $this->instances = [];
        $this->autoSingletons = [];
        $this->forgetRememberedResolutions();
        $this->sharedResolutions = [];
        $this->abstractAliases = [];
        $this->scopedInstances = [];
        $this->scopedContextKeys = [];
        $this->checkedForAttributeBindings = [];
        $this->checkedForSingletonOrScopedAttributes = [];
        $this->beforeResolvingTypes = [];

        static::flushState();
        BoundMethod::flushState();
    }

    /**
     * Give the cloned container its own coroutine context entries.
     *
     * Like its shared instances, the clone starts with the scoped instances
     * resolved in the current coroutine, but forgetting or replacing them on
     * one container leaves the other's untouched.
     */
    public function __clone(): void
    {
        // The source container still owns these builds and their provisional instances.
        foreach ($this->sharedResolutions as $abstract => $_) {
            unset($this->instances[$abstract], $this->autoSingletons[$abstract]);
        }
        $this->sharedResolutions = [];

        $sourcePrefix = $this->contextKeyPrefix;
        $this->contextKeyPrefix = null;
        $this->resolutionStateContextKey = null;
        $this->scopedContextKeys = [];

        if ($sourcePrefix === null) {
            return;
        }

        foreach ($this->scopedInstances as $abstract => $_) {
            if (($instance = CoroutineContext::get($sourcePrefix . 'scoped.' . $abstract)) !== null) {
                CoroutineContext::set($this->contextKey('scoped.' . $abstract), $instance);
            }
        }
    }

    /**
     * Get the globally available instance of the container.
     */
    public static function getInstance(): self
    {
        return static::$instance ??= new static;
    }

    /**
     * Set the shared instance of the container.
     *
     * Replaces the process-wide container singleton; runtime use races across
     * coroutines and breaks every facade/global container lookup.
     */
    #[TestsOnly]
    public static function setInstance(?self $container = null): ?self
    {
        return static::$instance = $container;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$buildRecipes = [];
    }

    // Hypervel intentionally omits container array and dynamic property access.
    // Use named methods so resolution and binding lifecycles remain explicit.
}
