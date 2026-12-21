<?php

declare(strict_types=1);

namespace Hypervel\Container;

use ReflectionAttribute;

/**
 * Cached reflection analysis used to resolve an unbound concrete class.
 *
 * @internal
 */
readonly class BuildRecipe
{
    /**
     * @param list<ReflectionAttribute<object>> $classAttributes
     * @param ParameterRecipe[] $parameters
     */
    public function __construct(
        public bool $isInstantiable,
        public bool $hasConstructor,
        public array $classAttributes,
        public array $parameters,
        public bool $executionScoped,
        public bool $selfBuilding,
        public bool $onlyClassDependencies = false,
    ) {
    }
}
