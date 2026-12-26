<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Hypervel\Http\Request;
use Hypervel\Support\Arr;

use function array_merge;
use function array_slice;
use function is_null;
use function is_string;
use function ltrim;
use function preg_match;

class RouteParameterBinder
{
    /**
     * Create a new Route parameter binder instance.
     */
    public function __construct(
        protected Route $route,
    ) {
    }

    /**
     * Get the parameters for the route.
     *
     * @return array<string, mixed>
     */
    public function parameters(Request $request): array
    {
        $parameters = $this->bindPathParameters($request);

        // If the route has a regular expression for the host part of the URI, we will
        // compile that and get the parameter matches for this domain. We will then
        // merge them into this parameters array so that this array is completed.
        // @phpstan-ignore method.nonObject (the route is compiled before this runs)
        if (! is_null($this->route->compiled->getHostRegex())) {
            $parameters = $this->bindHostParameters(
                $request,
                $parameters
            );
        }

        return $this->replaceDefaults($parameters);
    }

    /**
     * Get route parameters from a compiled matcher result.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    public function parametersFromCompiledMatch(array $parameters): array
    {
        return $this->replaceDefaults($this->matchToKeys($parameters));
    }

    /**
     * Get the parameter matches for the path portion of the URI.
     *
     * @return array<string, string>
     */
    protected function bindPathParameters(Request $request): array
    {
        $path = '/' . ltrim($request->decodedPath(), '/');

        // @phpstan-ignore method.nonObject (the route is compiled before this runs)
        preg_match($this->route->compiled->getRegex(), $path, $matches);

        return $this->matchToKeys(array_slice($matches, 1));
    }

    /**
     * Extract the parameter list from the host part of the request.
     *
     * @param array<string, string> $parameters
     * @return array<string, string>
     */
    protected function bindHostParameters(Request $request, array $parameters): array
    {
        // @phpstan-ignore method.nonObject (the route is compiled before this runs, and the caller checked that the route has a host pattern), argument.type (the route is compiled before this runs, and the caller checked that the route has a host pattern)
        preg_match($this->route->compiled->getHostRegex(), $request->getHost(), $matches);

        return array_merge($this->matchToKeys(array_slice($matches, 1)), $parameters);
    }

    /**
     * Combine a set of parameter matches with the route's keys.
     *
     * @param array<array-key, mixed> $matches
     * @return array<string, string>
     */
    protected function matchToKeys(array $matches): array
    {
        if (empty($parameterNames = $this->route->parameterNames())) {
            return [];
        }

        $parameters = [];

        // Preserve URI order without allocating array_flip() and
        // array_intersect_key() intermediates for every route match.
        foreach ($parameterNames as $parameterName) {
            $value = $matches[$parameterName] ?? null;

            if (is_string($value) && $value !== '') {
                $parameters[$parameterName] = $value;
            }
        }

        return $parameters;
    }

    /**
     * Replace null parameters with their defaults.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    protected function replaceDefaults(array $parameters): array
    {
        if ($this->route->defaults === []) {
            return $parameters;
        }

        foreach ($parameters as $key => $value) {
            if ($value === null) {
                $parameters[$key] = Arr::get($this->route->defaults, $key);
            }
        }

        foreach ($this->route->defaults as $key => $value) {
            $parameters[$key] ??= $value;
        }

        return $parameters;
    }
}
