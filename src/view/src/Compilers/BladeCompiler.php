<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers;

use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Support\Traits\ReflectsClosures;
use Hypervel\View\Component;
use Hypervel\View\Engines\CompilerEngine;
use Hypervel\View\Factory;
use Hypervel\View\View;
use InvalidArgumentException;
use ParseError;
use RuntimeException;

use function array_last;
use function array_reverse;
use function bin2hex;
use function call_user_func;
use function count;
use function explode;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_numeric;
use function ltrim;
use function method_exists;
use function preg_last_error_msg;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function random_bytes;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function substr_replace;
use function token_get_all;
use function touch;
use function trim;
use function ucfirst;
use function unlink;

class BladeCompiler extends Compiler
{
    use Concerns\CompilesAuthorizations;
    use Concerns\CompilesClasses;
    use Concerns\CompilesComments;
    use Concerns\CompilesComponents;
    use Concerns\CompilesConditionals;
    use Concerns\CompilesContexts;
    use Concerns\CompilesEchos;
    use Concerns\CompilesErrors;
    use Concerns\CompilesFragments;
    use Concerns\CompilesHelpers;
    use Concerns\CompilesIncludes;
    use Concerns\CompilesInjections;
    use Concerns\CompilesJson;
    use Concerns\CompilesJs;
    use Concerns\CompilesLayouts;
    use Concerns\CompilesLoops;
    use Concerns\CompilesRawPhp;
    use Concerns\CompilesSessions;
    use Concerns\CompilesStacks;
    use Concerns\CompilesStyles;
    use Concerns\CompilesTranslations;
    use Concerns\CompilesUseStatements;
    use ReflectsClosures;

    public const string DEFAULT_ECHO_FORMAT = 'e(%s)';

    /**
     * Temporarily store the raw blocks found in the template.
     */
    protected const string RAW_BLOCKS_CONTEXT_KEY = '__view.raw_blocks';

    /**
     * Footer lines to be added to the template.
     */
    protected const string FOOTER_CONTEXT_KEY = '__view.footer';

    /**
     * The file currently being compiled.
     */
    protected const string PATH_CONTEXT_KEY = '__view.path';

    /**
     * The temporary echo format override for the current coroutine.
     */
    protected const string ECHO_FORMAT_CONTEXT_KEY = '__view.echo_format';

    /**
     * All of the registered extensions.
     *
     * @var list<callable>
     */
    protected array $extensions = [];

    /**
     * All custom "directive" handlers.
     *
     * @var array<string, callable>
     */
    protected array $customDirectives = [];

    /**
     * All custom "condition" handlers.
     *
     * @var array<string, callable>
     */
    protected array $conditions = [];

    /**
     * The registered string preparation callbacks.
     *
     * @var list<callable>
     */
    protected array $prepareStringsForCompilationUsing = [];

    /**
     * All of the registered precompilers.
     *
     * @var list<callable>
     */
    protected array $precompilers = [];

    /**
     * Intentionally unset until a path exists so getPath() fails fast.
     */
    protected string $path;

    /**
     * All of the available compiler functions.
     *
     * @var list<string>
     */
    protected array $compilers = [
        'Extensions',
        'Statements',
        'Echos',
    ];

    /**
     * Array of opening and closing tags for raw echos.
     *
     * @var array{string, string}
     */
    protected array $rawTags = ['{!!', '!!}'];

    /**
     * Array of opening and closing tags for regular echos.
     *
     * @var array{string, string}
     */
    protected array $contentTags = ['{{', '}}'];

    /**
     * Array of opening and closing tags for escaped echos.
     *
     * @var array{string, string}
     */
    protected array $escapedTags = ['{{{', '}}}'];

    /**
     * The "regular" / legacy echo string format.
     */
    protected string $echoFormat = self::DEFAULT_ECHO_FORMAT;

    /**
     * The array of anonymous component paths to search for components in.
     *
     * @var list<array{path: string, prefix: ?string, prefixHash: string}>
     */
    protected array $anonymousComponentPaths = [];

    /**
     * The array of anonymous component namespaces to autoload from.
     *
     * @var array<string, string>
     */
    protected array $anonymousComponentNamespaces = [];

    /**
     * The array of class component aliases and their class names.
     *
     * @var array<string, string>
     */
    protected array $classComponentAliases = [];

    /**
     * The array of class component namespaces to autoload from.
     *
     * @var array<string, string>
     */
    protected array $classComponentNamespaces = [];

    /**
     * Indicates if component tags should be compiled.
     */
    protected bool $compilesComponentTags = true;

    /**
     * The component tag compiler instance.
     */
    protected ?ComponentTagCompiler $componentTagCompiler = null;

    /**
     * Compile the view at the given path.
     */
    public function compile(?string $path = null): void
    {
        if ($path !== null) {
            $this->setPath($path);
        }

        try {
            $source = $this->files->get($this->getPath());
        } catch (FileNotFoundException $exception) {
            // Unlike upstream, a worker outlives "view:clear", which deletes the generated
            // sources of inline component templates the worker still holds view names for.
            $source = Component::restoreInlineViewSource($this->getPath()) ?? throw $exception;
        }

        $contents = $this->compileString($source);

        if ($this->getPath() !== '') {
            $contents = $this->appendFilePath($contents);
        }

        $this->ensureCompiledDirectoryExists(
            $compiledPath = $this->getCompiledPath($this->getPath())
        );

        if (! $this->files->exists($compiledPath)) {
            $this->files->replace($compiledPath, $contents);

            return;
        }

        $compiledHash = $this->files->hash($compiledPath, 'xxh128');

        if ($compiledHash !== hash('xxh128', $contents)) {
            $this->files->replace($compiledPath, $contents);

            return;
        }

        $sourceModified = $this->files->lastModified($this->getPath());
        $compiledModified = $this->files->lastModified($compiledPath);

        if ($compiledModified === false) {
            $this->files->replace($compiledPath, $contents);

            return;
        }

        if ($sourceModified !== false && $sourceModified >= $compiledModified) {
            touch($compiledPath, $sourceModified + 1);
        }
    }

    /**
     * Append the file path to the compiled string.
     */
    protected function appendFilePath(string $contents): string
    {
        $tokens = $this->getOpenAndClosingPhpTokens($contents);

        if ($tokens->isNotEmpty() && $tokens->last() !== T_CLOSE_TAG) {
            $contents .= ' ?>';
        }

        return $contents . "<?php /**PATH {$this->getPath()} ENDPATH**/ ?>";
    }

    /**
     * Get the open and closing PHP tag tokens from the given string.
     *
     * @return Collection<int, int>
     */
    protected function getOpenAndClosingPhpTokens(string $contents): Collection
    {
        $tokens = [];

        foreach (token_get_all($contents) as $token) {
            if ($token[0] === T_OPEN_TAG || $token[0] === T_OPEN_TAG_WITH_ECHO || $token[0] === T_CLOSE_TAG) {
                $tokens[] = $token[0];
            }
        }

        return new Collection($tokens);
    }

    /**
     * Get the path currently being compiled.
     */
    public function getPath(): string
    {
        return CoroutineContext::get(static::PATH_CONTEXT_KEY) ?? $this->path;
    }

    /**
     * Set the path currently being compiled.
     */
    public function setPath(string $path): void
    {
        CoroutineContext::set(static::PATH_CONTEXT_KEY, $path);
    }

    /**
     * Compile the given Blade template contents.
     */
    public function compileString(string $value): string
    {
        // Raw blocks are pass-owned; component hashes may be publicly seeded for this pass.
        CoroutineContext::setMany([
            static::LAST_SECTION_CONTEXT_KEY => '',
            static::FOOTER_CONTEXT_KEY => [],
            static::RAW_BLOCKS_CONTEXT_KEY => [],
        ]);

        try {
            $result = '';

            foreach ($this->prepareStringsForCompilationUsing as $callback) {
                $value = $callback($value);
            }

            $value = $this->storeUncompiledBlocks($value);

            // First we will compile the Blade component tags. This is a precompile style
            // step which compiles the component Blade tags into @component directives
            // that may be used by Blade. Then we should call any other precompilers.
            $value = $this->compileComponentTags(
                $this->compileComments($value)
            );

            foreach ($this->precompilers as $precompiler) {
                $value = $precompiler($value);
            }

            // Here we will loop through all of the tokens returned by the Zend lexer and
            // parse each one into the corresponding valid PHP. We will then have this
            // template as the correctly rendered PHP that can be rendered natively.
            foreach (token_get_all($value) as $token) {
                $result .= is_array($token) ? $this->parseToken($token) : $token;
            }

            if (CoroutineContext::get(static::RAW_BLOCKS_CONTEXT_KEY, []) !== []) {
                $result = $this->restoreRawContent($result);
            }

            // If there are any footer lines that need to get added to a template we will
            // add them here at the end of the template. This gets used mainly for the
            // template inheritance via the extends keyword that should be appended.
            if (CoroutineContext::get(static::FOOTER_CONTEXT_KEY, []) !== []) {
                $result = $this->addFooters($result);
            }

            if (! empty($this->echoHandlers)) {
                $result = $this->addBladeCompilerVariable($result);
            }

            return str_replace(
                ['##BEGIN-COMPONENT-CLASS##', '##END-COMPONENT-CLASS##'],
                '',
                $result
            );
        } finally {
            // Caught failures must not accumulate pass state in coroutine or process-global context.
            CoroutineContext::setMany([
                static::RAW_BLOCKS_CONTEXT_KEY => [],
                static::COMPONENT_HASH_STACK_CONTEXT_KEY => [],
            ]);
        }
    }

    /**
     * Evaluate and render a Blade string to HTML.
     *
     * @param array<string, mixed> $data
     */
    public static function render(string $string, array $data = [], bool $deleteCachedView = false): string
    {
        $container = Container::getInstance();
        $factory = $container->make(ViewFactory::class);

        // Each deletable render owns its source file, so deleting it cannot break another render of the same
        // template. Factory implementations without temporary views keep the named render below.
        if ($deleteCachedView && $factory instanceof Factory) {
            $hash = hash('xxh128', $string);
            $directory = $container->make('config')->string('view.compiled');
            $path = $directory . '/' . $hash . '-' . bin2hex(random_bytes(8)) . '.blade.php';
            $files = $container->make(Filesystem::class);
            $view = null;

            $files->ensureDirectoryExists($directory);

            try {
                $files->put($path, $string);
                $view = $factory->makeFromTemporaryFile('__components::' . $hash, $path, $data);

                return $view->render();
            } finally {
                @unlink($path);

                if ($view instanceof View && ($engine = $view->getEngine()) instanceof CompilerEngine) {
                    $compiler = $engine->getCompiler();

                    @unlink($compiler->getCompiledPath($path));

                    // Each temporary path is used once, so a remembered one would never be read again.
                    if ($compiler instanceof Compiler) {
                        $compiler->forgetCompiledPath($path);
                    }
                }
            }
        }

        $component = new class($string) extends Component {
            /**
             * Create a new inline Blade component instance.
             */
            public function __construct(protected string $template)
            {
            }

            /**
             * Get the inline Blade source.
             */
            public function render(): string
            {
                return $this->template;
            }

            /**
             * Resolve the inline Blade source to its temporary view.
             *
             * Blade::render() receives raw source, so a literal template that
             * matches a view name must not resolve to that application view.
             */
            public function resolveView(): string
            {
                return self::$bladeViewCache[self::bladeViewCacheKey($this->template)]
                    ??= $this->createBladeViewFromString($this->factory(), $this->template);
            }
        };

        // @phpstan-ignore argument.type (the component's view was just created from its string)
        $view = $factory->make($component->resolveView(), $data);

        return tap($view->render(), function () use ($component, $string, $view, $deleteCachedView) {
            if ($deleteCachedView) {
                @unlink($view->getPath());

                // Other view caches remain valid because this source is republished at the same content-addressed path.
                $component::forgetBladeView($string);
            }
        });
    }

    /**
     * Render a component instance to HTML.
     */
    public static function renderComponent(Component $component): string
    {
        $data = $component->data();

        $view = value($component->resolveView(), $data);

        if ($view instanceof ViewContract) {
            return $view->with($data)->render();
        }
        if ($view instanceof Htmlable) {
            return $view->toHtml();
        }
        return Container::getInstance()
            ->make(ViewFactory::class)
            ->make($view, $data)
            ->render();
    }

    /**
     * Store the blocks that do not receive compilation.
     */
    protected function storeUncompiledBlocks(string $value): string
    {
        if (str_contains($value, '@verbatim')) {
            $value = $this->storeVerbatimBlocks($value);
        }

        if (str_contains($value, '@php')) {
            $value = $this->storePhpBlocks($value);
        }

        return $value;
    }

    /**
     * Store the verbatim blocks and replace them with a temporary placeholder.
     */
    protected function storeVerbatimBlocks(string $value): string
    {
        return preg_replace_callback('/(?<!@)@verbatim(\s*)(.*?)@endverbatim/s', function ($matches) {
            return $matches[1] . $this->storeRawBlock($matches[2]);
        }, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Store the PHP blocks and replace them with a temporary placeholder.
     */
    protected function storePhpBlocks(string $value): string
    {
        return preg_replace_callback('/(?<!@)@php(.*?)@endphp/s', function ($matches) {
            return $this->storeRawBlock("<?php{$matches[1]}?>");
        }, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Store a raw block and return a unique raw placeholder.
     */
    protected function storeRawBlock(string $value): string
    {
        return $this->getRawPlaceholder(
            $this->pushRawBlock($value) - 1
        );
    }

    /**
     * Temporarily store the raw block found in the template.
     *
     * @return int the number of raw blocks in the stack after pushing the new one
     */
    protected function pushRawBlock(string $value): int
    {
        $stack = CoroutineContext::get(static::RAW_BLOCKS_CONTEXT_KEY, []);
        $stack[] = $value;
        CoroutineContext::set(static::RAW_BLOCKS_CONTEXT_KEY, $stack);

        return count($stack);
    }

    /**
     * Compile the component tags.
     */
    protected function compileComponentTags(string $value): string
    {
        if (! $this->compilesComponentTags) {
            return $value;
        }

        return $this->getComponentTagCompiler()->compile($value);
    }

    /**
     * Get the component tag compiler.
     */
    protected function getComponentTagCompiler(): ComponentTagCompiler
    {
        if ($this->componentTagCompiler !== null) {
            return $this->componentTagCompiler;
        }

        return $this->componentTagCompiler = new ComponentTagCompiler(
            $this->classComponentAliases,
            $this->classComponentNamespaces,
            $this
        );
    }

    /**
     * Replace the raw placeholders with the original code stored in the raw blocks.
     */
    protected function restoreRawContent(string $result): string
    {
        $rawBlocks = CoroutineContext::get(static::RAW_BLOCKS_CONTEXT_KEY, []);

        $result = preg_replace_callback('/' . $this->getRawPlaceholder('(\d+)') . '/', function ($matches) use ($rawBlocks) {
            return $rawBlocks[$matches[1]];
        }, $result) ?? throw new RuntimeException(preg_last_error_msg());

        CoroutineContext::set(static::RAW_BLOCKS_CONTEXT_KEY, []);

        return $result;
    }

    /**
     * Get a placeholder to temporarily mark the position of raw blocks.
     */
    protected function getRawPlaceholder(int|string $replace): string
    {
        return str_replace('#', (string) $replace, '@__raw_block_#__@');
    }

    /**
     * Add the stored footers onto the given content.
     */
    protected function addFooters(string $result): string
    {
        $footers = CoroutineContext::get(static::FOOTER_CONTEXT_KEY, []);

        return ltrim($result, "\n")
                . "\n" . implode("\n", array_reverse($footers));
    }

    /**
     * Push a footer onto the stack.
     */
    protected function pushFooter(string $footer): void
    {
        $footers = CoroutineContext::get(static::FOOTER_CONTEXT_KEY, []);
        $footers[] = $footer;
        CoroutineContext::set(static::FOOTER_CONTEXT_KEY, $footers);
    }

    /**
     * Parse the tokens from the template.
     *
     * @param array{int, string, int} $token
     */
    protected function parseToken(array $token): string
    {
        [$id, $content] = $token;

        if ($id === T_INLINE_HTML) {
            foreach ($this->compilers as $type) {
                $content = $this->{"compile{$type}"}($content);
            }
        }

        return $content;
    }

    /**
     * Execute the user defined extensions.
     */
    protected function compileExtensions(string $value): string
    {
        foreach ($this->extensions as $compiler) {
            $value = $compiler($value, $this);
        }

        return $value;
    }

    /**
     * Compile Blade statements that start with "@".
     */
    protected function compileStatements(string $template): string
    {
        preg_match_all('/\B@(@?\w+(?:::\w+)?)([ \t]*)(\( ( [\S\s]*? ) \))?/x', $template, $matches);

        $offset = 0;

        for ($i = 0; isset($matches[0][$i]); ++$i) {
            $match = [
                $matches[0][$i],
                $matches[1][$i],
                $matches[2][$i],
                $matches[3][$i] ?: null,
                $matches[4][$i] ?: null,
            ];

            // Here we check to see if we have properly found the closing parenthesis by
            // regex pattern or not, and will recursively continue on to the next ")"
            // then check again until the tokenizer confirms we find the right one.
            while (isset($match[4])
                   && Str::endsWith($match[0], ')')
                   && ! $this->hasEvenNumberOfParentheses($match[0])) {
                if (($after = Str::after($template, $match[0])) === $template) {
                    break;
                }

                $rest = Str::before($after, ')');

                if (isset($matches[0][$i + 1]) && Str::contains($rest . ')', $matches[0][$i + 1])) {
                    unset($matches[0][$i + 1]);
                    ++$i;
                }

                $match[0] = $match[0] . $rest . ')';
                $match[3] = $match[3] . $rest . ')';
                $match[4] = $match[4] . $rest;
            }

            [$template, $offset] = $this->replaceFirstStatement(
                $match[0],
                $this->compileStatement($match),
                $template,
                $offset
            );
        }

        return $template;
    }

    /**
     * Replace the first match for a statement compilation operation.
     *
     * @return array{string, int}
     */
    protected function replaceFirstStatement(string $search, string $replace, string $subject, int $offset): array
    {
        if ($search === '') {
            return [$subject, 0];
        }

        $position = strpos($subject, $search, $offset);

        if ($position !== false) {
            return [
                substr_replace($subject, $replace, $position, strlen($search)),
                $position + strlen($replace),
            ];
        }

        return [$subject, 0];
    }

    /**
     * Determine if the given expression has the same number of opening and closing parentheses.
     */
    protected function hasEvenNumberOfParentheses(string $expression): bool
    {
        try {
            $tokens = token_get_all('<?php ' . $expression);
        } catch (ParseError) {
            // Xdebug can make token_get_all throw for incomplete expressions.
            return false;
        }

        if (array_last($tokens) !== ')') {
            return false;
        }

        $opening = 0;
        $closing = 0;

        foreach ($tokens as $token) {
            if ($token === ')') {
                ++$closing;
            } elseif ($token === '(') {
                ++$opening;
            }
        }

        return $opening === $closing;
    }

    /**
     * Compile a single Blade @ statement.
     *
     * @param array{string, string, string, ?string, ?string} $match
     */
    protected function compileStatement(array $match): string
    {
        if (str_contains($match[1], '@')) {
            $match[0] = isset($match[3]) ? $match[1] . $match[3] : $match[1];
        } elseif (isset($this->customDirectives[$match[1]])) {
            $match[0] = $this->callCustomDirective($match[1], Arr::get($match, 3));
        } elseif (method_exists($this, $method = 'compile' . ucfirst($match[1]))) {
            $match[0] = $this->{$method}(Arr::get($match, 3));
        } else {
            return $match[0];
        }

        return isset($match[3]) ? $match[0] : $match[0] . $match[2];
    }

    /**
     * Call the given directive with the given value.
     */
    protected function callCustomDirective(string $name, ?string $value): string
    {
        $value ??= '';

        if (str_starts_with($value, '(') && str_ends_with($value, ')')) {
            $value = Str::substr($value, 1, -1);
        }

        return call_user_func($this->customDirectives[$name], trim($value));
    }

    /**
     * Strip the parentheses from the given expression.
     */
    public function stripParentheses(string $expression): string
    {
        if (Str::startsWith($expression, '(')) {
            $expression = substr($expression, 1, -1);
        }

        return $expression;
    }

    /**
     * Split an expression at top-level commas.
     *
     * @return list<string>
     */
    protected function splitTopLevel(string $expression, int $limit): array
    {
        $expression = $this->stripParentheses($expression);

        if (! str_contains($expression, ',')) {
            return [$expression];
        }

        try {
            $tokens = token_get_all('<?php ' . $expression);
        } catch (ParseError) {
            return [$expression];
        }

        $segments = [];
        $segment = '';
        $depth = 0;

        foreach ($tokens as $token) {
            if (is_array($token)) {
                if ($token[0] === T_OPEN_TAG) {
                    continue;
                }

                if (in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true)) {
                    ++$depth;
                }

                $segment .= $token[1];

                continue;
            }

            if (in_array($token, ['(', '[', '{'], true)) {
                ++$depth;
            } elseif (in_array($token, [')', ']', '}'], true)) {
                --$depth;
            } elseif ($token === ',' && $depth === 0 && count($segments) < $limit - 1) {
                $segments[] = $segment;
                $segment = '';

                continue;
            }

            $segment .= $token;
        }

        $segments[] = $segment;

        return $segments;
    }

    /**
     * Register a custom Blade compiler.
     *
     * The compiler persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function extend(callable $compiler): void
    {
        $this->extensions[] = $compiler;
    }

    /**
     * Get the extensions used by the compiler.
     *
     * @return list<callable>
     */
    public function getExtensions(): array
    {
        return $this->extensions;
    }

    /**
     * Register an "if" statement directive.
     *
     * The condition and its generated directives persist on the singleton
     * BladeCompiler for the worker lifetime and apply to every subsequent
     * template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function if(string $name, callable $callback): void
    {
        $this->conditions[$name] = $callback;

        $this->directive($name, function ($expression) use ($name) {
            return $expression !== ''
                ? "<?php if (\\Hypervel\\Support\\Facades\\Blade::check('{$name}', {$expression})): ?>"
                : "<?php if (\\Hypervel\\Support\\Facades\\Blade::check('{$name}')): ?>";
        });

        $this->directive('unless' . $name, function ($expression) use ($name) {
            return $expression !== ''
                ? "<?php if (! \\Hypervel\\Support\\Facades\\Blade::check('{$name}', {$expression})): ?>"
                : "<?php if (! \\Hypervel\\Support\\Facades\\Blade::check('{$name}')): ?>";
        });

        $this->directive('else' . $name, function ($expression) use ($name) {
            return $expression !== ''
                ? "<?php elseif (\\Hypervel\\Support\\Facades\\Blade::check('{$name}', {$expression})): ?>"
                : "<?php elseif (\\Hypervel\\Support\\Facades\\Blade::check('{$name}')): ?>";
        });

        $this->directive('end' . $name, function () {
            return '<?php endif; ?>';
        });
    }

    /**
     * Check the result of a condition.
     */
    public function check(string $name, mixed ...$parameters): bool
    {
        return call_user_func($this->conditions[$name], ...$parameters);
    }

    /**
     * Register a class-based component alias directive.
     *
     * The alias persists in the singleton BladeCompiler's class component
     * aliases for the worker lifetime and applies to every subsequent template
     * compilation.
     */
    #[BootOnly(whenShared: true)]
    public function component(string $alias, ?string $class = null, string $prefix = ''): void
    {
        // Alias-first only — Laravel's class-first swap is intentionally not ported.
        if (is_null($class)) {
            $class = $alias;
            $alias = str_contains($class, '\View\Components\\')
                ? (new Stringable($class))->after('\View\Components\\')->explode('\\')
                    ->map(fn ($segment) => Str::kebab($segment))
                    ->implode(':')
                : Str::kebab(class_basename($class));
        }

        if (! empty($prefix)) {
            $alias = $prefix . '-' . $alias;
        }

        if (($this->classComponentAliases[$alias] ?? null) !== $class) {
            $this->classComponentAliases[$alias] = $class;
            $this->componentTagCompiler = null;
        }
    }

    /**
     * Register an array of class-based components.
     *
     * Delegates to component() per entry; all aliases persist on the singleton
     * BladeCompiler for the worker lifetime.
     *
     * @param array<array-key, string> $components
     */
    #[BootOnly(whenShared: true)]
    public function components(array $components, string $prefix = ''): void
    {
        foreach ($components as $key => $value) {
            if (is_numeric($key)) {
                $this->component($value, null, $prefix);
            } else {
                $this->component($key, $value, $prefix);
            }
        }
    }

    /**
     * Get the registered class component aliases.
     *
     * @return array<string, string>
     */
    public function getClassComponentAliases(): array
    {
        return $this->classComponentAliases;
    }

    /**
     * Register a new anonymous component path.
     *
     * The path persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation. Also
     * registers a namespace on the singleton ViewFactory.
     */
    #[BootOnly]
    public function anonymousComponentPath(string $path, ?string $prefix = null): void
    {
        $prefixHash = hash('xxh128', $prefix ?: $path);

        $this->anonymousComponentPaths[] = [
            'path' => $path,
            'prefix' => $prefix,
            'prefixHash' => $prefixHash,
        ];

        Container::getInstance()
            ->make(ViewFactory::class)
            ->addNamespace($prefixHash, $path);
    }

    /**
     * Register an anonymous component namespace.
     *
     * The namespace persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function anonymousComponentNamespace(string $directory, ?string $prefix = null): void
    {
        $prefix ??= $directory;

        $this->anonymousComponentNamespaces[$prefix] = (new Stringable($directory))
            ->replace('/', '.')
            ->trim('. ')
            ->toString();
    }

    /**
     * Register a class-based component namespace.
     *
     * The namespace persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function componentNamespace(string $namespace, string $prefix): void
    {
        if (($this->classComponentNamespaces[$prefix] ?? null) !== $namespace) {
            $this->classComponentNamespaces[$prefix] = $namespace;
            $this->componentTagCompiler = null;
        }
    }

    /**
     * Get the registered anonymous component paths.
     *
     * @return list<array{path: string, prefix: ?string, prefixHash: string}>
     */
    public function getAnonymousComponentPaths(): array
    {
        return $this->anonymousComponentPaths;
    }

    /**
     * Get the registered anonymous component namespaces.
     *
     * @return array<string, string>
     */
    public function getAnonymousComponentNamespaces(): array
    {
        return $this->anonymousComponentNamespaces;
    }

    /**
     * Get the registered class component namespaces.
     *
     * @return array<string, string>
     */
    public function getClassComponentNamespaces(): array
    {
        return $this->classComponentNamespaces;
    }

    /**
     * Register a component alias directive.
     *
     * Registers a directive on the singleton BladeCompiler for the worker lifetime.
     */
    #[BootOnly(whenShared: true)]
    public function aliasComponent(string $path, ?string $alias = null): void
    {
        $alias = $alias ?: array_last(explode('.', $path));

        $this->directive($alias, function ($expression) use ($path) {
            return $expression
                ? "<?php \$__env->startComponent('{$path}', {$expression}); ?>"
                : "<?php \$__env->startComponent('{$path}'); ?>";
        });

        $this->directive('end' . $alias, function ($expression) {
            return '<?php echo $__env->renderComponent(); ?>';
        });
    }

    /**
     * Register an include alias directive.
     *
     * Registers a directive on the singleton BladeCompiler for the worker lifetime.
     */
    #[BootOnly(whenShared: true)]
    public function include(string $path, ?string $alias = null): void
    {
        $this->aliasInclude($path, $alias);
    }

    /**
     * Register an include alias directive.
     *
     * Registers a directive on the singleton BladeCompiler for the worker lifetime.
     */
    #[BootOnly(whenShared: true)]
    public function aliasInclude(string $path, ?string $alias = null): void
    {
        $alias = $alias ?: array_last(explode('.', $path));

        $this->directive($alias, function ($expression) use ($path) {
            $expression = $this->stripParentheses($expression) ?: '[]';

            return "<?php echo \$__env->make('{$path}', {$expression}, array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>";
        });
    }

    /**
     * Register a handler for custom directives, binding the handler to the compiler.
     *
     * Delegates to directive() with bind=true; the handler persists on the
     * singleton BladeCompiler for the worker lifetime.
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenShared: true)]
    public function bindDirective(string $name, callable $handler): void
    {
        $this->directive($name, $handler, bind: true);
    }

    /**
     * Register a handler for custom directives.
     *
     * The handler persists in the singleton BladeCompiler's
     * customDirectives array for the worker lifetime and applies to every
     * subsequent template compilation.
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenShared: true)]
    public function directive(string $name, callable $handler, bool $bind = false): void
    {
        if (! preg_match('/^\w+(?:::\w+)?$/x', $name)) {
            throw new InvalidArgumentException("The directive name [{$name}] is not valid. Directive names must only contain alphanumeric characters and underscores.");
        }

        // PHP warns when a valid directive cannot be rebound to the compiler.
        $this->customDirectives[$name] = $bind
            ? (@$handler(...)->bindTo($this, self::class) ?? $handler)
            : $handler;
    }

    /**
     * Get the list of custom directives.
     *
     * @return array<string, callable>
     */
    public function getCustomDirectives(): array
    {
        return $this->customDirectives;
    }

    /**
     * Indicate that the following callable should be used to prepare strings for compilation.
     *
     * The callback persists on the singleton BladeCompiler for the worker
     * lifetime and runs on every subsequent template compilation.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function prepareStringsForCompilationUsing(callable $callback): static
    {
        $this->prepareStringsForCompilationUsing[] = $callback;

        return $this;
    }

    /**
     * Register a new precompiler.
     *
     * The precompiler persists on the singleton BladeCompiler for the worker
     * lifetime and runs on every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function precompiler(callable $precompiler): void
    {
        $this->precompilers[] = $precompiler;
    }

    /**
     * Get the path to the compiled version of a view.
     */
    public function getCompiledPath(string $path): string
    {
        $compiled = parent::getCompiledPath($path);
        $echoFormat = $this->getEchoFormat();

        // Non-default echo formats need their own compiled file so cached views are not reused...
        if ($echoFormat === self::DEFAULT_ECHO_FORMAT) {
            return $compiled;
        }

        return Str::beforeLast($compiled, '.') . '_' . hash('xxh128', $echoFormat) . '.' . $this->compiledExtension;
    }

    /**
     * Execute the given callback using a custom echo format.
     */
    public function usingEchoFormat(string $format, callable $callback): string
    {
        $previous = CoroutineContext::get(static::ECHO_FORMAT_CONTEXT_KEY);

        CoroutineContext::set(static::ECHO_FORMAT_CONTEXT_KEY, $format);

        try {
            return call_user_func($callback);
        } finally {
            if ($previous !== null) {
                CoroutineContext::set(static::ECHO_FORMAT_CONTEXT_KEY, $previous);
            } else {
                CoroutineContext::forget(static::ECHO_FORMAT_CONTEXT_KEY);
            }
        }
    }

    /**
     * Set the echo format to be used by the compiler.
     *
     * The format persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function setEchoFormat(string $format): void
    {
        $this->echoFormat = $format;
    }

    /**
     * Get the echo format to be used by the compiler.
     */
    protected function getEchoFormat(): string
    {
        return CoroutineContext::get(static::ECHO_FORMAT_CONTEXT_KEY, $this->echoFormat);
    }

    /**
     * Set the "echo" format to double encode entities.
     *
     * The format persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function withDoubleEncoding(): void
    {
        $this->setEchoFormat('e(%s, true)');
    }

    /**
     * Set the "echo" format to not double encode entities.
     *
     * The format persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function withoutDoubleEncoding(): void
    {
        $this->setEchoFormat('e(%s, false)');
    }

    /**
     * Indicate that component tags should not be compiled.
     *
     * The setting persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent template compilation.
     */
    #[BootOnly(whenShared: true)]
    public function withoutComponentTags(): void
    {
        $this->compilesComponentTags = false;
    }
}
