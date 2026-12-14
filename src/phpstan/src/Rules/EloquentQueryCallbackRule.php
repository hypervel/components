<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Closure;
use Hypervel\PHPStan\ClosureTypes\EloquentQueryCallbackExtension;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;

use function sprintf;

/**
 * Check callback arguments passed to short-form Eloquent where helpers against the builder the call actually passes.
 *
 * PHPStan stubs cannot tell an omitted operator from an explicit null in two- or four-argument short-form
 * calls, so their signatures keep both builders open when operator and value are null. This rule checks
 * closures against the narrowed builder for the call's actual arguments, matching PHPStan's argument checking.
 *
 * @implements Rule<CallLike>
 */
#[Conditional(attribute: new AutowiredService, if: '%checkFunctionArgumentTypes%')]
class EloquentQueryCallbackRule implements Rule
{
    /**
     * Create the rule.
     */
    public function __construct(
        private EloquentQueryCallbackExtension $callbackExtension,
        private ModelRuleHelper $modelRuleHelper,
        private RuleLevelHelper $ruleLevelHelper,
    ) {
    }

    /**
     * Get the node type the rule checks.
     */
    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * Report a callback that expects the wrong builder for a short-form where call.
     *
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // PHPStan also analyzes a nullsafe call as a method call on the non-null object, so it is checked there once.
        if (! ($node instanceof MethodCall || $node instanceof StaticCall) || ! $node->name instanceof Identifier) {
            return [];
        }

        $methodName = $node->name->toString();
        $columnPosition = $this->callbackExtension->shortFormColumnPositionByName($methodName);

        if ($columnPosition === null) {
            return [];
        }

        $columnArgument = $node->getArg('column', $columnPosition);

        if ($columnArgument === null) {
            return [];
        }

        $argumentType = $scope->getType($columnArgument->value);

        // Skip ordinary string/array columns early, including callable function names and array callables.
        if ((new ObjectType(Closure::class))->isSuperTypeOf($argumentType)->no()) {
            return [];
        }

        $callerType = $this->modelRuleHelper->callerType($node, $scope);
        $methodReflection = $scope->getMethodReflection($callerType, $methodName);

        if ($methodReflection === null || $this->callbackExtension->shortFormColumnPosition($methodReflection) === null) {
            return [];
        }

        $parametersAcceptor = ParametersAcceptorSelector::selectFromArgs(
            $scope,
            $node->getArgs(),
            $methodReflection->getVariants(),
        );
        $parameter = $parametersAcceptor->getParameters()[$columnPosition] ?? null;

        if ($parameter === null) {
            return [];
        }

        $expected = $this->callbackExtension->resolveCallbackExpectation($methodReflection, $node, $parameter, $scope);

        if ($expected === null) {
            return [];
        }

        $isStrictTypes = $scope->isDeclareStrictTypes();
        $accepts = $this->ruleLevelHelper->accepts($expected['parameterType'], $argumentType, $isStrictTypes);

        if ($accepts->result) {
            return [];
        }

        // Skip calls that PHPStan's own parameter check already rejects against the declared stub type.
        $stubParameterType = TypeUtils::resolveLateResolvableTypes($parameter->getType());

        if (! $this->ruleLevelHelper->accepts($stubParameterType, $argumentType, $isStrictTypes)->result) {
            return [];
        }

        $givenType = $accepts->witnessType ?? $argumentType;
        $verbosity = VerbosityLevel::getRecommendedLevelByType($expected['parameterType'], $givenType);
        $parameterDescription = $columnArgument->name !== null
            ? sprintf('Parameter $%s', $columnArgument->name->toString())
            : sprintf('Parameter #%d $%s', $columnPosition + 1, $parameter->getName());
        $builderDescription = $expected['builderType']->describe(VerbosityLevel::typeOnly());

        $tip = match ($expected['mode']) {
            'subquery' => sprintf(
                'This short-form call treats the operator argument as the comparison value, so the callback runs as a subquery and receives %s.',
                $builderDescription,
            ),
            'eloquent' => sprintf(
                'Without a comparison value, this callback groups nested Eloquent conditions and receives %s.',
                $builderDescription,
            ),
            'both' => sprintf(
                'Because the comparison operator or value may be null, this callback may receive %s.',
                $builderDescription,
            ),
        };

        return [
            RuleErrorBuilder::message(sprintf(
                '%s of %s %s::%s() expects %s, %s given.',
                $parameterDescription,
                $node instanceof StaticCall ? 'static method' : 'method',
                $callerType->describe(VerbosityLevel::typeOnly()),
                $methodReflection->getName(),
                $expected['parameterType']->describe($verbosity),
                $givenType->describe($verbosity),
            ))
                ->identifier('argument.type')
                ->line($columnArgument->getStartLine())
                ->acceptsReasonsTip($accepts->reasons)
                ->addTip($tip)
                ->build(),
        ];
    }
}
