<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Hypervel\Container\Container;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use LogicException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\RequestContext;

use function array_fill_keys;
use function array_keys;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function is_null;
use function is_string;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function trim;

/**
 * @phpstan-import-type CompiledRouteAttributes from RouteCollectionInterface
 */
class CompiledRouteCollection extends AbstractRouteCollection
{
    /**
     * The compiled routes collection.
     *
     * @var array<int, mixed>
     */
    protected array $compiled = [];

    /**
     * An array of the route attributes keyed by name.
     *
     * @var array<array-key, CompiledRouteAttributes>
     */
    protected array $attributes = [];

    /**
     * The dynamically added routes that were added after loading the cached, compiled routes.
     */
    protected RouteCollection $routes;

    /**
     * Whether routes have been added after this collection was compiled.
     */
    protected bool $hasDynamicRoutes = false;

    /**
     * The router instance used by the route.
     */
    protected Router $router;

    /**
     * The container instance used by the route.
     */
    protected Container $container;

    /**
     * A cache of resolved Route instances keyed by route name.
     *
     * @var array<string, Route>
     */
    protected array $nameCache = [];

    /**
     * The template for method-specific and request-specific contexts.
     */
    protected RequestContext $requestContextPrototype;

    /**
     * Whether any compiled route has a scheme constraint.
     */
    protected bool $requiresScheme;

    /**
     * Whether compiled route conditions require the complete request context.
     */
    protected bool $requiresFullRequestContext;

    /**
     * Matcher tables for configured listeners and a shared default for other ports.
     *
     * @var array<int|string, array{array<int, mixed>, array<string, CompiledUrlMatcher>}>
     */
    protected array $compiledByPort = [];

    /**
     * Whether exact static routes need only path, method, and slash checks.
     *
     * Host, scheme, and condition constraints retain Symfony matching.
     */
    protected bool $supportsDirectStaticMatching;

    /**
     * Matchers by HTTP method when all listeners share one route table.
     *
     * @var array<string, CompiledUrlMatcher>
     */
    private array $matchers = [];

    /**
     * A cache of route names grouped by the HTTP method they respond to, built from the route attributes.
     *
     * @var null|array<string, array<int, string>>
     */
    protected ?array $routeNamesByMethod = null;

    /**
     * A cache of route names keyed by their controller action, built from the route attributes.
     *
     * @var null|array<string, string>
     */
    protected ?array $routeNameByAction = null;

    /**
     * Create a new CompiledRouteCollection instance.
     *
     * @param array<int, mixed> $compiled
     * @param array<array-key, CompiledRouteAttributes> $attributes
     */
    public function __construct(array $compiled, array $attributes)
    {
        $this->compiled = $compiled;
        $this->attributes = $attributes;
        $this->routes = new RouteCollection;
        $this->requestContextPrototype = new RequestContext;

        // Symfony stores static/dynamic routes at top-level indexes 1/3,
        // conditions at 4, and required schemes at index 3 of each route tuple.
        $this->requiresScheme = $this->compiledRoutesRequireScheme($compiled);
        $this->requiresFullRequestContext = ($compiled[4] ?? null) !== null;
        $this->supportsDirectStaticMatching = ! empty($compiled[1]) && $this->matchesByMethodAndPath($compiled);
        $this->compiledByPort = $this->compileListenerTables($compiled, $attributes);

        if ($this->compiledByPort === []) {
            $this->matchers = $this->prepareMatchers($compiled);
        }
    }

    /**
     * Determine whether the compiled matcher contains scheme-constrained routes.
     *
     * @param array<int, mixed> $compiled
     */
    protected function compiledRoutesRequireScheme(array $compiled): bool
    {
        foreach ([$compiled[1] ?? [], $compiled[3] ?? []] as $routeGroups) {
            foreach ($routeGroups as $routes) {
                foreach ($routes as $route) {
                    if (! empty($route[3])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Determine whether matching is independent of the host, scheme and request conditions.
     *
     * @param array<int, mixed> $compiled
     */
    private function matchesByMethodAndPath(array $compiled): bool
    {
        return ! ($compiled[0] ?? false) && ! $this->requiresScheme && ! $this->requiresFullRequestContext;
    }

    /**
     * Prepare matchers for parameterized routes with a fixed context per method.
     *
     * Symfony's match() keeps captures local. Only the route tables vary across
     * listener ports, so their matchers can share the same read-only contexts.
     *
     * @param array<int, mixed> $compiled
     * @param array<string, RequestContext> $contexts
     * @return array<string, CompiledUrlMatcher>
     */
    private function prepareMatchers(array $compiled, array &$contexts = []): array
    {
        if (empty($compiled[2]) || ! $this->matchesByMethodAndPath($compiled)) {
            return [];
        }

        $matchers = [];

        foreach (Router::$verbs as $method) {
            $contexts[$method] ??= (clone $this->requestContextPrototype)->setMethod($method);
            $matchers[$method] = new CompiledUrlMatcher($compiled, $contexts[$method]);
        }

        return $matchers;
    }

    /**
     * Exclude routes on other listeners before Symfony matches or collects allowed methods.
     *
     * @param array<int, mixed> $compiled
     * @param array<array-key, CompiledRouteAttributes> $attributes
     * @return array<int|string, array{array<int, mixed>, array<string, CompiledUrlMatcher>}>
     */
    protected function compileListenerTables(array $compiled, array $attributes): array
    {
        $routePorts = [];

        foreach ($attributes as $name => $route) {
            if (isset($route['action']['port'])) {
                $routePorts[$name] = (int) $route['action']['port'];
            }
        }

        if ($routePorts === []) {
            return [];
        }

        $ports = [...array_unique($routePorts), ''];
        $tables = array_fill_keys($ports, $compiled);

        // Symfony's dynamic regexes reference groups by MARK. Preserve those keys
        // and their sentinel rows even when a listener has no routes in a group.
        foreach ([1, 3] as $index) {
            foreach ($compiled[$index] as $key => $routes) {
                foreach ($routes as $offset => $route) {
                    if ($route[0] === null) {
                        continue;
                    }

                    $port = $routePorts[$route[0]['_route']] ?? null;

                    if ($port === null) {
                        continue;
                    }

                    foreach ($ports as $listener) {
                        if ($port !== $listener) {
                            unset($tables[$listener][$index][$key][$offset]);
                        }
                    }
                }
            }
        }

        $contexts = [];
        $listenerTables = [];

        foreach ($ports as $listener) {
            $table = $tables[$listener];
            $listenerTables[$listener] = [$table, $this->prepareMatchers($table, $contexts)];
        }

        return $listenerTables;
    }

    /**
     * Add a Route instance to the collection.
     *
     * @throws LogicException
     */
    public function add(Route $route): Route
    {
        $this->routes->compiledPortMap ??= $this->buildCompiledPortMap();

        $route = $this->routes->add($route);
        $this->hasDynamicRoutes = true;

        return $route;
    }

    /**
     * Build the port lookup map from compiled route attributes.
     *
     * @return array<string, array<array-key, null|int>>
     */
    protected function buildCompiledPortMap(): array
    {
        $map = [];

        foreach ($this->attributes as $attributes) {
            $domain = str_replace(['http://', 'https://'], '', $attributes['action']['domain'] ?? '');

            $path = $domain . '/' . $attributes['uri'];
            foreach ($attributes['methods'] as $method) {
                $map[$method][$path] = $attributes['action']['port'] ?? null;
            }
        }

        return $map;
    }

    /**
     * Refresh the name look-up table.
     *
     * This is done in case any names are fluently defined or if routes are overwritten.
     */
    public function refreshNameLookups(): void
    {
        $this->routes->refreshNameLookups();
    }

    /**
     * Refresh the action look-up table.
     *
     * This is done in case any actions are overwritten with new controllers.
     */
    public function refreshActionLookups(): void
    {
        $this->routes->refreshActionLookups();
    }

    /**
     * Find the first route matching a given request.
     *
     * Match the trimmed path and pass it to compiled conditions as Laravel does,
     * leaving the original request URI intact.
     *
     * @throws MethodNotAllowedHttpException
     * @throws NotFoundHttpException
     */
    public function match(Request $request): Route
    {
        $method = $request->getMethod();
        $path = rtrim($request->getPathInfo(), '/') ?: '/';
        $result = null;

        $compiled = $this->compiled;
        $matchers = $this->matchers;

        if ($this->compiledByPort !== []) {
            [$compiled, $matchers] = $this->compiledByPort[$request->server->getInt('SERVER_PORT')]
                ?? $this->compiledByPort[''];
        }

        if ($this->supportsDirectStaticMatching && ! str_contains($path, '%') && isset($compiled[1][$path])) {
            $result = $this->matchDirectStaticRoute($method, $path, $compiled[1][$path]);
        }

        // Validate the host even when the route table doesn't depend on it.
        $host = $request->getHost();

        if ($result === null) {
            $matcher = $matchers[$method] ?? new CompiledUrlMatcher(
                $compiled,
                $this->newRequestContext($request, $method, $host, $path),
            );

            try {
                $result = $matcher->match($path);
            } catch (MethodNotAllowedException $exception) {
                $methods = $exception->getAllowedMethods();

                if ($this->hasDynamicRoutes) {
                    $dynamicRoute = $this->matchDynamicRoute($request);

                    if ($dynamicRoute !== null) {
                        return $dynamicRoute->bind($request);
                    }

                    // Runtime matching alone would advertise only the runtime routes in Allow.
                    $methods = array_values(array_unique([...$methods, ...$this->routes->checkForAlternateVerbs($request)]));
                }

                return $this->getRouteForMethods($request, $methods);
            } catch (ResourceNotFoundException) {
                if (! $this->hasDynamicRoutes) {
                    throw new NotFoundHttpException(sprintf(
                        'The route %s could not be found.',
                        $request->path()
                    ));
                }

                return $this->routes->match($request);
            }
        }

        $route = $this->compiledRoute($result['_route']);

        if ($route->isFallback && $this->hasDynamicRoutes) {
            $dynamicRoute = $this->matchDynamicRoute($request);

            if ($dynamicRoute !== null && ! $dynamicRoute->isFallback) {
                return $dynamicRoute->bind($request);
            }
        }

        return $route->bindFromCompiledMatch($result, $request);
    }

    /**
     * Build a private context for request-dependent matches and custom methods.
     */
    private function newRequestContext(Request $request, string $method, string $host, string $path): RequestContext
    {
        if ($this->requiresFullRequestContext) {
            return new RequestContext(
                method: $method,
                host: $host,
                scheme: $request->getScheme(),
                httpPort: $request->isSecure() ? 443 : (int) $request->getPort(),
                httpsPort: $request->isSecure() ? (int) $request->getPort() : 443,
                path: $path,
                queryString: $request->server->get('QUERY_STRING', ''),
            );
        }

        $context = clone $this->requestContextPrototype;

        if ($method !== 'GET') {
            $context->setMethod($method);
        }

        $context->setHost($host);

        if ($this->requiresScheme) {
            $context->setScheme($request->getScheme());
        }

        return $context;
    }

    /**
     * Find a registered runtime route for the requested method.
     */
    protected function matchDynamicRoute(Request $request): ?Route
    {
        return static::class === self::class
            ? $this->routes->matchForMethod($request)
            : $this->matchAgainstRoutes($this->routes->get($request->getMethod()), $request);
    }

    /**
     * Match an unconstrained exact path without constructing Symfony matcher state.
     *
     * Null means a static path existed but Symfony must resolve method or slash
     * semantics. Encoded paths never reach this method; the caller defers them
     * to Symfony before the table lookup.
     *
     * @param array<int, array<int, mixed>> $routes
     * @return null|array<string, mixed>
     */
    protected function matchDirectStaticRoute(string $method, string $path, array $routes): ?array
    {
        $canonicalMethod = $method === 'HEAD' ? 'GET' : $method;

        foreach ($routes as [$result, , $requiredMethods, , $hasTrailingSlash]) {
            if ($path !== '/' && $hasTrailingSlash) {
                continue;
            }

            if ($requiredMethods
                && ! isset($requiredMethods[$canonicalMethod])
                && ! isset($requiredMethods[$method])
            ) {
                continue;
            }

            return $result;
        }

        return null;
    }

    /**
     * Get routes from the collection by method.
     *
     * @return array<int|string, Route>
     */
    public function get(?string $method = null): array
    {
        if (is_null($method)) {
            return $this->getRoutes();
        }

        // Dynamic registrations take precedence over identical cached registrations in this lookup.
        $routes = $this->routes->get($method);
        foreach ($this->routeNamesByMethod()[$method] ?? [] as $name) {
            $route = $this->compiledRoute($name);
            $routes[self::uriKey($routes, $route)] ??= $route;
        }

        return $routes;
    }

    /**
     * Determine if the route collection contains a given named route.
     */
    public function hasNamedRoute(string $name): bool
    {
        if ($this->hasDynamicRoutes) {
            $this->routes->finishRegistration();
        }

        return isset($this->attributes[$name]) || $this->routes->hasNamedRoute($name);
    }

    /**
     * Get a route instance by its name.
     *
     * Returns cached Route objects for the lifetime of this collection.
     */
    public function getByName(string $name): ?Route
    {
        if ($this->hasDynamicRoutes) {
            $this->routes->finishRegistration();
        }

        if (isset($this->nameCache[$name])) {
            return $this->nameCache[$name];
        }

        if (isset($this->attributes[$name])) {
            return $this->nameCache[$name] = $this->newRoute($this->attributes[$name]);
        }

        return $this->routes->getByName($name);
    }

    /**
     * Get the route instance for the name of a compiled route.
     */
    private function compiledRoute(string $name): Route
    {
        // A pending runtime registration may conflict with this route, and that has to surface before it is used.
        if ($this->hasDynamicRoutes) {
            $this->routes->finishRegistration();
        }

        return $this->nameCache[$name] ??= $this->newRoute($this->attributes[$name]);
    }

    /**
     * Get a route instance by its controller action.
     */
    public function getByAction(string $action): ?Route
    {
        $name = $this->routeNameByAction()[$action] ?? null;

        if ($name !== null) {
            return $this->compiledRoute($name);
        }

        return $this->routes->getByAction($action);
    }

    /**
     * Get all of the routes in the collection.
     *
     * @return array<int, Route>
     */
    public function getRoutes(): array
    {
        return (new Collection($this->attributes))
            ->map(function (array $attributes): Route {
                return $this->newRoute($attributes);
            })
            ->merge($this->routes->getRoutes())
            ->values()
            ->all();
    }

    /**
     * Get the route instances that should be pre-warmed.
     *
     * Returns the collection's cached Route instances — these
     * are the objects actually used during request matching. Unlike
     * getRoutes() which creates fresh throwaway objects every call.
     *
     * @return array<int, Route>
     */
    public function getWarmableRoutes(): array
    {
        $routes = [];

        foreach (array_keys($this->attributes) as $name) {
            $routes[] = $this->compiledRoute((string) $name);
        }

        return array_merge($routes, $this->routes->getRoutes());
    }

    /**
     * Get all of the routes keyed by their HTTP verb / method.
     *
     * @return array<string, array<array-key, Route>>
     */
    public function getRoutesByMethod(): array
    {
        return (new Collection($this->routeNamesByMethod()))
            ->keys()
            ->merge(array_keys($this->routes->getRoutesByMethod()))
            ->unique()
            ->mapWithKeys(fn (string $method): array => [$method => $this->get($method)])
            ->all();
    }

    /**
     * Get all of the routes keyed by their name.
     *
     * @return array<array-key, Route>
     */
    public function getRoutesByName(): array
    {
        return (new Collection($this->getRoutes()))
            ->keyBy(function (Route $route): ?string {
                return $route->getName();
            })
            ->all();
    }

    /**
     * Get the cached route names grouped by the HTTP method they respond to.
     *
     * @return array<string, array<int, string>>
     */
    protected function routeNamesByMethod(): array
    {
        if (! is_null($this->routeNamesByMethod)) {
            return $this->routeNamesByMethod;
        }

        return $this->routeNamesByMethod = (new Collection($this->attributes))
            ->groupBy(fn (array $attributes): array => $attributes['methods'], preserveKeys: true)
            ->map(fn (Collection $group): array => $group->keys()
                ->map(fn (int|string $name): string => (string) $name)
                ->all())
            ->all();
    }

    /**
     * Get the cached route names keyed by their controller action.
     *
     * @return array<string, string>
     */
    protected function routeNameByAction(): array
    {
        if (! is_null($this->routeNameByAction)) {
            return $this->routeNameByAction;
        }

        return $this->routeNameByAction = (new Collection($this->attributes))
            ->map(fn (array $attributes): mixed => isset($attributes['action']['controller'])
                ? trim($attributes['action']['controller'], '\\')
                : ($attributes['action']['uses'] ?? null))
            ->filter(fn (mixed $action): bool => is_string($action))
            ->reverse()
            ->flip()
            ->map(fn (int|string $name): string => (string) $name)
            ->all();
    }

    /**
     * Resolve an array of attributes to a Route instance.
     *
     * @param CompiledRouteAttributes $attributes
     */
    protected function newRoute(array $attributes): Route
    {
        $prefix = trim($attributes['action']['prefix'] ?? '', '/');

        if ($prefix === '') {
            $baseUri = $attributes['uri'];
        } else {
            $baseUri = trim(implode(
                '/',
                array_slice(
                    explode('/', trim($attributes['uri'], '/')),
                    count(explode('/', $prefix))
                )
            ), '/');
        }

        return $this->router->newRoute($attributes['methods'], $baseUri === '' ? '/' : $baseUri, $attributes['action'])
            ->setFallback($attributes['fallback'])
            ->setDefaults($attributes['defaults'])
            ->setWheres($attributes['wheres'])
            ->setBindingFields($attributes['bindingFields'])
            ->block($attributes['lockSeconds'] ?? null, $attributes['waitSeconds'] ?? null)
            ->readOnlySession($attributes['readOnlySession'])
            ->withTrashed($attributes['withTrashed'] ?? false);
    }

    /**
     * Set the router instance on the route.
     *
     * @return $this
     */
    public function setRouter(Router $router): static
    {
        $this->router = $router;

        return $this;
    }

    /**
     * Set the container instance on the route.
     *
     * Swaps the container reference on the route collection used by the
     * singleton Router; per-request use races across coroutines.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        return $this;
    }
}
