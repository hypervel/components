<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Support\Providers\RouteServiceProvider;
use Hypervel\Routing\RouteCollectionInterface;
use Hypervel\Routing\Router;

/**
 * @phpstan-import-type CompiledRouteAttributes from RouteCollectionInterface
 */
trait WithCachedRoutes
{
    /**
     * After creating the routes once, we can cache them for the remaining tests.
     */
    protected function setUpWithCachedRoutes(): void
    {
        if ((CachedState::$cachedRoutes ?? null) === null) {
            $routes = $this->app->make(Router::class)->getRoutes();

            $routes->refreshNameLookups();
            $routes->refreshActionLookups();

            CachedState::$cachedRoutes = $routes->compile();
        }

        $this->markRoutesCached($this->app);
    }

    /**
     * Reset the route service provider so it's not defaulting to loading cached routes.
     *
     * This is helpful if some of the tests in the suite apply this trait while others do not.
     */
    protected function tearDownWithCachedRoutes(): void
    {
        RouteServiceProvider::loadCachedRoutesUsing(null);
    }

    /**
     * Inform the container to treat routes as cached.
     */
    protected function markRoutesCached(Application $app): void
    {
        $app->instance('routes.cached', true);

        /** @var array{compiled: array<int, mixed>, attributes: array<array-key, CompiledRouteAttributes>} $cachedRoutes */
        $cachedRoutes = CachedState::$cachedRoutes;

        RouteServiceProvider::loadCachedRoutesUsing(
            static fn (Router $router) => $router->setCompiledRoutes($cachedRoutes)
        );
    }
}
