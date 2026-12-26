<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use BackedEnum;
use BadMethodCallException;
use Closure;
use Hypervel\Support\Arr;
use Hypervel\Support\Reflector;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use Stringable;
use UnitEnum;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_merge;
use function in_array;
use function is_array;
use function is_null;
use function is_object;
use function is_string;
use function sprintf;
use function strncmp;

/**
 * @method Route any(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method Route delete(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method Route get(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method Route options(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method Route patch(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method Route post(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method Route put(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method Route query(string $uri, null|array<array-key, mixed>|callable|string $action = null)
 * @method $this as(string $value)
 * @method $this can(UnitEnum|string $ability, array<int, string>|string $models = [])
 * @method $this controller(string $controller)
 * @method $this domain(null|BackedEnum|string $value)
 * @method $this metadata(array<array-key, mixed> $metadata)
 * @method $this middleware(null|array<int, string|Stringable>|string|Stringable $middleware)
 * @method $this missing(Closure $missing)
 * @method $this name(BackedEnum|string $value)
 * @method $this namespace(null|string $value)
 * @method $this port(int $port)
 * @method $this prefix(string $prefix)
 * @method $this scopeBindings()
 * @method $this where(array<string, string> $where)
 * @method $this withoutMiddleware(array<int, string>|string $middleware)
 * @method $this withoutScopedBindings()
 */
class RouteRegistrar
{
    use CreatesRegularExpressionRouteConstraints;
    use Macroable {
        __call as macroCall;
    }

    /**
     * The router instance.
     */
    protected Router $router;

    /**
     * The attributes to pass on to the router.
     *
     * @var array<string, mixed>
     */
    protected array $attributes = [];

    /**
     * The methods to dynamically pass through to the router.
     *
     * @var array<int, string>
     */
    protected array $passthru = [
        'get', 'post', 'put', 'patch', 'delete', 'options', 'query', 'any',
    ];

    /**
     * The attributes that can be set through this class.
     *
     * @var array<int, string>
     */
    protected array $allowedAttributes = [
        'as',
        'can',
        'controller',
        'domain',
        'metadata',
        'middleware',
        'missing',
        'name',
        'namespace',
        'port',
        'prefix',
        'scopeBindings',
        'where',
        'withoutMiddleware',
        'withoutScopedBindings',
    ];

    /**
     * The attributes that are aliased.
     *
     * @var array<string, string>
     */
    protected array $aliases = [
        'name' => 'as',
        'scopeBindings' => 'scope_bindings',
        'withoutScopedBindings' => 'scope_bindings',
        'withoutMiddleware' => 'excluded_middleware',
    ];

    /**
     * Create a new route registrar instance.
     */
    public function __construct(Router $router)
    {
        $this->router = $router;
    }

    /**
     * Set the value for a given attribute.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function attribute(string $key, mixed $value): static
    {
        if (! in_array($key, $this->allowedAttributes)) {
            throw new InvalidArgumentException("Attribute [{$key}] does not exist.");
        }

        if ($key === 'middleware') {
            $value = array_filter(Arr::wrap($value));

            foreach ($value as $index => $middleware) {
                $value[$index] = (string) $middleware;
            }
        }

        if ($key === 'metadata') {
            if (! is_array($value)) {
                throw new InvalidArgumentException('Attribute [metadata] expects an array.');
            }

            $value = RouteGroup::mergeMetadata(
                $this->attributes['metadata'] ?? [],
                $value
            );
        }

        $attributeKey = Arr::get($this->aliases, $key, $key);

        if ($key === 'withoutMiddleware') {
            $value = array_merge(
                (array) ($this->attributes[$attributeKey] ?? []),
                Arr::wrap($value)
            );
        }

        if ($key === 'withoutScopedBindings') {
            $value = false;
        }

        if ($value instanceof BackedEnum && ! is_string($value = $value->value)) {
            throw new InvalidArgumentException("Attribute [{$key}] expects a string backed enum.");
        }

        $this->attributes[$attributeKey] = $value;

        return $this;
    }

    /**
     * Route a resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function resource(string $name, string $controller, array $options = []): PendingResourceRegistration
    {
        return $this->router->resource($name, $controller, $this->attributes + $options);
    }

    /**
     * Route an API resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function apiResource(string $name, string $controller, array $options = []): PendingResourceRegistration
    {
        return $this->router->apiResource($name, $controller, $this->attributes + $options);
    }

    /**
     * Route a singleton resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function singleton(string $name, string $controller, array $options = []): PendingSingletonResourceRegistration
    {
        return $this->router->singleton($name, $controller, $this->attributes + $options);
    }

    /**
     * Route an API singleton resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function apiSingleton(string $name, string $controller, array $options = []): PendingSingletonResourceRegistration
    {
        return $this->router->apiSingleton($name, $controller, $this->attributes + $options);
    }

    /**
     * Create a route group with shared attributes.
     *
     * @param array<int, Closure|string>|Closure|string $callback
     * @return $this
     */
    public function group(Closure|array|string $callback): static
    {
        $this->router->group($this->attributes, $callback);

        return $this;
    }

    /**
     * Register a new route with the given verbs.
     *
     * @param array<int, string>|string $methods
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function match(array|string $methods, string $uri, callable|array|string|null $action = null): Route
    {
        return $this->router->match($methods, $uri, $this->compileAction($action));
    }

    /**
     * Add metadata to routes registered by the registrar.
     *
     * @param array<array-key, mixed> $metadata
     * @return $this
     */
    public function metadata(array $metadata): static
    {
        return $this->attribute('metadata', $metadata);
    }

    /**
     * Register a new route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    protected function registerRoute(string $method, string $uri, callable|array|string|null $action = null): Route
    {
        if (! is_array($action)) {
            $action = array_merge($this->attributes, $action ? ['uses' => $action] : []);
        }

        return $this->router->{$method}($uri, $this->compileAction($action));
    }

    /**
     * Compile the action into an array including the attributes.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     * @return array<array-key, mixed>
     */
    protected function compileAction(callable|array|string|null $action): array
    {
        if (is_null($action)) {
            return $this->attributes;
        }

        if (! is_array($action)) {
            $action = ['uses' => $action];
        }

        // Normalize first so merging registrar attributes does not hide the callable array.
        if (array_is_list($action)
            && Reflector::isCallable($action, true)) {
            if (is_object($action[0])) {
                // @phpstan-ignore argument.type (an object and a method name form a callable and a missing method must fail here)
                $action = ['uses' => Closure::fromCallable($action)];
            } else {
                if (strncmp($action[0], '\\', 1)) {
                    $action[0] = '\\' . $action[0];
                }
                $action = [
                    'uses' => $action[0] . '@' . $action[1],
                    'controller' => $action[0] . '@' . $action[1],
                ];
            }
        }

        $metadata = RouteGroup::mergeMetadata(
            $this->attributes['metadata'] ?? [],
            $action['metadata'] ?? [],
        );

        $action = array_merge($this->attributes, $action);

        if ($metadata !== []) {
            $action['metadata'] = $metadata;
        }

        return $action;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Dynamically handle calls into the route registrar.
     *
     * @param array<array-key, mixed> $parameters
     * @return Route|static
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (in_array($method, $this->passthru)) {
            return $this->registerRoute($method, ...$parameters);
        }

        if (in_array($method, $this->allowedAttributes)) {
            if ($method === 'middleware') {
                return $this->attribute($method, is_array($parameters[0]) ? $parameters[0] : $parameters);
            }

            if ($method === 'can') {
                return $this->attribute($method, [$parameters]);
            }

            return $this->attribute($method, array_key_exists(0, $parameters) ? $parameters[0] : true);
        }

        throw new BadMethodCallException(sprintf(
            'Method %s::%s does not exist.',
            static::class,
            $method
        ));
    }
}
