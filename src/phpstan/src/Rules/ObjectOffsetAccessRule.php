<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use ArrayAccess;
use Hypervel\Testing\TestResponse;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeCombinator;

/** @implements Rule<ArrayDimFetch> */
#[RegisteredRule(level: 0)]
final class ObjectOffsetAccessRule implements Rule
{
    public function getNodeType(): string
    {
        return ArrayDimFetch::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $type = TypeCombinator::removeNull($scope->getType($node->var));
        if (! $type->isObject()->yes()) {
            return [];
        }

        $classes = $type->getObjectClassReflections();
        if ($classes === []) {
            return [];
        }

        foreach ($classes as $class) {
            if (! $class->is(TestResponse::class) || $class->is(ArrayAccess::class)) {
                return [];
            }
        }

        return [RuleErrorBuilder::message('Cannot use TestResponse as an array. Read the response with json() or viewData().')
            ->identifier('hypervel.objectOffsetAccess')->build()];
    }
}
