<?php

declare(strict_types=1);

namespace Hypervel\Auth\Access;

use ArrayObject;
use Closure;
use Exception;
use Hypervel\Auth\Access\Events\GateEvaluated;
use Hypervel\Contracts\Auth\Access\Gate as GateContract;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Attributes\UsePolicy;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use UnitEnum;
use WeakMap;

use function array_shift;
use function array_slice;
use function class_exists;
use function count;
use function dirname;
use function explode;
use function func_get_args;
use function hash;
use function Hypervel\Support\enum_value;
use function implode;
use function intdiv;
use function is_array;
use function is_callable;
use function is_iterable;
use function is_null;
use function is_object;
use function is_string;
use function is_subclass_of;
use function method_exists;
use function sprintf;
use function str_contains;
use function str_replace;

class Gate implements GateContract
{
    use HandlesAuthorization;

    private const int MAX_ABILITY_METHODS = 1024;

    /**
     * All of the defined abilities using class@method notation.
     *
     * @var array<array-key, string>
     */
    protected array $stringCallbacks = [];

    /**
     * The default denial response for gates and policies.
     */
    protected ?Response $defaultDenialResponse = null;

    /**
     * The callback to be used to guess policy names.
     *
     * @var null|callable
     */
    protected $guessPolicyNamesUsingCallback;

    /**
     * The policy classes resolved for this gate's policy configuration.
     *
     * Stores the resolved policy class (or false for "no policy found") per
     * model class. Gates created by forUser() share it; policy() and
     * guessPolicyNamesUsing() replace it because they change how policies
     * resolve. The policy *instance* is not cached here; resolvePolicy()
     * goes through the container each time. Created on first use so that
     * forUser() does not allocate a cache it immediately replaces.
     *
     * @var null|ArrayObject<string, false|string>
     */
    protected ?ArrayObject $policyClassCache = null;

    /**
     * Gate classes whose guest checks depend only on the parameter signature.
     *
     * @var array<class-string, bool>
     */
    private static array $defaultGuestParameterChecks = [];

    /**
     * Guest eligibility for declared class and method names.
     *
     * @var array<string, bool>
     */
    protected static array $guestMethodCache = [];

    /**
     * Cached guest-access results for object callables.
     *
     * WeakMap ensures entries disappear with the object, preventing stale
     * results when object IDs are recycled during a long worker lifetime.
     *
     * @var null|WeakMap<object, bool>
     */
    protected static ?WeakMap $guestCallbackCache = null;

    /**
     * Recently converted dashed ability names.
     *
     * @var array<string, string>
     */
    protected static array $abilityMethodCache = [];

    /**
     * Create a new gate instance.
     *
     * @param array<array-key, callable> $abilities
     * @param array<string, string> $policies
     * @param array<int, callable> $beforeCallbacks
     * @param array<int, callable> $afterCallbacks
     */
    public function __construct(
        protected Container $container,
        protected Closure $userResolver,
        protected array $abilities = [],
        protected array $policies = [],
        protected array $beforeCallbacks = [],
        protected array $afterCallbacks = [],
        ?callable $guessPolicyNamesUsingCallback = null,
    ) {
        $this->guessPolicyNamesUsingCallback = $guessPolicyNamesUsingCallback;
    }

    /**
     * Determine if a given ability has been defined.
     */
    public function has(array|UnitEnum|string $ability): bool
    {
        $abilities = is_array($ability) ? $ability : func_get_args();

        // Keep this loop to avoid an extra callback per item.
        foreach ($abilities as $ability) {
            if (! isset($this->abilities[(string) enum_value($ability)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Perform an on-demand authorization check. Throw an authorization exception if the condition or callback is false.
     *
     * @throws AuthorizationException
     */
    public function allowIf(mixed $condition, ?string $message = null, int|string|null $code = null): Response
    {
        return $this->authorizeOnDemand($condition, $message, $code, true);
    }

    /**
     * Perform an on-demand authorization check. Throw an authorization exception if the condition or callback is true.
     *
     * @throws AuthorizationException
     */
    public function denyIf(mixed $condition, ?string $message = null, int|string|null $code = null): Response
    {
        return $this->authorizeOnDemand($condition, $message, $code, false);
    }

    /**
     * Authorize a given condition or callback.
     *
     * @throws AuthorizationException
     */
    protected function authorizeOnDemand(mixed $condition, ?string $message, int|string|null $code, bool $allowWhenResponseIs): Response
    {
        $user = $this->resolveUser();

        if ($condition instanceof Closure) {
            $response = $this->canBeCalledWithUser($user, $condition)
                ? $condition($user)
                : new Response(false, $message, $code);
        } else {
            $response = $condition;
        }

        return ($response instanceof Response ? $response : new Response(
            (bool) $response === $allowWhenResponseIs,
            $message,
            $code
        ))->authorize();
    }

    /**
     * Define a new ability.
     *
     * The definition persists on the singleton Gate for the worker lifetime
     * and affects authorization in every subsequent request.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenShared: true)]
    public function define(UnitEnum|string $ability, array|callable|string $callback): static
    {
        $ability = (string) enum_value($ability);

        if (is_array($callback) && isset($callback[0]) && is_string($callback[0])) {
            $callback = $callback[0] . '@' . $callback[1];
        }

        if (is_callable($callback)) {
            unset($this->stringCallbacks[$ability]);
            $this->abilities[$ability] = $callback;
        } elseif (is_string($callback)) {
            $handler = $this->buildAbilityCallback($ability, $callback);
            $this->stringCallbacks[$ability] = $callback;
            $this->abilities[$ability] = $handler;
        } else {
            throw new InvalidArgumentException("Callback must be a callable, callback array, or a 'Class@method' string.");
        }

        return $this;
    }

    /**
     * Define abilities for a resource.
     *
     * The definitions persist on the singleton Gate for the worker lifetime
     * and affect authorization in every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function resource(string $name, string $class, ?array $abilities = null): static
    {
        $abilities = $abilities ?: [
            'viewAny' => 'viewAny',
            'view' => 'view',
            'create' => 'create',
            'update' => 'update',
            'delete' => 'delete',
        ];

        foreach ($abilities as $ability => $method) {
            $this->define($name . '.' . $ability, $class . '@' . $method);
        }

        return $this;
    }

    /**
     * Create the ability callback for a callback string.
     */
    protected function buildAbilityCallback(string $ability, string $callback): Closure
    {
        if (str_contains($callback, '@')) {
            [$class, $method] = Str::parseCallback($callback);
        } else {
            $class = $callback;
            $method = null;
        }

        return function () use ($ability, $class, $method) {
            $arguments = func_get_args();
            $user = array_shift($arguments);

            $policy = $this->resolvePolicy($class);

            $result = $this->callPolicyBefore(
                $policy,
                $user,
                $ability,
                $arguments
            );

            if (! is_null($result)) {
                return $result;
            }

            return $method !== null
                ? $policy->{$method}($user, ...$arguments)
                : $policy($user, ...$arguments);
        };
    }

    /**
     * Define a policy class for a given class type.
     *
     * The policy persists on the singleton Gate for the worker lifetime
     * and affects authorization in every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function policy(string $class, string $policy): static
    {
        $this->policies[$class] = $policy;

        // Registrations change subclass and inherited-attribute resolution, so
        // detach from the cache shared with gates keeping the previous policies.
        $this->policyClassCache = null;

        return $this;
    }

    /**
     * Register a callback to run before all Gate checks.
     *
     * The callback persists on the singleton Gate for the worker lifetime
     * and runs during authorization in every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function before(callable $callback): static
    {
        $this->beforeCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to run after all Gate checks.
     *
     * The callback persists on the singleton Gate for the worker lifetime
     * and runs during authorization in every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function after(callable $callback): static
    {
        $this->afterCallbacks[] = $callback;

        return $this;
    }

    /**
     * Determine if all of the given abilities should be granted for the current user.
     */
    public function allows(iterable|UnitEnum|string $ability, mixed $arguments = []): bool
    {
        return $this->check($ability, $arguments);
    }

    /**
     * Determine if any of the given abilities should be denied for the current user.
     */
    public function denies(iterable|UnitEnum|string $ability, mixed $arguments = []): bool
    {
        return ! $this->allows($ability, $arguments);
    }

    /**
     * Determine if all of the given abilities should be granted for the current user.
     */
    public function check(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool
    {
        foreach (is_iterable($abilities) ? $abilities : [$abilities] as $ability) {
            if (! $this->inspect($ability, $arguments)->allowed()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if any one of the given abilities should be granted for the current user.
     */
    public function any(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool
    {
        foreach (is_iterable($abilities) ? $abilities : [$abilities] as $ability) {
            if ($this->check($ability, $arguments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if all of the given abilities should be denied for the current user.
     */
    public function none(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool
    {
        return ! $this->any($abilities, $arguments);
    }

    /**
     * Determine if the given ability should be granted for the current user.
     *
     * @throws AuthorizationException
     */
    public function authorize(UnitEnum|string $ability, mixed $arguments = []): Response
    {
        return $this->inspect($ability, $arguments)->authorize();
    }

    /**
     * Inspect the user for the given ability.
     */
    public function inspect(UnitEnum|string $ability, mixed $arguments = []): Response
    {
        try {
            $result = $this->raw((string) enum_value($ability), $arguments);

            if ($result instanceof Response) {
                return $result;
            }

            return $result
                ? Response::allow()
                : ($this->defaultDenialResponse ?? Response::deny());
        } catch (AuthorizationException $e) {
            return $e->toResponse();
        }
    }

    /**
     * Get the raw result from the authorization callback.
     *
     * @throws AuthorizationException
     */
    public function raw(string $ability, mixed $arguments = []): mixed
    {
        $arguments = Arr::wrap($arguments);

        $user = $this->resolveUser();

        // First we will call the "before" callbacks for the Gate. If any of these give
        // back a non-null response, we will immediately return that result in order
        // to let the developers override all checks for some authorization cases.
        $result = $this->callBeforeCallbacks(
            $user,
            $ability,
            $arguments
        );

        $result ??= $this->callAuthCallback($user, $ability, $arguments);

        // After calling the authorization callback, we will call the "after" callbacks
        // that are registered with the Gate, which allows a developer to do logging
        // if that is required for this application. Then we'll return the result.
        $result = $this->callAfterCallbacks(
            $user,
            $ability,
            $arguments,
            $result
        );

        $this->dispatchGateEvaluatedEvent($user, $ability, $arguments, $result);

        return $result;
    }

    /**
     * Determine whether the callback/method can be called with the given user.
     */
    protected function canBeCalledWithUser(mixed $user, mixed $class, ?string $method = null): bool
    {
        if (! is_null($user)) {
            return true;
        }

        if (! is_null($method)) {
            return $this->methodAllowsGuests($class, $method);
        }

        if (is_array($class)) {
            $className = is_string($class[0]) ? $class[0] : $class[0]::class;

            return $this->methodAllowsGuests($className, $class[1]);
        }

        return $this->callbackAllowsGuests($class);
    }

    /**
     * Determine whether guest eligibility can be shared across gates.
     */
    private static function usesDefaultGuestParameterCheck(): bool
    {
        return self::$defaultGuestParameterChecks[static::class] ??= (new ReflectionMethod(
            static::class,
            'parameterAllowsGuests'
        ))->class === self::class;
    }

    /**
     * Determine if the given class method allows guests.
     */
    protected function methodAllowsGuests(mixed $class, string $method): bool
    {
        $className = is_string($class) ? $class : $class::class;
        $key = $className . '::' . $method;
        $cacheable = static::class === self::class || self::usesDefaultGuestParameterCheck();

        if ($cacheable && ($allowed = static::$guestMethodCache[$key] ?? null) !== null) {
            return $allowed;
        }

        try {
            $reflection = new ReflectionClass($className);

            if (! $reflection->hasMethod($method)) {
                return false;
            }

            $target = $reflection->getMethod($method);
        } catch (Exception) {
            return false;
        }

        $parameters = $target->getParameters();
        $allowed = isset($parameters[0]) && $this->parameterAllowsGuests($parameters[0]);

        if ($cacheable && $reflection->name === $className && $target->name === $method) {
            static::$guestMethodCache[$key] = $allowed;
        }

        return $allowed;
    }

    /**
     * Determine if the callback allows guests.
     */
    protected function callbackAllowsGuests(callable $callback): bool
    {
        if (is_object($callback) && (static::class === self::class || self::usesDefaultGuestParameterCheck())) {
            $cache = static::$guestCallbackCache ??= new WeakMap;

            return $cache[$callback] ??= $this->resolveCallbackAllowsGuests($callback);
        }

        return $this->resolveCallbackAllowsGuests($callback);
    }

    /**
     * Resolve whether a callable allows guest users via reflection.
     */
    private function resolveCallbackAllowsGuests(callable $callback): bool
    {
        $parameters = (new ReflectionFunction(
            Closure::fromCallable($callback)
        ))->getParameters();

        return isset($parameters[0]) && $this->parameterAllowsGuests($parameters[0]);
    }

    /**
     * Determine if the given parameter allows guests.
     */
    protected function parameterAllowsGuests(ReflectionParameter $parameter): bool
    {
        return ($parameter->hasType() && $parameter->allowsNull())
               || ($parameter->isDefaultValueAvailable() && is_null($parameter->getDefaultValue()));
    }

    /**
     * Resolve and call the appropriate authorization callback.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function callAuthCallback(mixed $user, string $ability, array $arguments): bool|Response|null
    {
        // A subclass may override resolveAuthCallback() or resolvePolicyCallback(), so it is given the
        // callback they return. The base gate makes the calls that callback would make, with no closure
        // built per check: keep the two in step.
        if (static::class !== self::class) {
            $callback = $this->resolveAuthCallback($user, $ability, $arguments);

            return $callback($user, ...$arguments);
        }

        if (isset($arguments[0])
            && (is_object($arguments[0]) || is_string($arguments[0]))
            && ! is_null($policy = $this->getPolicyFor($arguments[0]))
            && is_callable([$policy, $method = $this->formatAbilityToMethod($ability)])) {
            return $this->callPolicyBefore($policy, $user, $ability, $arguments)
                ?? $this->callPolicyMethod($policy, $method, $user, $arguments);
        }

        $callback = $user !== null
            ? ($this->abilities[$ability] ?? null)
            : $this->resolveAbilityCallback($user, $ability);

        return $callback === null ? null : $callback($user, ...$arguments);
    }

    /**
     * Call all of the before callbacks and return if a result is given.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function callBeforeCallbacks(mixed $user, string $ability, array $arguments): mixed
    {
        foreach ($this->beforeCallbacks as $before) {
            if (! $this->canBeCalledWithUser($user, $before)) {
                continue;
            }

            if (! is_null($result = $before($user, $ability, $arguments))) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Call all of the after callbacks with check result.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function callAfterCallbacks(mixed $user, string $ability, array $arguments, bool|Response|null $result): bool|Response|null
    {
        foreach ($this->afterCallbacks as $after) {
            if (! $this->canBeCalledWithUser($user, $after)) {
                continue;
            }

            $afterResult = $after($user, $ability, $result, $arguments);

            $result ??= $afterResult;
        }

        return $result;
    }

    /**
     * Dispatch a gate evaluation event.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function dispatchGateEvaluatedEvent(mixed $user, string $ability, array $arguments, bool|Response|null $result): void
    {
        if (! $this->container->bound(Dispatcher::class)) {
            return;
        }

        $events = $this->container->make(Dispatcher::class);

        if ($events->hasListeners(GateEvaluated::class)) {
            $events->dispatch(new GateEvaluated($user, $ability, $result, $arguments));
        }
    }

    /**
     * Resolve the callable for the given ability and arguments.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function resolveAuthCallback(mixed $user, string $ability, array $arguments): callable
    {
        // Gates also accept plain data; only classes and objects can identify a policy.
        if (isset($arguments[0])
            && (is_object($arguments[0]) || is_string($arguments[0]))
            && ! is_null($policy = $this->getPolicyFor($arguments[0]))
            && $callback = $this->resolvePolicyCallback($user, $ability, $arguments, $policy)) {
            return $callback;
        }

        return $this->resolveAbilityCallback($user, $ability) ?? function () {};
    }

    /**
     * Resolve the callable defined for the given ability.
     */
    private function resolveAbilityCallback(mixed $user, string $ability): ?callable
    {
        if (isset($this->stringCallbacks[$ability])) {
            [$class, $method] = Str::parseCallback($this->stringCallbacks[$ability]);

            return $this->canBeCalledWithUser($user, $class, $method ?: '__invoke')
                ? $this->abilities[$ability]
                : null;
        }

        if (isset($this->abilities[$ability])
            && $this->canBeCalledWithUser($user, $this->abilities[$ability])) {
            return $this->abilities[$ability];
        }

        return null;
    }

    /**
     * Get a policy instance for a given class.
     */
    public function getPolicyFor(object|string $class): mixed
    {
        if (is_object($class)) {
            $class = $class::class;
        }

        // Explicitly registered policies are a fast hash lookup, so they bypass the cache.
        if (isset($this->policies[$class])) {
            return $this->resolvePolicy($this->policies[$class]);
        }

        $policyClass = $this->policyClassCache[$class] ?? null;

        if ($policyClass === null) {
            // Cache only declared model names. Normalize other guesses so the container doesn't
            // cache a policy instance per user-supplied spelling. Register policies explicitly
            // when those inputs rely on container configuration for PHP class aliases.
            $isDeclaredClass = class_exists($class) && (new ReflectionClass($class))->getName() === $class;
            $policyClass = $this->resolvePolicyClass($class, $isDeclaredClass);

            if ($isDeclaredClass) {
                $this->policyClassCache ??= new ArrayObject;
                $this->policyClassCache[$class] = $policyClass;
            }
        }

        return $policyClass !== false
            ? $this->resolvePolicy($policyClass)
            : null;
    }

    /**
     * Resolve the policy class for the given model class.
     *
     * Checks the UsePolicy attribute, convention-based guessing, subclass
     * fallback, and inherited UsePolicy attributes. Returns the policy class
     * string or false if no policy is found.
     */
    private function resolvePolicyClass(string $class, bool $isDeclaredClass): string|false
    {
        $policy = $this->getPolicyFromAttribute($class);

        if (! is_null($policy)) {
            return $policy;
        }

        foreach ($this->guessPolicyName($class) as $guessedPolicy) {
            if (class_exists($guessedPolicy)) {
                return $isDeclaredClass ? $guessedPolicy : (new ReflectionClass($guessedPolicy))->getName();
            }
        }

        foreach ($this->policies as $expected => $policy) {
            if (is_subclass_of($class, $expected)) {
                return $policy;
            }
        }

        return $this->getPolicyFromAttribute($class, includeParents: true) ?? false;
    }

    /**
     * Get the policy class from the UsePolicy attribute.
     *
     * @return null|class-string
     */
    protected function getPolicyFromAttribute(string $class, bool $includeParents = false): ?string
    {
        if (! class_exists($class)) {
            return null;
        }

        $reflection = new ReflectionClass($class);

        do {
            $attributes = $reflection->getAttributes(UsePolicy::class);

            if ($attributes !== []) {
                return $attributes[0]->newInstance()->class;
            }
        } while ($includeParents && $reflection = $reflection->getParentClass());

        return null;
    }

    /**
     * Guess the policy name for the given class.
     *
     * @return array<array-key, string>
     */
    protected function guessPolicyName(string $class): array
    {
        if ($this->guessPolicyNamesUsingCallback) {
            return Arr::wrap(($this->guessPolicyNamesUsingCallback)($class));
        }

        $classDirname = str_replace('/', '\\', dirname(str_replace('\\', '/', $class)));

        $classDirnameSegments = explode('\\', $classDirname);

        $registry = $this->container->bound(ModuleRegistry::class)
            ? $this->container->make(ModuleRegistry::class)
            : null;

        $candidates = Collection::times(count($classDirnameSegments), function ($index) use ($class, $classDirnameSegments) {
            $classDirname = implode('\\', array_slice($classDirnameSegments, 0, $index));

            return $classDirname . '\Policies\\' . class_basename($class) . 'Policy';
        })->when(str_contains($classDirname, '\Models\\'), function ($collection) use ($class, $classDirname) {
            return $collection->concat([str_replace('\Models\\', '\Policies\\', $classDirname) . '\\' . class_basename($class) . 'Policy'])
                ->concat([str_replace('\Models\\', '\Models\Policies\\', $classDirname) . '\\' . class_basename($class) . 'Policy']);
        });

        if ($registry !== null && ($module = $registry->forClass($class)) !== null) {
            // Unlike Laravel, a module class is only given a policy from its own module. The
            // candidates reach above the module's namespace, where a class with the same
            // name belongs to another module or to the application.
            $candidates = $candidates->filter(fn ($policy) => $registry->forClass($policy) === $module);
        }

        return Arr::wrap($candidates->reverse()->values()->first(function ($class) {
            return class_exists($class);
        }) ?: [$classDirname . '\Policies\\' . class_basename($class) . 'Policy']);
    }

    /**
     * Specify a callback to be used to guess policy names.
     *
     * The callback persists on the singleton Gate for the worker lifetime
     * and affects policy discovery in every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function guessPolicyNamesUsing(callable $callback): static
    {
        $this->guessPolicyNamesUsingCallback = $callback;

        // A custom guess callback changes how unregistered policies are resolved,
        // so detach from the cache shared with gates keeping the previous guesser.
        $this->policyClassCache = null;

        return $this;
    }

    /**
     * Build a policy class instance of the given type.
     */
    public function resolvePolicy(string $class): mixed
    {
        return $this->container->make($class);
    }

    /**
     * Resolve the callback for a policy check.
     *
     * @param array<array-key, mixed> $arguments
     * @return callable|false
     */
    protected function resolvePolicyCallback(mixed $user, string $ability, array $arguments, mixed $policy): bool|callable
    {
        $method = $this->formatAbilityToMethod($ability);

        if (! is_callable([$policy, $method])) {
            return false;
        }

        return function () use ($user, $ability, $arguments, $policy, $method) {
            // This callback will be responsible for calling the policy's before method and
            // running this policy method if necessary. This is used to when objects are
            // mapped to policy objects in the user's configurations or on this class.
            $result = $this->callPolicyBefore(
                $policy,
                $user,
                $ability,
                $arguments
            );

            // When we receive a non-null result from this before method, we will return it
            // as the "final" results. This will allow developers to override the checks
            // in this policy to return the result for all rules defined in the class.
            if (! is_null($result)) {
                return $result;
            }

            return $this->callPolicyMethod($policy, $method, $user, $arguments);
        };
    }

    /**
     * Call the "before" method on the given policy, if applicable.
     *
     * @param object $policy
     * @param array<array-key, mixed> $arguments
     */
    protected function callPolicyBefore(mixed $policy, mixed $user, string $ability, array $arguments): mixed
    {
        if (! method_exists($policy, 'before')) {
            return null;
        }

        if ($this->canBeCalledWithUser($user, $policy, 'before')) {
            return $policy->before($user, $ability, ...$arguments);
        }

        return null;
    }

    /**
     * Call the appropriate method on the given policy.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function callPolicyMethod(mixed $policy, string $method, mixed $user, array $arguments): mixed
    {
        // If this first argument is a string, that means they are passing a class name
        // to the policy. We will remove the first argument from this argument array
        // because this policy already knows what type of models it can authorize.
        if (isset($arguments[0]) && is_string($arguments[0])) {
            array_shift($arguments);
        }

        if (! is_callable([$policy, $method])) {
            return null;
        }

        if ($this->canBeCalledWithUser($user, $policy, $method)) {
            return $policy->{$method}($user, ...$arguments);
        }

        return null;
    }

    /**
     * Format the policy ability into a method name.
     */
    protected function formatAbilityToMethod(string $ability): string
    {
        if (! str_contains($ability, '-')) {
            return $ability;
        }

        if (isset(static::$abilityMethodCache[$ability])) {
            return static::$abilityMethodCache[$ability];
        }

        // Ability names can vary on every request. Evict in batches to avoid copying the cache on every miss at capacity.
        if (count(static::$abilityMethodCache) >= self::MAX_ABILITY_METHODS) {
            static::$abilityMethodCache = array_slice(
                static::$abilityMethodCache,
                intdiv(self::MAX_ABILITY_METHODS, 2),
                preserve_keys: true
            );
        }

        return static::$abilityMethodCache[$ability] = Str::camel($ability);
    }

    /**
     * Get a gate instance for the given user.
     */
    public function forUser(mixed $user): static
    {
        $gate = new static(
            $this->container,
            fn (): mixed => $user,
            $this->abilities,
            $this->policies,
            $this->beforeCallbacks,
            $this->afterCallbacks,
            $this->guessPolicyNamesUsingCallback,
        );

        $gate->defaultDenialResponse = $this->defaultDenialResponse;
        $gate->stringCallbacks = $this->stringCallbacks;

        // The new gate has the same policy configuration, so it shares resolved policies.
        $gate->policyClassCache = $this->policyClassCache ??= new ArrayObject;

        return $gate;
    }

    /**
     * Resolve the user from the user resolver.
     */
    protected function resolveUser(): mixed
    {
        return ($this->userResolver)();
    }

    /**
     * Get all of the defined abilities.
     */
    public function abilities(): array
    {
        return $this->abilities;
    }

    /**
     * Get all of the defined policies.
     */
    public function policies(): array
    {
        return $this->policies;
    }

    /**
     * Set the default denial response for gates and policies.
     *
     * The response persists on the singleton Gate for the worker lifetime and
     * affects authorization failures in every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function defaultDenialResponse(Response $response): static
    {
        $this->defaultDenialResponse = $response;

        return $this;
    }

    /**
     * Set the container instance used by the gate.
     *
     * Swaps the container on the singleton Gate used by every coroutine;
     * per-request use races across coroutines and breaks every concurrent
     * authorization check.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        return $this;
    }

    /**
     * Apply the policy's scope method to filter a query to authorized rows.
     *
     * A policy scope is preferred, with a scalar selection used as the fallback.
     *
     * @throws LogicException
     * @throws RuntimeException
     */
    public function scope(UnitEnum|string $ability, Builder $query): Builder
    {
        $ability = (string) enum_value($ability);
        $abilityMethod = $this->formatAbilityToMethod($ability);
        $scopeMethod = $abilityMethod . 'Scope';
        $selectMethod = $abilityMethod . 'Select';

        [$user, $policy, $method, $beforeResult] = $this->resolveQueryPolicy(
            $ability,
            $query,
            $scopeMethod,
            $selectMethod,
        );

        if ($beforeResult === true) {
            return $query;
        }

        if ($beforeResult === false) {
            return $this->denyQuery($query);
        }

        /** @var string $method */
        if (! $this->canBeCalledWithUser($user, $policy, $method)) {
            return $this->denyQuery($query);
        }

        if ($method === $scopeMethod) {
            $this->callPolicyScope($policy, $method, $user, $query);

            return $query;
        }

        $selection = $this->callPolicySelection($policy, $method, $user, $query);

        $query->applyScopeCallback(function (Builder $scopeQuery) use ($selection): void {
            if ($selection instanceof ExpressionContract) {
                $scopeQuery->whereRaw(sprintf(
                    '(%s)',
                    $selection->getValue($scopeQuery->getQuery()->getGrammar()),
                ));
            } else {
                $scopeQuery->whereRaw(
                    '(' . $selection->toSql() . ')',
                    $selection->getBindings(),
                );
            }
        });

        return $query;
    }

    /**
     * Get a scalar boolean selection from the policy for per-row authorization.
     *
     * @throws LogicException
     * @throws RuntimeException
     */
    public function select(UnitEnum|string $ability, Builder|Model|string $query): ExpressionContract|QueryBuilder
    {
        $ability = (string) enum_value($ability);

        if (! $query instanceof Builder) {
            $query = is_object($query)
                ? $query->newQuery()
                : (new $query)->newQuery();
        }

        $abilityMethod = $this->formatAbilityToMethod($ability);
        $selectMethod = $abilityMethod . 'Select';
        $scopeMethod = $abilityMethod . 'Scope';

        [$user, $policy, $method, $beforeResult] = $this->resolveQueryPolicy(
            $ability,
            $query,
            $selectMethod,
            $scopeMethod,
        );

        if ($beforeResult === true) {
            return new Expression('true');
        }

        if ($beforeResult === false) {
            return new Expression('false');
        }

        /** @var string $method */
        if (! $this->canBeCalledWithUser($user, $policy, $method)) {
            return new Expression('false');
        }

        if ($method === $selectMethod) {
            $selection = $this->callPolicySelection($policy, $method, $user, $query);

            if ($selection instanceof ExpressionContract) {
                return new Expression(sprintf(
                    'coalesce((%s), false)',
                    $selection->getValue($query->getQuery()->getGrammar()),
                ));
            }

            return $selection->newQuery()->selectRaw(
                'coalesce((' . $selection->toSql() . '), false)',
                $selection->getBindings(),
            );
        }

        return $this->buildScopeSelection($ability, $policy, $method, $user, $query);
    }

    /**
     * Resolve the policy method and authorization state for a query operation.
     *
     * @param Builder<*> $query
     * @return array{mixed, mixed, null|string, mixed}
     */
    protected function resolveQueryPolicy(
        string $ability,
        Builder $query,
        string $nativeMethod,
        string $fallbackMethod,
    ): array {
        $user = $this->resolveUser();
        $beforeResult = $this->callBeforeCallbacks($user, $ability, [$query->getModel()]);

        if ($beforeResult === true || $beforeResult === false) {
            return [$user, null, null, $beforeResult];
        }

        $policy = $this->getPolicyFor($query->getModel());

        if ($policy && is_callable([$policy, $nativeMethod])) {
            $method = $nativeMethod;
        } elseif ($policy && is_callable([$policy, $fallbackMethod])) {
            $method = $fallbackMethod;
        } else {
            throw new RuntimeException(
                'Policy [' . ($policy ? $policy::class : 'null')
                . '] does not define an [' . $nativeMethod . '] or [' . $fallbackMethod . '] method.'
            );
        }

        $beforeResult = $this->callPolicyBefore($policy, $user, $ability, [$query->getModel()]);

        return [$user, $policy, $method, $beforeResult];
    }

    /**
     * Deny every row on the given query.
     *
     * Scope grouping prevents an existing caller OR from bypassing the denial.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    protected function denyQuery(Builder $query): Builder
    {
        return $query->applyScopeCallback(function (Builder $scopeQuery): void {
            $scopeQuery->whereRaw('0 = 1');
        });
    }

    /**
     * Apply a policy scope to the given query.
     *
     * @param Builder<*> $query
     *
     * @throws LogicException
     */
    protected function callPolicyScope(mixed $policy, string $method, mixed $user, Builder $query): void
    {
        $scopeResult = null;

        $query->applyScopeCallback(function (Builder $scopeQuery) use (&$scopeResult, $policy, $method, $user): void {
            $scopeResult = $policy->{$method}($user, $scopeQuery);
        });

        if ($scopeResult !== $query) {
            throw new LogicException(
                'Policy [' . $policy::class . '] query scope [' . $method
                . '] must return the same Eloquent builder instance it receives.'
            );
        }
    }

    /**
     * Get a scalar boolean selection from a policy method.
     *
     * @param Builder<*> $query
     */
    protected function callPolicySelection(
        mixed $policy,
        string $method,
        mixed $user,
        Builder $query,
    ): ExpressionContract|QueryBuilder {
        return $policy->{$method}($user, $query);
    }

    /**
     * Build a correlated scalar selection from a policy scope.
     *
     * @param Builder<*> $query
     *
     * @throws LogicException
     */
    protected function buildScopeSelection(
        string $ability,
        mixed $policy,
        string $method,
        mixed $user,
        Builder $query,
    ): QueryBuilder {
        $outerModel = $query->getModel();
        $keyName = $outerModel->getKeyName();

        if ($keyName === '') {
            throw new LogicException(
                'Cannot derive a query-policy selection for model [' . $outerModel::class
                . '] because it does not define a primary key.'
            );
        }

        $alias = 'hypervel_reserved_' . hash(
            'xxh128',
            $outerModel::class . "\0" . $ability,
        );
        $table = $outerModel->getTable();
        $innerModel = $outerModel->newInstance();
        $innerQuery = $innerModel
            ->newQueryWithoutRelationships()
            ->withoutGlobalScopes();

        $innerQuery->from($table . ' as ' . $alias);
        $innerModel->setTable($alias);

        $this->callPolicyScope($policy, $method, $user, $innerQuery);

        $innerQuery->whereColumn(
            $innerModel->qualifyColumn($keyName),
            $query->qualifyColumn($outerModel->getQualifiedKeyName()),
        );

        $innerBaseQuery = $innerQuery->toBase();

        return $query->getQuery()->newQuery()->selectRaw(
            'exists (' . $innerBaseQuery->toSql() . ')',
            $innerBaseQuery->getBindings(),
        );
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$defaultGuestParameterChecks = [];
        static::$guestMethodCache = [];
        static::$guestCallbackCache = null;
        static::$abilityMethodCache = [];
    }
}
