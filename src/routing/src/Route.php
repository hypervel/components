<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use BackedEnum;
use Closure;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Http\Request;
use Hypervel\Routing\Attributes\Controllers\Middleware as MiddlewareAttribute;
use Hypervel\Routing\Attributes\Controllers\WithoutMiddleware;
use Hypervel\Routing\Contracts\CallableDispatcher;
use Hypervel\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Hypervel\Routing\Controllers\HasMiddleware;
use Hypervel\Routing\Controllers\Middleware;
use Hypervel\Routing\Matching\HostValidator;
use Hypervel\Routing\Matching\MethodValidator;
use Hypervel\Routing\Matching\PortValidator;
use Hypervel\Routing\Matching\SchemeValidator;
use Hypervel\Routing\Matching\UriValidator;
use Hypervel\Routing\Matching\ValidatorInterface;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native as NativeSerializer;
use Laravel\SerializableClosure\Serializers\Signed as SignedSerializer;
use Laravel\SerializableClosure\Support\SelfReference;
use Laravel\SerializableClosure\UnsignedSerializableClosure;
use LogicException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionParameter;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\CompiledRoute;
use Symfony\Component\Routing\Route as SymfonyRoute;
use UnexpectedValueException;
use UnitEnum;

use function array_any;
use function array_fill_keys;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_last;
use function array_map;
use function array_merge;
use function array_search;
use function array_values;
use function explode;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_a;
use function is_array;
use function is_int;
use function is_null;
use function is_string;
use function ltrim;
use function method_exists;
use function preg_last_error_msg;
use function preg_match_all;
use function preg_replace;
use function rtrim;
use function serialize;
use function spl_object_id;
use function str_replace;
use function str_starts_with;
use function trim;
use function unserialize;

class Route
{
    use Conditionable;
    use CreatesRegularExpressionRouteConstraints;
    use FiltersControllerMiddleware;
    use Macroable;
    use ResolvesRouteDependencies;

    /**
     * Context key for coroutine-local route parameters.
     *
     * Route objects are cached and shared across coroutines, so per-request
     * mutable state (parameters, controller instances) must be stored in
     * coroutine-local Context rather than on the Route instance.
     */
    private const string PARAMS_CONTEXT_KEY_PREFIX = '__routing.parameters.';

    /**
     * Context key for coroutine-local original route parameters.
     */
    private const string ORIGINAL_PARAMS_CONTEXT_KEY_PREFIX = '__routing.original_parameters.';

    /**
     * Context key prefix for coroutine-local controller instances.
     */
    private const string CONTROLLER_CONTEXT_KEY_PREFIX = '__routing.controller.';

    /**
     * The URI pattern the route responds to.
     */
    public string $uri;

    /**
     * The HTTP methods the route responds to.
     *
     * @var array<int, string>
     */
    public array $methods;

    /**
     * The route action array.
     *
     * @var array<array-key, mixed>
     */
    public array $action;

    /**
     * Indicates whether the route is a fallback route.
     */
    public bool $isFallback = false;

    /**
     * The default values for the route.
     *
     * @var array<string, mixed>
     */
    public array $defaults = [];

    /**
     * The regular expression requirements.
     *
     * @var array<string, string>
     */
    public array $wheres = [];

    /**
     * The parameter names for the route.
     *
     * @var null|list<string>
     */
    public ?array $parameterNames = null;

    /**
     * The optional parameter names for the route.
     *
     * @var null|array<string, null>
     */
    protected ?array $optionalParameterNames = null;

    /**
     * Indicates "trashed" models can be retrieved when resolving implicit model bindings for this route.
     */
    protected bool $withTrashedBindings = false;

    /**
     * Indicates the maximum number of seconds the route should acquire a session lock for.
     */
    protected ?int $lockSeconds = null;

    /**
     * Indicates the maximum number of seconds the route should wait while attempting to acquire a session lock.
     */
    protected ?int $waitSeconds = null;

    /**
     * Indicates if the route should use a read-only session.
     */
    protected bool $readOnlySession = false;

    /**
     * The gathered middleware when it can be shared across requests.
     *
     * @var null|list<Closure|string>
     */
    public ?array $computedMiddleware = null;

    /**
     * The cached resolved middleware with class names expanded and groups resolved.
     *
     * Computed by Router::gatherRouteMiddleware() from the $computedMiddleware
     * list. Cached here because the router's middleware aliases and groups are
     * stable after boot in Swoole workers.
     *
     * @var null|array<int, mixed>
     */
    public ?array $resolvedMiddleware = null;

    /**
     * The cached pipeline descriptors for resolved class-string middleware.
     *
     * @var null|array<int, mixed>
     */
    public ?array $middlewareDescriptors = null;

    /**
     * The gathered middleware list the compiled pipeline was built from.
     *
     * Stable overrides producing an equal list reuse the compiled pipeline.
     *
     * @var null|array<int, mixed>
     */
    public ?array $pipelineMiddleware = null;

    /**
     * The reusable route middleware pipeline.
     *
     * Each invocation supplies its own request, resolves descriptor middleware
     * without caching the instance, and applies the pipeline's execution hooks.
     */
    public ?Closure $middlewarePipeline = null;

    /**
     * The compiled version of the route.
     *
     * Safe to cache on the Route instance — immutable after compilation,
     * persists for the worker lifetime.
     */
    public ?CompiledRoute $compiled = null;

    /**
     * The resolved callable for the route.
     *
     * Serialized closures are decoded once. Direct callable objects are retained
     * on the shared route for the worker lifetime.
     *
     * @var null|(callable&object)
     */
    protected ?object $callable = null;

    /**
     * The resolved missing model handler for the route.
     *
     * Same caching rationale as $callable — avoids repeated unserialize().
     */
    protected ?Closure $missing = null;

    /**
     * The cached callable dispatcher instance.
     */
    protected ?CallableDispatcher $callableDispatcher = null;

    /**
     * The cached controller instance for worker-shared (singleton) controllers.
     */
    protected mixed $controller = null;

    /**
     * The container revision that supplied the cached controller.
     */
    private ?int $controllerRevision = null;

    /**
     * Whether any coroutine may have a controller to clear on its next dispatch.
     */
    private bool $hasLocalController = false;

    private ?int $parameterContextObjectId = null;

    private string $parametersContextKey = '';

    private string $originalParametersContextKey = '';

    /**
     * Stable attributes for a controller whose instance middleware must be read on each dispatch.
     *
     * @var null|list<Closure|string>
     */
    private ?array $instanceMiddlewareAttributes = null;

    /**
     * The "uses" action last inspected, whether it names a controller, and its parsed callback.
     *
     * Kept with the value it was derived from, so replacing the action is noticed without a reset.
     *
     * @var null|array{0: mixed, 1: bool, 2: null|array{string, string}}
     */
    private ?array $controllerAction = null;

    /**
     * The cached controller dispatcher instance.
     */
    protected ?ControllerDispatcherContract $controllerDispatcher = null;

    /**
     * The router instance used by the route.
     */
    protected ?Router $router = null;

    /**
     * The container instance used by the route.
     */
    protected ?Container $container = null;

    /**
     * The fields that implicit binding should use for a given parameter.
     *
     * @var array<string, ?string>
     */
    protected array $bindingFields = [];

    /**
     * The validators used by the routes.
     *
     * @var null|array<int, ValidatorInterface>
     */
    public static ?array $validators = null;

    /**
     * Create a new Route instance.
     *
     * @param array<int, string>|string $methods
     * @param null|array<array-key, mixed>|callable $action
     */
    public function __construct(array|string $methods, string $uri, callable|array|null $action)
    {
        $this->uri = $uri;
        $this->methods = (array) $methods;
        $this->action = Arr::except($this->parseAction($action), ['prefix']);

        if (in_array('GET', $this->methods) && ! in_array('HEAD', $this->methods)) {
            $this->methods[] = 'HEAD';
        }

        $this->prefix(is_array($action) ? Arr::get($action, 'prefix') : '');

        if (isset($this->action['domain'])) {
            $this->domain($this->action['domain']);
        }
    }

    /**
     * Parse the route action into a standard array.
     *
     * @param null|array<array-key, mixed>|callable $action
     * @return array<array-key, mixed>
     *
     * @throws UnexpectedValueException
     */
    protected function parseAction(callable|array|null $action): array
    {
        return RouteAction::parse($this->uri, $action);
    }

    /**
     * Run the route action and return the response.
     */
    public function run(): mixed
    {
        $this->container = $this->container ?: new Container;

        try {
            if ($this->isControllerAction()) {
                return $this->runController();
            }

            return $this->runCallable();
        } catch (HttpResponseException $exception) {
            return $exception->getResponse();
        }
    }

    /**
     * Check whether the route's action is a controller.
     */
    protected function isControllerAction(): bool
    {
        $uses = $this->action['uses'];

        // A request asks this several times, so the answer is kept for the action it was derived from.
        if ($this->controllerAction === null || $this->controllerAction[0] !== $uses) {
            $this->controllerAction = [$uses, is_string($uses) && ! $this->isSerializedClosure(), null];
        }

        return $this->controllerAction[1];
    }

    /**
     * Run the callable route action and return the response.
     */
    protected function runCallable(): mixed
    {
        $callable = $this->callable ??= $this->isSerializedClosure()
            ? unserialize($this->action['uses'], ['allowed_classes' => [
                SerializableClosure::class,
                UnsignedSerializableClosure::class,
                NativeSerializer::class,
                SignedSerializer::class,
                SelfReference::class,
            ]])->getClosure()
            : $this->action['uses'];

        return $this->callableDispatcher()->dispatch($this, $callable);
    }

    /**
     * Get the callable dispatcher for the route.
     */
    protected function callableDispatcher(): CallableDispatcher
    {
        // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
        return $this->callableDispatcher ??= $this->container->make(CallableDispatcher::class);
    }

    /**
     * Determine if the route action is a serialized Closure.
     */
    protected function isSerializedClosure(): bool
    {
        return RouteAction::containsSerializedClosure($this->action);
    }

    /**
     * Run the controller route action and return the response.
     *
     * @throws NotFoundHttpException
     */
    protected function runController(): mixed
    {
        return $this->controllerDispatcher()->dispatch(
            $this,
            $this->getController(),
            $this->getControllerMethod()
        );
    }

    /**
     * Get the controller instance for the route.
     *
     * Middleware and dispatch need the same instance within a request. Only
     * controllers the container can reuse across requests belong on the route.
     */
    public function getController(): mixed
    {
        if (! $this->isControllerAction()) {
            return null;
        }

        if ($this->controller !== null) {
            // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
            if ($this->controllerRevision === $this->container->resolutionRevision()) {
                return $this->controller;
            }

            $this->forgetControllerAndMiddleware();
        }

        if ($this->hasLocalController && ($controller = CoroutineContext::get($this->controllerContextKey())) !== null) {
            return $controller;
        }

        $class = ltrim((string) $this->getControllerClass(), '\\');
        // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
        $controller = $this->container->make($class);

        // Binding attributes can establish the lifetime during the first resolution.
        // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
        if ($this->container->canReuseSharedInstance($class, $controller)) {
            if ($this->instanceMiddlewareAttributes !== null) {
                $this->forgetControllerAndMiddleware();
            }

            // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
            $this->controllerRevision = $this->container->resolutionRevision();

            return $this->controller = $controller;
        }

        $this->hasLocalController = true;

        return CoroutineContext::set($this->controllerContextKey(), $controller);
    }

    /**
     * Get this route's coroutine-local controller context key.
     */
    private function controllerContextKey(): string
    {
        return self::CONTROLLER_CONTEXT_KEY_PREFIX . spl_object_id($this);
    }

    /**
     * Get the controller class used for the route.
     */
    public function getControllerClass(): ?string
    {
        return $this->isControllerAction() ? $this->parseControllerCallback()[0] : null;
    }

    /**
     * Get the controller method used for the route.
     */
    protected function getControllerMethod(): string
    {
        return $this->parseControllerCallback()[1];
    }

    /**
     * Parse the controller.
     *
     * @return array{string, string}
     */
    protected function parseControllerCallback(): array
    {
        $uses = $this->action['uses'];

        if ($this->controllerAction !== null && $this->controllerAction[0] === $uses) {
            return $this->controllerAction[2] ??= Str::parseCallback($uses, '__invoke');
        }

        return Str::parseCallback($uses, '__invoke');
    }

    /**
     * Flush the cached controller state on the route.
     *
     * Clears caches on the worker-shared route and evicts its
     * controller class from the container.
     *
     * Clears both the route-level property cache (for worker-shared controllers)
     * and the coroutine Context entry (for scoped/bound controllers), plus the
     * container's auto-singleton cache so make() creates a fresh instance.
     */
    #[BootOrTestsOnly]
    public function flushController(): void
    {
        $this->forgetControllerAndMiddleware();

        if ($this->isControllerAction()) {
            $class = ltrim((string) $this->getControllerClass(), '\\');
            $this->container?->forgetInstance($class);
        }
    }

    /**
     * Clear the controller and middleware derived from this action and container.
     */
    private function forgetControllerAndMiddleware(): void
    {
        $this->computedMiddleware = null;
        $this->instanceMiddlewareAttributes = null;
        $this->controller = null;
        $this->controllerAction = null;
        $this->controllerRevision = null;
        $this->middlewareDescriptors = null;
        $this->middlewarePipeline = null;
        $this->pipelineMiddleware = null;
        $this->resolvedMiddleware = null;

        CoroutineContext::forget($this->controllerContextKey());
    }

    /**
     * Determine if the route matches a given request.
     */
    public function matches(Request $request, bool $includingMethod = true): bool
    {
        $this->compileRoute();

        foreach (self::getValidators() as $validator) {
            if (! $includingMethod && $validator instanceof MethodValidator) {
                continue;
            }

            if (! $validator->matches($this, $request)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compile the route into a Symfony CompiledRoute instance.
     *
     * The compiled result is cached on the Route instance for the worker
     * lifetime — it's immutable after compilation and safe to share.
     */
    protected function compileRoute(): CompiledRoute
    {
        if (! $this->compiled) {
            $this->compiled = $this->toSymfonyRoute()->compile();
        }

        return $this->compiled;
    }

    /**
     * Ensure the route is compiled.
     *
     * Called during server boot pre-warming to populate the compiled regex
     * cache before fork, so workers inherit it via copy-on-write.
     */
    public function ensureCompiled(): void
    {
        $this->compileRoute();
    }

    /**
     * Rebuild the context keys when a route is cloned or restored from the route cache.
     */
    private function ensureParameterContextKeys(): void
    {
        $id = spl_object_id($this);

        if ($this->parameterContextObjectId !== $id) {
            $this->parameterContextObjectId = $id;
            $this->parametersContextKey = self::PARAMS_CONTEXT_KEY_PREFIX . $id;
            $this->originalParametersContextKey = self::ORIGINAL_PARAMS_CONTEXT_KEY_PREFIX . $id;
        }
    }

    /**
     * Bind the route to a given request for execution.
     *
     * Parameters are stored in coroutine Context, not on the Route instance,
     * because Route objects are cached and shared across coroutines.
     *
     * @return $this
     */
    public function bind(Request $request): static
    {
        $this->compileRoute();

        $parameters = (new RouteParameterBinder($this))->parameters($request);

        return $this->storeParameters($parameters);
    }

    /**
     * Bind parameters returned by the compiled route matcher.
     *
     * @internal
     *
     * @param array<string, mixed> $parameters
     * @return $this
     */
    public function bindFromCompiledMatch(array $parameters, Request $request): static
    {
        // A custom Route may override bind() semantics, so only the base class
        // can safely reuse parameters produced by Symfony's compiled matcher.
        if ($this::class !== self::class) {
            return $this->bind($request);
        }

        $this->compileRoute();

        // Keep the bound-empty context state, but avoid allocating a binder
        // when the compiled matcher cannot have produced route parameters.
        $parameters = $this->parameterNames() === [] && $this->defaults === []
            ? []
            : (new RouteParameterBinder($this))->parametersFromCompiledMatch($parameters);

        return $this->storeParameters($parameters);
    }

    /**
     * Store the route's current and original parameters for this coroutine.
     *
     * @param array<string, mixed> $parameters
     * @return $this
     */
    private function storeParameters(array $parameters): static
    {
        $this->ensureParameterContextKeys();

        // Two dispatches can share a coroutine. Reset only this route's controller
        // when a new dispatch starts, never when another route changes its binding.
        if ($this->hasLocalController) {
            CoroutineContext::forget(self::CONTROLLER_CONTEXT_KEY_PREFIX . $this->parameterContextObjectId);
        }

        CoroutineContext::setMany([
            $this->parametersContextKey => $parameters,
            $this->originalParametersContextKey => $parameters,
        ]);

        return $this;
    }

    /**
     * Determine if the route has parameters.
     */
    public function hasParameters(): bool
    {
        $this->ensureParameterContextKeys();

        return CoroutineContext::has($this->parametersContextKey);
    }

    /**
     * Determine if a given parameter exists on the route.
     */
    public function hasParameter(string $name): bool
    {
        if ($this->hasParameters()) {
            return array_key_exists($name, $this->parameters());
        }

        return false;
    }

    /**
     * Get a given parameter from the route.
     */
    public function parameter(string $name, mixed $default = null): mixed
    {
        return Arr::get($this->parameters(), $name, $default);
    }

    /**
     * Get original value of a given parameter from the route.
     */
    public function originalParameter(string $name, mixed $default = null): mixed
    {
        return Arr::get($this->originalParameters(), $name, $default);
    }

    /**
     * Set a parameter to the given value.
     */
    public function setParameter(string $name, mixed $value): void
    {
        $parameters = $this->parametersForUpdate();
        $parameters[$name] = $value;
        CoroutineContext::set($this->parametersContextKey, $parameters);
    }

    /**
     * Unset a parameter on the route if it is set.
     */
    public function forgetParameter(string $name): void
    {
        $parameters = $this->parametersForUpdate();
        unset($parameters[$name]);
        CoroutineContext::set($this->parametersContextKey, $parameters);
    }

    /**
     * Read the stored values even when a subclass filters the parameters it exposes.
     *
     * @return array<string, mixed>
     */
    private function parametersForUpdate(): array
    {
        $parameters = $this->parameters();

        if (static::class === self::class) {
            return $parameters;
        }

        $this->ensureParameterContextKeys();

        return CoroutineContext::get($this->parametersContextKey, []);
    }

    /**
     * Get the key / value list of parameters for the route.
     *
     * @return array<string, mixed>
     *
     * @throws LogicException
     */
    public function parameters(): array
    {
        $this->ensureParameterContextKeys();
        $parameters = CoroutineContext::get($this->parametersContextKey);

        if ($parameters !== null) {
            return $parameters;
        }

        throw new LogicException('Route is not bound.');
    }

    /**
     * Get the key / value list of original parameters for the route.
     *
     * @return array<string, mixed>
     *
     * @throws LogicException
     */
    public function originalParameters(): array
    {
        $this->ensureParameterContextKeys();
        $parameters = CoroutineContext::get($this->originalParametersContextKey);

        if ($parameters !== null) {
            return $parameters;
        }

        throw new LogicException('Route is not bound.');
    }

    /**
     * Get the key / value list of parameters without null values.
     *
     * @return array<string, mixed>
     */
    public function parametersWithoutNulls(): array
    {
        $parameters = $this->parameters();

        foreach ($parameters as $name => $value) {
            if ($value === null) {
                unset($parameters[$name]);
            }
        }

        return $parameters;
    }

    /**
     * Get all of the parameter names for the route.
     *
     * @return list<string>
     */
    public function parameterNames(): array
    {
        return $this->parameterNames ?? $this->parameterNames = $this->compileParameterNames();
    }

    /**
     * Get the parameter names for the route.
     *
     * @return list<string>
     */
    protected function compileParameterNames(): array
    {
        return $this->parameterNamesIn($this->getDomain() . $this->uri);
    }

    /**
     * Extract the parameter names from a domain or path.
     *
     * @return list<string>
     */
    private function parameterNamesIn(string $pattern): array
    {
        preg_match_all('/\{(.*?)\}/', $pattern, $matches);

        return array_map(fn ($match) => trim($match, '?'), $matches[1]);
    }

    /**
     * Get the parameters that are listed in the route / controller signature.
     *
     * @param array<string, mixed>|string $conditions
     * @return array<int, ReflectionParameter>
     */
    public function signatureParameters(array|string $conditions = []): array
    {
        if (is_string($conditions)) {
            $conditions = ['subClass' => $conditions];
        }

        return RouteSignatureParameters::fromAction($this->action, $conditions);
    }

    /**
     * Get the binding field for the given parameter.
     */
    public function bindingFieldFor(string|int $parameter): ?string
    {
        $fields = is_int($parameter) ? array_values($this->bindingFields) : $this->bindingFields;

        return $fields[$parameter] ?? null;
    }

    /**
     * Get the binding fields for the route.
     *
     * @return array<string, ?string>
     */
    public function bindingFields(): array
    {
        return $this->bindingFields;
    }

    /**
     * Set the binding fields for the route.
     *
     * @param array<string, ?string> $bindingFields
     * @return $this
     */
    public function setBindingFields(array $bindingFields): static
    {
        $this->bindingFields = $bindingFields;

        return $this;
    }

    /**
     * Get the parent parameter of the given parameter.
     */
    public function parentOfParameter(string $parameter): mixed
    {
        $parameters = $this->parameters();
        $keys = array_keys($parameters);
        $key = array_search($parameter, $keys);

        if ($key === 0 || $key === false) {
            return null;
        }

        return $parameters[$keys[$key - 1]];
    }

    /**
     * Allow "trashed" models to be retrieved when resolving implicit model bindings for this route.
     *
     * @return $this
     */
    public function withTrashed(bool $withTrashed = true): static
    {
        $this->withTrashedBindings = $withTrashed;

        return $this;
    }

    /**
     * Determine if the route allows "trashed" models to be retrieved when resolving implicit model bindings.
     */
    public function allowsTrashedBindings(): bool
    {
        return $this->withTrashedBindings;
    }

    /**
     * Set a default value for the route.
     *
     * @return $this
     */
    public function defaults(string $key, mixed $value): static
    {
        $this->defaults[$key] = $value;

        return $this;
    }

    /**
     * Set the default values for the route.
     *
     * @param array<string, mixed> $defaults
     * @return $this
     */
    public function setDefaults(array $defaults): static
    {
        $this->defaults = $defaults;

        return $this;
    }

    /**
     * Set a regular expression requirement on the route.
     *
     * @param array<string, string>|string $name
     * @return $this
     */
    public function where(array|string $name, ?string $expression = null): static
    {
        foreach ($this->parseWhere($name, $expression) as $name => $expression) {
            // @phpstan-ignore assign.propertyType (a parameter named as a string comes with its expression)
            $this->wheres[$name] = $expression;
            $this->compiled = null;
        }

        return $this;
    }

    /**
     * Parse arguments to the where method into an array.
     *
     * @param array<string, string>|string $name
     * @return array<string, ?string>
     */
    protected function parseWhere(array|string $name, ?string $expression): array
    {
        return is_array($name) ? $name : [$name => $expression];
    }

    /**
     * Set a list of regular expression requirements on the route.
     *
     * @param array<string, string> $wheres
     * @return $this
     */
    public function setWheres(array $wheres): static
    {
        foreach ($wheres as $name => $expression) {
            $this->where($name, $expression);
        }

        return $this;
    }

    /**
     * Mark this route as a fallback route.
     *
     * @return $this
     */
    public function fallback(): static
    {
        $this->isFallback = true;

        return $this;
    }

    /**
     * Set the fallback value.
     *
     * @return $this
     */
    public function setFallback(bool $isFallback): static
    {
        $this->isFallback = $isFallback;

        return $this;
    }

    /**
     * Get the HTTP verbs the route responds to.
     *
     * @return array<int, string>
     */
    public function methods(): array
    {
        return $this->methods;
    }

    /**
     * Determine if the route only responds to HTTP requests.
     */
    public function httpOnly(): bool
    {
        return in_array('http', $this->action, true);
    }

    /**
     * Determine if the route only responds to HTTPS requests.
     */
    public function httpsOnly(): bool
    {
        return $this->secure();
    }

    /**
     * Determine if the route only responds to HTTPS requests.
     */
    public function secure(): bool
    {
        return in_array('https', $this->action, true);
    }

    /**
     * Get or set the domain for the route.
     *
     * @return ($domain is null ? null|string : $this)
     *
     * @throws InvalidArgumentException
     */
    public function domain(BackedEnum|string|null $domain = null): static|string|null
    {
        if (is_null($domain)) {
            return $this->getDomain();
        }

        if ($domain instanceof BackedEnum) {
            $domain = $domain->value;

            if (! is_string($domain)) {
                throw new InvalidArgumentException('Enum must be string backed.');
            }
        }

        $parsed = RouteUri::parse($domain);

        $this->resetRoutePattern(keepPath: true);
        $this->action['domain'] = $parsed->uri;
        $this->bindingFields = array_merge($this->bindingFields, $parsed->bindingFields);

        return $this;
    }

    /**
     * Keep only the binding fields from the part of the route that didn't change.
     */
    private function resetRoutePattern(bool $keepPath): void
    {
        $this->parameterNames = null;
        $this->optionalParameterNames = null;
        $this->compiled = null;

        if ($this->bindingFields !== []) {
            $unchanged = $keepPath ? $this->uri : ($this->getDomain() ?? '');
            $this->bindingFields = array_intersect_key(
                $this->bindingFields,
                array_flip($this->parameterNamesIn($unchanged))
            );
        }
    }

    /**
     * Get the domain defined for the route.
     */
    public function getDomain(): ?string
    {
        // @phpstan-ignore return.type (the domain action is a string)
        return isset($this->action['domain'])
            ? str_replace(['http://', 'https://'], '', $this->action['domain'])
            : null;
    }

    /**
     * Get or set the port for the route.
     */
    public function port(?int $port = null): static|int|null
    {
        if (is_null($port)) {
            return $this->getPort();
        }

        $this->action['port'] = $port;

        return $this;
    }

    /**
     * Get the port defined for the route.
     */
    public function getPort(): ?int
    {
        return isset($this->action['port']) ? (int) $this->action['port'] : null;
    }

    /**
     * Get the prefix of the route instance.
     */
    public function getPrefix(): ?string
    {
        return $this->action['prefix'] ?? null;
    }

    /**
     * Add a prefix to the route URI.
     *
     * @return $this
     */
    public function prefix(?string $prefix): static
    {
        $prefix ??= '';

        $this->updatePrefixOnAction($prefix);

        $uri = rtrim($prefix, '/') . '/' . ltrim($this->uri, '/');

        // The existing path has already had its binding fields stripped.
        $fields = $this->bindingFields;
        $route = $this->setUri($uri !== '/' ? trim($uri, '/') : $uri);
        $route->bindingFields = array_merge($route->bindingFields, $fields);

        return $route;
    }

    /**
     * Update the "prefix" attribute on the action array.
     */
    protected function updatePrefixOnAction(string $prefix): void
    {
        $newPrefix = trim(rtrim($prefix, '/') . '/' . ltrim($this->action['prefix'] ?? '', '/'), '/');

        if ($newPrefix !== '') {
            $this->action['prefix'] = $newPrefix;
        }
    }

    /**
     * Get the URI associated with the route.
     */
    public function uri(): string
    {
        return $this->uri;
    }

    /**
     * Set the URI that the route responds to.
     *
     * @return $this
     */
    public function setUri(string $uri): static
    {
        $this->resetRoutePattern(keepPath: false);
        $this->uri = $this->parseUri($uri);

        return $this;
    }

    /**
     * Parse the route URI and normalize / store any implicit binding fields.
     */
    protected function parseUri(string $uri): string
    {
        $parsed = RouteUri::parse($uri);

        $this->bindingFields = array_merge($parsed->bindingFields, $this->bindingFields);

        return $parsed->uri;
    }

    /**
     * Get the name of the route instance.
     */
    public function getName(): ?string
    {
        return $this->action['as'] ?? null;
    }

    /**
     * Add or change the route name.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function name(BackedEnum|string $name): static
    {
        if ($name instanceof BackedEnum && ! is_string($name = $name->value)) {
            throw new InvalidArgumentException('Enum must be string backed.');
        }

        $this->action['as'] = isset($this->action['as']) ? $this->action['as'] . $name : $name;

        return $this;
    }

    /**
     * Determine whether the route's name matches the given patterns.
     */
    public function named(mixed ...$patterns): bool
    {
        if (is_null($routeName = $this->getName())) {
            return false;
        }

        // Keep this loop to avoid an extra callback per item.
        foreach ($patterns as $pattern) {
            if (Str::is($pattern, $routeName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set the handler for the route.
     *
     * @param array{string, string}|Closure|string $action
     * @return $this
     */
    public function uses(Closure|array|string $action): static
    {
        if (is_array($action)) {
            $action = $action[0] . '@' . $action[1];
        }

        $attributes = $this->action;
        if ($action instanceof Closure) {
            unset($attributes['controller']);
        } else {
            $controller = $this->addGroupNamespaceToStringUses($action);
            $action = ['uses' => $controller, 'controller' => $controller];
        }

        return $this->setAction(array_merge($attributes, $this->parseAction($action)));
    }

    /**
     * Parse a string based action for the "uses" fluent method.
     */
    protected function addGroupNamespaceToStringUses(string $action): string
    {
        // @phpstan-ignore method.nonObject (the router gives a route its router when it is created)
        $groupStack = last($this->router->getGroupStack());

        if (isset($groupStack['namespace']) && ! str_starts_with($action, '\\')) {
            return $groupStack['namespace'] . '\\' . $action;
        }

        return $action;
    }

    /**
     * Get the action name for the route.
     */
    public function getActionName(): string
    {
        return $this->action['controller'] ?? 'Closure';
    }

    /**
     * Get the method name of the route action.
     */
    public function getActionMethod(): string
    {
        return array_last(explode('@', $this->getActionName()));
    }

    /**
     * Get the action array or one of its properties for the route.
     */
    public function getAction(?string $key = null): mixed
    {
        return Arr::get($this->action, $key);
    }

    /**
     * Set the action array for the route.
     *
     * @param array<array-key, mixed> $action
     * @return $this
     */
    public function setAction(array $action): static
    {
        $this->forgetControllerAndMiddleware();
        $previousDomain = $this->action['domain'] ?? null;
        $this->action = $action;
        $this->callable = null;
        $this->missing = null;

        if (($action['domain'] ?? null) !== $previousDomain) {
            if (isset($action['domain'])) {
                $this->domain($action['domain']);
            } else {
                $this->resetRoutePattern(keepPath: true);
            }
        }

        if (isset($this->action['can'])) {
            foreach ($this->action['can'] as $can) {
                $this->can($can[0], $can[1] ?? []);
            }
        }

        return $this;
    }

    /**
     * Get the value of the action that should be taken on a missing model exception.
     */
    public function getMissing(): ?Closure
    {
        if ($this->missing) {
            return $this->missing;
        }

        $missing = $this->action['missing'] ?? null;

        if (is_string($missing)
            && Str::startsWith($missing, [
                'O:47:"Laravel\SerializableClosure\SerializableClosure',
                'O:55:"Laravel\SerializableClosure\UnsignedSerializableClosure',
            ])) {
            return $this->missing = unserialize($missing, ['allowed_classes' => [
                SerializableClosure::class,
                UnsignedSerializableClosure::class,
                NativeSerializer::class,
                SignedSerializer::class,
                SelfReference::class,
            ]])->getClosure();
        }

        return $missing;
    }

    /**
     * Define the callable that should be invoked on a missing model exception.
     *
     * @return $this
     */
    public function missing(Closure $missing): static
    {
        $this->action['missing'] = $missing;
        $this->missing = null;

        return $this;
    }

    /**
     * Get all middleware, including the ones from the controller.
     *
     * @return list<Closure|string>
     */
    public function gatherMiddleware(): array
    {
        // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
        if ($this->controllerRevision !== null && $this->controllerRevision !== $this->container->resolutionRevision()) {
            $this->forgetControllerAndMiddleware();
        }

        if ($this->computedMiddleware !== null && $this->instanceMiddlewareAttributes === null) {
            return $this->computedMiddleware;
        }

        $middleware = Router::uniqueMiddleware(array_merge($this->middleware(), $this->controllerMiddleware()));

        if ($middleware === $this->computedMiddleware) {
            return $this->computedMiddleware;
        }

        // Reuse matching names, but never retain a closure bound to a request's controller.
        if ($this->instanceMiddlewareAttributes !== null
            && array_any($middleware, static fn (mixed $name): bool => ! is_string($name))
        ) {
            return $middleware;
        }

        $this->resolvedMiddleware = null;
        $this->middlewareDescriptors = null;

        return $this->computedMiddleware = $middleware;
    }

    /**
     * Get or set the middlewares attached to the route.
     *
     * @param null|array<int, string|Stringable>|string|Stringable $middleware
     * @return ($middleware is null ? array<int, Closure|string> : $this)
     */
    public function middleware(array|string|Stringable|null $middleware = null): static|array
    {
        if (is_null($middleware)) {
            return (array) ($this->action['middleware'] ?? []);
        }

        if (! is_array($middleware)) {
            $middleware = func_get_args();
        }

        foreach ($middleware as $index => $value) {
            $middleware[$index] = (string) $value;
        }

        $this->action['middleware'] = array_merge(
            (array) ($this->action['middleware'] ?? []),
            $middleware
        );

        return $this;
    }

    /**
     * Specify that the "Authorize" / "can" middleware should be applied to the route.
     *
     * @param array<int, string>|string $models
     * @return $this
     */
    public function can(UnitEnum|string $ability, array|string $models = []): static
    {
        $ability = enum_value($ability);

        return empty($models)
            ? $this->middleware(['can:' . $ability])
            : $this->middleware(['can:' . $ability . ',' . implode(',', Arr::wrap($models))]);
    }

    /**
     * Get the middleware for the route's controller.
     *
     * @return list<Closure|string>
     */
    public function controllerMiddleware(): array
    {
        if (! $this->isControllerAction()) {
            return [];
        }

        [$controllerClass, $controllerMethod] = $this->parseControllerCallback();
        $attributes = $this->instanceMiddlewareAttributes ?? $this->attributeProvidedControllerMiddleware($controllerClass, $controllerMethod);

        if (is_a($controllerClass, HasMiddleware::class, true)) {
            return array_merge($this->staticallyProvidedControllerMiddleware($controllerClass, $controllerMethod), $attributes);
        }

        if (! method_exists($controllerClass, 'getMiddleware')) {
            return $attributes;
        }

        $middleware = $this->controllerDispatcher()->getMiddleware($this->getController(), $controllerMethod);

        if ($this->controller === null) {
            $this->instanceMiddlewareAttributes = $attributes;
        }

        return array_merge($middleware, $attributes);
    }

    /**
     * Get the statically provided controller middleware for the given class and method.
     *
     * @return list<Closure|string>
     */
    protected function staticallyProvidedControllerMiddleware(string $class, string $method): array
    {
        return (new Collection($class::middleware()))
            ->map(function ($middleware) {
                return $middleware instanceof Middleware
                    ? $middleware
                    : new Middleware($middleware);
            })
            ->reject(function ($middleware) use ($method) {
                return static::methodExcludedByOptions(
                    $method,
                    ['only' => $middleware->only, 'except' => $middleware->except],
                );
            })
            ->map
            ->middleware
            ->flatten()
            ->values()
            ->all();
    }

    /**
     * Get the attribute provided controller middleware for the given class and method.
     *
     * @return list<Closure|string>
     */
    protected function attributeProvidedControllerMiddleware(string $class, string $method): array
    {
        return $this->controllerMiddlewareAttributes($class, $method, MiddlewareAttribute::class);
    }

    /**
     * Get the excluded middleware for the route's controller.
     *
     * @return list<string>
     */
    public function excludedControllerMiddleware(): array
    {
        if (! $this->isControllerAction()) {
            return [];
        }

        [$controllerClass, $controllerMethod] = $this->parseControllerCallback();

        return $this->attributeProvidedControllerMiddlewareExclusions($controllerClass, $controllerMethod);
    }

    /**
     * Get the attribute provided excluded controller middleware for the given class and method.
     *
     * @return list<string>
     */
    protected function attributeProvidedControllerMiddlewareExclusions(string $class, string $method): array
    {
        return $this->controllerMiddlewareAttributes($class, $method, WithoutMiddleware::class);
    }

    /**
     * Collect middleware in declaration order from parent classes through the action method.
     *
     * @param MiddlewareAttribute::class|WithoutMiddleware::class $attribute
     * @return ($attribute is WithoutMiddleware::class ? list<string> : list<Closure|string>)
     */
    private function controllerMiddlewareAttributes(string $class, string $method, string $attribute): array
    {
        try {
            // @phpstan-ignore argument.type (reflection checks the controller name)
            $current = new ReflectionClass($class);
        } catch (ReflectionException) {
            return [];
        }

        $action = RouteSignatureParameters::resolveActionMethod($current, $method);
        $attributes = $action?->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF) ?? [];

        do {
            $classAttributes = $current->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF);

            if ($classAttributes !== []) {
                $attributes = array_merge($classAttributes, $attributes);
            }
        } while ($current = $current->getParentClass());

        $middleware = [];

        foreach ($attributes as $reflection) {
            $instance = $reflection->newInstance();

            if (! static::methodExcludedByOptions($method, ['only' => $instance->only, 'except' => $instance->except])) {
                $middleware[] = $instance->middleware;
            }
        }

        return $middleware;
    }

    /**
     * Specify middleware that should be removed from the given route.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function withoutMiddleware(array|string $middleware): static
    {
        $this->action['excluded_middleware'] = array_merge(
            (array) ($this->action['excluded_middleware'] ?? []),
            Arr::wrap($middleware)
        );

        return $this;
    }

    /**
     * Get the middleware that should be removed from the route.
     *
     * @return list<string>
     */
    public function excludedMiddleware(): array
    {
        // @phpstan-ignore return.type (excluded middleware are names)
        return array_merge(
            (array) ($this->action['excluded_middleware'] ?? []),
            $this->excludedControllerMiddleware(),
        );
    }

    /**
     * Indicate that the route should enforce scoping of multiple implicit Eloquent bindings.
     *
     * @return $this
     */
    public function scopeBindings(): static
    {
        $this->action['scope_bindings'] = true;

        return $this;
    }

    /**
     * Indicate that the route should not enforce scoping of multiple implicit Eloquent bindings.
     *
     * @return $this
     */
    public function withoutScopedBindings(): static
    {
        $this->action['scope_bindings'] = false;

        return $this;
    }

    /**
     * Determine if the route should enforce scoping of multiple implicit Eloquent bindings.
     */
    public function enforcesScopedBindings(): bool
    {
        return (bool) ($this->action['scope_bindings'] ?? false);
    }

    /**
     * Determine if the route should prevent scoping of multiple implicit Eloquent bindings.
     */
    public function preventsScopedBindings(): bool
    {
        return isset($this->action['scope_bindings']) && $this->action['scope_bindings'] === false;
    }

    /**
     * Specify that the route should not allow concurrent requests from the same session.
     *
     * @return $this
     */
    public function block(?int $lockSeconds = 10, ?int $waitSeconds = 10): static
    {
        $this->lockSeconds = $lockSeconds;
        $this->waitSeconds = $waitSeconds;

        return $this;
    }

    /**
     * Specify that the route should allow concurrent requests from the same session.
     *
     * @return $this
     */
    public function withoutBlocking(): static
    {
        return $this->block(null, null);
    }

    /**
     * Get the maximum number of seconds the route's session lock should be held for.
     */
    public function locksFor(): ?int
    {
        return $this->lockSeconds;
    }

    /**
     * Get the maximum number of seconds to wait while attempting to acquire a session lock.
     */
    public function waitsFor(): ?int
    {
        return $this->waitSeconds;
    }

    /**
     * Specify that the route should read the session without saving it.
     *
     * @return $this
     */
    public function readOnlySession(bool $readOnly = true): static
    {
        $this->readOnlySession = $readOnly;

        return $this;
    }

    /**
     * Determine if the route uses a read-only session.
     */
    public function hasReadOnlySession(): bool
    {
        return $this->readOnlySession;
    }

    /**
     * Add metadata to the route.
     *
     * @param array<array-key, mixed> $metadata
     * @return $this
     */
    public function metadata(array $metadata): static
    {
        $this->action['metadata'] = RouteGroup::mergeMetadata(
            $this->action['metadata'] ?? [],
            $metadata
        );

        return $this;
    }

    /**
     * Get metadata for the route.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    public function getMetadata(?string $key = null, mixed $default = null): mixed
    {
        $metadata = $this->action['metadata'] ?? [];

        return is_null($key) ? $metadata : Arr::get($metadata, $key, $default);
    }

    /**
     * Set the metadata for the route, replacing any existing metadata.
     *
     * @param array<array-key, mixed> $metadata
     * @return $this
     */
    public function setMetadata(array $metadata): static
    {
        $this->action['metadata'] = $metadata;

        return $this;
    }

    /**
     * Get the dispatcher for the route's controller.
     */
    public function controllerDispatcher(): ControllerDispatcherContract
    {
        if ($this->controllerDispatcher) {
            return $this->controllerDispatcher;
        }

        // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
        return $this->controllerDispatcher = $this->container->bound(ControllerDispatcherContract::class)
            // @phpstan-ignore method.nonObject (the router gives a route its container before it is dispatched)
            ? $this->container->make(ControllerDispatcherContract::class)
            // @phpstan-ignore argument.type (the router gives a route its container before it is dispatched)
            : new ControllerDispatcher($this->container);
    }

    /**
     * Get the route validators for the instance.
     *
     * @return array<int, ValidatorInterface>
     */
    public static function getValidators(): array
    {
        // To match the route, we will use a chain of responsibility pattern with the
        // validator implementations. We will spin through each one making sure it
        // passes and then we will know if the route as a whole matches request.
        return static::$validators ?? static::$validators = [
            new UriValidator, new MethodValidator,
            new SchemeValidator, new HostValidator,
            new PortValidator,
        ];
    }

    /**
     * Convert the route to a Symfony route.
     */
    public function toSymfonyRoute(): SymfonyRoute
    {
        return new SymfonyRoute(
            preg_replace('/\{(\w+?)\?\}/', '{$1}', $this->uri()) ?? throw new RuntimeException(preg_last_error_msg()),
            $this->getOptionalParameterNames(),
            $this->wheres,
            ['utf8' => true],
            $this->getDomain() ?: '',
            match (true) {
                $this->httpOnly() => ['http'],
                $this->secure() => ['https'],
                default => [],
            },
            $this->methods
        );
    }

    /**
     * Get the optional parameter names for the route, remembered until its pattern changes.
     *
     * @return array<string, null>
     */
    public function optionalParameterNames(): array
    {
        return $this->optionalParameterNames ??= $this->getOptionalParameterNames();
    }

    /**
     * Get the optional parameter names for the route.
     *
     * @return array<string, null>
     */
    public function getOptionalParameterNames(): array
    {
        preg_match_all('/\{(\w+?)\?\}/', $this->uri(), $matches);

        return array_fill_keys($matches[1], null);
    }

    /**
     * Get the compiled version of the route.
     */
    public function getCompiled(): ?CompiledRoute
    {
        return $this->compiled;
    }

    /**
     * Set the router instance on the route.
     *
     * @return $this
     */
    public function setRouter(Router $router): static
    {
        $this->router = $router;

        return $this;
    }

    /**
     * Set the container instance on the route.
     *
     * @return $this
     */
    public function setContainer(Container $container): static
    {
        // Router::findRoute() reinstalls this container on every dispatch. Returning
        // early preserves resolved middleware and controller caches; changing
        // middleware aliases or groups after resolution requires explicit invalidation.
        if ($this->container === $container) {
            return $this;
        }

        $this->container = $container;
        $this->callableDispatcher = null;
        $this->controllerDispatcher = null;
        $this->forgetControllerAndMiddleware();

        return $this;
    }

    /**
     * Prepare the route instance for serialization.
     *
     * @throws LogicException
     */
    public function prepareForSerialization(): void
    {
        if ($this->action['uses'] instanceof Closure) {
            $this->action['uses'] = serialize(
                SerializableClosure::unsigned($this->action['uses'])
            );
        }

        if (isset($this->action['missing']) && $this->action['missing'] instanceof Closure) {
            $this->action['missing'] = serialize(
                SerializableClosure::unsigned($this->action['missing'])
            );
        }

        $this->compileRoute();

        $this->callable = null;
        $this->callableDispatcher = null;
        $this->container = null;
        $this->controllerDispatcher = null;
        $this->forgetControllerAndMiddleware();
        $this->hasLocalController = false;
        $this->parameterContextObjectId = null;
        $this->parametersContextKey = '';
        $this->originalParametersContextKey = '';
        $this->missing = null;
        $this->router = null;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$validators = null;
        static::flushMacros();
        static::flushEnumCache();
    }

    /**
     * Dynamically access route parameters.
     */
    public function __get(string $key): mixed
    {
        return $this->parameter($key);
    }
}
