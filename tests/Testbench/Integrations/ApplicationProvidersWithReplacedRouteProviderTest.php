<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Integrations;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Configuration\Routing;
use Hypervel\Routing\Router;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\TestCase;
use Override;
use PHPUnit\Framework\Attributes\Test;

use function array_keys;

class ApplicationProvidersWithReplacedRouteProviderTest extends TestCase
{
    /**
     * Get application providers.
     */
    protected function getApplicationProviders(ApplicationContract $app): array
    {
        return [...parent::getApplicationProviders($app), OriginalRouteServiceProvider::class];
    }

    /**
     * Get package providers.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [ReplacementPackageRoutesServiceProvider::class];
    }

    #[Override]
    protected function overrideApplicationProviders(ApplicationContract $app): array
    {
        return [
            OriginalRouteServiceProvider::class => ReplacementRouteServiceProvider::class,
        ];
    }

    #[Test]
    public function itRegistersTheReplacementRouteProvider(): void
    {
        $this->assertSame(
            [ReplacementRouteServiceProvider::class],
            array_keys($this->app->getProviders(OriginalRouteServiceProvider::class))
        );

        $this->get('replacement')->assertOk()->assertContent('replacement');
        $this->get('replacement-package')->assertOk()->assertContent('package');
    }
}

class ReplacementPackageRoutesServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any package services.
     */
    public function boot(Routing $routing): void
    {
        $routing->beforeLoadingRoutes(function (Router $router): void {
            $router->get('replacement-package', fn () => 'package');
        });
    }
}

class OriginalRouteServiceProvider extends ServiceProvider
{
}

class ReplacementRouteServiceProvider extends OriginalRouteServiceProvider
{
    public function boot(Routing $routing): void
    {
        $routing->beforeLoadingRoutes(static function (Router $router): void {
            $router->get('replacement', fn () => 'replacement');
        });
    }
}
