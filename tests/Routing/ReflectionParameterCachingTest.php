<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing\ReflectionParameterCachingTest;

use Closure;
use Hypervel\Container\Attributes\RouteParameter;
use Hypervel\Container\Container;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Routing\CallableDispatcher;
use Hypervel\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Hypervel\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Hypervel\Routing\Controller;
use Hypervel\Routing\ControllerDispatcher;
use Hypervel\Routing\RouteActionParameters;
use Hypervel\Routing\Router;
use Hypervel\Tests\Routing\RoutingTestCase;
use ReflectionFunction;
use ReflectionParameter;
use ReflectionProperty;
use WeakMap;

use function array_map;
use function spl_autoload_register;
use function spl_autoload_unregister;

class ReflectionParameterCachingTest extends RoutingTestCase
{
    public function testClosureParametersAreCached(): void
    {
        $router = $this->getRouter();

        $closure = function (string $name) {
            return $name;
        };

        $router->get('foo/{name}', $closure);
        $router->dispatch(Request::create('foo/taylor', 'GET'));

        $parameters = $this->getCallableDispatcherCachedParameters($closure);

        $this->assertIsArray($parameters);
        $this->assertContainsOnlyInstancesOf(ReflectionParameter::class, $parameters);
    }

    public function testClosureParameterCacheReturnsSameArrayOnRepeatDispatch(): void
    {
        $router = $this->getRouter();

        $closure = function (string $name) {
            return $name;
        };

        $router->get('foo/{name}', $closure);

        $router->dispatch(Request::create('foo/taylor', 'GET'));
        $cacheAfterFirst = $this->getCallableDispatcherCachedParameters($closure);

        $router->dispatch(Request::create('foo/dayle', 'GET'));
        $cacheAfterSecond = $this->getCallableDispatcherCachedParameters($closure);

        $this->assertSame($cacheAfterFirst, $cacheAfterSecond);
    }

    public function testInvokableObjectParametersAreCachedAcrossDispatches(): void
    {
        $router = $this->getRouter();
        $invokable = new ParameterCachingInvoker;

        $router->get('foo/{name}', $invokable);

        $this->assertSame('taylor', $router->dispatch(Request::create('foo/taylor', 'GET'))->getContent());
        $cacheAfterFirst = $this->getCallableDispatcherCachedParameters($invokable);

        $this->assertSame('dayle', $router->dispatch(Request::create('foo/dayle', 'GET'))->getContent());
        $cacheAfterSecond = $this->getCallableDispatcherCachedParameters($invokable);

        $this->assertSame($cacheAfterFirst, $cacheAfterSecond);
        $this->assertContainsOnlyInstancesOf(ReflectionParameter::class, $cacheAfterSecond);
    }

    public function testControllerParametersAreCachedByClassAndMethod(): void
    {
        $router = $this->getRouter();
        $router->get('foo/{name}', ParameterCachingController::class . '@show');

        $router->dispatch(Request::create('foo/taylor', 'GET'));

        $cache = (new ReflectionProperty(ControllerDispatcher::class, 'reflectionCache'))->getValue();

        $key = ParameterCachingController::class . '::show';
        $this->assertArrayHasKey($key, $cache);
        $this->assertInstanceOf(RouteActionParameters::class, $cache[$key]);
        $this->assertContainsOnlyInstancesOf(ReflectionParameter::class, $cache[$key]->parameters);
    }

    public function testControllerParameterCacheReusesThePlanOnRepeatDispatch(): void
    {
        $router = $this->getRouter();
        $router->get('foo/{name}', ParameterCachingController::class . '@show');

        $router->dispatch(Request::create('foo/taylor', 'GET'));
        $cacheAfterFirst = (new ReflectionProperty(ControllerDispatcher::class, 'reflectionCache'))->getValue();

        $router->dispatch(Request::create('foo/dayle', 'GET'));
        $cacheAfterSecond = (new ReflectionProperty(ControllerDispatcher::class, 'reflectionCache'))->getValue();

        $key = ParameterCachingController::class . '::show';
        $this->assertSame($cacheAfterFirst[$key], $cacheAfterSecond[$key]);
    }

    public function testWarmReflectionCachesParameters(): void
    {
        ControllerDispatcher::warmReflection(ParameterCachingController::class, 'show');

        $cache = (new ReflectionProperty(ControllerDispatcher::class, 'reflectionCache'))->getValue();

        $key = ParameterCachingController::class . '::show';
        $this->assertArrayHasKey($key, $cache);
        $this->assertInstanceOf(RouteActionParameters::class, $cache[$key]);
        $this->assertContainsOnlyInstancesOf(ReflectionParameter::class, $cache[$key]->parameters);
        $this->assertCount(1, $cache[$key]->parameters);
        $this->assertSame('name', $cache[$key]->parameters[0]->getName());
        $this->assertSame([], $cache[$key]->dependencies);
    }

    public function testWarmReflectionDoesNotLoadAttributesOrConstructDefaults(): void
    {
        $loaded = [];
        $loader = static function (string $class) use (&$loaded): void {
            if ($class === DeferredRouteAttribute::class || $class === DeferredRouteDefault::class) {
                $loaded[] = $class;
            }
        };

        spl_autoload_register($loader, prepend: true);

        try {
            ControllerDispatcher::warmReflection(ParameterCachingController::class, 'deferred');
        } finally {
            spl_autoload_unregister($loader);
        }

        $this->assertSame([], $loaded);
    }

    public function testFlushCacheClearsCallableDispatcherCache(): void
    {
        $router = $this->getRouter();
        $router->get('foo', function () {
            return 'ok';
        });
        $router->dispatch(Request::create('foo', 'GET'));

        $cache = (new ReflectionProperty(CallableDispatcher::class, 'reflectionCache'))->getValue();
        $this->assertNotEmpty($cache);

        CallableDispatcher::flushCache();

        $cache = (new ReflectionProperty(CallableDispatcher::class, 'reflectionCache'))->getValue();
        $this->assertEmpty($cache);
    }

    public function testFlushCacheClearsControllerDispatcherCache(): void
    {
        ControllerDispatcher::warmReflection(ParameterCachingController::class, 'show');

        $cache = (new ReflectionProperty(ControllerDispatcher::class, 'reflectionCache'))->getValue();
        $this->assertNotEmpty($cache);

        ControllerDispatcher::flushCache();

        $cache = (new ReflectionProperty(ControllerDispatcher::class, 'reflectionCache'))->getValue();
        $this->assertEmpty($cache);
    }

    public function testControllerDispatchCorrectlyResolvesParameters(): void
    {
        $router = $this->getRouter();
        $router->get('foo/{name}', ParameterCachingController::class . '@show');

        $response = $router->dispatch(Request::create('foo/taylor', 'GET'));
        $this->assertSame('taylor', $response->getContent());

        // Second dispatch with different parameter — verifies cached parameters
        // are used for resolution (not stale resolved values).
        $response = $router->dispatch(Request::create('foo/dayle', 'GET'));
        $this->assertSame('dayle', $response->getContent());
    }

    public function testClosureDispatchCorrectlyResolvesParameters(): void
    {
        $router = $this->getRouter();
        $router->get('foo/{name}', function (string $name) {
            return $name;
        });

        $response = $router->dispatch(Request::create('foo/taylor', 'GET'));
        $this->assertSame('taylor', $response->getContent());

        $response = $router->dispatch(Request::create('foo/dayle', 'GET'));
        $this->assertSame('dayle', $response->getContent());
    }

    public function testClosureDispatchPassesParameterMetadataToContextualAttributes(): void
    {
        $container = new Container;
        $request = Request::create('foo/taylor', 'GET');
        $container->instance('request', $request);

        $router = $this->getRouter($container);
        $router->get('foo/{name}', function (#[RouteParameter] string $name) {
            return $name;
        });

        $response = $router->dispatch($request);

        $this->assertSame('taylor', $response->getContent());
    }

    public function testClosureDispatchDoesNotReuseStaleParametersWhenClosureObjectIdIsReused(): void
    {
        $router = $this->getRouter();

        $closureWithNoParameters = function () {
            return 'ok';
        };
        $closureNeedingRequest = function (Request $request) {
            return $request->getMethod();
        };

        $staleParameters = (new ReflectionFunction($closureWithNoParameters))->getParameters();
        $this->seedCallableDispatcherCacheWithStaleParameters(
            $closureWithNoParameters,
            $staleParameters,
        );

        $router->get('needs-request', $closureNeedingRequest);

        $response = $router->dispatch(Request::create('/needs-request', 'GET'));

        $this->assertSame('GET', $response->getContent());
        $this->assertSame(
            ['request'],
            array_map(
                static fn (ReflectionParameter $parameter): string => $parameter->getName(),
                $this->getCallableDispatcherCachedParameters($closureNeedingRequest) ?? [],
            ),
        );
    }

    protected function getRouter(?Container $container = null): Router
    {
        $container ??= new Container;

        $router = new Router($container->make(Dispatcher::class), $container);

        $container->instance(Registrar::class, $router);

        $container->bind(ControllerDispatcherContract::class, fn ($app) => new ControllerDispatcher($app));
        $container->bind(CallableDispatcherContract::class, fn ($app) => new CallableDispatcher($app));

        return $router;
    }

    protected function getCallableDispatcherCachedParameters(object $callable): ?array
    {
        $cache = (new ReflectionProperty(CallableDispatcher::class, 'reflectionCache'))->getValue();

        return $cache[$callable]->parameters ?? null;
    }

    protected function seedCallableDispatcherCacheWithStaleParameters(
        Closure $staleClosure,
        array $parameters,
    ): void {
        $reflectionProperty = new ReflectionProperty(CallableDispatcher::class, 'reflectionCache');
        $cache = $reflectionProperty->getValue() ?? new WeakMap;
        $cache[$staleClosure] = new RouteActionParameters($parameters);
        $reflectionProperty->setValue(null, $cache);
    }
}

class ParameterCachingController extends Controller
{
    /**
     * Reference types that are unavailable at server boot.
     */
    public function deferred(#[DeferredRouteAttribute] string $name, array $options = [new DeferredRouteDefault]): void
    {
    }

    public function show(string $name): string
    {
        return $name;
    }
}

class ParameterCachingInvoker
{
    public function __invoke(string $name): string
    {
        return $name;
    }
}
