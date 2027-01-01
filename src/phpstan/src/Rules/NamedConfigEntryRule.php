<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\PHPStan\Rules\Coroutine\WorkerStateHelper;
use Hypervel\Support\Facades\Config;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function array_any;
use function in_array;
use function strstr;

/** @implements Rule<CallLike> */
#[RegisteredRule(level: 0)]
final class NamedConfigEntryRule implements Rule
{
    private const array PREFIXES = [
        'database.connections.',
        'database.redis.',
        'cache.stores.',
        'auth.guards.',
        'auth.providers.',
        'auth.passwords.',
    ];

    public function __construct(private readonly WorkerStateHelper $helper)
    {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $key = $node->getArg('key', 0)?->value;
        if ($key === null || ! $this->usesDynamicName($key, $scope)) {
            return [];
        }

        $config = match (true) {
            $node instanceof FuncCall => $this->helper->isConfigFunction($node, $scope),
            $node instanceof MethodCall && $node->name instanceof Identifier => $this->helper->isConfigRepositoryType($scope->getType($node->var)),
            $node instanceof StaticCall && $node->class instanceof Name => $scope->resolveName($node->class) === Config::class,
            default => false,
        };

        return $config ? [RuleErrorBuilder::message('Read the configuration map and index it by the literal name. A dot in a name can select another entry.')
            ->identifier('hypervel.namedConfigEntry')->build()] : [];
    }

    private function usesDynamicName(Expr $key, Scope $scope): bool
    {
        if ($key instanceof Array_) {
            return array_any($key->items, fn ($item): bool => $item?->key !== null && $this->usesDynamicName($item->key, $scope));
        }

        while ($key instanceof Concat && $key->left instanceof Concat) {
            $key = $key->left;
        }

        $name = match (true) {
            $key instanceof InterpolatedString && $key->parts[0] instanceof InterpolatedStringPart
                && in_array($key->parts[0]->value, self::PREFIXES, true) => $key->parts[1] ?? null,
            $key instanceof Concat && $key->left instanceof String_ && in_array($key->left->value, self::PREFIXES, true) => $key->right,
            $key instanceof FuncCall && $key->name instanceof Name && $key->name->toLowerString() === 'sprintf'
                && ($format = $key->getArg('format', 0)?->value) instanceof String_
                && in_array(strstr($format->value, '%s', true), self::PREFIXES, true) => $key->getArg('values', 1)?->value,
            default => null,
        };

        return $name instanceof Expr && ! $scope->getType($name)->isConstantScalarValue()->yes();
    }
}
