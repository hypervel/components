<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Support\Providers;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Configuration\Exceptions;
use Hypervel\Foundation\Configuration\Middleware;
use Hypervel\Foundation\Configuration\Routing;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\TestCase;

use function file_put_contents;

class RouteServiceProviderTest extends TestCase
{
    /**
     * The route groups loaded while the application booted, in order.
     *
     * @var list<string>
     */
    public static array $loaded = [];

    protected function setUp(): void
    {
        static::$loaded = [];

        parent::setUp();
    }

    /**
     * Resolve application implementation.
     */
    protected function resolveApplication(): ApplicationContract
    {
        return Application::configure(static::applicationBasePath())
            ->booting(static fn (Application $app) => $app->register(ReceiverPatternServiceProvider::class))
            ->withRouting(using: function (Application $app): void {
                static::$loaded[] = 'application';
                $app->register(new class($app) extends ServiceProvider {
                    public function boot(): void
                    {
                        RouteServiceProviderTest::$loaded[] = 'route provider';
                    }
                });

                Route::any('{path}', fn () => 'application')->where('path', '.*');
            })
            ->withMiddleware(function (Middleware $middleware): void {
            })
            ->withExceptions(function (Exceptions $exceptions): void {
            })
            ->create();
    }

    /**
     * Get package providers.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [WebhookRoutesServiceProvider::class];
    }

    /**
     * Treat the application's routes as cached.
     */
    protected function useCachedRoutes(ApplicationContract $app): void
    {
        $path = $app->getCachedRoutesPath();
        file_put_contents($path, '<?php \\' . self::class . "::\$loaded[] = 'cached';");
        $this->beforeApplicationDestroyed(static fn () => unlink($path));
    }

    public function testRoutesLoadedBeforeTheApplicationRoutesMatchFirstAndUseLaterPatterns(): void
    {
        $this->post('webhooks/github')->assertOk()->assertContent('webhook github');

        // The pattern was registered after the callback, by a provider that booted later.
        $this->post('webhooks/123')->assertOk()->assertContent('application');
    }

    #[DefineEnvironment('useCachedRoutes')]
    public function testCachedRoutesSkipTheCallbacks(): void
    {
        $this->assertSame(['cached'], static::$loaded);
    }

    public function testCallbacksRunInRegistrationOrderBeforeTheApplicationRoutes(): void
    {
        $this->assertSame(['first callback', 'second callback', 'application', 'route provider'], static::$loaded);
    }
}

class WebhookRoutesServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(Routing $routing): void
    {
        $routing->beforeLoadingRoutes(function (Router $router): void {
            RouteServiceProviderTest::$loaded[] = 'first callback';

            $router->post('webhooks/{receiver}', fn (string $receiver) => "webhook {$receiver}");
        });
    }
}

class ReceiverPatternServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(Routing $routing): void
    {
        Route::pattern('receiver', '[a-z]+');
        $routing->beforeLoadingRoutes(function (): void {
            RouteServiceProviderTest::$loaded[] = 'second callback';
        });
    }
}
