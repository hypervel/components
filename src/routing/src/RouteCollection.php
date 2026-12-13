<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Hypervel\Container\Container;
use Hypervel\Http\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RouteCollection as SymfonyRouteCollection;

use function array_key_exists;
use function array_values;
use function implode;
use function is_null;
use function trim;

class RouteCollection extends AbstractRouteCollection
{
    /**
     * An array of the routes keyed by method.
     *
     * @var array<string, array<string, Route>>
     */
    protected array $routes = [];

    /**
     * Domain routes keyed by method, used to maintain domain-first ordering.
     *
     * @var array<string, array<string, Route>>
     */
    protected array $domainRoutes = [];

    /**
     * A flattened array of all of the routes.
     *
     * @var array<string, Route>
     */
    protected array $allRoutes = [];

    /**
     * Domain routes in the flattened array, used to maintain domain-first ordering.
     *
     * @var array<string, Route>
     */
    protected array $allDomainRoutes = [];

    /**
     * A look-up table of routes by their names.
     *
     * @var array<string, Route>
     */
    protected array $nameList = [];

    /**
     * A look-up table of routes by controller action.
     *
     * @var array<string, Route>
     */
    protected array $actionList = [];

    /**
     * Add a Route instance to the collection.
     */
    public function add(Route $route): Route
    {
        $this->addToCollections($route);

        $this->addLookups($route);

        return $route;
    }

    /**
     * Add the given route to the arrays of routes.
     */
    protected function addToCollections(Route $route): void
    {
        $methods = $route->methods();
        $domainAndUri = $route->getDomain() . $route->uri();
        $allRoutesKey = implode('|', $methods) . $domainAndUri;

        if ($route->getDomain()) {
            foreach ($methods as $method) {
                $existing = $this->domainRoutes[$method][$domainAndUri] ?? null;

                if ($existing !== null && $existing->getPort() !== $route->getPort()) {
                    throw new LogicException(
                        "Cannot register [{$method} {$domainAndUri}] for multiple ports. "
                        . 'Routes with the same method, domain and URI must use the same port.'
                    );
                }

                $this->domainRoutes[$method][$domainAndUri] = $route;
            }

            $this->allDomainRoutes[$allRoutesKey] = $route;
        } else {
            foreach ($methods as $method) {
                $existing = $this->routes[$method][$domainAndUri] ?? null;

                if ($existing !== null && $existing->getPort() !== $route->getPort()) {
                    throw new LogicException(
                        "Cannot register [{$method} {$domainAndUri}] for multiple ports. "
                        . 'Routes with the same method, domain and URI must use the same port.'
                    );
                }

                $this->routes[$method][$domainAndUri] = $route;
            }

            $this->allRoutes[$allRoutesKey] = $route;
        }
    }

    /**
     * Add the route to any look-up tables if necessary.
     */
    protected function addLookups(Route $route): void
    {
        // If the route has a name, we will add it to the name look-up table, so that we
        // will quickly be able to find the route associated with a name and not have
        // to iterate through every route every time we need to find a named route.
        if (($name = $route->getName()) !== null && $name !== '' && ! $this->inNameLookup($name)) {
            $this->nameList[$name] = $route;
        }

        // When the route is routing to a controller we will also store the action that
        // is used by the route. This will let us reverse route to controllers while
        // processing a request and easily generate URLs to the given controllers.
        $action = $route->getAction();

        if (($controller = $action['controller'] ?? null) && ! $this->inActionLookup($controller)) {
            $this->addToActionList($action, $route);
        }
    }

    /**
     * Add a route to the controller action dictionary.
     *
     * @param array<array-key, mixed> $action
     */
    protected function addToActionList(array $action, Route $route): void
    {
        $this->actionList[trim($action['controller'], '\\')] = $route;
    }

    /**
     * Determine if the given controller is in the action lookup table.
     */
    protected function inActionLookup(string $controller): bool
    {
        return array_key_exists(trim($controller, '\\'), $this->actionList);
    }

    /**
     * Determine if the given name is in the name lookup table.
     */
    protected function inNameLookup(string $name): bool
    {
        return array_key_exists($name, $this->nameList);
    }

    /**
     * Refresh the name look-up table.
     *
     * This is done in case any names are fluently defined or if routes are overwritten.
     */
    public function refreshNameLookups(): void
    {
        $this->nameList = [];

        foreach ($this->allDomainRoutes + $this->allRoutes as $route) {
            if (($name = $route->getName()) !== null && $name !== '' && ! $this->inNameLookup($name)) {
                $this->nameList[$name] = $route;
            }
        }
    }

    /**
     * Refresh the action look-up table.
     *
     * This is done in case any actions are overwritten with new controllers.
     */
    public function refreshActionLookups(): void
    {
        $this->actionList = [];

        foreach ($this->allDomainRoutes + $this->allRoutes as $route) {
            if (($controller = $route->getAction()['controller'] ?? null) && ! $this->inActionLookup($controller)) {
                $this->addToActionList($route->getAction(), $route);
            }
        }
    }

    /**
     * Find the first route matching a given request.
     *
     * @throws MethodNotAllowedHttpException
     * @throws NotFoundHttpException
     */
    public function match(Request $request): Route
    {
        $routes = $this->get($request->getMethod());

        // First, we will see if we can find a matching route for this current request
        // method. If we can, great, we can just return it so that it can be called
        // by the consumer. Otherwise we will check for routes with another verb.
        $route = $this->matchAgainstRoutes($routes, $request);

        return $this->handleMatchedRoute($request, $route);
    }

    /**
     * Get routes from the collection by method.
     *
     * @return array<int|string, Route>
     */
    public function get(?string $method = null): array
    {
        return is_null($method)
            ? $this->getRoutes()
            : ($this->domainRoutes[$method] ?? []) + ($this->routes[$method] ?? []);
    }

    /**
     * Determine if the route collection contains a given named route.
     */
    public function hasNamedRoute(string $name): bool
    {
        return ! is_null($this->getByName($name));
    }

    /**
     * Get a route instance by its name.
     */
    public function getByName(string $name): ?Route
    {
        return $this->nameList[$name] ?? null;
    }

    /**
     * Get a route instance by its controller action.
     */
    public function getByAction(string $action): ?Route
    {
        return $this->actionList[$action] ?? null;
    }

    /**
     * Get all of the routes in the collection.
     *
     * @return array<int, Route>
     */
    public function getRoutes(): array
    {
        return array_values($this->allDomainRoutes + $this->allRoutes);
    }

    /**
     * Get all of the routes keyed by their HTTP verb / method.
     *
     * @return array<string, array<array-key, Route>>
     */
    public function getRoutesByMethod(): array
    {
        $result = $this->domainRoutes;

        foreach ($this->routes as $method => $routes) {
            $result[$method] = ($result[$method] ?? []) + $routes;
        }

        return $result;
    }

    /**
     * Get all of the routes keyed by their name.
     *
     * @return array<array-key, Route>
     */
    public function getRoutesByName(): array
    {
        return $this->nameList;
    }

    /**
     * Convert the collection to a Symfony RouteCollection instance.
     */
    public function toSymfonyRouteCollection(): SymfonyRouteCollection
    {
        $symfonyRoutes = parent::toSymfonyRouteCollection();

        $this->refreshNameLookups();

        return $symfonyRoutes;
    }

    /**
     * Convert the collection to a CompiledRouteCollection instance.
     */
    public function toCompiledRouteCollection(Router $router, Container $container): CompiledRouteCollection
    {
        ['compiled' => $compiled, 'attributes' => $attributes] = $this->compile();

        return (new CompiledRouteCollection($compiled, $attributes))
            ->setRouter($router)
            ->setContainer($container);
    }
}
