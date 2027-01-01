<?php

declare(strict_types=1);

namespace Hypervel\Tests\Wayfinder;

use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Routing\Route as BaseRoute;
use Hypervel\Support\Collection;
use Hypervel\Testbench\TestCase;
use Hypervel\Wayfinder\BindingResolver;
use Hypervel\Wayfinder\ControllerPathResolver;
use Hypervel\Wayfinder\Route;
use Laravel\SerializableClosure\SerializableClosure;
use stdClass;
use Throwable;

use function dirname;
use function rtrim;
use function serialize;

class RouteTest extends TestCase
{
    public function testSerializedClosuresStillResolveTheirControllerPath(): void
    {
        $route = $this->routeFor(serialize(SerializableClosure::unsigned(fn () => 'ok')));

        $this->assertSame('[serialized-closure]', $route->controllerPath());
    }

    public function testSerializedClosuresAllowOnlySerializableClosureClasses(): void
    {
        $captured = new InsecureWayfinderDeserializationStub;
        $route = $this->routeFor(serialize(SerializableClosure::unsigned(function () use ($captured) {
            return $captured;
        })));

        InsecureWayfinderDeserializationStub::$instantiated = false;

        try {
            $route->controllerPath();
        } catch (Throwable) {
        }

        $this->assertFalse(InsecureWayfinderDeserializationStub::$instantiated);
    }

    public function testControllerPathsOnlyBecomeRelativeInsideTheApplicationBoundary(): void
    {
        $resolver = new ControllerPathResolver(base_path());
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR);
        $inside = $base . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Http' . DIRECTORY_SEPARATOR . 'Controller.php';
        $outside = dirname($base) . DIRECTORY_SEPARATOR . 'external' . DIRECTORY_SEPARATOR . 'Controller.php';
        $sibling = $base . '-backup' . DIRECTORY_SEPARATOR . 'Controller.php';

        $this->assertSame('app/Http/Controller.php', $resolver->resolve($inside));
        $this->assertSame($outside, $resolver->resolve($outside));
        $this->assertSame($sibling, $resolver->resolve($sibling));
    }

    public function testBindingAwareDefaultsNormalizeRoutableAndEnumValues(): void
    {
        $default = new WayfinderUrlRoutableStub;
        $default->slug = WayfinderRouteDefault::Team;

        $route = $this->route(
            new BaseRoute(['GET'], 'teams/{team:slug}', [WayfinderRouteDefaultsController::class, 'show']),
            new Collection(['team:slug' => $default]),
        );

        $parameter = $route->parameters()->sole();

        $this->assertTrue($parameter->optional);
        $this->assertFalse($parameter->routeOptional);
        $this->assertSame('engineering', $parameter->default);
        $this->assertSame("'/teams/{team?}'", $route->uri());
    }

    public function testBindingAwareDefaultsRejectPlainKeysAndUnsupportedValues(): void
    {
        $baseRoute = new BaseRoute(['GET'], 'teams/{team:slug}', [WayfinderRouteDefaultsController::class, 'show']);

        $plainDefault = $this->route($baseRoute, new Collection(['team' => 'engineering']));
        $unsupportedDefault = $this->route($baseRoute, new Collection(['team:slug' => new stdClass]));

        foreach ([$plainDefault, $unsupportedDefault] as $route) {
            $parameter = $route->parameters()->sole();

            $this->assertFalse($parameter->optional);
            $this->assertFalse($parameter->routeOptional);
            $this->assertNull($parameter->default);
            $this->assertSame("'/teams/{team}'", $route->uri());
        }
    }

    public function testUnboundDefaultsNormalizeEnumsAndRoutableKeys(): void
    {
        $member = new WayfinderUrlRoutableStub;
        $member->routeKey = 42;

        $route = $this->route(
            new BaseRoute(['GET'], 'status/{status}/members/{member}', fn () => null),
            new Collection([
                'status' => WayfinderRouteDefault::Active,
                'member' => $member,
            ]),
        );

        [$status, $member] = $route->parameters()->all();

        $this->assertSame('active', $status->default);
        $this->assertSame(42, $member->default);
        $this->assertSame("'/status/{status?}/members/{member?}'", $route->uri());
    }

    public function testOriginalNamePreservesNamespacedRouteNames(): void
    {
        $baseRoute = new BaseRoute(['GET'], 'package', fn () => null);
        $baseRoute->name('my-package::store');

        $route = $this->route($baseRoute, new Collection);

        $this->assertSame('my-package::store', $route->originalName());
        $this->assertSame('namespaced.my-package.store', $route->name());
    }

    private function routeFor(string $serializedClosure): Route
    {
        return $this->route(new BaseRoute(['GET'], 'foo', ['uses' => $serializedClosure]), new Collection);
    }

    /**
     * @param Collection<string, mixed> $defaults
     */
    private function route(BaseRoute $base, Collection $defaults): Route
    {
        return new Route(
            $base,
            $defaults,
            null,
            new ControllerPathResolver($this->app->basePath()),
            new BindingResolver($this->app),
            null,
        );
    }
}

class WayfinderRouteDefaultsController
{
    public function show(WayfinderUrlRoutableStub $team): void
    {
    }
}

class WayfinderUrlRoutableStub implements UrlRoutable
{
    public int|string $routeKey = 1;

    public string|WayfinderRouteDefault $slug = 'engineering';

    public function getRouteKey(): int|string
    {
        return $this->routeKey;
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }

    public function resolveRouteBinding(mixed $value, ?string $field = null): mixed
    {
        return null;
    }

    public function resolveChildRouteBinding(string $childType, mixed $value, ?string $field): mixed
    {
        return null;
    }
}

enum WayfinderRouteDefault: string
{
    case Active = 'active';
    case Team = 'engineering';
}

class InsecureWayfinderDeserializationStub
{
    public static bool $instantiated = false;

    public function __wakeup(): void
    {
        self::$instantiated = true;
    }
}
