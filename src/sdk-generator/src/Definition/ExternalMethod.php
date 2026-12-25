<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use ReflectionClass;
use ReflectionException;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Traversable;

use function count;
use function in_array;
use function is_a;
use function method_exists;
use function min;

readonly class ExternalMethod
{
    /**
     * Retain the called class independently of an inherited method's declaration.
     *
     * @param class-string $class
     */
    private function __construct(
        public string $class,
        public string $name,
        private ReflectionMethod $reflection,
    ) {
    }

    /**
     * Validate a method call without executing provider or application code.
     */
    public static function resolve(string $class, string $method, bool $static, int $arguments, string $definition): self
    {
        try {
            // @phpstan-ignore argument.type (reflection checks the name and the failure is caught)
            $classReflection = new ReflectionClass($class);
            $reflection = $classReflection->getMethod($method);
        } catch (ReflectionException $exception) {
            throw new InvalidDefinitionException("Cannot resolve [{$class}::{$method}] in [{$definition}]: {$exception->getMessage()}", previous: $exception);
        }

        if (! $reflection->isPublic() || $reflection->isStatic() !== $static || ($static && $reflection->isAbstract())) {
            $kind = $static ? 'public concrete static' : 'public instance';

            throw new InvalidDefinitionException("[{$class}::{$method}] in [{$definition}] must be a {$kind} method.");
        }

        if ($reflection->getNumberOfRequiredParameters() > $arguments
            || (! $reflection->isVariadic() && $reflection->getNumberOfParameters() < $arguments)) {
            throw new InvalidDefinitionException("[{$class}::{$method}] in [{$definition}] must accept exactly {$arguments} supplied arguments.");
        }

        $parameters = $reflection->getParameters();

        for ($index = 0; $index < $arguments; ++$index) {
            $parameter = $parameters[min($index, count($parameters) - 1)];

            if ($parameter->isPassedByReference()) {
                throw new InvalidDefinitionException("[{$class}::{$method}] in [{$definition}] cannot receive a supplied argument by reference.");
            }
        }

        $return = $reflection->getReturnType() ?? $reflection->getTentativeReturnType();

        if ($return instanceof ReflectionNamedType && in_array($return->getName(), ['void', 'never'], true)) {
            throw new InvalidDefinitionException("[{$class}::{$method}] in [{$definition}] must return a value.");
        }

        return new self($classReflection->getName(), $reflection->getName(), $reflection);
    }

    /**
     * Return the first parameter's contract for schema-dependent wire checks.
     */
    public function parameter(): ?ReflectionParameter
    {
        return $this->reflection->getParameters()[0] ?? null;
    }

    /**
     * Return the native result contract, including internal tentative types.
     */
    public function returnType(): ?ReflectionType
    {
        return $this->reflection->getReturnType() ?? $this->reflection->getTentativeReturnType();
    }

    /**
     * Determine whether a class check on the factory result would be redundant.
     *
     * @param class-string $class
     */
    public function guarantees(string $class): bool
    {
        return $this->typeGuarantees($this->returnType(), $class);
    }

    /**
     * Determine whether the declared result can contain an object.
     */
    public function canReturnObject(): bool
    {
        $type = $this->returnType();

        if ($type === null || $type instanceof ReflectionIntersectionType) {
            return true;
        }

        foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
            if ($member instanceof ReflectionIntersectionType) {
                return true;
            }

            /** @var ReflectionNamedType $member */
            if (! $member->isBuiltin() || in_array($member->getName(), ['mixed', 'object', 'iterable', 'callable'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the serializer accepts every instance of the mapped type.
     *
     * @param class-string $class
     */
    public function acceptsObject(string $class): bool
    {
        return $this->typeAcceptsObject($this->parameter()?->getType(), $class);
    }

    /**
     * Resolve a contextual native class name using the method's call site.
     */
    public function typeName(ReflectionNamedType $type): string
    {
        return match ($type->getName()) {
            'static' => $this->class,
            'self' => $this->reflection->getDeclaringClass()->getName(),
            // @phpstan-ignore method.nonObject (a parent type requires a parent class)
            'parent' => $this->reflection->getDeclaringClass()->getParentClass()->getName(),
            default => $type->getName(),
        };
    }

    /**
     * Prove class membership through nullable, union and intersection returns.
     *
     * @param class-string $class
     */
    private function typeGuarantees(?ReflectionType $type, string $class): bool
    {
        if ($type === null || $type->allowsNull()) {
            return false;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (! $this->typeGuarantees($member, $class)) {
                    return false;
                }
            }

            return true;
        }

        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->typeGuarantees($member, $class)) {
                    return true;
                }
            }

            return false;
        }

        /** @var ReflectionNamedType $type */
        return ! $type->isBuiltin() && is_a($this->typeName($type), $class, true);
    }

    /**
     * Check an object argument against the serializer's native parameter type.
     *
     * @param class-string $class
     */
    private function typeAcceptsObject(?ReflectionType $type, string $class): bool
    {
        if ($type === null) {
            return true;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->typeAcceptsObject($member, $class)) {
                    return true;
                }
            }

            return false;
        }

        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if (! $this->typeAcceptsObject($member, $class)) {
                    return false;
                }
            }

            return true;
        }

        /** @var ReflectionNamedType $type */
        $name = $this->typeName($type);

        if (! $type->isBuiltin()) {
            return is_a($class, $name, true);
        }

        return match ($name) {
            'mixed', 'object' => true,
            'iterable' => is_a($class, Traversable::class, true),
            'callable' => method_exists($class, '__invoke') && (new ReflectionClass($class))->getMethod('__invoke')->isPublic(),
            default => false,
        };
    }
}
