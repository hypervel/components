<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Exception;
use Hypervel\Support\Attributes\Sensitive;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use SensitiveParameter;

use function array_key_exists;
use function is_object;

class ClassMetadataCache
{
    /**
     * @var array<class-string, ReflectionClass<object>>
     */
    protected static array $classes = [];

    /**
     * @var array<class-string, array<string, ReflectionMethod>>
     */
    protected static array $methods = [];

    /**
     * @var array<class-string, array<string, mixed>>
     */
    protected static array $defaultProperties = [];

    /**
     * @var array<class-string, list<ReflectionProperty>>
     */
    protected static array $properties = [];

    /**
     * @var array<class-string, list<ReflectionProperty>>
     */
    protected static array $allProperties = [];

    /**
     * @var array<class-string, array<string, ReflectionProperty>>
     */
    protected static array $instanceProperties = [];

    /** @var array<class-string, array<string, true>> */
    protected static array $sensitiveProperties = [];

    /**
     * @var array<class-string, array<class-string, true>>
     */
    protected static array $traits = [];

    /**
     * @var array<class-string, class-string-map<TAttribute of object, CachedClassAttribute<TAttribute>|null>>
     */
    protected static array $attributes = [];

    /**
     * @var array<class-string, array<class-string, array<int, bool>>>
     */
    protected static array $classAttributePresence = [];

    /**
     * @var array<class-string, array<string, array<class-string, bool>>>
     */
    protected static array $propertyAttributePresence = [];

    /**
     * Get the cached reflection class for the given class.
     *
     * @param class-string|object $target
     * @return ReflectionClass<object>
     *
     * @throws ReflectionException
     */
    public static function reflectClass(object|string $target): ReflectionClass
    {
        $class = static::className($target);

        return static::$classes[$class] ??= new ReflectionClass($class);
    }

    /**
     * Get the cached reflection method for the given class and method.
     *
     * @param class-string|object $target
     *
     * @throws ReflectionException
     */
    public static function reflectMethod(object|string $target, string $method): ReflectionMethod
    {
        $class = static::className($target);

        return static::$methods[$class][$method]
            ??= static::reflectClass($class)->getMethod($method);
    }

    /**
     * Get the cached default properties for the given class.
     *
     * @param class-string|object $target
     * @return array<string, mixed>
     *
     * @throws ReflectionException
     */
    public static function defaultProperties(object|string $target): array
    {
        $class = static::className($target);

        return static::$defaultProperties[$class]
            ??= static::reflectClass($class)->getDefaultProperties();
    }

    /**
     * Get the cached properties for the given class.
     *
     * @param class-string|object $target
     * @return list<ReflectionProperty>
     *
     * @throws ReflectionException
     */
    public static function properties(object|string $target): array
    {
        $class = static::className($target);

        return static::$properties[$class]
            ??= static::reflectClass($class)->getProperties();
    }

    /**
     * Get the cached properties for the given class, followed by the private properties its parents declare.
     *
     * Reflection omits a parent's private properties from the class's properties, though every
     * instance of the class holds them.
     *
     * @param class-string|object $target
     * @return list<ReflectionProperty>
     *
     * @throws ReflectionException
     */
    public static function allProperties(object|string $target): array
    {
        $class = static::className($target);

        if (isset(static::$allProperties[$class])) {
            return static::$allProperties[$class];
        }

        $properties = static::properties($class);

        for ($parent = static::reflectClass($class)->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            foreach ($parent->getProperties(ReflectionProperty::IS_PRIVATE) as $property) {
                $properties[] = $property;
            }
        }

        return static::$allProperties[$class] = $properties;
    }

    /**
     * Get stored instance properties keyed by their PHP serialization names.
     *
     * Private names include the declaring class so a child and parent can use the same name.
     *
     * @param class-string|object $target
     * @return array<string, ReflectionProperty>
     */
    public static function instanceProperties(object|string $target): array
    {
        $class = static::className($target);

        if (isset(static::$instanceProperties[$class])) {
            return static::$instanceProperties[$class];
        }

        $properties = [];
        $reflection = static::reflectClass($class);
        $filter = null;

        do {
            foreach ($reflection->getProperties($filter) as $property) {
                if ($property->isStatic() || $property->isVirtual()) {
                    continue;
                }

                $name = $property->getName();

                if ($property->isPrivate()) {
                    $name = "\0{$property->class}\0{$name}";
                } elseif ($property->isProtected()) {
                    $name = "\0*\0{$name}";
                }

                $properties[$name] = $property;
            }

            // Reflection already includes inherited public and protected properties.
            $filter = ReflectionProperty::IS_PRIVATE;
        } while ($reflection = $reflection->getParentClass());

        return static::$instanceProperties[$class] = $properties;
    }

    /**
     * @param class-string|object $target
     * @return array<string, true>
     */
    public static function sensitiveProperties(object|string $target): array
    {
        $class = static::className($target);
        if (isset(static::$sensitiveProperties[$class])) {
            return static::$sensitiveProperties[$class];
        }

        $names = [];
        $properties = static::instanceProperties($class);
        foreach ($properties as $key => $property) {
            if ($property->getAttributes(Sensitive::class) !== []) {
                $names[$key] = true;
            }
        }

        $reflection = static::reflectClass($class);
        do {
            $constructor = $reflection->getConstructor();
            if ($constructor === null || $constructor->class !== $reflection->name) {
                continue;
            }

            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->getAttributes(Sensitive::class) !== [] || $parameter->getAttributes(SensitiveParameter::class) !== []) {
                    $name = $parameter->name;
                    $private = "\0{$reflection->name}\0{$name}";
                    if (isset($properties[$private])) {
                        $names[$private] = true;
                    } elseif ($reflection->hasProperty($name)) {
                        $key = isset($properties[$name]) ? $name : "\0*\0{$name}";
                        if (isset($properties[$key])) {
                            $names[$key] = true;
                        }
                    }
                }
            }
        } while ($reflection = $reflection->getParentClass());

        return static::$sensitiveProperties[$class] = $names;
    }

    /**
     * Determine if the class uses a trait directly, through another trait or through a parent.
     *
     * @param class-string|object $target
     * @param class-string $trait
     *
     * @throws ReflectionException
     */
    public static function usesTrait(object|string $target, string $trait): bool
    {
        $class = static::className($target);
        static::$traits[$class] ??= static::resolveTraits(static::reflectClass($class));

        return isset(static::$traits[$class][$trait]);
    }

    /**
     * Get the cached class attribute metadata for the given class.
     *
     * @template TAttribute of object
     *
     * @param class-string|object $target
     * @param class-string<TAttribute> $attributeClass
     * @return null|CachedClassAttribute<TAttribute>
     *
     * @throws ReflectionException
     */
    public static function getAttribute(object|string $target, string $attributeClass): ?CachedClassAttribute
    {
        $class = static::className($target);

        if (! array_key_exists($class, static::$attributes)) {
            static::$attributes[$class] = [];
        }

        if (array_key_exists($attributeClass, static::$attributes[$class])) {
            return static::$attributes[$class][$attributeClass];
        }

        return static::$attributes[$class][$attributeClass] = static::resolveAttribute($class, $attributeClass);
    }

    /**
     * Determine if the given class has the given attribute, optionally checking its parents.
     *
     * @param class-string|object $target
     * @param class-string $attributeClass
     *
     * @throws ReflectionException
     */
    public static function hasClassAttribute(object|string $target, string $attributeClass, bool $ascend = false): bool
    {
        $class = static::className($target);
        $cacheKey = (int) $ascend;

        if (isset(static::$classAttributePresence[$class][$attributeClass][$cacheKey])) {
            return static::$classAttributePresence[$class][$attributeClass][$cacheKey];
        }

        $reflection = static::reflectClass($class);

        // Presence checks do not instantiate attributes or inherit attributes from traits.
        do {
            if ($reflection->getAttributes($attributeClass) !== []) {
                return static::$classAttributePresence[$class][$attributeClass][$cacheKey] = true;
            }
        } while ($ascend && ($reflection = $reflection->getParentClass()) !== false);

        return static::$classAttributePresence[$class][$attributeClass][$cacheKey] = false;
    }

    /**
     * Determine if the given property has the given concrete property attribute.
     *
     * @param class-string $attributeClass
     */
    public static function hasPropertyAttribute(ReflectionProperty $property, string $attributeClass): bool
    {
        $class = $property->getDeclaringClass()->getName();
        $propertyName = $property->getName();

        if (! array_key_exists($class, static::$propertyAttributePresence)) {
            static::$propertyAttributePresence[$class] = [];
        }

        if (! array_key_exists($propertyName, static::$propertyAttributePresence[$class])) {
            static::$propertyAttributePresence[$class][$propertyName] = [];
        }

        if (array_key_exists($attributeClass, static::$propertyAttributePresence[$class][$propertyName])) {
            return static::$propertyAttributePresence[$class][$propertyName][$attributeClass];
        }

        return static::$propertyAttributePresence[$class][$propertyName][$attributeClass]
            = $property->getAttributes($attributeClass) !== [];
    }

    /**
     * Collect the traits used by a class and its parents.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<class-string, true>
     */
    protected static function resolveTraits(ReflectionClass $reflection): array
    {
        $traits = [];

        do {
            foreach ($reflection->getTraits() as $trait) {
                $traits[$trait->name] = true;
                $traits += static::resolveTraits($trait);
            }
        } while (($reflection = $reflection->getParentClass()) !== false);

        return $traits;
    }

    /**
     * Resolve the class attribute metadata for the given class.
     *
     * @template TAttribute of object
     *
     * @param class-string $class
     * @param class-string<TAttribute> $attributeClass
     * @return null|CachedClassAttribute<TAttribute>
     */
    protected static function resolveAttribute(string $class, string $attributeClass): ?CachedClassAttribute
    {
        $reflection = static::reflectClass($class);

        try {
            do {
                $attributes = $reflection->getAttributes($attributeClass);

                if ($attributes !== []) {
                    return new CachedClassAttribute($attributes[0]->newInstance(), $reflection);
                }

                foreach ($reflection->getTraits() as $trait) {
                    $attributes = $trait->getAttributes($attributeClass);

                    if ($attributes !== []) {
                        return new CachedClassAttribute($attributes[0]->newInstance(), $reflection);
                    }
                }

                $reflection = $reflection->getParentClass();
            } while ($reflection !== false);
        } catch (Exception) {
            // Attribute configuration is optional, so constructor exceptions fall
            // back to the property/default. Programming Errors must still surface
            // and remain uncached, which is why this deliberately catches Exception.
        }

        return null;
    }

    /**
     * Get the class name for the given target.
     *
     * @param class-string|object $target
     * @return class-string
     */
    protected static function className(object|string $target): string
    {
        return is_object($target) ? $target::class : $target;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$classes = [];
        static::$methods = [];
        static::$defaultProperties = [];
        static::$properties = [];
        static::$allProperties = [];
        static::$instanceProperties = [];
        static::$sensitiveProperties = [];
        static::$traits = [];
        static::$attributes = [];
        static::$classAttributePresence = [];
        static::$propertyAttributePresence = [];
    }
}
