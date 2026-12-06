<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passkeys;

use Hypervel\Auth\Middleware\Authenticate;
use Hypervel\Auth\Middleware\RedirectIfAuthenticated;
use Hypervel\Auth\Middleware\RequirePassword;
use Hypervel\Auth\Middleware\UseGuard;
use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\Attributes\WithConfig;

use function array_any;
use function dirname;
use function is_string;
use function str_starts_with;

class PasskeysRouteTest extends TestCase
{
    #[WithConfig('passkeys.guard', 'admin')]
    public function testGuardConfigAddsGuardSelectionMiddlewareBeforeGuestMiddlewareAtRuntime(): void
    {
        $this->assertRouteMiddlewareRunsBefore(
            'passkey.login',
            UseGuard::class . ':admin',
            RedirectIfAuthenticated::class,
        );
    }

    #[WithConfig('passkeys.guard', 'admin')]
    public function testGuardConfigRunsBeforeStandaloneAuthMiddlewareAtRuntime(): void
    {
        $this->assertRouteMiddlewareRunsBefore(
            'passkey.confirm-options',
            UseGuard::class . ':admin',
            Authenticate::class,
        );
    }

    #[WithConfig('passkeys.guard', 'admin')]
    public function testGuardConfigRunsBeforePasswordConfirmationMiddlewareAtRuntime(): void
    {
        $this->assertRouteMiddlewareRunsBefore(
            'passkey.registration-options',
            UseGuard::class . ':admin',
            RequirePassword::class,
        );
    }

    public function testNullGuardConfigDoesNotAddGuardSelectionMiddleware(): void
    {
        $route = Route::getRoutes()->getByName('passkey.login');

        $this->assertNotNull($route);

        $middleware = $route->gatherMiddleware();

        $this->assertNotContains('auth.guard:admin', $middleware);
        $this->assertContains('guest', $middleware);
    }

    #[WithConfig('passkeys.throttle', null)]
    public function testNullThrottleOmitsThrottleMiddlewareFromLoginAndRegistrationRoutes(): void
    {
        foreach (['passkey.login', 'passkey.registration-options'] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);

            $this->assertNotNull($route);
            $this->assertFalse(array_any(
                $route->middleware(),
                static fn (mixed $middleware): bool => is_string($middleware)
                    && str_starts_with($middleware, 'throttle:'),
            ));
        }
    }

    public function testOmittedThrottleUsesDefaultMiddlewareOnLoginAndRegistrationRoutes(): void
    {
        $config = config()->array('passkeys');
        unset($config['throttle']);
        config()->set('passkeys', $config);

        require dirname(__DIR__, 2) . '/src/passkeys/routes/routes.php';

        foreach (['passkey.login', 'passkey.registration-options'] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);

            $this->assertNotNull($route);
            $this->assertContains('throttle:6,1', $route->middleware());
        }
    }

    #[WithConfig('passkeys.throttle', 'throttle:12,1')]
    public function testConfiguredThrottleDoesNotApplyToPasskeyDeletion(): void
    {
        $this->assertContains('throttle:12,1', Route::getRoutes()->getByName('passkey.store')->middleware());

        $route = Route::getRoutes()->getByName('passkey.destroy');

        $this->assertNotNull($route);
        $this->assertContains('auth', $route->middleware());
        $this->assertContains('password.confirm', $route->middleware());
        $this->assertFalse(array_any(
            $route->middleware(),
            static fn (mixed $middleware): bool => is_string($middleware)
                && str_starts_with($middleware, 'throttle:'),
        ));
    }
}
