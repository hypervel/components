<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Routing;

use Hypervel\Routing\Attributes\Controllers\WithoutMiddleware;
use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\TestCase;

class WithoutMiddlewareAttributeTest extends TestCase
{
    public function testAttributeWithoutMiddlewareIsRespected(): void
    {
        $route = Route::get('/', [WithoutMiddlewareAttributeController::class, 'index']);
        $this->assertSame([
            'all',
            'only-index',
            'also-index',
        ], $route->excludedMiddleware());

        $route = Route::get('/', [WithoutMiddlewareAttributeController::class, 'show'])->withoutMiddleware('merged');
        $this->assertSame([
            'merged',
            'all',
            'except-index',
        ], $route->excludedMiddleware());

        $route = Route::get('/', [ChildWithoutMiddlewareAttributeController::class, 'index']);
        $this->assertSame([
            'all',
            'only-index',
            'also-index',
        ], $route->excludedMiddleware());

        $route = Route::get('/', [ChildWithoutMiddlewareAttributeController::class, 'show'])->withoutMiddleware('merged');
        $this->assertSame([
            'merged',
            'all',
            'except-index',
        ], $route->excludedMiddleware());

        $route = Route::get('/', [MethodOnlyWithoutMiddlewareController::class, 'index']);
        $this->assertSame(['only-index'], $route->excludedMiddleware());

        $route = Route::get('/', [MethodOnlyWithoutMiddlewareController::class, 'show']);
        $this->assertSame([], $route->excludedMiddleware());
        $this->assertSame(['merged'], $route->withoutMiddleware('merged')->excludedMiddleware());
    }

    public function testAttributePreservesFalsyMiddlewareNames(): void
    {
        $route = Route::get('/', [FalsyWithoutMiddlewareAttributeController::class, 'index']);

        $this->assertSame(['0', ''], $route->excludedControllerMiddleware());
    }
}

#[WithoutMiddleware('all')]
#[WithoutMiddleware('only-index', only: ['index'])]
#[WithoutMiddleware('except-index', except: ['index'])]
class WithoutMiddlewareAttributeController
{
    #[WithoutMiddleware('also-index')]
    public function index(): void
    {
        // ...
    }

    public function show(): void
    {
        // ...
    }
}

class ChildWithoutMiddlewareAttributeController extends WithoutMiddlewareAttributeController
{
}

class MethodOnlyWithoutMiddlewareController
{
    #[WithoutMiddleware('only-index')]
    public function index(): void
    {
        // ...
    }

    public function show(): void
    {
        // ...
    }
}

#[WithoutMiddleware('0')]
#[WithoutMiddleware('')]
class FalsyWithoutMiddlewareAttributeController
{
    public function index(): void
    {
        // ...
    }
}
