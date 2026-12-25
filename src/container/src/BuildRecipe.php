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
     * @param bool $executionScoped whether the class derives an execution scope from its constructor
     * @param null|string $executionScopedParameter the first constructor parameter an attribute resolves for one execution
     */
    public function __construct(
        public bool $isInstantiable,
        public bool $hasConstructor,
        public array $classAttributes,
        public array $parameters,
        public bool $executionScoped,
        public bool $selfBuilding,
        public bool $onlyClassDependencies = false,
        public ?string $executionScopedParameter = null,
    ) {
    }
}
