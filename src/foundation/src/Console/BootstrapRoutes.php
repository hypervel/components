<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\ManuallyFailedException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RuntimeException;

use function array_filter;
use function array_last;
use function function_exists;
use function intval;
use function opcache_invalidate;

/** @internal */
final class BootstrapRoutes
{
    /** @param 'api'|'channels' $route */
    public static function register(Filesystem $files, string $path, string $route): void
    {
        $source = $files->get($path);
        $parser = (new ParserFactory)->createForHostVersion();
        $original = $parser->parse($source) ?? [];
        $statements = (new NodeTraverser(new CloningVisitor, new NameResolver(null, ['replaceNodes' => false])))
            ->traverse($original);
        $return = array_last(array_filter($statements, static fn (Node $statement): bool => ! $statement instanceof Nop));
        $call = $return instanceof Return_ ? $return->expr : null;
        $manual = "Unable to register {$route} routes. In [{$path}], use withRouting({$route}: __DIR__ . '/../routes/{$route}.php') with named arguments.";

        if (! $call instanceof MethodCall || ! $call->name instanceof Identifier || $call->name->name !== 'create') {
            throw new ManuallyFailedException($manual);
        }

        $routing = null;
        $broadcasting = false;
        while ($call instanceof MethodCall && $call->name instanceof Identifier) {
            if ($call->name->name === 'withRouting') {
                $routing = $call;
            } elseif ($call->name->name === 'withBroadcasting') {
                $broadcasting = true;
            }
            $call = $call->var;
        }

        if (! $call instanceof StaticCall || ! $call->class instanceof Name
            || (string) $call->class->getAttribute('resolvedName') !== Application::class
            || ! $call->name instanceof Identifier || $call->name->name !== 'configure') {
            throw new ManuallyFailedException($manual);
        }

        if ($route === 'channels' && $broadcasting) {
            return;
        }

        if ($routing === null) {
            throw new ManuallyFailedException($manual);
        }

        $options = [];
        foreach ($routing->args as $argument) {
            if (! $argument instanceof Arg || $argument->name === null) {
                throw new ManuallyFailedException($manual);
            }

            $options[$argument->name->name] = true;
        }

        if (isset($options[$route])) {
            return;
        }

        if ($route === 'api' && isset($options['using'])) {
            throw new ManuallyFailedException($manual . ' Move custom routing from using to then before adding api.');
        }

        $routing->args[] = new Arg(new Concat(new Dir, new String_("/../routes/{$route}.php")), name: new Identifier($route));
        $permissions = $files->chmod($path);
        if ($permissions === false) {
            throw new RuntimeException("Unable to determine permissions for [{$path}].");
        }

        $files->replace($path, (new Standard)->printFormatPreserving($statements, $original, $parser->getTokens()), intval($permissions, 8));

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }
}
