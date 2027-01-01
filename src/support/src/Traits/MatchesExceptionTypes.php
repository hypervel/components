<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Closure;
use Hypervel\Support\Reflector;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;

use function array_all;
use function in_array;
use function is_string;

/**
 * @internal
 * @phpstan-type ExceptionTypes list<string|list<string>>
 */
trait MatchesExceptionTypes
{
    /**
     * Each entry is an alternative. An intersection requires every type in that entry.
     *
     * @return ExceptionTypes
     */
    private static function exceptionTypes(Closure $callback, int $argumentCount, bool $allowUntyped = false): array
    {
        $reflection = new ReflectionFunction($callback);
        if ($reflection->getNumberOfRequiredParameters() > $argumentCount) {
            throw new InvalidArgumentException("Too many required parameters for the exception callback. The maximum is {$argumentCount}.");
        }

        $parameter = $reflection->getParameters()[0] ?? null;
        $type = $parameter?->getType();
        if ($allowUntyped && ($type === null || ($type instanceof ReflectionNamedType && in_array($type->getName(), ['mixed', 'object'], true)))) {
            return [Throwable::class];
        }

        $types = $parameter === null ? [] : Reflector::getParameterClassNames($parameter);
        foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
            if ($member instanceof ReflectionIntersectionType) {
                $intersection = [];
                foreach ($member->getTypes() as $part) {
                    $intersection[] = $part->getName();
                }
                $types[] = $intersection;
            }
        }

        if ($types === []) {
            throw new InvalidArgumentException('Declare the exception type on the first parameter of the callback.');
        }

        return $types;
    }

    /**
     * @param ExceptionTypes $types
     */
    private static function matchesException(Throwable $exception, array $types): bool
    {
        foreach ($types as $type) {
            if (is_string($type) ? $exception instanceof $type : array_all($type, static fn (string $part): bool => $exception instanceof $part)) {
                return true;
            }
        }

        return false;
    }
}
