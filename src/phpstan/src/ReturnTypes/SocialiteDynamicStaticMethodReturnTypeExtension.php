<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ReturnTypes;

use Hypervel\Socialite\Socialite;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\Type;

use function in_array;

#[AutowiredService]
class SocialiteDynamicStaticMethodReturnTypeExtension implements DynamicStaticMethodReturnTypeExtension
{
    /**
     * Create a new extension instance.
     */
    public function __construct(
        private SocialiteDriverHelper $driverHelper,
    ) {
    }

    /**
     * Get the class whose static method calls are typed.
     */
    public function getClass(): string
    {
        return Socialite::class;
    }

    /**
     * Determine whether the method returns a Socialite provider.
     */
    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['driver', 'with'], true);
    }

    /**
     * Get the type of the selected provider.
     *
     * @param DependencyTracker&Scope $scope
     */
    public function getTypeFromStaticMethodCall(
        MethodReflection $methodReflection,
        StaticCall $methodCall,
        Scope $scope,
    ): ?Type {
        return $this->driverHelper->getDriverType(
            $methodReflection->getName(),
            $methodCall->getArgs()[0] ?? null,
            $scope,
            ParametersAcceptorSelector::selectFromArgs($scope, $methodCall->getArgs(), $methodReflection->getVariants())->getReturnType(),
        );
    }
}
