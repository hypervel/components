<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing\RouteControllerCachingTest;

use Attribute;
use Closure;
use Hypervel\Container\Attributes\Bind;
use Hypervel\Container\Attributes\Scoped;
use Hypervel\Container\Attributes\Singleton;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\ExecutionScopedAttribute;
use Hypervel\Contracts\Container\SelfBuilding;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Routing\CallableDispatcher;
use Hypervel\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Hypervel\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Hypervel\Routing\Controller;
use Hypervel\Routing\ControllerDispatcher;
use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Tests\Routing\RoutingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;

use function Hypervel\Coroutine\parallel;
use function usleep;

class RouteControllerCachingTest extends RoutingTestCase
{
    public function testUnboundControllerIsCachedOnRouteProperty(): void
    {
        $router = $this->getRouter();
        $router->get('foo', UnboundController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $first = $request->route()->getController();
        $second = $request->route()->getController();

        $this->assertSame($first, $second);
    }

    public function testReplacedActionIsUsedAfterTheRouteHasRun(): void
    {
        $router = $this->getRouter();
        $route = $router->get('foo', UnboundController::class . '@index');

        $this->assertSame('unbound', $router->dispatch(Request::create('foo', 'GET'))->getContent());
        $this->assertSame(UnboundController::class, $route->getControllerClass());

        $route->uses(fn (): string => 'closure');

        $this->assertNull($route->getControllerClass());
        $this->assertNull($route->getController());
        $this->assertSame('closure', $router->dispatch(Request::create('foo', 'GET'))->getContent());

        $route->uses(ScopedController::class . '@index');

        $this->assertSame(ScopedController::class, $route->getControllerClass());
        $this->assertSame('scoped', $router->dispatch(Request::create('foo', 'GET'))->getContent());

        $route->uses(UnboundController::class . '@index');
        $this->assertSame('unbound', $router->dispatch(Request::create('foo', 'GET'))->getContent());
    }

    #[TestWith([BoundControllerContract::class])]
    #[TestWith([ScopedControllerContract::class])]
    public function testControllerBindingAttributesTakeEffectOnTheFirstRequest(string $contract): void
    {
        $container = new Container;
        $container->resolveEnvironmentUsing(static fn (): bool => true);
        $route = $this->getRouter($container)->get('foo', $contract . '@index');

        $resolve = function () use ($route): BoundController {
            $controller = $route->getController();
            $this->assertSame($controller, $route->getController());

            return $controller;
        };

        [$first, $second] = parallel([$resolve, $resolve]);

        $this->assertNotSame($first, $second);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testContextualControllersStayLocalRegardlessOfRequestOrder(bool $contextualFirst): void
    {
        $container = new Container;
        $route = $this->getRouter($container)->get('foo', UnboundController::class . '@index');
        $ordinary = $container->make(UnboundController::class);
        $replacement = new UnboundController;
        $container->when(Route::class)->needs(UnboundController::class)->give(static fn () => $replacement);

        $direct = $route->getController(...);
        $contextual = static fn () => $container->call([$route, 'getController']);

        $this->assertSame(
            $contextualFirst ? [$replacement, $ordinary] : [$ordinary, $replacement],
            parallel($contextualFirst ? [$contextual, $direct] : [$direct, $contextual]),
        );
    }

    public function testReplacingASharedControllerBindingInvalidatesTheRouteInstance(): void
    {
        $container = new Container;
        $route = $this->getRouter($container)->get('foo', UnboundController::class . '@index');
        $first = $route->getController();

        $container->bind(UnboundController::class);
        [$second, $third] = parallel([$route->getController(...), $route->getController(...)]);

        $this->assertNotSame($first, $second);
        $this->assertNotSame($second, $third);
    }

    #[TestWith([false], 'shared')]
    #[TestWith([true], 'bound')]
    public function testReplacementControllerSuppliesMiddlewareOnItsFirstDispatch(bool $bound): void
    {
        $container = new Container;

        if ($bound) {
            $container->bind(UnboundController::class);
        }

        $router = $this->getRouter($container);
        $route = $router->get('foo', UnboundController::class . '@index');
        $this->assertSame('unbound', $router->dispatch(Request::create('foo'))->getContent());

        $replacement = new UnboundController;
        $replacement->middleware(static fn (): string => 'replacement');
        $container->instance(UnboundController::class, $replacement);

        $this->assertSame('replacement', $router->dispatch(Request::create('foo'))->getContent());
        $this->assertSame($replacement, $route->getController());
    }

    public function testLocalControllerMiddlewareBelongsToOneDispatch(): void
    {
        $container = new Container;
        $router = $this->getRouter($container);
        $route = $router->get('foo', MiddlewareOwner::class . '@index');
        $container->bind(MiddlewareOwner::class, static function (): MiddlewareOwner {
            usleep(5000);

            return new MiddlewareOwner;
        });

        $dispatch = static fn (): string => $router->dispatch(Request::create('foo'))->getContent();
        $this->assertSame(['ran', 'ran'], parallel([$dispatch, $dispatch]));
        $this->assertNull($route->middlewarePipeline);

        $this->assertSame('ran', $dispatch());
        $first = $route->getController();
        $this->assertSame('ran', $dispatch());
        $this->assertNotSame($first, $route->getController());
    }

    public function testControllerMiddlewareCanAlternateBetweenNamesAndClosures(): void
    {
        $container = new Container;
        $router = $this->getRouter($container);
        $router->aliasMiddleware('first', static fn (): string => 'first');
        $router->aliasMiddleware('second', static fn (): string => 'second');
        $route = $router->get('foo', UnboundController::class . '@index');
        $middleware = 'first';
        $container->bind(UnboundController::class, static function () use (&$middleware): UnboundController {
            $controller = new UnboundController;
            $controller->middleware($middleware);

            return $controller;
        });

        $dispatch = static fn (): string => $router->dispatch(Request::create('foo'))->getContent();
        $this->assertSame('first', $dispatch());
        $pipeline = $route->middlewarePipeline;
        $middleware = static fn (): string => 'local';
        $this->assertSame('local', $dispatch());
        $middleware = 'first';
        $this->assertSame('first', $dispatch());
        $this->assertSame($pipeline, $route->middlewarePipeline);
        $middleware = 'second';
        $this->assertSame('second', $dispatch());

        $container->instance(UnboundController::class, new UnboundController);
        $this->assertSame('unbound', $dispatch());
        $this->assertSame([], $router->gatherRouteMiddleware($route));
    }

    public function testFailedControllerResolutionDoesNotCacheEmptyMiddleware(): void
    {
        $container = new Container;
        $router = $this->getRouter($container);
        $route = $router->get('foo', MiddlewareOwner::class . '@index');
        $failure = new RuntimeException;
        $container->bind(MiddlewareOwner::class, static fn () => throw $failure);

        try {
            $router->gatherRouteMiddleware($route);
            $this->fail('Expected controller resolution to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $container->bind(MiddlewareOwner::class);
        $this->assertSame('ran', $router->dispatch(Request::create('foo'))->getContent());
    }

    public function testScopedControllerUsesContextNotRouteProperty(): void
    {
        $router = $this->getRouter();
        $router->get('foo', ScopedController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $controller = $route->getController();

        $this->assertInstanceOf(ScopedController::class, $controller);

        // The controller property on the route should be null — scoped
        // controllers are stored in Context, not on the Route instance.
        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNull($reflection->getValue($route));
    }

    public function testControllerWithExecutionScopedConstructorAttributeUsesContextNotRouteProperty(): void
    {
        $router = $this->getRouter();
        $router->get('foo', ExecutionScopedController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $controller = $route->getController();

        $this->assertInstanceOf(ExecutionScopedController::class, $controller);
        $this->assertSame('execution-value', $controller->value);

        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNull($reflection->getValue($route));
    }

    public function testBoundControllerUsesContextNotRouteProperty(): void
    {
        $container = new Container;
        $container->bind(BoundController::class);

        $router = $this->getRouter($container);
        $router->get('foo', BoundController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $controller = $route->getController();

        $this->assertInstanceOf(BoundController::class, $controller);

        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNull($reflection->getValue($route));
    }

    public function testSingletonControllerIsCachedOnRouteProperty(): void
    {
        $container = new Container;
        $container->singleton(SingletonController::class);

        $router = $this->getRouter($container);
        $router->get('foo', SingletonController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $first = $route->getController();
        $second = $route->getController();

        $this->assertSame($first, $second);

        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNotNull($reflection->getValue($route));
    }

    #[DataProvider('freshControllerProvider')]
    public function testFreshLifetimeControllerUsesContextNotRouteProperty(string $class): void
    {
        $router = $this->getRouter();
        $router->get('foo', $class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $controller = $route->getController();

        $this->assertInstanceOf($class, $controller);
        // Middleware gathering and dispatch share one instance within the request.
        $this->assertSame($controller, $route->getController());

        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNull($reflection->getValue($route));
    }

    public static function freshControllerProvider(): array
    {
        return [
            'transient' => [TransientController::class],
            'self-building' => [SelfBuildingController::class],
        ];
    }

    public function testExplicitSingletonLifetimeWinsOverTransientController(): void
    {
        $container = new Container;
        $container->singleton(TransientController::class);

        $router = $this->getRouter($container);
        $router->get('foo', TransientController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $route->getController();

        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNotNull($reflection->getValue($route));
    }

    public function testSingletonAttributeWinsOverTransientController(): void
    {
        $router = $this->getRouter();
        $router->get('foo', SingletonAttributeTransientController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $route->getController();

        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNotNull($reflection->getValue($route));
    }

    public function testFlushControllerClearsPropertyCache(): void
    {
        $router = $this->getRouter();
        $router->get('foo', UnboundController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $route->getController();

        $reflection = new ReflectionProperty($route, 'controller');
        $this->assertNotNull($reflection->getValue($route));

        $route->flushController();

        $this->assertNull($reflection->getValue($route));
    }

    public function testSetContainerClearsControllerCache(): void
    {
        $container = new Container;
        $router = $this->getRouter($container);
        $router->get('foo', UnboundController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $route->getController();

        $controllerProperty = new ReflectionProperty($route, 'controller');
        $cacheDecisionProperty = new ReflectionProperty($route, 'controllerRevision');

        $this->assertNotNull($controllerProperty->getValue($route));
        $this->assertNotNull($cacheDecisionProperty->getValue($route));

        // Swapping the container should clear all controller caches
        // since the caching decision was made against the old container.
        $route->setContainer(new Container);

        $this->assertNull($controllerProperty->getValue($route));
        $this->assertNull($cacheDecisionProperty->getValue($route));
    }

    public function testSetContainerClearsCoroutineLocalController(): void
    {
        $firstContainer = new Container;
        $firstController = new BoundController;
        $firstContainer->bind(BoundController::class, fn () => $firstController);

        $route = $this->getRouter($firstContainer)
            ->get('foo', BoundController::class . '@index');

        $this->assertSame($firstController, $route->getController());

        $secondContainer = new Container;
        $secondController = new BoundController;
        $secondContainer->bind(BoundController::class, fn () => $secondController);

        $route->setContainer($secondContainer);

        $this->assertSame($secondController, $route->getController());
    }

    public function testPrepareForSerializationClearsControllerCache(): void
    {
        $router = $this->getRouter();
        $router->get('foo', UnboundController::class . '@index');

        $request = Request::create('foo', 'GET');
        $router->dispatch($request);

        $route = $request->route();
        $route->getController();

        $controllerProperty = new ReflectionProperty($route, 'controller');
        $cacheDecisionProperty = new ReflectionProperty($route, 'controllerRevision');

        $this->assertNotNull($controllerProperty->getValue($route));
        $this->assertNotNull($cacheDecisionProperty->getValue($route));

        $route->prepareForSerialization();

        $this->assertNull($controllerProperty->getValue($route));
        $this->assertNull($cacheDecisionProperty->getValue($route));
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
}

class MiddlewareOwner extends Controller
{
    private bool $ran = false;

    public function __construct()
    {
        $this->middleware(function (Request $request, Closure $next): mixed {
            $this->ran = true;

            return $next($request);
        });
    }

    public function index(): string
    {
        return $this->ran ? 'ran' : 'skipped';
    }
}

class UnboundController extends Controller
{
    public function index(): string
    {
        return 'unbound';
    }
}

#[Scoped]
class ScopedController extends Controller
{
    public function index(): string
    {
        return 'scoped';
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class RouteExecutionScopedAttribute implements ExecutionScopedAttribute
{
    public function isExecutionScoped(): bool
    {
        return true;
    }

    public static function resolve(): string
    {
        return 'execution-value';
    }
}

class ExecutionScopedController extends Controller
{
    public function __construct(
        #[RouteExecutionScopedAttribute]
        public readonly string $value,
    ) {
    }

    public function index(): string
    {
        return $this->value;
    }
}

#[Bind(BoundController::class)]
interface BoundControllerContract
{
    public function index(): string;
}

#[Bind(BoundController::class)]
#[Scoped]
interface ScopedControllerContract extends BoundControllerContract
{
}

class BoundController extends Controller implements ScopedControllerContract
{
    public function index(): string
    {
        return 'bound';
    }
}

class SingletonController extends Controller
{
    public function index(): string
    {
        return 'singleton';
    }
}

class TransientController extends Controller implements Transient
{
    public function index(): string
    {
        return 'transient';
    }
}

#[Singleton]
class SingletonAttributeTransientController extends Controller implements Transient
{
    public function index(): string
    {
        return 'singleton-attribute';
    }
}

class SelfBuildingController extends Controller implements SelfBuilding
{
    public static function newInstance(): static
    {
        return new static;
    }

    public function index(): string
    {
        return 'self-building';
    }
}
