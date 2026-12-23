<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ReflectionClass;

/**
 * @template-covariant TAttribute of object
 */
readonly class CachedClassAttribute
{
    /**
     * Create a new cached class attribute metadata instance.
     *
     * @param TAttribute $instance
     * @param ReflectionClass<object> $declaringClass
     */
    public function __construct(
        public object $instance,
        public ReflectionClass $declaringClass,
    ) {
    }
}
