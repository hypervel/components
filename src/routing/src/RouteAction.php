<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Closure;
use Hypervel\Support\Arr;
use Hypervel\Support\Reflector;
use Hypervel\Support\Str;
use LogicException;
use UnexpectedValueException;

use function is_array;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function method_exists;
use function str_contains;

class RouteAction
{
    /**
     * Parse the given action into an array.
     *
     * @return array<array-key, mixed>
     */
    public static function parse(string $uri, mixed $action): array
    {
        // If no action is passed in right away, we assume the user will make use of
        // fluent routing. In that case, we set a default closure, to be executed
        // if the user never explicitly sets an action to handle the given uri.
        if (is_null($action)) {
            return static::missingAction($uri);
        }

        if (is_string($action)) {
            throw new UnexpectedValueException("Invalid route action: [{$action}].");
        }

        // If the action is already a Closure instance, we will just set that instance
        // as the "uses" property, because there is nothing else we need to do when
        // it is available. Otherwise we will need to find it in the action list.
        if (Reflector::isCallable($action, true)) {
            return static::normalizeCallable([], $action);
        }

        // If no "uses" property has been set, we will dig through the array to find a
        // Closure instance within this list. We will set the first Closure we come
        // across into the "uses" property that will get fired off by this route.
        if (! isset($action['uses'])) {
            $action['uses'] = static::findCallable($action);
        }

        $action = static::normalizeCallable($action, $action['uses']);

        if (! static::containsSerializedClosure($action) && is_string($action['uses']) && ! str_contains($action['uses'], '@')) {
            $action['uses'] = static::makeInvokable($action['uses']);
        }

        return $action;
    }

    /**
     * Normalize a callable route action.
     *
     * @param array<array-key, mixed> $action
     * @return array<array-key, mixed>
     */
    protected static function normalizeCallable(array $action, mixed $callable): array
    {
        if (! is_array($callable) || ! Reflector::isCallable($callable, true)) {
            $action['uses'] = $callable;

            return $action;
        }

        if (is_object($callable[0])) {
            // @phpstan-ignore argument.type (an object and a method name form a callable and a missing method must fail here)
            $action['uses'] = Closure::fromCallable($callable);

            return $action;
        }

        $controller = $callable[0] . '@' . $callable[1];
        $action['uses'] = $controller;
        $action['controller'] = $controller;

        return $action;
    }

    /**
     * Get an action for a route that has no action.
     *
     * @return array{uses: Closure(): never}
     *
     * @throws LogicException
     */
    protected static function missingAction(string $uri): array
    {
        return ['uses' => function () use ($uri) {
            throw new LogicException("Route for [{$uri}] has no action.");
        }];
    }

    /**
     * Find the callable in an action array.
     *
     * @param array<array-key, mixed> $action
     */
    protected static function findCallable(array $action): ?callable
    {
        return Arr::first($action, function ($value, $key) {
            return Reflector::isCallable($value) && is_numeric($key);
        });
    }

    /**
     * Make an action for an invokable controller.
     *
     * @throws UnexpectedValueException
     */
    protected static function makeInvokable(string $action): string
    {
        if (! method_exists($action, '__invoke')) {
            throw new UnexpectedValueException("Invalid route action: [{$action}].");
        }

        return $action . '@__invoke';
    }

    /**
     * Determine if the given array actions contain a serialized Closure.
     *
     * @param array<array-key, mixed> $action
     */
    public static function containsSerializedClosure(array $action): bool
    {
        return is_string($action['uses']) && Str::startsWith($action['uses'], [
            'O:47:"Laravel\SerializableClosure\SerializableClosure',
            'O:55:"Laravel\SerializableClosure\UnsignedSerializableClosure',
        ]);
    }
}
