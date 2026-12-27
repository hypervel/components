<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ReturnTypes;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function count;
use function str_contains;

/**
 * FormRequest and the Validator contract share the same safe() behavior.
 */
class FormRequestSafeDynamicMethodReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    /**
     * Create an extension for the given class.
     *
     * @param class-string $class
     */
    public function __construct(private string $class)
    {
    }

    /**
     * Get the class whose method calls are typed.
     */
    public function getClass(): string
    {
        return $this->class;
    }

    /**
     * Determine whether the method returns validated input.
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'safe';
    }

    /**
     * Get the shape of the validated input for the given keys.
     */
    public function getTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        Scope $scope,
    ): ?Type {
        $args = $methodCall->getArgs();

        if (count($args) === 0 || $args[0]->unpack) {
            return null;
        }

        $argType = $scope->getType($args[0]->value);

        if (! $argType->isConstantArray()->yes()) {
            return null;
        }

        $types = [];

        foreach ($argType->getConstantArrays() as $constantArray) {
            $builder = ConstantArrayTypeBuilder::createEmpty();

            foreach ($constantArray->getValueTypes() as $keyType) {
                $keys = $keyType->getConstantStrings();

                // A dynamic key can select any input.
                if ($keys === []) {
                    return null;
                }

                foreach ($keys as $constantString) {
                    // only() nests dotted keys and expands wildcards.
                    if (str_contains($constantString->getValue(), '.') || str_contains($constantString->getValue(), '*')) {
                        return null;
                    }

                    // only() omits keys missing from the validated input.
                    $builder->setOffsetValueType($constantString, new MixedType, true);
                }
            }

            $types[] = $builder->getArray();
        }

        return TypeCombinator::union(...$types);
    }
}
