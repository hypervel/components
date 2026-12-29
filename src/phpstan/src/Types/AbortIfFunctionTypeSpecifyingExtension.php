<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Types;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Analyser\TypeSpecifierAwareExtension;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Type\FunctionTypeSpecifyingExtension;

use function count;
use function in_array;

class AbortIfFunctionTypeSpecifyingExtension implements FunctionTypeSpecifyingExtension, TypeSpecifierAwareExtension
{
    private TypeSpecifier $typeSpecifier;

    /**
     * Determine whether the call is a statement-level call of the helper.
     */
    public function isFunctionSupported(
        FunctionReflection $functionReflection,
        FuncCall $node,
        TypeSpecifierContext $context,
    ): bool {
        return $context->null() && in_array($functionReflection->getName(), ['abort_if', 'abort_unless'], true);
    }

    /**
     * Narrow the condition to the outcome that lets the call return.
     */
    public function specifyTypes(
        FunctionReflection $functionReflection,
        FuncCall $node,
        Scope $scope,
        TypeSpecifierContext $context,
    ): SpecifiedTypes {
        $args = $node->getArgs();

        // An unpacked argument holds the whole argument array.
        if (count($args) < 2 || $args[0]->unpack) {
            return new SpecifiedTypes;
        }

        $context = $functionReflection->getName() === 'abort_if'
            ? TypeSpecifierContext::createFalsey()
            : TypeSpecifierContext::createTruthy();

        return $this->typeSpecifier->specifyTypesInCondition($scope, $args[0]->value, $context);
    }

    /**
     * Set the type specifier used to narrow the condition.
     */
    public function setTypeSpecifier(TypeSpecifier $typeSpecifier): void
    {
        $this->typeSpecifier = $typeSpecifier;
    }
}
