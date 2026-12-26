<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Closure;
use Hypervel\Support\Reflector;
use Hypervel\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native as NativeSerializer;
use Laravel\SerializableClosure\Serializers\Signed as SignedSerializer;
use Laravel\SerializableClosure\Support\SelfReference;
use Laravel\SerializableClosure\UnsignedSerializableClosure;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionParameter;
use WeakMap;

use function array_filter;
use function is_string;
use function unserialize;

class RouteSignatureParameters
{
    /**
     * Cached reflection parameters keyed by action string.
     *
     * Reflection is resolved once per action and persists for the worker
     * lifetime. Filtering (subClass, backedEnum) is applied per call since
     * the same action may be queried with different conditions.
     *
     * @var array<string, array<int, ReflectionParameter>>
     */
    protected static array $cache = [];

    /**
     * Cached reflection parameters keyed by callable object.
     *
     * WeakMap ensures entries disappear with the callable, preventing stale
     * signature reuse when object IDs are recycled during a long worker lifetime.
     *
     * @var null|WeakMap<object, array<int, ReflectionParameter>>
     */
    protected static ?WeakMap $objectCache = null;

    /**
     * Extract the route action's signature parameters.
     *
     * @param array<array-key, mixed> $action
     * @param array<string, mixed> $conditions
     * @return array<int, ReflectionParameter>
     */
    public static function fromAction(array $action, array $conditions = []): array
    {
        $callback = RouteAction::containsSerializedClosure($action)
            ? unserialize($action['uses'], ['allowed_classes' => [
                SerializableClosure::class,
                UnsignedSerializableClosure::class,
                NativeSerializer::class,
                SignedSerializer::class,
                SelfReference::class,
            ]])->getClosure()
            : $action['uses'];

        if (is_string($callback)) {
            $parameters = static::$cache[$callback] ??= static::fromClassMethodString($callback);
        } else {
            $objectCache = static::$objectCache ??= new WeakMap;

            if (! isset($objectCache[$callback])) {
                $objectCache[$callback] = $callback instanceof Closure
                    ? (new ReflectionFunction($callback))->getParameters()
                    : (new ReflectionMethod($callback, '__invoke'))->getParameters();
            }

            $parameters = $objectCache[$callback];
        }

        return match (true) {
            ! empty($conditions['subClass']) => array_filter($parameters, fn (ReflectionParameter $parameter) => Reflector::isParameterSubclassOf($parameter, $conditions['subClass'])),
            ! empty($conditions['backedEnum']) => array_filter($parameters, fn (ReflectionParameter $parameter) => Reflector::isParameterBackedEnumWithStringBackingType($parameter)),
            default => $parameters,
        };
    }

    /**
     * Flush the static parameter cache.
     *
     * Clears the process-wide signature caches shared by every coroutine;
     * next signature lookup re-reflects.
     */
    public static function flushCache(): void
    {
        static::$cache = [];
        static::$objectCache = new WeakMap;
    }

    /**
     * Get the parameters for the given class / method by string.
     *
     * @return array<int, ReflectionParameter>
     *
     * @throws ReflectionException
     */
    protected static function fromClassMethodString(string $uses): array
    {
        [$class, $method] = Str::parseCallback($uses, '__invoke');

        // @phpstan-ignore argument.type (reflection checks the controller name)
        return static::resolveActionMethod(new ReflectionClass($class), $method)?->getParameters() ?? [];
    }

    /**
     * Find the action visible to the controller dispatcher or callAction().
     *
     * @internal
     *
     * @param ReflectionClass<object> $class
     */
    public static function resolveActionMethod(ReflectionClass $class, string $method): ?ReflectionMethod
    {
        if (! $class->hasMethod($method)) {
            return null;
        }

        $action = $class->getMethod($method);

        if ($action->isPublic()) {
            return $action;
        }

        // A hidden helper can share a name with an action handled by __call().
        if (! $class->hasMethod('callAction') || ! ($caller = $class->getMethod('callAction'))->isPublic()) {
            return null;
        }

        return $action->isProtected() || $action->class === $caller->class ? $action : null;
    }
}
