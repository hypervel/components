<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Closure;
use LogicException;

use function array_merge;
use function array_pad;
use function array_search;
use function array_slice;
use function explode;
use function implode;
use function is_null;

class MiddlewareNameResolver
{
    /**
     * Resolve the middleware name to a class name(s) preserving passed parameters.
     *
     * @param array<string, Closure|string> $map
     * @param array<string, array<int, string>> $middlewareGroups
     * @return array<int, Closure|string>|Closure|string
     */
    public static function resolve(Closure|string $name, array $map, array $middlewareGroups): Closure|string|array
    {
        // When the middleware is simply a Closure, we will return this Closure instance
        // directly so that Closures can be registered as middleware inline, which is
        // convenient on occasions when the developers are experimenting with them.
        if ($name instanceof Closure) {
            return $name;
        }

        if (isset($map[$name]) && $map[$name] instanceof Closure) {
            return $map[$name];
        }

        // If the middleware is the name of a middleware group, we will return the array
        // of middlewares that belong to the group. This allows developers to group a
        // set of middleware under single keys that can be conveniently referenced.
        if (isset($middlewareGroups[$name])) {
            self::validateMiddlewareGroup($name, $middlewareGroups);

            return static::parseMiddlewareGroup($name, $map, $middlewareGroups);
        }

        // Finally, when the middleware is simply a string mapped to a class name the
        // middleware name will get parsed into the full class name and parameters
        // which may be run using the Pipeline which accepts this string format.
        [$name, $parameters] = array_pad(explode(':', $name, 2), 2, null);

        // @phpstan-ignore binaryOp.invalid (a closure alias cannot take parameters and the split name is a string)
        return ($map[$name] ?? $name) . (! is_null($parameters) ? ':' . $parameters : '');
    }

    /**
     * Parse the middleware group and format it for usage.
     *
     * @param array<string, Closure|string> $map
     * @param array<string, array<int, string>> $middlewareGroups
     * @return list<Closure|string>
     *
     * @throws LogicException
     */
    protected static function parseMiddlewareGroup(string $name, array $map, array $middlewareGroups): array
    {
        $results = [];

        foreach ($middlewareGroups[$name] as $middleware) {
            // If the middleware is another middleware group we will pull in the group and
            // merge its middleware into the results. This allows groups to conveniently
            // reference other groups without needing to repeat all their middlewares.
            if (isset($middlewareGroups[$middleware])) {
                if ($name === $middleware) {
                    throw new LogicException("[{$name}] middleware group is referencing itself.");
                }

                $results = array_merge($results, static::parseMiddlewareGroup(
                    $middleware,
                    $map,
                    $middlewareGroups
                ));

                continue;
            }

            if (isset($map[$middleware]) && $map[$middleware] instanceof Closure) {
                $results[] = $map[$middleware];

                continue;
            }

            [$middleware, $parameters] = array_pad(
                explode(':', $middleware, 2),
                2,
                null
            );

            // If this middleware is actually a route middleware, we will extract the full
            // class name out of the middleware list now. Then we'll add the parameters
            // back onto this class' name so the pipeline will properly extract them.
            if (isset($map[$middleware])) {
                $middleware = $map[$middleware];
            }

            // @phpstan-ignore binaryOp.invalid (a closure alias cannot take parameters and the split name is a string)
            $results[] = $middleware . (! is_null($parameters) ? ':' . $parameters : '');
        }

        return $results;
    }

    /**
     * Validate that the middleware group contains no indirect cycles.
     *
     * @param array<string, array<int, string>> $middlewareGroups
     * @param list<string> $activePath
     *
     * @throws LogicException
     */
    private static function validateMiddlewareGroup(
        string $name,
        array $middlewareGroups,
        array $activePath = []
    ): void {
        $activePath[] = $name;

        foreach ($middlewareGroups[$name] as $middleware) {
            if (! isset($middlewareGroups[$middleware]) || $middleware === $name) {
                continue;
            }

            if (($start = array_search($middleware, $activePath, true)) !== false) {
                $cycle = [...array_slice($activePath, $start), $middleware];

                throw new LogicException('Middleware group cycle detected: [' . implode(' -> ', $cycle) . '].');
            }

            self::validateMiddlewareGroup($middleware, $middlewareGroups, $activePath);
        }
    }
}
