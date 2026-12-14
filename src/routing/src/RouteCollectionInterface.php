<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Countable;
use Hypervel\Http\Request;
use IteratorAggregate;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @phpstan-type CompiledRouteAttributes array{
 *     methods: array<array-key, string>,
 *     uri: string,
 *     action: array<array-key, mixed>,
 *     fallback: bool,
 *     defaults: array<string, mixed>,
 *     wheres: array<string, string>,
 *     bindingFields: array<string, ?string>,
 *     lockSeconds?: ?int,
 *     waitSeconds?: ?int,
 *     readOnlySession: bool,
 *     withTrashed?: bool,
 * }
 *
 * @extends IteratorAggregate<int, Route>
 */
interface RouteCollectionInterface extends Countable, IteratorAggregate
{
    /**
     * Add a Route instance to the collection.
     */
    public function add(Route $route): Route;

    /**
     * Compile the routes for caching.
     *
     * @return array{compiled: array<int, mixed>, attributes: array<array-key, CompiledRouteAttributes>}
     */
    public function compile(): array;

    /**
     * Refresh the name look-up table.
     *
     * This is done in case any names are fluently defined or if routes are overwritten.
     */
    public function refreshNameLookups(): void;

    /**
     * Refresh the action look-up table.
     *
     * This is done in case any actions are overwritten with new controllers.
     */
    public function refreshActionLookups(): void;

    /**
     * Find the first route matching a given request.
     *
     * @throws MethodNotAllowedHttpException
     * @throws NotFoundHttpException
     */
    public function match(Request $request): Route;

    /**
     * Get routes from the collection by method.
     *
     * @return array<array-key, Route>
     */
    public function get(?string $method = null): array;

    /**
     * Determine if the route collection contains a given named route.
     */
    public function hasNamedRoute(string $name): bool;

    /**
     * Get a route instance by its name.
     */
    public function getByName(string $name): ?Route;

    /**
     * Get a route instance by its controller action.
     */
    public function getByAction(string $action): ?Route;

    /**
     * Get the route instances that should be pre-warmed.
     *
     * @return array<int, Route>
     */
    public function getWarmableRoutes(): array;

    /**
     * Get all of the routes in the collection.
     *
     * @return array<int, Route>
     */
    public function getRoutes(): array;

    /**
     * Get all of the routes keyed by their HTTP verb / method.
     *
     * @return array<string, array<array-key, Route>>
     */
    public function getRoutesByMethod(): array;

    /**
     * Get all of the routes keyed by their name.
     *
     * @return array<array-key, Route>
     */
    public function getRoutesByName(): array;
}
