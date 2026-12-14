<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Hypervel\Support\Reflector;
use ReflectionParameter;

/**
 * @internal
 */
final readonly class RouteActionParameters
{
    /** @var array<int, class-string|ReflectionParameter> */
    public array $dependencies;

    /**
     * Keep the full signature for custom dispatchers and only the positions that need work for standard dispatch.
     *
     * @param array<int, ReflectionParameter> $parameters
     */
    public function __construct(public array $parameters)
    {
        $dependencies = [];

        foreach ($parameters as $index => $parameter) {
            // Resolving an attribute or reading a default can run application code during warmup.
            if ($parameter->isDefaultValueAvailable() || $parameter->getAttributes() !== []) {
                $dependencies[$index] = $parameter;
            } elseif (($class = Reflector::getParameterClassName($parameter)) !== null) {
                $dependencies[$index] = $class;
            }
        }

        $this->dependencies = $dependencies;
    }
}
