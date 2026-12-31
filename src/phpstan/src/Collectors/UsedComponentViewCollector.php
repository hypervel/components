<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Collectors;

use Hypervel\PHPStan\Concerns\CollectsViewNames;
use Hypervel\View\Component;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Type\ClosureType;

use function array_push;
use function strtolower;

/** @implements Collector<MethodReturnStatementsNode, list<string>> */
#[Conditional(attribute: new AutowiredService, if: '%checkUnusedViews%')]
final class UsedComponentViewCollector implements Collector
{
    use CollectsViewNames;

    public function getNodeType(): string
    {
        return MethodReturnStatementsNode::class;
    }

    /**
     * @param MethodReturnStatementsNode $node
     * @return null|list<string>
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        if (strtolower($node->getMethodReflection()->getName()) !== 'render' || ! $node->getClassReflection()->is(Component::class)) {
            return null;
        }

        $names = [];
        foreach ($node->getReturnStatements() as $statement) {
            $value = $statement->getReturnNode()->expr;
            if ($value === null) {
                continue;
            }

            foreach ($this->viewTypes($statement->getScope()->getType($value)) as $type) {
                array_push($names, ...$this->viewNamesFromType($type instanceof ClosureType ? $type->getReturnType() : $type));
            }
        }

        return $names ?: null;
    }
}
