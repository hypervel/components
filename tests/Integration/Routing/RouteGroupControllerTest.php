<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Routing;

use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function class_alias;
use function class_exists;

class RouteGroupControllerTest extends TestCase
{
    public function testGroupControllerMethodIsUsed(): void
    {
        Route::controller(RouteGroupControllerTestController::class)->group(function () {
            Route::get('report', 'show');
        });

        $this->get('report')->assertOk()->assertSee('controller show');
    }

    #[DataProvider('methodsNamedAfterGlobalClasses')]
    public function testGroupControllerMethodNamedAfterAGlobalClassIsUsed(string $className, string $method): void
    {
        $this->assertTrue(class_exists($className));
        $this->assertTrue(class_exists($method));

        Route::controller(RouteGroupControllerTestController::class)->group(function () use ($method) {
            Route::get('report', $method);
        });

        $this->get('report')->assertOk()->assertSee("controller {$method}");

        Route::group([
            'namespace' => __NAMESPACE__,
            'controller' => 'RouteGroupControllerTestController',
        ], function () use ($method) {
            Route::get('namespaced-report', $method);
        });

        $this->get('namespaced-report')->assertOk()->assertSee("controller {$method}");
    }

    /**
     * Provide global class names and matching controller method names.
     */
    public static function methodsNamedAfterGlobalClasses(): array
    {
        return [
            'error' => ['Error', 'error'],
            'directory' => ['Directory', 'directory'],
        ];
    }

    public function testInvokableControllerWithFullyQualifiedNameCanBeUsedInGroup(): void
    {
        Route::controller(RouteGroupControllerTestController::class)->group(function () {
            Route::get('report', RouteGroupControllerTestInvokableController::class);
        });

        $this->get('report')->assertOk()->assertSee('invokable controller');
    }

    public function testInvokableControllerInTheGlobalNamespaceCanBeUsedInGroup(): void
    {
        if (! class_exists('RouteGroupControllerTestGlobalInvokableController')) {
            class_alias(RouteGroupControllerTestInvokableController::class, 'RouteGroupControllerTestGlobalInvokableController');
        }

        Route::controller(RouteGroupControllerTestController::class)->group(function () {
            Route::get('report', 'RouteGroupControllerTestGlobalInvokableController');
        });

        $this->get('report')->assertOk()->assertSee('invokable controller');
    }

    public function testNonPublicGroupControllerMethodDoesNotShadowGlobalInvokableController(): void
    {
        if (! class_exists('RouteGroupControllerTestPrivateGlobalInvokableController')) {
            class_alias(RouteGroupControllerTestInvokableController::class, 'RouteGroupControllerTestPrivateGlobalInvokableController');
        }

        if (! class_exists('RouteGroupControllerTestProtectedGlobalInvokableController')) {
            class_alias(RouteGroupControllerTestInvokableController::class, 'RouteGroupControllerTestProtectedGlobalInvokableController');
        }

        Route::controller(RouteGroupControllerTestController::class)->group(function () {
            Route::get('private-collision', 'RouteGroupControllerTestPrivateGlobalInvokableController');
            Route::get('protected-collision', 'RouteGroupControllerTestProtectedGlobalInvokableController');
        });

        $this->get('private-collision')->assertOk()->assertSee('invokable controller');
        $this->get('protected-collision')->assertOk()->assertSee('invokable controller');
    }

    public function testControllerAndMethodStringOverridesGroupController(): void
    {
        Route::controller(RouteGroupControllerTestController::class)->group(function () {
            Route::get('report', RouteGroupControllerTestInvokableController::class . '@other');
        });

        $this->get('report')->assertOk()->assertSee('other controller method');
    }
}

class RouteGroupControllerTestController
{
    /**
     * Show the report.
     */
    public function show(): string
    {
        return 'controller show';
    }

    /**
     * Handle the error route.
     */
    public function error(): string
    {
        return 'controller error';
    }

    /**
     * Handle the directory route.
     */
    public function directory(): string
    {
        return 'controller directory';
    }

    /**
     * Ensure private helpers cannot shadow global invokable controllers.
     */
    private function routeGroupControllerTestPrivateGlobalInvokableController(): string
    {
        return 'private helper';
    }

    /**
     * Ensure protected helpers cannot shadow global invokable controllers.
     */
    protected function routeGroupControllerTestProtectedGlobalInvokableController(): string
    {
        return 'protected helper';
    }
}

class RouteGroupControllerTestInvokableController
{
    /**
     * Invoke the controller.
     */
    public function __invoke(): string
    {
        return 'invokable controller';
    }

    /**
     * Handle the other route.
     */
    public function other(): string
    {
        return 'other controller method';
    }
}
