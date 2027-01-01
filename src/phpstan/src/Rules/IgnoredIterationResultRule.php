<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Support\Enumerable;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/** @implements Rule<CallLike> */
#[RegisteredRule(level: 0)]
final class IgnoredIterationResultRule implements Rule
{
    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) || ! $node->name instanceof Identifier) {
            return [];
        }

        $method = $node->name->toLowerString();
        if ($method !== 'each' && $method !== 'eachspread') {
            return [];
        }

        $callback = $node->getArg('callback', 0)?->value;
        if (! $callback instanceof Closure && ! $callback instanceof ArrowFunction) {
            return [];
        }

        $receiver = TypeCombinator::removeNull($scope->getType($node->var));
        if (! (new ObjectType(Enumerable::class))->isSuperTypeOf($receiver)->yes()
            && ($method !== 'each' || ! (new ObjectType(StreamableAgentResponse::class))->isSuperTypeOf($receiver)->yes())) {
            return [];
        }

        $visitor = new class extends NodeVisitorAbstract {
            public ?int $line = null;

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof FunctionLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if ($node instanceof Return_ && $node->expr instanceof ConstFetch && $node->expr->name->toLowerString() === 'false') {
                    $this->line = $node->expr->getStartLine();
                    return NodeVisitor::STOP_TRAVERSAL;
                }

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($callback->getStmts());

        return $visitor->line === null ? [] : [
            RuleErrorBuilder::message("{$node->name}() ignores return values. Use foreach and break to stop iteration.")
                ->identifier('hypervel.ignoredIterationResult')->line($visitor->line)->build(),
        ];
    }
}
