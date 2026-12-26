<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use ArrayIterator;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RouteCollection as SymfonyRouteCollection;
use Traversable;

use function array_key_exists;
use function array_keys;
use function array_unique;
use function count;
use function implode;
use function is_null;
use function sprintf;
use function str_ends_with;

abstract class AbstractRouteCollection implements RouteCollectionInterface
{
    /**
     * Listener constraints shared with routes registered after compilation.
     *
     * @var null|array<string, array<array-key, null|int>>
     */
    protected ?array $compiledPortMap = null;

    /**
     * Identify a registration without joining the host to the first path segment.
     */
    protected static function registrationKey(Route $route): string
    {
        return implode(' ', $route->methods()) . ' ' . $route->getDomain() . '/' . $route->uri();
    }

    /**
     * Keep Laravel's lookup key unless it would hide another route. Port checks
     * use the first route at this path, even when the full method lists differ.
     *
     * @param array<array-key, Route> $routes
     */
    protected static function uriKey(array $routes, Route $route, bool $includeMethods = true): string
    {
        $domain = $route->getDomain();
        $key = $domain . $route->uri();
        if (! isset($routes[$key])) {
            return $key;
        }

        if (($routes[$key]->getDomain() ?? '') !== ($domain ?? '')) {
            $key = '/' . $domain . '/' . $route->uri();
        }

        if ($includeMethods && isset($routes[$key]) && $routes[$key]->methods() !== $route->methods()) {
            return '/' . self::registrationKey($route);
        }

        return $key;
    }

    /**
     * Finish any registration awaiting fluent configuration.
     */
    protected function finishRegistration(): void
    {
    }

    /**
     * Check every verb before publishing any part of a registration.
     *
     * @param array<string, array<array-key, Route>> $routes
     */
    protected function checkRoutePorts(Route $route, array $routes = []): void
    {
        $domain = $route->getDomain();
        $uri = $route->uri();
        $path = $this->compiledPortMap === null ? null : $domain . '/' . $uri;

        foreach ($route->methods() as $method) {
            $candidates = $routes[$method] ?? [];
            $key = $domain === null ? $uri : self::uriKey($candidates, $route, includeMethods: false);
            if (isset($candidates[$key])) {
                $port = $candidates[$key]->getPort();
            } elseif ($path !== null && array_key_exists($path, $this->compiledPortMap[$method] ?? [])) {
                $port = $this->compiledPortMap[$method][$path];
            } else {
                continue;
            }

            if ($port !== $route->getPort()) {
                throw new LogicException(
                    "Cannot register [{$method} {$domain}{$uri}] for multiple ports. "
                    . 'Routes with the same method, domain and URI must use the same port.'
                );
            }
        }
    }

    /**
     * Handle the matched route.
     *
     * @throws NotFoundHttpException
     */
    protected function handleMatchedRoute(Request $request, ?Route $route): Route
    {
        if (! is_null($route)) {
            return $route->bind($request);
        }

        // If no route was found we will now check if a matching route is specified by
        // another HTTP verb. If it is we will need to throw a MethodNotAllowed and
        // inform the user agent of which HTTP verb it should use for this route.
        $others = $this->checkForAlternateVerbs($request);

        if (count($others) > 0) {
            return $this->getRouteForMethods($request, $others);
        }

        throw new NotFoundHttpException(sprintf(
            'The route %s could not be found.',
            $request->path()
        ));
    }

    /**
     * Find a route for this method without binding the request.
     */
    protected function matchForMethod(Request $request): ?Route
    {
        return $this->matchAgainstRoutes($this->get($request->getMethod()), $request);
    }

    /**
     * Determine if any routes match on another HTTP verb.
     *
     * @return array<int, string>
     */
    protected function checkForAlternateVerbs(Request $request): array
    {
        return $this->matchingMethods($request, $this->getRoutesByMethod());
    }

    /**
     * Find alternate methods without merging or reindexing the route lists.
     *
     * @param array<string, array<array-key, Route>> $routes
     * @param array<string, array<array-key, Route>> $domains
     * @return array<int, string>
     */
    protected function matchingMethods(Request $request, array $routes, array $domains = []): array
    {
        $matches = [];

        // Explicitly registered custom methods also belong in the Allow header.
        $methods = array_unique([...Router::$verbs, ...array_keys($domains), ...array_keys($routes)]);
        $current = $request->getMethod();

        foreach ($methods as $method) {
            if ($method === $current) {
                continue;
            }

            if ((isset($domains[$method]) && $this->matchAgainstRoutes($domains[$method], $request, false))
                || (isset($routes[$method]) && $this->matchAgainstRoutes($routes[$method], $request, false))) {
                $matches[] = $method;
            }
        }

        return $matches;
    }

    /**
     * Determine if a route in the array matches the request.
     *
     * @param array<array-key, Route> $routes
     */
    protected function matchAgainstRoutes(array $routes, Request $request, bool $includingMethod = true): ?Route
    {
        $fallbackRoute = null;

        foreach ($routes as $route) {
            if ($route->matches($request, $includingMethod)) {
                if ($route->isFallback) {
                    $fallbackRoute ??= $route;

                    continue;
                }

                return $route;
            }
        }

        return $fallbackRoute;
    }

    /**
     * Get a route (if necessary) that responds when other available methods are present.
     *
     * @param array<int, string> $methods
     *
     * @throws MethodNotAllowedHttpException
     */
    protected function getRouteForMethods(Request $request, array $methods): Route
    {
        if ($request->isMethod('OPTIONS')) {
            return (new Route('OPTIONS', $request->path(), function () use ($methods) {
                return new Response('', 200, ['Allow' => implode(',', $methods)]);
            }))->bind($request);
        }

        $this->requestMethodNotAllowed($request, $methods, $request->method());
    }

    /**
     * Throw a method not allowed HTTP exception.
     *
     * @param array<int, string> $others
     *
     * @throws MethodNotAllowedHttpException
     */
    protected function requestMethodNotAllowed(Request $request, array $others, string $method): never
    {
        throw new MethodNotAllowedHttpException(
            $others,
            sprintf(
                'The %s method is not supported for route %s. Supported methods: %s.',
                $method,
                $request->path(),
                implode(', ', $others)
            )
        );
    }

    /**
     * Compile the routes for caching.
     */
    public function compile(): array
    {
        $compiled = $this->dumper()->getCompiledRoutes();

        $attributes = [];

        foreach ($this->getRoutes() as $route) {
            // @phpstan-ignore offsetAccess.invalidOffset (every route was given a name while the Symfony collection was built)
            $attributes[$route->getName()] = [
                'methods' => $route->methods(),
                'uri' => $route->uri(),
                'action' => $route->getAction(),
                'fallback' => $route->isFallback,
                'defaults' => $route->defaults,
                'wheres' => $route->wheres,
                'bindingFields' => $route->bindingFields(),
                'lockSeconds' => $route->locksFor(),
                'waitSeconds' => $route->waitsFor(),
                'readOnlySession' => $route->hasReadOnlySession(),
                'withTrashed' => $route->allowsTrashedBindings(),
            ];
        }

        return ['compiled' => $compiled, 'attributes' => $attributes];
    }

    /**
     * Return the CompiledUrlMatcherDumper instance for the route collection.
     */
    public function dumper(): CompiledUrlMatcherDumper
    {
        return new CompiledUrlMatcherDumper($this->toSymfonyRouteCollection());
    }

    /**
     * Convert the collection to a Symfony RouteCollection instance.
     */
    public function toSymfonyRouteCollection(): SymfonyRouteCollection
    {
        $symfonyRoutes = new SymfonyRouteCollection;

        $fallbackRoutes = [];

        foreach ($this->getRoutes() as $route) {
            if ($route->isFallback) {
                $fallbackRoutes[] = $route;

                continue;
            }

            $symfonyRoutes = $this->addToSymfonyRoutesCollection($symfonyRoutes, $route);
        }

        foreach ($fallbackRoutes as $route) {
            $symfonyRoutes = $this->addToSymfonyRoutesCollection($symfonyRoutes, $route);
        }

        return $symfonyRoutes;
    }

    /**
     * Add a route to the SymfonyRouteCollection instance.
     *
     * @throws LogicException
     */
    protected function addToSymfonyRoutesCollection(SymfonyRouteCollection $symfonyRoutes, Route $route): SymfonyRouteCollection
    {
        $name = $route->getName();

        if (
            ! is_null($name)
            && str_ends_with($name, '.')
            && ! is_null($symfonyRoutes->get($name))
        ) {
            $name = null;
        }

        if ($name === null || $name === '') {
            $route->name($this->generateRouteName());

            $this->add($route);
        } elseif (! is_null($symfonyRoutes->get($name))) {
            throw new LogicException("Unable to prepare route [{$route->uri}] for serialization. Another route has already been assigned name [{$name}].");
        }

        // @phpstan-ignore argument.type (the route was just given a name)
        $symfonyRoutes->add($route->getName(), $route->toSymfonyRoute());

        return $symfonyRoutes;
    }

    /**
     * Get a randomly generated route name.
     */
    protected function generateRouteName(): string
    {
        return 'generated::' . Str::random();
    }

    /**
     * Get the route instances that should be pre-warmed.
     *
     * For RouteCollection, this is the same as getRoutes(). For
     * CompiledRouteCollection, this returns the cached Route instances
     * from $nameCache that are actually used during matching,
     * not throwaway objects from getRoutes().
     *
     * @return array<int, Route>
     */
    public function getWarmableRoutes(): array
    {
        return $this->getRoutes();
    }

    /**
     * Get an iterator for the items.
     *
     * @return ArrayIterator<int, Route>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->getRoutes());
    }

    /**
     * Count the number of items in the collection.
     */
    public function count(): int
    {
        return count($this->getRoutes());
    }
}
