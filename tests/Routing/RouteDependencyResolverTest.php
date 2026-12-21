<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing;

use Attribute;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Routing\CallableDispatcher;
use Hypervel\Routing\Controller;
use Hypervel\Routing\ControllerDispatcher;
use Hypervel\Routing\Route;
use Hypervel\Tests\TestCase;
use ReflectionException;
use ReflectionFunction;
use ReflectionParameter;
use TypeError;

class RouteDependencyResolverTest extends TestCase
{
    public function testInjectedModelsAreFreshWhileOrdinaryServicesRemainShared(): void
    {
        $container = new Container;
        $dispatcher = new CallableDispatcher($container);
        $action = function (InjectedRouteModel $model, InjectedRouteService $service): array {
            $modelWasDirty = $model->exists || $model->getAttribute('leaked') !== null;
            $model->exists = true;
            $model->setAttribute('leaked', true);

            return [$modelWasDirty, ++$service->hits];
        };
        $route = new Route('GET', '/injected-model', $action);
        $route->bind(Request::create('/injected-model'));

        $this->assertSame([false, 1], $dispatcher->dispatch($route, $action));
        $this->assertSame([false, 2], $dispatcher->dispatch($route, $action));
    }

    public function testNativeCallablesReflectTheMethodPhpWillInvoke(): void
    {
        $dispatcher = new CallableDispatcher(new Container);
        $route = (new Route('GET', '/posts/{id}', [NativeRouteHandler::class, 'show']))->bind(Request::create('/posts/123'));

        $this->assertSame(123, $dispatcher->dispatch($route, NativeRouteHandler::class . '::show'));
        $this->assertSame(['123'], $dispatcher->dispatch($route, [new NativeRouteHandler, 'missing']));
        $this->assertSame(['123'], $dispatcher->dispatch($route, [new NativeRouteHandler, 'hidden']));
    }

    public function testAttributeCallbacksReceiveBoundValuesAndDefaultsAfterInjection(): void
    {
        $container = new Container;
        $values = [];
        $container->afterResolvingAttribute(RouteValue::class, static function (RouteValue $attribute, InjectedRouteModel|string $value) use (&$values): void {
            $values[] = $value;
        });

        $controller = new TypedRouteController;
        $action = $controller->filter(...);
        $route = (new Route('GET', '/authors/{authorId}/posts/{post}/{slug}', $action))
            ->bind(Request::create('/authors/7/posts/123/title'));
        $route->setParameter('post', $post = new InjectedRouteModel);
        $expected = [7, $container->make(InjectedRouteService::class), $post, 'title', 'all'];

        $this->assertSame($expected, (new ControllerDispatcher($container))->dispatch($route, $controller, 'filter'));
        $this->assertSame([$post, 'title', 'all'], $values);

        $values = [];
        $this->assertSame($expected, (new CallableDispatcher($container))->dispatch($route, $action));
        $this->assertSame([$post, 'title', 'all'], $values);
    }

    public function testAttributeCallbacksDistinguishSuppliedNullFromAnAbsentArgument(): void
    {
        $container = new Container;
        $values = [];
        $container->afterResolvingAttribute(RouteValue::class, static function (RouteValue $attribute, ?string $value) use (&$values): void {
            $values[] = $value;
        });

        $action = static fn (#[RouteValue] ?string $slug, #[RouteValue] string ...$tags) => $slug;
        (new CallableDispatcher($container))->resolveMethodDependencies(['slug' => null], (new ReflectionFunction($action))->getParameters());

        $this->assertSame([null], $values);
    }

    public function testCustomDispatchersSeeScalarParametersAfterStandardDispatch(): void
    {
        $container = new Container;
        $controller = new TypedRouteController;
        $action = $controller->show(...);
        $route = (new Route('GET', '/posts/{id}', $action))->bind(Request::create('/posts/123'));

        $this->assertSame(123, (new ControllerDispatcher($container))->dispatch($route, $controller, 'show'));
        $this->assertSame(123, (new CallableDispatcher($container))->dispatch($route, $action));

        $controllers = new class($container) extends ControllerDispatcher {
            /**
             * Replace the scalar route argument.
             */
            protected function transformDependency(ReflectionParameter $parameter, array $parameters, object $skippableValue): int
            {
                return 42;
            }
        };
        $callables = new class($container) extends CallableDispatcher {
            /**
             * Read the full signature before resolving the route.
             */
            public function resolveMethodDependencies(array $parameters, array $reflectedParameters): array
            {
                return [$reflectedParameters[0]->getName() === 'id' ? 42 : 0];
            }
        };

        $this->assertSame(42, $controllers->dispatch($route, $controller, 'show'));
        $this->assertSame(42, $callables->dispatch($route, $action));
    }

    public function testMissingClassFailsAtDispatchOnBothResolutionPaths(): void
    {
        $dispatcher = new CallableDispatcher(new Container);
        $action = static fn (MissingRouteService $service) => $service;
        $route = (new Route('GET', '/', $action))->bind(Request::create('/'));

        foreach ([$action, [$action, '__invoke']] as $callback) {
            try {
                $dispatcher->dispatch($route, $callback);
                $this->fail('Missing dependency was not reported.');
            } catch (ReflectionException $exception) {
                $this->assertStringContainsString(MissingRouteService::class, $exception->getMessage());
            }
        }
    }

    public function testTypedRouteParametersConvertWithPhpWeakTyping(): void
    {
        $container = new Container;
        $callables = new CallableDispatcher($container);
        $controllers = new ControllerDispatcher($container);
        $closure = static fn (int $id): int => $id;
        $route = (new Route('GET', '/posts/{id}', $closure))->bind(Request::create('/posts/123'));

        $this->assertSame(123, $callables->dispatch($route, $closure));
        $this->assertSame(123, $controllers->dispatch($route, new TypedRouteController, 'show'));
        $this->assertSame(123, $controllers->dispatch($route, new TypedRouteBaseController, 'show'));

        $invalid = (new Route('GET', '/posts/{id}', $closure))->bind(Request::create('/posts/abc'));

        $this->expectException(TypeError::class);

        $callables->dispatch($invalid, $closure);
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class RouteValue
{
}

class NativeRouteHandler
{
    /**
     * Require a service before the route parameter.
     */
    public static function show(InjectedRouteService $service, int $id): int
    {
        return $id;
    }

    /**
     * Declare a dependency invisible to the dispatcher.
     */
    private function hidden(InjectedRouteService $service): void
    {
    }

    /**
     * Return the supplied route parameters.
     */
    public function __call(string $method, array $arguments): array
    {
        return $arguments;
    }
}

class TypedRouteController
{
    /**
     * Return the arguments in the order received by the action.
     */
    public function filter(
        int $authorId,
        InjectedRouteService $service,
        #[RouteValue]
        InjectedRouteModel $post,
        #[RouteValue]
        string $slug,
        #[RouteValue]
        string $filter = 'all',
    ): array {
        return [$authorId, $service, $post, $slug, $filter];
    }

    /**
     * Return the route identifier.
     */
    public function show(int $id): int
    {
        return $id;
    }
}

class TypedRouteBaseController extends Controller
{
    /**
     * Return the route identifier.
     */
    public function show(int $id): int
    {
        return $id;
    }
}

class InjectedRouteModel extends Model
{
}

class InjectedRouteService
{
    public int $hits = 0;
}
