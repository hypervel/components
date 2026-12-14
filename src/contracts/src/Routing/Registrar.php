<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Routing;

use Closure;
use Hypervel\Routing\PendingResourceRegistration;
use Hypervel\Routing\PendingSingletonResourceRegistration;
use Hypervel\Routing\Route;
use Hypervel\Routing\RouteCollectionInterface;
use Hypervel\Support\Attributes\BootOnly;

interface Registrar
{
    /**
     * Register a new GET route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function get(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new POST route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function post(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new PUT route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function put(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new PATCH route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function patch(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new DELETE route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function delete(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new OPTIONS route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function options(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new QUERY route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function query(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new route responding to all verbs.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function any(string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register a new fallback route with the router.
     *
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function fallback(array|string|callable|null $action): Route;

    /**
     * Create a redirect from one URI to another.
     */
    public function redirect(string $uri, string $destination, int $status = 302): Route;

    /**
     * Create a permanent redirect from one URI to another.
     */
    public function permanentRedirect(string $uri, string $destination): Route;

    /**
     * Register a new route that returns a view.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|int $status
     * @param array<string, mixed> $headers
     */
    public function view(string $uri, string $view, array $data = [], int|array $status = 200, array $headers = []): Route;

    /**
     * Register a new route with the given verbs.
     *
     * @param array<int, string>|string $methods
     * @param null|array<array-key, mixed>|callable|string $action
     */
    public function match(array|string $methods, string $uri, array|string|callable|null $action = null): Route;

    /**
     * Register an array of resource controllers.
     *
     * @param array<string, string> $resources
     * @param array<string, mixed> $options
     */
    public function resources(array $resources, array $options = []): void;

    /**
     * Register an array of resource controllers that can be soft deleted.
     *
     * @param array<string, string> $resources
     * @param array<string, mixed> $options
     */
    public function softDeletableResources(array $resources, array $options = []): void;

    /**
     * Route a resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function resource(string $name, string $controller, array $options = []): PendingResourceRegistration;

    /**
     * Register an array of API resource controllers.
     *
     * @param array<string, string> $resources
     * @param array<string, mixed> $options
     */
    public function apiResources(array $resources, array $options = []): void;

    /**
     * Route an API resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function apiResource(string $name, string $controller, array $options = []): PendingResourceRegistration;

    /**
     * Register an array of singleton resource controllers.
     *
     * @param array<string, string> $singletons
     * @param array<string, mixed> $options
     */
    public function singletons(array $singletons, array $options = []): void;

    /**
     * Route a singleton resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function singleton(string $name, string $controller, array $options = []): PendingSingletonResourceRegistration;

    /**
     * Register an array of API singleton resource controllers.
     *
     * @param array<string, string> $singletons
     * @param array<string, mixed> $options
     */
    public function apiSingletons(array $singletons, array $options = []): void;

    /**
     * Route an API singleton resource to a controller.
     *
     * @param array<string, mixed> $options
     */
    public function apiSingleton(string $name, string $controller, array $options = []): PendingSingletonResourceRegistration;

    /**
     * Create a route group with shared attributes.
     *
     * @param array<string, mixed> $attributes
     * @param array<int, Closure|string>|Closure|string $routes
     * @return $this
     */
    public function group(array $attributes, Closure|array|string $routes): static;

    /**
     * Substitute the route bindings onto the route.
     */
    public function substituteBindings(Route $route): Route;

    /**
     * Substitute the implicit Eloquent model bindings for the route.
     */
    public function substituteImplicitBindings(Route $route): mixed;

    /**
     * Set a global where pattern on all routes.
     *
     * When called on a worker-shared registrar, the pattern persists for the
     * worker lifetime and applies to every subsequent route definition.
     */
    #[BootOnly(whenShared: true)]
    public function pattern(string $key, string $pattern): void;

    /**
     * Set a group of global where patterns on all routes.
     *
     * When called on a worker-shared registrar, the patterns persist for the
     * worker lifetime and apply to every subsequent route definition.
     *
     * @param array<string, string> $patterns
     */
    #[BootOnly(whenShared: true)]
    public function patterns(array $patterns): void;

    /**
     * Get the currently dispatched route instance.
     */
    public function current(): ?Route;

    /**
     * Check if a route with the given name exists.
     *
     * @param array<int, string>|string $name
     */
    public function has(string|array $name): bool;

    /**
     * Get the current route name.
     */
    public function currentRouteName(): ?string;

    /**
     * Alias for the "currentRouteNamed" method.
     */
    public function is(mixed ...$patterns): bool;

    /**
     * Determine if the current route matches a pattern.
     */
    public function currentRouteNamed(mixed ...$patterns): bool;

    /**
     * Get the current route action.
     */
    public function currentRouteAction(): ?string;

    /**
     * Alias for the "currentRouteUses" method.
     *
     * @param array<int, string>|string ...$patterns
     */
    public function uses(array|string ...$patterns): bool;

    /**
     * Determine if the current route action matches a given action.
     */
    public function currentRouteUses(string $action): bool;

    /**
     * Get the underlying route collection.
     */
    public function getRoutes(): RouteCollectionInterface;
}
