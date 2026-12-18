<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Routing\MiddlewareAttributeTest;

use Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Hypervel\Http\Request;
use Hypervel\Routing\Attributes\Controllers\Middleware;
use Hypervel\Routing\Attributes\Controllers\WithoutMiddleware;
use Hypervel\Routing\Controller;
use Hypervel\Support\Facades\Route;
use Hypervel\Tests\Integration\Routing\RoutingTestCase;
use RuntimeException;

class MiddlewareAttributeTest extends RoutingTestCase
{
    public function testAttributeMiddlewareIsRespected(): void
    {
        $route = Route::get('/', [MiddlewareAttributeController::class, 'index']);
        $this->assertEquals([
            'all',
            'only-index',
            'also-index',
        ], $route->controllerMiddleware());

        $route = Route::get('/', [MiddlewareAttributeController::class, 'show']);
        $this->assertEquals([
            'all',
            'except-index',
        ], $route->controllerMiddleware());
    }

    public function testMagicActionsKeepClassMiddlewareAndIgnoreHiddenHelpers(): void
    {
        $missing = Route::get('missing/{id}', [MagicController::class, 'missing']);
        $hidden = Route::get('hidden/{id}', [MagicController::class, 'hidden']);
        Route::warmUp();

        foreach ([$missing, $hidden] as $route) {
            $this->assertSame([HandlePrecognitiveRequests::class], $route->gatherMiddleware());
            $this->assertSame([], $route->excludedMiddleware());
            $this->assertSame([], $route->signatureParameters());
        }

        $this->get('hidden/42')->assertExactJson(['42']);

        $this->withoutExceptionHandling();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('::hidden()');
        $this->get('hidden/42', ['Precognition' => 'true']);
    }

    public function testActionsVisibleToCallActionKeepTheirMiddlewareAndDependencies(): void
    {
        foreach ([ProtectedActionController::class, PrivateActionController::class] as $index => $class) {
            $route = Route::get("actions/{$index}", [$class, 'show']);

            $this->assertSame([HandlePrecognitiveRequests::class], $route->controllerMiddleware());
            $this->get("actions/{$index}")->assertContent("actions/{$index}");
        }
    }

    public function testAttributeSupportsNamedMiddlewareArgument(): void
    {
        $route = Route::get('/', [NamedMiddlewareAttributeController::class, 'index']);

        $this->assertEquals([
            'named',
        ], $route->controllerMiddleware());
    }

    public function testAttributePreservesFalsyMiddlewareNames(): void
    {
        $route = Route::get('/', [FalsyMiddlewareAttributeController::class, 'index']);

        $this->assertSame(['0', ''], $route->controllerMiddleware());
    }
}

#[Middleware(HandlePrecognitiveRequests::class)]
class MagicController extends Controller
{
    /**
     * Shadow a magic action with a private helper.
     */
    #[WithoutMiddleware(HandlePrecognitiveRequests::class)]
    private function hidden(Request $request): void
    {
    }

    /**
     * Return the arguments received by the action.
     */
    public function __call(string $method, array $parameters): array
    {
        return $parameters;
    }
}

class ProtectedActionController extends Controller
{
    /**
     * Return the path from the injected request.
     */
    #[Middleware(HandlePrecognitiveRequests::class)]
    protected function show(Request $request): string
    {
        return $request->path();
    }
}

class PrivateActionController
{
    /**
     * Dispatch from the scope that owns the private action.
     */
    public function callAction(string $method, array $parameters): mixed
    {
        return $this->{$method}(...$parameters);
    }

    /**
     * Return the path from the injected request.
     */
    #[Middleware(HandlePrecognitiveRequests::class)]
    private function show(Request $request): string
    {
        return $request->path();
    }
}

#[Middleware('all')]
#[Middleware('only-index', only: ['index'])]
#[Middleware('except-index', except: ['index'])]
class MiddlewareAttributeController
{
    #[Middleware('also-index')]
    public function index(): void
    {
        // ...
    }

    public function show(): void
    {
        // ...
    }
}

class NamedMiddlewareAttributeController
{
    #[Middleware(middleware: 'named')]
    public function index(): void
    {
        // ...
    }
}

#[Middleware('0')]
#[Middleware('')]
class FalsyMiddlewareAttributeController
{
    public function index(): void
    {
        // ...
    }
}
