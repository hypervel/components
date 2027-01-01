<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Collectors;

use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Routing\ResponseFactory;
use Hypervel\Contracts\View\Factory;
use Hypervel\PHPStan\Concerns\CollectsViewNames;
use Hypervel\View\Component;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/** @implements Collector<MethodCall, list<string>> */
#[AutowiredService]
class UsedViewMakeCollector implements Collector
{
    use CollectsViewNames;

    /**
     * Get the node type the collector inspects.
     */
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * Collect views used by factories and route registrations.
     *
     * @param MethodCall $node
     * @return null|list<string>
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $name = $node->name;

        if (! $name instanceof Identifier) {
            return null;
        }

        $method = $name->toLowerString();

        if ($method !== 'view' && ! $this->isFactoryViewMethod($method)) {
            return null;
        }

        $type = $scope->getType($node->var);
        if ($type->isNull()->yes()) {
            return null;
        }

        $type = TypeCombinator::removeNull($type);

        if ($method === 'view') {
            return match (true) {
                (new ObjectType(Registrar::class))->isSuperTypeOf($type)->yes() => $this->getViewNames($node->getArg('view', 1)?->value, $scope),
                (new ObjectType(ResponseFactory::class))->isSuperTypeOf($type)->yes() => $this->getViewNamesWithFallbacks($node->getArg('view', 0)?->value, $scope),
                (new ObjectType(Component::class))->isSuperTypeOf($type)->yes() => $this->getViewNames($node->getArg('view', 0)?->value, $scope),
                default => null,
            };
        }

        if (! (new ObjectType(Factory::class))->isSuperTypeOf($type)->yes()) {
            return null;
        }

        return $this->getFactoryViewNames($method, $node, $scope);
    }
}
