<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ReturnTypes\Helpers;

use Hypervel\PHPStan\Concerns\InfersFactoryHelperCalls;
use Hypervel\Support\Stringable;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

#[AutowiredService]
class StrExtension implements DynamicFunctionReturnTypeExtension
{
    use InfersFactoryHelperCalls;

    private ?ObjectType $stringableType = null;

    private ?MixedType $mixedType = null;

    /**
     * Determine whether the function is str().
     */
    public function isFunctionSupported(FunctionReflection $functionReflection): bool
    {
        return $functionReflection->getName() === 'str';
    }

    /**
     * Get mixed for a call without arguments, and otherwise a stringable.
     *
     * Without arguments, str() returns an anonymous proxy for Str. Typing it as
     * object would reject every forwarded call.
     */
    public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?Type
    {
        // An unpacked argument list can be empty.
        return $this->getFactoryHelperType(
            $functionCall,
            fn (): Type => $this->mixedType ??= new MixedType,
            $this->stringableType ??= new ObjectType(Stringable::class),
        );
    }
}
