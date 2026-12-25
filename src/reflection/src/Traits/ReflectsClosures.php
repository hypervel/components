<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Closure;
use Hypervel\Support\Collection;
use Hypervel\Support\Reflector;
use ReflectionException;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use RuntimeException;

use function array_values;

trait ReflectsClosures
{
    /**
     * Get the class name of the first parameter of the given Closure.
     *
     * @return class-string
     *
     * @throws ReflectionException
     * @throws RuntimeException
     */
    protected function firstClosureParameterType(Closure $closure): string
    {
        $types = array_values($this->closureParameterTypes($closure));

        if (! $types) {
            throw new RuntimeException('The given Closure has no parameters.');
        }

        if ($types[0] === null) {
            throw new RuntimeException('The first parameter of the given Closure is missing a type hint.');
        }

        return $types[0];
    }

    /**
     * Get the class names of the first parameter of the given Closure, including union types.
     *
     * @return list<class-string>
     *
     * @throws ReflectionException
     * @throws RuntimeException
     */
    protected function firstClosureParameterTypes(Closure $closure): array
    {
        $parameters = (new ReflectionFunction($closure))->getParameters();

        if ($parameters === []) {
            throw new RuntimeException('The given Closure has no parameters.');
        }

        $types = $parameters[0]->isVariadic()
            ? []
            : Reflector::getParameterClassNames($parameters[0]);

        if ($types === []) {
            throw new RuntimeException('The first parameter of the given Closure is missing a type hint.');
        }

        return array_values($types);
    }

    /**
     * Get the class names / types of the parameters of the given Closure.
     *
     * @return array<string, null|class-string>
     *
     * @throws ReflectionException
     */
    protected function closureParameterTypes(Closure $closure): array
    {
        $reflection = new ReflectionFunction($closure);

        return (new Collection($reflection->getParameters()))
            ->mapWithKeys(function (ReflectionParameter $parameter): array {
                if ($parameter->isVariadic()) {
                    return [$parameter->getName() => null];
                }

                return [$parameter->getName() => Reflector::getParameterClassName($parameter)];
            })
            ->all();
    }

    /**
     * Get the class names / types of the return type of the given Closure.
     *
     * @return list<class-string>
     *
     * @throws ReflectionException
     */
    protected function closureReturnTypes(Closure $closure): array
    {
        $reflection = new ReflectionFunction($closure);

        if ($reflection->getReturnType() === null
            || $reflection->getReturnType() instanceof ReflectionIntersectionType) {
            return [];
        }

        $types = $reflection->getReturnType() instanceof ReflectionUnionType
            ? $reflection->getReturnType()->getTypes()
            : [$reflection->getReturnType()];

        /** @var Collection<int, ReflectionNamedType> $namedTypes */
        $namedTypes = (new Collection($types))
            ->filter(fn ($type) => $type instanceof ReflectionNamedType && ! $type->isBuiltin());

        // @phpstan-ignore return.type (a named type that is not built in names a class)
        return $namedTypes
            // PHP resolves relative types differently for named and anonymous closures.
            ->map(fn (ReflectionNamedType $type): ?string => match ($type->getName()) {
                'self' => $reflection->getClosureScopeClass()?->getName(),
                'parent' => ($reflection->getClosureScopeClass()?->getParentClass() ?: null)?->getName(),
                'static' => $reflection->getClosureCalledClass()?->getName(),
                default => $type->getName(),
            })
            ->filter(fn (?string $type): bool => $type !== null)
            ->values()
            ->all();
    }
}
