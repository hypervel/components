<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ReturnTypes\ConsoleCommand;

use Hypervel\Console\Command;
use Hypervel\PHPStan\Internal\ConsoleApplicationHelper;
use Hypervel\PHPStan\Internal\ConsoleApplicationResolver;
use InvalidArgumentException;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function count;
use function in_array;

#[AutowiredService]
class OptionDynamicReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    /**
     * Create a new extension instance.
     */
    public function __construct(private ConsoleApplicationResolver $consoleApplicationResolver, private ConsoleApplicationHelper $consoleApplicationHelper)
    {
    }

    /**
     * Get the class whose method calls are typed.
     */
    public function getClass(): string
    {
        return Command::class;
    }

    /**
     * Determine whether the method reads command options.
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['option', 'options'], true)
            && $methodReflection->getDeclaringClass()->getName() === Command::class;
    }

    /**
     * Get the type of the requested command options.
     *
     * @param DependencyTracker&Scope $scope
     */
    public function getTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        Scope $scope,
    ): ?Type {
        // The receiving command can differ from the enclosing class.
        $commands = $this->consoleApplicationResolver->findCommandsForType($scope->getType($methodCall->var), $scope);

        if ($commands === []) {
            return null;
        }

        $args = $methodCall->getArgs();

        if ($args === []
            || $methodReflection->getName() === 'options'
            || (! $args[0]->unpack && $scope->getType($args[0]->value)->isNull()->yes())
        ) {
            return $this->consoleApplicationHelper->getOptions($commands, $scope);
        }

        $argStrings = $scope->getType($args[0]->value)->getConstantStrings();

        if (count($argStrings) === 0) {
            return null;
        }

        $defaultReturnType = ParametersAcceptorSelector::selectFromArgs($scope, $args, $methodReflection->getVariants())->getReturnType();

        $returnTypes = [];

        foreach ($argStrings as $argString) {
            $argName = $argString->getValue();

            $argTypes = [];

            foreach ($commands as $command) {
                try {
                    $definition = $command->getDefinition();

                    // Negations such as no-ansi have the original option's bool|null type.
                    $argument = $definition->getOption($definition->hasNegation($argName) ? $definition->negationToName($argName) : $argName);

                    $argTypes[] = $this->consoleApplicationHelper->getOptionType($scope, $argument);
                } catch (InvalidArgumentException) {
                    // noop
                }
            }

            // Use the default only after checking every command.
            $returnTypes[] = count($argTypes) > 0 ? TypeCombinator::union(...$argTypes) : $defaultReturnType;
        }

        return TypeCombinator::union(...$returnTypes);
    }
}
