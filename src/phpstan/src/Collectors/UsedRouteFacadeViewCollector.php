<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Collectors;

use Hypervel\Mcp\Response as McpResponse;
use Hypervel\PHPStan\Concerns\CollectsViewNames;
use Hypervel\Support\Facades\Response;
use Hypervel\Support\Facades\Route;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Type\ObjectType;

/** @implements Collector<StaticCall, list<string>> */
#[AutowiredService]
class UsedRouteFacadeViewCollector implements Collector
{
    use CollectsViewNames;

    /**
     * Get the node type the collector inspects.
     */
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    /**
     * Collect views used by routes and responses.
     *
     * @param StaticCall $node
     * @return null|list<string>
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $name = $node->name;

        if (! $name instanceof Identifier) {
            return null;
        }

        if ($name->toLowerString() !== 'view') {
            return null;
        }

        $class = $node->class;

        if (! $class instanceof Name) {
            return null;
        }

        $type = new ObjectType($scope->resolveName($class));

        return match (true) {
            (new ObjectType(Route::class))->isSuperTypeOf($type)->yes() => $this->getViewNames($node->getArg('view', 1)?->value, $scope),
            (new ObjectType(Response::class))->isSuperTypeOf($type)->yes() => $this->getViewNamesWithFallbacks($node->getArg('view', 0)?->value, $scope),
            (new ObjectType(McpResponse::class))->isSuperTypeOf($type)->yes() => $this->getViewNames($node->getArg('view', 0)?->value, $scope),
            default => null,
        };
    }
}
