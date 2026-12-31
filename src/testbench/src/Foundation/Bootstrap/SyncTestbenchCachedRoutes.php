<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Bootstrap;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Routing\Router;
use Hypervel\Support\Collection;

use function Hypervel\Filesystem\glob_paths;
use function Hypervel\Filesystem\glob_quote;

class SyncTestbenchCachedRoutes
{
    /**
     * Bootstrap the given application.
     */
    public function bootstrap(Application $app): void
    {
        /** @var Router $router */
        $router = $app->make('router');
        $routeFiles = glob_paths(glob_quote($app->basePath('routes')) . '/testbench-*.php');

        (new Collection($routeFiles))
            ->each(static function ($routeFile) use ($app, $router) {
                // Required route files inherit both application and router scope from this loader.
                require $routeFile;
            });
    }
}
