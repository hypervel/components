<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\Database\Eloquent\Model;
use Hypervel\PHPStan\Properties\ModelHelper;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use ReflectionException;

use function sprintf;

/**
 * This rule validates that the properties a model appends are computed properties,
 * which serialization reads through a get accessor or a class cast.
 *
 * Check each concrete model with the appends it inherits. A database column can be appended
 * when a get accessor or class cast computes it. A set-only accessor cannot compute a value.
 *
 * @implements Rule<InClassNode>
 */
#[Conditional(attribute: new AutowiredService, if: '%checkModelAppends%')]
class ModelAppendsRule implements Rule
{
    /**
     * The model methods that decide how serialization reads appended properties.
     */
    private const array SERIALIZATION_METHODS = [
        'toArray',
        'attributesToArray',
        'getArrayableAppends',
        'mutateAttributeForArray',
        'mutateAttribute',
    ];

    /**
     * Create a new model appends rule instance.
     */
    public function __construct(
        private ModelHelper $modelHelper,
        private ModelRuleHelper $modelRuleHelper,
        private InitializerExprTypeResolver $initializerExprTypeResolver,
    ) {
    }

    /**
     * Get the node type the rule checks.
     */
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * Report appended properties that serialization cannot compute.
     *
     * @param DependencyTracker&Scope $scope
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $classReflection = $node->getClassReflection();

        if (! $classReflection->is(Model::class)
            || $classReflection->isAbstract()
            || ! $this->modelRuleHelper->usesModelMethods($classReflection, self::SERIALIZATION_METHODS)) {
            return [];
        }

        // A model the runtime cannot instantiate has no known casts.
        try {
            $this->modelHelper->getInstance($classReflection);
        } catch (ReflectionException) {
            return [];
        }

        $this->modelRuleHelper->trackModelSources($classReflection, $scope);

        $errors = [];

        foreach ($this->appendedProperties($classReflection, $node) as [$name, $line]) {
            if ($this->modelRuleHelper->isComputedProperty($classReflection, $name)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message($classReflection->hasInstanceProperty($name)
                ? sprintf("Property '%s' is not a computed property, remove from \$appends.", $name)
                : sprintf("Property '%s' does not exist in model.", $name))
                ->identifier('hypervel.modelAppends')
                ->line($line)
                ->build();
        }

        return $errors;
    }

    /**
     * Get each property the model appends and the line to report it on.
     *
     * Report inherited appends at the model, which can define what they need. Reflection
     * reparses expressions without their positions, so read local declarations from source.
     *
     * @return list<array{string, int}>
     */
    private function appendedProperties(ClassReflection $classReflection, InClassNode $node): array
    {
        $property = $classReflection->getNativeReflection()->getProperty('appends');

        if (! $property->hasDefaultValue()) {
            return [];
        }

        $declaringClass = $property->getDeclaringClass();
        $declared = $declaringClass->getName() === $classReflection->getName();
        $default = $declared
            ? $this->modelRuleHelper->declaredPropertyDefault($node->getOriginalNode(), 'appends')
            : $property->getDefaultValueExpression();

        if ($default === null) {
            return [];
        }

        $context = InitializerExprContext::fromClass($declaringClass->getName(), $declaringClass->getFileName() ?: null);
        $properties = [];

        foreach ($this->listedNames($default, $context) as [$name, $expression]) {
            $properties[] = [$name, $declared ? $expression->getStartLine() : $node->getStartLine()];
        }

        return $properties;
    }

    /**
     * Get the constant names in the default array with their source expressions.
     *
     * @return list<array{string, Expr}>
     */
    private function listedNames(Expr $default, InitializerExprContext $context): array
    {
        if (! $default instanceof Array_) {
            return $this->arrayNames($default, $context);
        }

        $names = [];

        foreach ($default->items as $item) {
            $values = $item->unpack ? $this->arrayNames($item->value, $context) : $this->constantNames($item->value, $context);

            foreach ($values as $value) {
                $names[] = $value;
            }
        }

        return $names;
    }

    /**
     * Get the constant names an array expression holds, each with that expression.
     *
     * @return list<array{string, Expr}>
     */
    private function arrayNames(Expr $expression, InitializerExprContext $context): array
    {
        $names = [];

        foreach ($this->initializerExprTypeResolver->getType($expression, $context)->getConstantArrays() as $array) {
            foreach ($array->getValueTypes() as $valueType) {
                foreach ($valueType->getConstantStrings() as $name) {
                    $names[] = [$name->getValue(), $expression];
                }
            }
        }

        return $names;
    }

    /**
     * Get the constant names an expression can be, each with that expression.
     *
     * @return list<array{string, Expr}>
     */
    private function constantNames(Expr $expression, InitializerExprContext $context): array
    {
        $names = [];

        foreach ($this->initializerExprTypeResolver->getType($expression, $context)->getConstantStrings() as $name) {
            $names[] = [$name->getValue(), $expression];
        }

        return $names;
    }
}
