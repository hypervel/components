<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ReturnTypes;

use Hypervel\PHPStan\Support\CollectionHelper;
use Hypervel\Support\Enumerable;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Type;

#[AutowiredService]
class CollectionAllDynamicReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    /**
     * Get the class the extension applies to.
     */
    public function getClass(): string
    {
        return Enumerable::class;
    }

    /**
     * Determine whether the method returns the collection's items.
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'all';
    }

    /**
     * Preserve the consecutive keys when all() immediately follows values().
     */
    public function getTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        Scope $scope,
    ): ?Type {
        $values = $methodCall->var;
        if (! $values instanceof MethodCall || ! $values->name instanceof Identifier || $values->name->toLowerString() !== 'values') {
            return null;
        }

        $classes = $scope->getType($values->var)->getObjectClassReflections();
        if ($classes === []) {
            return null;
        }

        foreach ($classes as $class) {
            if (! CollectionHelper::usesFrameworkMethods($class, ['values', 'all'])) {
                return null;
            }
        }

        return ParametersAcceptorSelector::selectFromArgs($scope, $methodCall->getArgs(), $methodReflection->getVariants())
            ->getReturnType()
            ->getValuesArray();
    }
}
