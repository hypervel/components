<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Support\Providers;

use Hypervel\Foundation\Configuration\Routing;
use Hypervel\Routing\Router;
use Hypervel\Support\ServiceProvider;

final class RouteServiceProvider extends ServiceProvider
{
    public function boot(Routing $routing): void
    {
        if ($this->app->routesAreCached()) {
            $this->app->booted(function (): void {
                require $this->app->getCachedRoutesPath();
            });

            return;
        }

        $routing->load($this->app);

        $this->app->booted(function (): void {
            $routes = $this->app->make(Router::class)->getRoutes();
            $routes->refreshNameLookups();
            $routes->refreshActionLookups();
        });
    }
}
