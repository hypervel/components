<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static void aliasComponent(string $path, string|null $alias = null)
 * @method static void aliasInclude(string $path, string|null $alias = null)
 * @method static void anonymousComponentNamespace(string $directory, string|null $prefix = null)
 * @method static void anonymousComponentPath(string $path, string|null $prefix = null)
 * @method static mixed applyEchoHandler(mixed $value)
 * @method static void bindDirective(string $name, callable $handler)
 * @method static bool check(string $name, mixed ...$parameters)
 * @method static void compile(string|null $path = null)
 * @method static string compileClassComponentOpening(string $component, string $alias, string $data, string $hash)
 * @method static string compileEchos(string $value)
 * @method static string compileEndComponentClass()
 * @method static string compileEndOnce()
 * @method static string compileString(string $value)
 * @method static void component(string $alias, string|null $class = null, string $prefix = '')
 * @method static void componentNamespace(string $namespace, string $prefix)
 * @method static void components(array<array-key, string> $components, string $prefix = '')
 * @method static void directive(string $name, callable $handler, bool $bind = false)
 * @method static void extend(callable $compiler)
 * @method static array<string, string> getAnonymousComponentNamespaces()
 * @method static array<int, array{path: string, prefix: ?string, prefixHash: string}> getAnonymousComponentPaths()
 * @method static array<string, string> getClassComponentAliases()
 * @method static array<string, string> getClassComponentNamespaces()
 * @method static string getCompiledPath(string $path)
 * @method static array<string, callable> getCustomDirectives()
 * @method static array<int, callable> getExtensions()
 * @method static string getPath()
 * @method static void if(string $name, callable $callback)
 * @method static void include(string $path, string|null $alias = null)
 * @method static bool isExpired(string $path)
 * @method static string newComponentHash(string $component)
 * @method static void precompiler(callable $precompiler)
 * @method static \Hypervel\View\Compilers\BladeCompiler prepareStringsForCompilationUsing(callable $callback)
 * @method static string render(string $string, array<string, mixed> $data = [], bool $deleteCachedView = false)
 * @method static string renderComponent(\Hypervel\View\Component $component)
 * @method static mixed sanitizeComponentAttribute(mixed $value)
 * @method static void setEchoFormat(string $format)
 * @method static void setPath(string $path)
 * @method static void stringable(\Closure|string $class, callable|null $handler = null)
 * @method static string stripParentheses(string $expression)
 * @method static string usingEchoFormat(string $format, callable $callback)
 * @method static void withDoubleEncoding()
 * @method static void withoutComponentTags()
 * @method static void withoutDoubleEncoding()
 *
 * @see \Hypervel\View\Compilers\BladeCompiler
 */
class Blade extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'blade.compiler';
    }
}
