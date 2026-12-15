<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ClosureTypes;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasOneOrManyThrough;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\PHPStan\Reflection\ForwardedMethodReflection;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Type\ClosureType;
use PHPStan\Type\MethodParameterClosureTypeExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticMethodParameterClosureTypeExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;

use function in_array;
use function strtolower;

/**
 * Narrow Eloquent query callback builder types on short-form where helpers.
 *
 * Stub conditional types cannot tell an omitted operator from an explicit null in two- or four-argument
 * short-form calls, so those stubs keep both builders open when operator and value are null and this
 * extension resolves the exact builder from the call arguments.
 */
#[AutowiredService]
class EloquentQueryCallbackExtension implements MethodParameterClosureTypeExtension, StaticMethodParameterClosureTypeExtension
{
    /**
     * Short-form where methods mapped to their column parameter index and declaring owners.
     *
     * @var array<string, array{int, list<class-string>}>
     */
    private const array SHORT_FORM_METHODS = [
        'orwhere' => [0, [Builder::class]],
        'wherenot' => [0, [Builder::class]],
        'orwherenot' => [0, [Builder::class]],
        'firstwhere' => [0, [BelongsToMany::class, HasOneOrManyThrough::class]],
        'wheremorphrelation' => [2, [Builder::class]],
        'orwheremorphrelation' => [2, [Builder::class]],
        'wheremorphdoesnthaverelation' => [2, [Builder::class]],
        'orwheremorphdoesnthaverelation' => [2, [Builder::class]],
    ];

    /**
     * Determine whether the parameter is a supported short-form Eloquent where callback.
     */
    public function isMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return $parameter->getName() === 'column'
            && $this->shortFormColumnPosition($methodReflection) !== null;
    }

    /**
     * Determine whether the parameter is a supported short-form Eloquent where callback.
     */
    public function isStaticMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return $this->isMethodSupported($methodReflection, $parameter);
    }

    /**
     * Return the callback type for an instance call.
     */
    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, ParameterReflection $parameter, Scope $scope): ?Type
    {
        return $this->resolveCallbackExpectation($methodReflection, $methodCall, $parameter, $scope)['parameterType'] ?? null;
    }

    /**
     * Return the callback type for a static call.
     */
    public function getTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, ParameterReflection $parameter, Scope $scope): ?Type
    {
        return $this->resolveCallbackExpectation($methodReflection, $methodCall, $parameter, $scope)['parameterType'] ?? null;
    }

    /**
     * Return the column parameter index for a short-form where method name, or null if unrelated.
     */
    public function shortFormColumnPositionByName(string $methodName): ?int
    {
        return self::SHORT_FORM_METHODS[strtolower($methodName)][0] ?? null;
    }

    /**
     * Return the column parameter index when the resolved method is a framework short-form where helper.
     */
    public function shortFormColumnPosition(MethodReflection $methodReflection): ?int
    {
        $definition = self::SHORT_FORM_METHODS[strtolower($methodReflection->getName())] ?? null;

        if ($definition === null) {
            return null;
        }

        $owner = $this->unwrapForwardedMethod($methodReflection)->getDeclaringClass()->getName();

        return in_array($owner, $definition[1], true) ? $definition[0] : null;
    }

    /**
     * Resolve the narrowed parameter type, call mode, and expected callback builder type for this call.
     *
     * @return null|array{parameterType: Type, mode: 'both'|'eloquent'|'subquery', builderType: Type}
     */
    public function resolveCallbackExpectation(MethodReflection $methodReflection, MethodCall|StaticCall $call, ParameterReflection $parameter, Scope $scope): ?array
    {
        $columnPosition = self::SHORT_FORM_METHODS[strtolower($methodReflection->getName())][0] ?? null;

        if ($columnPosition === null) {
            return null;
        }

        $arguments = [];

        foreach ($call->getArgs() as $position => $argument) {
            // An unpacked argument hides argument count and positional targets.
            if ($argument->unpack) {
                return null;
            }

            $arguments[$argument->name?->toString() ?? $position] = $argument->value;
        }

        $mode = $this->shortFormMode($arguments, $columnPosition + 1, $scope);
        $parameterType = TypeUtils::resolveLateResolvableTypes($parameter->getType());
        $queryBuilderType = new ObjectType(QueryBuilder::class);
        $builderSuperType = TypeCombinator::union(
            new ObjectType(Builder::class),
            $queryBuilderType,
        );
        $resolvedBuilderType = null;

        $narrowedType = TypeTraverser::map($parameterType, static function (Type $type, callable $traverse) use ($builderSuperType, $queryBuilderType, $mode, &$resolvedBuilderType): Type {
            if (! $type instanceof ClosureType) {
                return $traverse($type);
            }

            return $type->traverse(static function (Type $innerType) use ($builderSuperType, $queryBuilderType, $mode, &$resolvedBuilderType): Type {
                if (! $builderSuperType->isSuperTypeOf($innerType)->yes()) {
                    return $innerType;
                }

                if ($mode === 'subquery') {
                    return $resolvedBuilderType = $queryBuilderType;
                }

                $eloquentType = TypeUtils::toStrictUnion(TypeCombinator::remove($innerType, $queryBuilderType));

                if ($eloquentType instanceof NeverType) {
                    return $innerType;
                }

                return $resolvedBuilderType = $mode === 'both'
                    ? TypeCombinator::union($eloquentType, $queryBuilderType)
                    : $eloquentType;
            });
        });

        if ($resolvedBuilderType === null) {
            return null;
        }

        return [
            'parameterType' => $narrowedType,
            'mode' => $mode,
            'builderType' => $resolvedBuilderType,
        ];
    }

    /**
     * Unwrap forwarded calls to the underlying method without jumping to a native override's parent prototype.
     */
    private function unwrapForwardedMethod(MethodReflection $method): MethodReflection
    {
        while (($prototype = $method->getPrototype()) instanceof ForwardedMethodReflection) {
            $method = $prototype->getForwardedMethod();
        }

        return $method;
    }

    /**
     * Determine whether a short-form where call invokes an Eloquent callback, a subquery callback, or either.
     *
     * @param array<int|string, Expr> $arguments
     * @return 'both'|'eloquent'|'subquery'
     */
    private function shortFormMode(array $arguments, int $operatorPosition, Scope $scope): string
    {
        $operatorArgument = $arguments['operator'] ?? $arguments[$operatorPosition] ?? null;
        $valueArgument = $arguments['value'] ?? $arguments[$operatorPosition + 1] ?? null;
        $hasLaterArgument = $valueArgument !== null
            || isset($arguments['boolean'])
            || isset($arguments[$operatorPosition + 2]);

        // A two- or four-argument call rewrites [$value, $operator] = [$operator, '='], so the callback always receives QueryBuilder.
        if ($operatorArgument !== null && ! $hasLaterArgument) {
            return 'subquery';
        }

        $operatorType = $operatorArgument !== null ? $scope->getType($operatorArgument) : new NullType;
        $valueType = $valueArgument !== null ? $scope->getType($valueArgument) : new NullType;

        if ($operatorType->isNull()->no() || $valueType->isNull()->no()) {
            return 'subquery';
        }

        if ($operatorType->isNull()->yes() && $valueType->isNull()->yes()) {
            return 'eloquent';
        }

        return 'both';
    }
}
