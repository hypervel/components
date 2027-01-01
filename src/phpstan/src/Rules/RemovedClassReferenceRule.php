<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Names the replacement where a constant, including ::class, is read from a
 * removed class written with a qualified name.
 *
 * @implements Rule<ClassConstFetch>
 */
#[RegisteredRule(level: 0)]
final class RemovedClassReferenceRule implements Rule
{
    public function getNodeType(): string
    {
        return ClassConstFetch::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->class instanceof Name) {
            return [];
        }

        $removal = RemovedClassRule::removalOfQualifiedName($node->class, $scope);

        return $removal === null
            ? []
            : [RuleErrorBuilder::message($removal)->identifier('hypervel.removedClass')->build()];
    }
}
