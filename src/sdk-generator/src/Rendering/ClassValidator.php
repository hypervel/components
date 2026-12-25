<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\PromotedParameter;
use Override;
use ReflectionClass;
use ReflectionException;

use function array_fill_keys;
use function array_keys;
use function ltrim;
use function strcasecmp;
use function strtolower;

class ClassValidator
{
    /**
     * Check generated and customized members against their actual parent and traits.
     */
    public function validate(GeneratedType $artifact): void
    {
        $class = $artifact->type();

        if (! $class instanceof ClassType) {
            return;
        }

        $properties = array_fill_keys(array_keys($class->getProperties()), $artifact->className());
        $methods = [];
        $inheritedMethods = [];
        $explicitOverrides = [];

        foreach ($class->getMethods() as $name => $method) {
            if (strtolower($name) !== '__construct') {
                $methods[strtolower($name)] = $artifact->className();
            }

            foreach ($method->getAttributes() as $attribute) {
                if (strcasecmp(ltrim($attribute->getName(), '\\'), Override::class) === 0) {
                    $explicitOverrides[strtolower($name)] = true;
                }
            }

            foreach ($method->getParameters() as $parameter) {
                if ($parameter instanceof PromotedParameter) {
                    $name = $parameter->getName();

                    if (isset($properties[$name])) {
                        throw new GenerationException("Property [\${$name}] on [{$artifact->className()}] collides with a promoted parameter at [{$artifact->source()->location}]. Configure a naming callback or change the customizer.");
                    }

                    $properties[$name] = $artifact->className();
                }
            }
        }

        foreach ([...($class->getExtends() === null ? [] : [$class->getExtends()]), ...array_keys($class->getTraits())] as $name) {
            try {
                // @phpstan-ignore argument.type (reflection checks the name and the failure is caught)
                $reflection = new ReflectionClass($name);
            } catch (ReflectionException $exception) {
                throw new GenerationException("Cannot inspect [{$name}] used by [{$artifact->className()}] at [{$artifact->source()->location}].", previous: $exception);
            }

            foreach ($reflection->getProperties() as $property) {
                if ($reflection->isTrait() === false && $property->isPrivate()) {
                    continue;
                }

                $name = $property->getName();

                if (isset($properties[$name])) {
                    if ($properties[$name] === $artifact->className()
                        && ! $reflection->isTrait() && ! $property->isFinal()
                        && $artifact->overridesProperty($name)) {
                        continue;
                    }

                    throw new GenerationException("Property [\${$name}] on [{$artifact->className()}] collides between [{$properties[$name]}] and [{$property->getDeclaringClass()->getName()}] at [{$artifact->source()->location}]. Configure a property naming override or change the customizer.");
                }

                $properties[$name] = $property->getDeclaringClass()->getName();
            }

            foreach ($reflection->getMethods() as $method) {
                $name = strtolower($method->getName());

                if ($name === '__construct' || (! $reflection->isTrait() && $method->isPrivate())) {
                    continue;
                }

                if (isset($methods[$name])) {
                    if ($methods[$name] === $artifact->className()
                        && ($artifact->overridesMethod($name) || isset($explicitOverrides[$name]))
                        && ($reflection->isTrait() || ! $method->isFinal())) {
                        continue;
                    }

                    $inherited = $inheritedMethods[$name] ?? null;

                    // Traits replace parent methods; repeated use of the same trait shares its declaration.
                    // Abstract trait requirements may share a name with their concrete implementation.
                    if ($inherited !== null && $reflection->isTrait()
                        && ((! $inherited->getDeclaringClass()->isTrait() && ! $inherited->isFinal())
                            || $inherited->getDeclaringClass()->getName() === $method->getDeclaringClass()->getName()
                            || $inherited->isAbstract() || $method->isAbstract())) {
                        if (! $method->isAbstract()) {
                            $methods[$name] = $method->getDeclaringClass()->getName();
                            $inheritedMethods[$name] = $method;
                        }

                        continue;
                    }

                    throw new GenerationException("Method [{$method->getName()}] on [{$artifact->className()}] collides between [{$methods[$name]}] and [{$method->getDeclaringClass()->getName()}] at [{$artifact->source()->location}]. Change the generated method or customizer.");
                }

                $methods[$name] = $method->getDeclaringClass()->getName();
                $inheritedMethods[$name] = $method;
            }
        }
    }
}
