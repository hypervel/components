<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Concerns;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Routing\CompiledRouteCollection;
use Hypervel\Routing\Router;
use Hypervel\Testbench\TestCase;

use function file_put_contents;
use function var_export;

class ApplicationCacheTest extends TestCase
{
    protected int $routeDefinitions = 0;

    /** @var array<int, bool> */
    protected array $configCacheObservations = [];

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $this->configCacheObservations[] = $app->bound('config_loaded_from_cache')
            && $app->make('config_loaded_from_cache') === true;
    }

    protected function defineRoutes(Router $router): void
    {
        ++$this->routeDefinitions;

        $router->get('/cached-testbench-state', static fn (): string => 'cached')
            ->name('cached-testbench-state');
    }

    public function testReloadUsesTheConfigAndRouteCachesOnDisk(): void
    {
        $this->assertSame([false], $this->configCacheObservations);
        $this->assertSame(1, $this->routeDefinitions);
        $routes = $this->app->make(Router::class)->getRoutes();
        $this->assertNotNull($routes->getByName('cached-testbench-state'));

        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }

        $path = $this->app->getCachedConfigPath();
        $routePath = $this->app->getCachedRoutesPath();
        $config = $this->app->make('config')->all();
        $config['app']['name'] = 'Cached test application';

        try {
            file_put_contents($path, '<?php return ' . var_export($config, true) . ';');
            file_put_contents($routePath, "<?php app('router')->setCompiledRoutes(" . var_export($routes->compile(), true) . ');');
            $this->reloadApplication();

            $this->assertSame('Cached test application', $this->app->make('config')->string('app.name'));
            $this->assertSame([false, true], $this->configCacheObservations);
            $this->assertSame(1, $this->routeDefinitions);
            $routes = $this->app->make(Router::class)->getRoutes();
            $this->assertInstanceOf(CompiledRouteCollection::class, $routes);
            $this->assertNotNull($routes->getByName('cached-testbench-state'));
        } finally {
            unlink($path);
            unlink($routePath);
        }
    }
}
