<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Factories;

use Hypervel\Data\Data;
use Hypervel\Data\Dto;
use Hypervel\Data\Exceptions\InvalidDataDeclaration;
use Hypervel\Data\Resource;
use Hypervel\Data\Support\DataAttributesCollection;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionParameter;
use ReflectionProperty;

use function class_exists;
use function class_implements;
use function class_parents;
use function in_array;

class DataAttributesCollectionFactory
{
    /**
     * Reject these imports before grouping skips missing attribute classes.
     */
    private const array FOUNDATION_ATTRIBUTES = [
        'Hypervel\Foundation\Http\Attributes\StopOnFirstFailure',
        'Hypervel\Foundation\Http\Attributes\ErrorBag',
        'Hypervel\Foundation\Http\Attributes\RedirectTo',
        'Hypervel\Foundation\Http\Attributes\RedirectToRoute',
    ];

    /**
     * Build the attribute recipes for a class and its data parents.
     *
     * @param ReflectionClass<object> $reflectionClass
     */
    public static function buildFromReflectionClass(ReflectionClass $reflectionClass): DataAttributesCollection
    {
        $attributes = [];

        do {
            foreach ($reflectionClass->getAttributes() as $attribute) {
                if (in_array($attribute->getName(), self::FOUNDATION_ATTRIBUTES, true)) {
                    $name = class_basename($attribute->getName());

                    throw new InvalidDataDeclaration(
                        "The #[{$name}] attribute on [{$reflectionClass->name}] must be imported from Hypervel\\Data\\Attributes\\{$name}."
                    );
                }

                self::groupAttribute($attributes, $attribute);
            }
        } while ($reflectionClass = static::findParentReflectionClass($reflectionClass));

        return new DataAttributesCollection($attributes);
    }

    /**
     * Build the attribute recipes for a property.
     */
    public static function buildFromReflectionProperty(ReflectionProperty $reflectionProperty): DataAttributesCollection
    {
        return new DataAttributesCollection(
            static::mapAttributesIntoGroups($reflectionProperty->getAttributes()),
        );
    }

    /**
     * Build the attribute recipes for a parameter.
     */
    public static function buildFromReflectionParameter(ReflectionParameter $reflectionParameter): DataAttributesCollection
    {
        return new DataAttributesCollection(
            static::mapAttributesIntoGroups($reflectionParameter->getAttributes()),
        );
    }

    /**
     * Find the next parent whose attributes belong to the data declaration.
     *
     * @param ReflectionClass<object> $reflectionClass
     * @return null|ReflectionClass<object>
     */
    protected static function findParentReflectionClass(ReflectionClass $reflectionClass): ?ReflectionClass
    {
        $parent = $reflectionClass->getParentClass();

        if ($parent === false) {
            return null;
        }

        if (in_array($parent->name, [Data::class, Dto::class, Resource::class], true)) {
            return null;
        }

        return $parent;
    }

    /**
     * Group attribute recipes by their concrete type, parents, and interfaces.
     *
     * @param list<ReflectionAttribute<object>> $reflectionAttributes
     * @return array<class-string, non-empty-list<ReflectionAttribute<object>>>
     */
    protected static function mapAttributesIntoGroups(array $reflectionAttributes): array
    {
        $attributes = [];

        foreach ($reflectionAttributes as $reflectionAttribute) {
            self::groupAttribute($attributes, $reflectionAttribute);
        }

        return $attributes;
    }

    /**
     * Index an attribute by every type a data class can request.
     *
     * @param array<class-string, non-empty-list<ReflectionAttribute<object>>> $attributes
     * @param ReflectionAttribute<object> $attribute
     */
    private static function groupAttribute(array &$attributes, ReflectionAttribute $attribute): void
    {
        $name = $attribute->getName();

        if (! class_exists($name)) {
            return;
        }

        $attributes[$name][] = $attribute;

        foreach (class_implements($name) ?: [] as $interface) {
            $attributes[$interface][] = $attribute;
        }

        foreach (class_parents($name) ?: [] as $parent) {
            $attributes[$parent][] = $attribute;
        }
    }
}
