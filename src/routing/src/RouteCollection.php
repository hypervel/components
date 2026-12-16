<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Hypervel\Container\Container;
use Hypervel\Http\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RouteCollection as SymfonyRouteCollection;

use function array_filter;
use function array_key_exists;
use function array_values;
use function count;
use function is_null;
use function trim;

class RouteCollection extends AbstractRouteCollection
{
    /**
     * An array of the routes keyed by method.
     *
     * @var array<string, array<array-key, Route>>
     */
    protected array $routes = [];

    /**
     * Domain routes keyed by method, used to maintain domain-first ordering.
     *
     * @var array<string, array<array-key, Route>>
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

    private ?Route $pendingRoute = null;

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
        $this->finishRegistration();
        $this->checkRoutePorts($route, $route->getDomain() ? $this->domainRoutes : $this->routes);

        // The caller can still chain domain(), prefix() or port() on the returned route.
        $this->pendingRoute = $route;
    }

    /**
     * Index the last registration after its fluent configuration is complete.
     */
    protected function finishRegistration(): void
    {
        $route = $this->pendingRoute;
        if ($route === null) {
            return;
        }

        $this->pendingRoute = null;

        $domain = $route->getDomain();
        if ($domain) {
            $routes = &$this->domainRoutes;
        } else {
            $routes = &$this->routes;
        }

        try {
            $this->checkRoutePorts($route, $routes);
        } catch (LogicException $exception) {
            $this->nameList = array_filter($this->nameList, static fn (Route $entry): bool => $entry !== $route);
            $this->actionList = array_filter($this->actionList, static fn (Route $entry): bool => $entry !== $route);

            throw $exception;
        }

        foreach ($route->methods() as $method) {
            $index = self::uriKey($routes[$method] ?? [], $route);
            $routes[$method][$index] = $route;
        }

        $key = self::registrationKey($route);
        if ($domain) {
            $this->allDomainRoutes[$key] = $route;
        } else {
            $this->allRoutes[$key] = $route;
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
        $this->finishRegistration();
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
        $this->finishRegistration();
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
        // First, we will see if we can find a matching route for this current request
        // method. If we can, great, we can just return it so that it can be called
        // by the consumer. Otherwise we will check for routes with another verb.
        return $this->handleMatchedRoute($request, $this->matchForMethod($request));
    }

    /**
     * Match domain routes first, but let a regular route beat a domain fallback.
     */
    protected function matchForMethod(Request $request): ?Route
    {
        if (static::class !== self::class) {
            return parent::matchForMethod($request);
        }

        $this->finishRegistration();
        $method = $request->getMethod();
        $domain = null;
        if (isset($this->domainRoutes[$method])) {
            $domain = $this->matchAgainstRoutes($this->domainRoutes[$method], $request);
            if ($domain !== null && ! $domain->isFallback) {
                return $domain;
            }
        }

        $route = $this->matchAgainstRoutes($this->routes[$method] ?? [], $request);

        return $route === null || $route->isFallback ? $domain ?? $route : $route;
    }

    /**
     * Check the registered methods directly unless a subclass supplies its own routes.
     */
    protected function checkForAlternateVerbs(Request $request): array
    {
        if (static::class !== self::class) {
            return parent::checkForAlternateVerbs($request);
        }

        $this->finishRegistration();

        return $this->matchingMethods($request, $this->routes, $this->domainRoutes);
    }

    /**
     * Get routes from the collection by method.
     *
     * @return array<int|string, Route>
     */
    public function get(?string $method = null): array
    {
        if ($method === null) {
            return $this->getRoutes();
        }

        $this->finishRegistration();
        $routes = $this->routes[$method] ?? [];
        if (! isset($this->domainRoutes[$method])) {
            return $routes;
        }

        $domains = $this->domainRoutes[$method];
        if ($routes === []) {
            return $domains;
        }

        $merged = $domains + $routes;
        if (count($merged) === count($domains) + count($routes)) {
            return $merged;
        }

        foreach ($routes as $route) {
            $domains[self::uriKey($domains, $route)] = $route;
        }

        return $domains;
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
        $this->finishRegistration();

        return $this->nameList[$name] ?? null;
    }

    /**
     * Get a route instance by its controller action.
     */
    public function getByAction(string $action): ?Route
    {
        $this->finishRegistration();

        return $this->actionList[$action] ?? null;
    }

    /**
     * Get all of the routes in the collection.
     *
     * @return array<int, Route>
     */
    public function getRoutes(): array
    {
        $this->finishRegistration();

        return array_values($this->allDomainRoutes === [] ? $this->allRoutes : $this->allDomainRoutes + $this->allRoutes);
    }

    /**
     * Get all of the routes keyed by their HTTP verb / method.
     *
     * @return array<string, array<array-key, Route>>
     */
    public function getRoutesByMethod(): array
    {
        $this->finishRegistration();
        if ($this->domainRoutes === []) {
            return $this->routes;
        }

        $result = [];

        foreach ($this->domainRoutes + $this->routes as $method => $routes) {
            $result[$method] = $this->get($method);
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
        $this->finishRegistration();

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
