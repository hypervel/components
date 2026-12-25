<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Hypervel\Container\Container;
use Hypervel\Container\NativeInvoker;
use Hypervel\Context\RequestContext;
use Hypervel\Foundation\Routing\PrecognitionControllerDispatcher;
use Hypervel\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use ReflectionClass;

use function array_values;
use function method_exists;

class ControllerDispatcher implements ControllerDispatcherContract
{
    use FiltersControllerMiddleware;
    use ResolvesRouteDependencies;

    /**
     * Action parameters keyed by "class::method".
     *
     * Persists for the worker lifetime — controller method signatures never
     * change at runtime. Bounded by the number of unique controller actions.
     *
     * @var array<string, RouteActionParameters>
     */
    protected static array $reflectionCache = [];

    /**
     * The container instance.
     */
    protected Container $container;

    /**
     * The cached precognition dispatcher instance.
     */
    protected ?PrecognitionControllerDispatcher $precognitionDispatcher = null;

    /**
     * Create a new controller dispatcher instance.
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * Dispatch a request to a given controller and method.
     */
    public function dispatch(Route $route, mixed $controller, string $method): mixed
    {
        $request = RequestContext::getOrNull();

        if ($request?->attributes->get('precognitive_dispatch')) {
            return ($this->precognitionDispatcher ??= new PrecognitionControllerDispatcher($this->container))
                ->dispatch($route, $controller, $method);
        }

        $parameters = $this->resolveParameters($route, $controller, $method);

        if (method_exists($controller, 'callAction')) {
            return $controller->callAction($method, $parameters);
        }

        return $parameters === []
            ? $controller->{$method}()
            : NativeInvoker::call($controller->{$method}(...), array_values($parameters));
    }

    /**
     * Resolve the parameters for the controller.
     *
     * @return array<array-key, mixed>
     */
    protected function resolveParameters(Route $route, mixed $controller, string $method): array
    {
        return $this->resolveClassMethodDependencies(
            $route->parametersWithoutNulls(),
            $controller,
            $method
        );
    }

    /**
     * Resolve the object method's type-hinted dependencies.
     *
     * Overrides ResolvesRouteDependencies to use a static parameter cache.
     *
     * @param array<array-key, mixed> $parameters
     * @return array<array-key, mixed>
     */
    protected function resolveClassMethodDependencies(array $parameters, object $instance, string $method): array
    {
        if (! method_exists($instance, $method)) {
            return $parameters;
        }

        $key = $instance::class . '::' . $method;
        $action = static::$reflectionCache[$key] ?? self::cacheActionParameters($instance::class, $method);

        if ($action === null) {
            return $parameters;
        }

        if (static::class !== self::class) {
            return $this->resolveMethodDependencies($parameters, $action->parameters);
        }

        return $action->dependencies === [] ? $parameters : $this->resolveDependencies($parameters, $action->dependencies);
    }

    /**
     * Pre-warm the reflection parameter cache for a controller action.
     *
     * Called during server boot to populate reflection data in a process-wide
     * cache before fork so workers inherit it copy-on-write.
     */
    public static function warmReflection(string $class, string $method): void
    {
        if (! isset(static::$reflectionCache[$class . '::' . $method])) {
            self::cacheActionParameters($class, $method);
        }
    }

    /**
     * Cache declared actions without retaining dynamic method names.
     */
    private static function cacheActionParameters(string $class, string $method): ?RouteActionParameters
    {
        // @phpstan-ignore argument.type (reflection checks the controller name)
        $action = RouteSignatureParameters::resolveActionMethod(new ReflectionClass($class), $method);

        if ($action === null) {
            return null;
        }

        return static::$reflectionCache[$class . '::' . $method] = new RouteActionParameters($action->getParameters());
    }

    /**
     * Flush the static reflection cache.
     *
     * Clears the process-wide reflection cache shared by every coroutine;
     * next dispatch re-reflects.
     */
    public static function flushCache(): void
    {
        static::$reflectionCache = [];
    }

    /**
     * Get the middleware for the controller instance.
     */
    public function getMiddleware(mixed $controller, string $method): array
    {
        if (! method_exists($controller, 'getMiddleware')) {
            return [];
        }

        $middleware = [];

        foreach ($controller->getMiddleware() as $data) {
            if (! static::methodExcludedByOptions($method, $data['options'])) {
                $middleware[] = $data['middleware'];
            }
        }

        return $middleware;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushCache();
        static::flushEnumCache();
    }
}
