<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Hypervel\Support\ClassMetadataCache;
use ReflectionClass;

use function get_object_vars;
use function reset;

trait ReadsClassAttributes
{
    /**
     * Get a configuration value from an attribute, falling back to a property.
     *
     * @param class-string $attributeClass
     */
    protected function getAttributeValue(object $target, string $attributeClass, ?string $property = null, mixed $default = null): mixed
    {
        if ($property !== null
            && isset($target->{$property})
            && $target->{$property} !== (ClassMetadataCache::defaultProperties($target)[$property] ?? null)
        ) {
            return $target->{$property};
        }

        if (($attribute = ClassMetadataCache::getAttribute($target, $attributeClass)) !== null) {
            if ($this->propertyOverridesAttribute($target, ClassMetadataCache::reflectClass($target), $property, $attribute->declaringClass)) {
                return $target->{$property};
            }

            return $this->extractAttributeValue($attribute->instance);
        }

        return $property !== null
            ? ($target->{$property} ?? $default)
            : $default;
    }

    /**
     * Extract the value from an attribute instance.
     */
    protected function extractAttributeValue(object $instance): mixed
    {
        $properties = get_object_vars($instance);

        return $properties === [] ? true : reset($properties);
    }

    /**
     * Get an instance of the given attribute class from the target class or its parents.
     *
     * @template TAttribute of object
     *
     * @param class-string<TAttribute> $attributeClass
     * @param null|ReflectionClass<object> $declaringClass
     * @return null|TAttribute
     */
    protected function getAttributeInstance(object $target, string $attributeClass, ?ReflectionClass &$declaringClass = null): ?object
    {
        $attribute = ClassMetadataCache::getAttribute($target, $attributeClass);

        if ($attribute === null) {
            return null;
        }

        $declaringClass = $attribute->declaringClass;

        return $attribute->instance;
    }

    /**
     * Determine if a property declared on a child class overrides an inherited attribute.
     *
     * @param ReflectionClass<object> $reflection
     * @param ReflectionClass<object> $attributeDeclaringClass
     */
    protected function propertyOverridesAttribute(object $target, ReflectionClass $reflection, ?string $property, ReflectionClass $attributeDeclaringClass): bool
    {
        if ($property === null || ! $reflection->hasProperty($property)) {
            return false;
        }

        $propertyReflection = $reflection->getProperty($property);

        return $propertyReflection->isPublic()
            && $propertyReflection->isInitialized($target)
            && $target->{$property} !== null
            && $propertyReflection->getDeclaringClass()->isSubclassOf($attributeDeclaringClass->getName());
    }
}
