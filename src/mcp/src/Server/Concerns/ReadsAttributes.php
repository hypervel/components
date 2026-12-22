<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Concerns;

use LogicException;
use ReflectionClass;

use function array_key_exists;
use function sprintf;

trait ReadsAttributes
{
    /**
     * @var array<string, null|list<object>|object>
     */
    protected static array $attributeCache = [];

    /**
     * @var array<class-string, true>
     */
    protected static array $checkedClasses = [];

    /**
     * Reject unsupported attributes on the class or any of its parents.
     *
     * @param array<string, string> $replacements
     */
    protected static function ensureSupportedAttributes(array $replacements): void
    {
        if (isset(static::$checkedClasses[static::class])) {
            return;
        }

        $class = new ReflectionClass(static::class);

        do {
            foreach ($class->getAttributes() as $attribute) {
                $name = $attribute->getName();

                if (isset($replacements[$name])) {
                    throw new LogicException(sprintf(
                        'The #[%s] attribute on [%s] is not supported in Hypervel. Declare the %s instead.',
                        class_basename($name),
                        $class->name,
                        $replacements[$name],
                    ));
                }
            }
        } while ($class = $class->getParentClass());

        static::$checkedClasses[static::class] = true;
    }

    /**
     * Resolve the nearest matching attribute in the class hierarchy.
     *
     * @template T of object
     *
     * @param class-string<T> $attributeClass
     * @return null|T
     */
    protected function resolveAttribute(string $attributeClass): mixed
    {
        $cacheKey = static::class . '@' . $attributeClass;

        if (array_key_exists($cacheKey, static::$attributeCache)) {
            /** @var null|T $attribute */
            $attribute = static::$attributeCache[$cacheKey];

            return $attribute;
        }

        $reflection = new ReflectionClass($this);

        do {
            $attributes = $reflection->getAttributes($attributeClass);

            if ($attributes !== []) {
                return static::$attributeCache[$cacheKey] = $attributes[0]->newInstance();
            }
        } while ($reflection = $reflection->getParentClass());

        return static::$attributeCache[$cacheKey] = null;
    }

    /**
     * Resolve all matching attributes in the class hierarchy.
     *
     * @template T of object
     *
     * @param class-string<T> $attributeClass
     * @return list<T>
     */
    protected function resolveAttributes(string $attributeClass): array
    {
        $cacheKey = static::class . '@' . $attributeClass . '[]';

        if (array_key_exists($cacheKey, static::$attributeCache)) {
            /** @var list<T> $instances */
            $instances = static::$attributeCache[$cacheKey];

            return $instances;
        }

        $instances = [];
        $reflection = new ReflectionClass($this);

        do {
            foreach ($reflection->getAttributes($attributeClass) as $attribute) {
                $instances[] = $attribute->newInstance();
            }
        } while ($reflection = $reflection->getParentClass());

        return static::$attributeCache[$cacheKey] = $instances;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$attributeCache = [];
        static::$checkedClasses = [];
    }
}
