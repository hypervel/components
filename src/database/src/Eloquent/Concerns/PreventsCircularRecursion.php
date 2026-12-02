<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use Hypervel\Context\CoroutineContext;
use Hypervel\Support\Arr;
use Hypervel\Support\Onceable;
use WeakMap;

trait PreventsCircularRecursion
{
    /**
     * The context key for the recursion cache.
     */
    protected const string RECURSION_CACHE_CONTEXT_KEY = '__database.model.recursion_cache';

    /**
     * Prevent a method from being called multiple times on the same object within the same call stack.
     */
    protected function withoutRecursion(callable $callback, mixed $default = null): mixed
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2);

        $onceable = Onceable::tryFromTrace($trace, $callback);

        if (is_null($onceable)) {
            return call_user_func($callback);
        }

        return $this->withoutRecursionForKey($onceable->hash, $callback, $default);
    }

    /**
     * Guard a callback whose identity is already known on this object.
     */
    private function withoutRecursionForKey(string $hash, callable $callback, mixed $default): mixed
    {
        $stack = static::getRecursiveCallStack($this);

        if (array_key_exists($hash, $stack)) {
            return is_callable($stack[$hash])
                ? static::setRecursiveCallValue($this, $hash, call_user_func($stack[$hash]))
                : $stack[$hash];
        }

        try {
            static::setRecursiveCallValue($this, $hash, $default);

            return $callback();
        } finally {
            static::clearRecursiveCallValue($this, $hash);
        }
    }

    /**
     * Remove an entry from the recursion cache for an object.
     */
    protected static function clearRecursiveCallValue(object $object, string $hash): void
    {
        if ($stack = Arr::except(static::getRecursiveCallStack($object), $hash)) {
            static::getRecursionCache()->offsetSet($object, $stack);
        } else {
            unset(static::getRecursionCache()[$object]);
        }
    }

    /**
     * Get the stack of methods being called recursively for the current object.
     *
     * @return array<string, mixed>
     */
    protected static function getRecursiveCallStack(object $object): array
    {
        return static::getRecursionCache()[$object] ?? [];
    }

    /**
     * Get the current recursion cache being used by the model.
     *
     * @return WeakMap<object, array<string, mixed>>
     */
    protected static function getRecursionCache(): WeakMap
    {
        return CoroutineContext::get(self::RECURSION_CACHE_CONTEXT_KEY)
            ?? CoroutineContext::set(self::RECURSION_CACHE_CONTEXT_KEY, new WeakMap);
    }

    /**
     * Set a value in the recursion cache for the given object and method.
     */
    protected static function setRecursiveCallValue(object $object, string $hash, mixed $value): mixed
    {
        $stack = static::getRecursiveCallStack($object);
        $stack[$hash] = $value;
        static::getRecursionCache()[$object] = $stack;

        return static::getRecursiveCallStack($object)[$hash];
    }
}
