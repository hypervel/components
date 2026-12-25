<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ReflectionAttribute;
use ReflectionEnum;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

use function array_first;
use function array_key_exists;
use function array_map;
use function class_exists;
use function count;
use function enum_exists;
use function interface_exists;
use function is_array;
use function is_callable;
use function is_object;
use function is_string;
use function method_exists;

class Reflector
{
    /**
     * This is a PHP 7.4 compatible implementation of is_callable.
     */
    public static function isCallable(mixed $var, bool $syntaxOnly = false): bool
    {
        if (! is_array($var)) {
            return is_callable($var, $syntaxOnly);
        }

        if (count($var) !== 2
            || ! array_key_exists(0, $var)
            || ! array_key_exists(1, $var)
            || (! is_string($var[0]) && ! is_object($var[0]))
            || ! is_string($var[1])) {
            return false;
        }

        if ($syntaxOnly) {
            return true;
        }

        $class = is_object($var[0]) ? $var[0]::class : $var[0];

        $method = $var[1];

        if (! class_exists($class)) {
            return false;
        }

        if (method_exists($class, $method)) {
            return (new ReflectionMethod($class, $method))->isPublic();
        }

        if (is_object($var[0]) && method_exists($class, '__call')) {
            return (new ReflectionMethod($class, '__call'))->isPublic();
        }

        if (! is_object($var[0]) && method_exists($class, '__callStatic')) {
            return (new ReflectionMethod($class, '__callStatic'))->isPublic();
        }

        return false;
    }

    /**
     * Get the specified class attribute, optionally following an inheritance chain.
     *
     * @template TAttribute of object
     *
     * @param class-string|object $objectOrClass
     * @param class-string<TAttribute> $attribute
     * @return null|TAttribute
     */
    public static function getClassAttribute(object|string $objectOrClass, string $attribute, bool $ascend = false): ?object
    {
        return static::getClassAttributes($objectOrClass, $attribute, $ascend)->flatten()->first();
    }

    /**
     * Get the specified class attribute(s), optionally following an inheritance chain.
     *
     * @template TTarget of object
     * @template TAttribute of object
     *
     * @param class-string<TTarget>|TTarget $objectOrClass
     * @param class-string<TAttribute> $attribute
     * @return ($includeParents is true ? Collection<class-string<contravariant TTarget>, Collection<int, TAttribute>> : Collection<int, TAttribute>)
     *
     * @throws ReflectionException
     */
    public static function getClassAttributes(object|string $objectOrClass, string $attribute, bool $includeParents = false): Collection
    {
        $reflectionClass = ClassMetadataCache::reflectClass($objectOrClass);

        $attributes = [];

        do {
            $attributes[$reflectionClass->name] = new Collection(array_map(
                fn (ReflectionAttribute $reflectionAttribute): object => $reflectionAttribute->newInstance(),
                $reflectionClass->getAttributes($attribute)
            ));
        } while ($includeParents && false !== $reflectionClass = $reflectionClass->getParentClass());

        // @phpstan-ignore return.type (the keys are the target and its parents)
        return $includeParents ? new Collection($attributes) : array_first($attributes);
    }

    /**
     * Get the class name of the given parameter's type, if possible.
     *
     * @return null|class-string
     */
    public static function getParameterClassName(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return static::getTypeName($parameter, $type);
    }

    /**
     * Get the class names of the given parameter's type, including union types.
     *
     * @return list<class-string>
     */
    public static function getParameterClassNames(ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionUnionType) {
            $className = static::getParameterClassName($parameter);

            return $className === null ? [] : [$className];
        }

        $unionTypes = [];

        foreach ($type->getTypes() as $listedType) {
            if (! $listedType instanceof ReflectionNamedType || $listedType->isBuiltin()) {
                continue;
            }

            $unionTypes[] = static::getTypeName($parameter, $listedType);
        }

        return $unionTypes;
    }

    /**
     * Get the given type's class name.
     *
     * @return class-string
     */
    protected static function getTypeName(ReflectionParameter $parameter, ReflectionNamedType $type): string
    {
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
     * Determine if the parameter's type is a subclass of the given type.
     */
    public static function isParameterSubclassOf(ReflectionParameter $parameter, string $className): bool
    {
        $paramClassName = static::getParameterClassName($parameter);

        return $paramClassName
            && (class_exists($paramClassName) || interface_exists($paramClassName))
            && ClassMetadataCache::reflectClass($paramClassName)->isSubclassOf($className);
    }

    /**
     * Determine if the parameter's type is a Backed Enum with a string backing type.
     */
    public static function isParameterBackedEnumWithStringBackingType(ReflectionParameter $parameter): bool
    {
        if (! $parameter->getType() instanceof ReflectionNamedType) {
            return false;
        }

        $backedEnumClass = $parameter->getType()->getName();

        if (enum_exists($backedEnumClass)) {
            $reflectionBackedEnum = new ReflectionEnum($backedEnumClass);

            return $reflectionBackedEnum->isBacked()
                && $reflectionBackedEnum->getBackingType()->getName() === 'string';
        }

        return false;
    }
}
