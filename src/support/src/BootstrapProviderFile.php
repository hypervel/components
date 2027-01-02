<?php

declare(strict_types=1);

namespace Hypervel\Support;

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

use function in_array;
use function strtolower;

/** @internal */
final class BootstrapProviderFile
{
    /**
     * Only edit a literal list. Evaluating a conditional could make a local provider permanent.
     *
     * @param list<string> $remove
     */
    public static function edit(string $source, ?string $add, array $remove): ?string
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $original = $parser->parse($source);
        if (! $original) {
            return null;
        }

        $statements = (new NodeTraverser(new CloningVisitor, new NameResolver(null, ['replaceNodes' => false])))
            ->traverse($original);
        $return = null;
        foreach ($statements as $statement) {
            if ($statement instanceof Nop) {
                continue;
            }

            if ($return !== null) {
                return null;
            }

            if ($statement instanceof Return_) {
                $return = $statement;
            } elseif (! $statement instanceof Use_ && ! $statement instanceof GroupUse
                && ! ($statement instanceof Declare_ && $statement->stmts === null)) {
                return null;
            }
        }

        if (! $return?->expr instanceof Array_) {
            return null;
        }

        $changed = false;
        foreach ($return->expr->items as $index => $item) {
            $value = $item->value;
            if ($item->unpack || $item->key !== null || ! $value instanceof ClassConstFetch
                || ! $value->class instanceof Name || ! $value->name instanceof Identifier
                || strtolower($value->name->name) !== 'class') {
                return null;
            }

            $class = (string) $value->class->getAttribute('resolvedName');
            if ($class === $add) {
                $add = null;
            }

            if (in_array($class, $remove, true)) {
                unset($return->expr->items[$index]);
                $changed = true;
            }
        }

        if ($add !== null) {
            $return->expr->items[] = new ArrayItem(new ClassConstFetch(new FullyQualified($add), 'class'));
            $changed = true;
        }

        return $changed ? (new Standard)->printFormatPreserving($statements, $original, $parser->getTokens()) : $source;
    }
}
