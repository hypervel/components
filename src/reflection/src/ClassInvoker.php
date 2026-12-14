<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ReflectionClass;

/**
 * Provides access to protected and private members of an object.
 */
class ClassInvoker
{
    /**
     * @var ReflectionClass<object>
     */
    protected ReflectionClass $reflection;

    public function __construct(
        protected object $instance
    ) {
        $this->reflection = ClassMetadataCache::reflectClass($instance);
    }

    /**
     * Get a property value from the wrapped instance.
     */
    public function __get(string $name): mixed
    {
        $property = $this->reflection->getProperty($name);

        return $property->getValue($this->instance);
    }

    /**
     * Call a method on the wrapped instance.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        $method = $this->reflection->getMethod($name);

        return $method->invokeArgs($this->instance, $arguments);
    }
}
