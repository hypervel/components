<?php

// This file omits strict_types so PHP can convert string route parameters at the call site.
// An int parameter accepts '123' and rejects 'abc' with a TypeError.

namespace Hypervel\Container;

/**
 * @internal
 */
final class NativeInvoker
{
    /**
     * Call application code with PHP's weak scalar conversion.
     *
     * @param list<mixed> $arguments
     */
    public static function call(callable $callback, array $arguments): mixed
    {
        return $callback(...$arguments);
    }

    /**
     * Construct a class with PHP's weak scalar conversion.
     *
     * @template TClass of object
     *
     * @param class-string<TClass> $class
     * @param array<array-key, mixed> $arguments
     * @return TClass
     */
    public static function construct(string $class, array $arguments): object
    {
        return new $class(...$arguments);
    }
}
