<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Closure;
use Hypervel\Contracts\Container\ContextualAttribute;
use ReflectionAttribute;
use ReflectionNamedType;
use ReflectionParameter;

use function is_array;
use function is_null;

/**
 * @internal
 */
class Util
{
    /**
     * If the given value is not an array and not null, wrap it in one.
     *
     * From Arr::wrap() in Hypervel\Support.
     *
     * @template TValue
     *
     * @param null|array<array-key, TValue>|TValue $value
     * @return array<array-key, TValue>
     */
    public static function arrayWrap(mixed $value): array
    {
        if (is_null($value)) {
            return [];
        }

        return is_array($value) ? $value : [$value];
    }

    /**
     * Return the default value of the given value.
     *
     * From global value() helper in Hypervel\Support.
     */
    public static function unwrapIfClosure(mixed $value, mixed ...$args): mixed
    {
        return $value instanceof Closure ? $value(...$args) : $value;
    }

    /**
     * Get the class name of the given parameter's type, if possible.
     *
     * From Reflector::getParameterClassName() in Hypervel\Support.
     *
     * @return null|class-string
     */
    public static function getParameterClassName(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $name = $type->getName();

        if ($name === 'self' && $class = $parameter->getDeclaringClass()) {
            return $class->getName();
        }

        if ($name === 'parent' && $parent = $parameter->getDeclaringClass()?->getParentClass()) {
            return $parent->getName();
        }

        // @phpstan-ignore return.type (a named type that is not built in names a class)
        return $name;
    }

    /**
     * Get a contextual attribute from a dependency.
     *
     * @return null|ReflectionAttribute<ContextualAttribute>
     */
    public static function getContextualAttributeFromDependency(ReflectionParameter $dependency): ?ReflectionAttribute
    {
        return $dependency->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;
    }
}
