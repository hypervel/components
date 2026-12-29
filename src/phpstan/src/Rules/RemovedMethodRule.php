<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<FuncCall> */
#[RegisteredRule(level: 0)]
class RemovedMethodRule implements Rule
{
    private const array FUNCTIONS = [
        'object_get' => 'Read the property directly and use ?? for a default.',
        'optional' => 'Use ?-> for nullable objects, ?? for array keys or an explicit null check for callbacks.',
        'throw_if' => 'Use an if statement and throw the exception directly.',
        'throw_unless' => 'Negate the condition in an if statement and throw the exception directly.',
    ];

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Name) {
            return [];
        }

        $name = $node->name->toLowerString();
        $replacement = self::FUNCTIONS[$name] ?? null;

        if ($replacement === null || $this->reflectionProvider->hasFunction($node->name, $scope)) {
            return [];
        }

        return [RuleErrorBuilder::message("{$name}() was removed. {$replacement}")
            ->identifier('hypervel.removedMethod')->build()];
    }
}
