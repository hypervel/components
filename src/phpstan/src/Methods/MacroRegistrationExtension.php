<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Methods;

use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\PHPStan\Reflection\MacroRegistrationMethodReflection;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Type;

/**
 * An instance mixin() reaches the query builder and returns the Eloquent builder.
 */
#[AutowiredService]
class MacroRegistrationExtension implements DynamicMethodReturnTypeExtension
{
    /**
     * Get the class the extension applies to.
     */
    public function getClass(): string
    {
        return EloquentBuilder::class;
    }

    /**
     * Determine whether the call is an instance mixin().
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'mixin'
            && $methodReflection->getPrototype() instanceof MacroRegistrationMethodReflection;
    }

    /**
     * Return the builder an instance mixin() returns.
     */
    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): Type
    {
        return $scope->getType($methodCall->var);
    }
}
