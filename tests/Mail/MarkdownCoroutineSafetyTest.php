<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mail;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Mail\Factory as MailFactory;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Contracts\View\Factory as ViewFactoryContract;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Mail\Mailable;
use Hypervel\Mail\Markdown;
use Hypervel\Notifications\Channels\MailChannel;
use Hypervel\Notifications\Messages\MailMessage as NotificationMailMessage;
use Hypervel\Support\EncodedHtmlString;
use Hypervel\Support\HtmlString;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Engines\CompilerEngine;
use Hypervel\View\Engines\EngineResolver;
use Hypervel\View\Engines\FileEngine;
use Hypervel\View\Engines\PhpEngine;
use Hypervel\View\Factory as ViewFactory;
use Hypervel\View\FileViewFinder;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function call_user_func;
use function Hypervel\Coroutine\parallel;
use function is_null;
use function str_starts_with;
use function usleep;

class MarkdownCoroutineSafetyTest extends TestCase
{
    use VerifiesDoubles;

    protected Filesystem $filesystem;

    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('MarkdownCoroutineSafetyTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        $this->filesystem->makeDirectory($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testRenderDoesNotClearBootEncoder(): void
    {
        EncodedHtmlString::encodeUsing(fn ($value) => "boot:{$value}");

        $markdown = new Markdown(new MarkdownTestViewFactory(
            fn () => (new EncodedHtmlString('rendered'))->toHtml()
        ));

        $this->assertSame('boot:rendered', $markdown->render('view', inliner: new MarkdownPassthroughInliner)->toHtml());
        $this->assertSame('boot:after', (new EncodedHtmlString('after'))->toHtml());
    }

    public function testEncodedParseDoesNotClearBootEncoder(): void
    {
        EncodedHtmlString::encodeUsing(fn ($value) => "boot:{$value}");

        $html = Markdown::parse(new EncodedHtmlString('Visit <span>https://hypervel.org/docs</span>'), encoded: true);

        $this->assertStringContainsString('Visit &lt;span&gt;https://hypervel.org/docs&lt;/span&gt;', $html->toHtml());
        $this->assertSame('boot:after', (new EncodedHtmlString('after'))->toHtml());
    }

    public function testSecuredRenderEncodingIsIsolatedBetweenCoroutines(): void
    {
        Markdown::withSecuredEncoding();

        $results = parallel([
            'a' => fn () => $this->renderEncodingProbe(),
            'b' => fn () => $this->renderEncodingProbe(),
        ]);

        $this->assertSame('scoped:scoped', $results['a']);
        $this->assertSame('scoped:scoped', $results['b']);
    }

    public function testRenderUsesPerCallThemeWithoutMutatingDefaultTheme(): void
    {
        $markdown = new Markdown(new MarkdownTestViewFactory(
            fn () => 'content',
            fn (string $view) => $view
        ));
        $markdown->theme('default-a');

        $this->assertSame('content|theme:mail::themes.theme-b', $markdown->render(
            'view',
            inliner: new MarkdownPassthroughInliner,
            theme: 'theme-b'
        )->toHtml());
        $this->assertSame('default-a', $markdown->getTheme());
    }

    public function testRenderDoesNotFlushUnrelatedFinderCache(): void
    {
        $factory = new MarkdownTestViewFactory(fn () => 'content');
        $factory->cacheView('unrelated', '/cached/unrelated.php');

        $markdown = new Markdown($factory);

        $markdown->render('view', inliner: new MarkdownPassthroughInliner);

        $this->assertSame('/cached/unrelated.php', $factory->cachedView('unrelated'));
    }

    public function testRenderAndRenderTextUseIsolatedMailNamespaces(): void
    {
        $markdown = new Markdown($this->makeRealViewFactory(), [
            'paths' => [$this->markdownComponentsPath()],
        ]);

        $results = parallel([
            'html' => fn () => $markdown->render('mail::probe', inliner: new MarkdownPassthroughInliner)->toHtml(),
            'text' => fn () => $markdown->renderText('mail::probe')->toHtml(),
        ]);

        $this->assertStringContainsString('html-start', $results['html']);
        $this->assertStringContainsString('html-end', $results['html']);
        $this->assertStringNotContainsString('text-start', $results['html']);
        $this->assertStringContainsString('text-start', $results['text']);
        $this->assertStringContainsString('text-end', $results['text']);
        $this->assertStringNotContainsString('html-start', $results['text']);
    }

    public function testMailComponentTagsResolveThroughClonedFactory(): void
    {
        $markdown = new Markdown($this->makeRealViewFactory(), [
            'paths' => [$this->markdownComponentsPath()],
        ]);

        $result = $markdown->render('component-tag', inliner: new MarkdownPassthroughInliner)->toHtml();

        $this->assertStringContainsString('html-layout', $result);
        $this->assertStringContainsString('Component Body', $result);
    }

    public function testNestedMarkdownRenderRestoresOuterEchoFormat(): void
    {
        $compiler = new BladeCompiler($this->filesystem, $this->tempDir . '/views', shouldCache: false);
        $inner = new Markdown(new MarkdownTestViewFactory(
            fn () => 'inner',
            bladeCompiler: $compiler
        ));
        $compiled = [];
        $outer = new Markdown(new MarkdownTestViewFactory(
            function () use ($compiler, $inner, &$compiled): string {
                $compiled[] = $compiler->compileString('{{ $value }}');
                $inner->render('inner', inliner: new MarkdownPassthroughInliner);
                $compiled[] = $compiler->compileString('{{ $value }}');

                return 'outer';
            },
            bladeCompiler: $compiler
        ));

        $outer->render('outer', inliner: new MarkdownPassthroughInliner);

        $this->assertSame([
            '<?php echo new \Hypervel\Support\EncodedHtmlString($value); ?>',
            '<?php echo new \Hypervel\Support\EncodedHtmlString($value); ?>',
        ], $compiled);
        $this->assertSame('<?php echo e($value); ?>', $compiler->compileString('{{ $value }}'));
    }

    public function testConcurrentMailablesUseTheirOwnThemes(): void
    {
        $markdown = $this->swapThemeProbeMarkdownIntoContainer();

        $results = parallel([
            'a' => fn () => (new ThemeProbeMailable('theme-a'))->renderProbe(),
            'b' => fn () => (new ThemeProbeMailable('theme-b'))->renderProbe(),
        ]);

        $this->assertSame('theme-a:theme-a', $results['a']);
        $this->assertSame('theme-b:theme-b', $results['b']);
        $this->assertSame('default', $markdown->getTheme());
    }

    public function testMailMessageRenderUsesThemeWithoutMutatingMarkdownSingleton(): void
    {
        $markdown = $this->swapThemeProbeMarkdownIntoContainer();

        $message = (new NotificationMailMessage)->theme('theme-a');

        $this->assertSame('theme-a:theme-a', $message->render());
        $this->assertSame('default', $markdown->getTheme());
    }

    public function testMailChannelUsesNotificationThemeWithoutMutatingMarkdownSingleton(): void
    {
        $markdown = $this->swapThemeProbeMarkdownIntoContainer();
        $channel = new ThemeProbeMailChannel(Double::for(MailFactory::class)->strict(), $markdown);
        $message = (new NotificationMailMessage)->theme('theme-a');

        $this->assertSame('theme-a:theme-a', $channel->renderHtml($message));
        $this->assertSame('default', $markdown->getTheme());
    }

    protected function swapThemeProbeMarkdownIntoContainer(): ThemeProbeMarkdown
    {
        $container = new Container;
        $markdown = new ThemeProbeMarkdown;

        $container->instance('config', new Repository([
            'mail' => [
                'markdown' => [
                    'theme' => 'default',
                ],
            ],
        ]));
        $container->instance(Markdown::class, $markdown);

        Container::setInstance($container);

        return $markdown;
    }

    protected function renderEncodingProbe(): string
    {
        $markdown = new Markdown(new MarkdownTestViewFactory(function () {
            $before = $this->encodingMarker();
            usleep(5000);

            return $before . ':' . $this->encodingMarker();
        }));

        return $markdown->render('view', inliner: new MarkdownPassthroughInliner)->toHtml();
    }

    protected function encodingMarker(): string
    {
        return (new EncodedHtmlString('['))->toHtml() !== '['
            ? 'scoped'
            : 'default';
    }

    protected function makeRealViewFactory(): ViewFactory
    {
        $container = new Container;
        $filesystem = $this->filesystem;
        $resolver = new EngineResolver;
        $application = Double::for(ApplicationContract::class, override: true)->strict();
        $compiledPath = $this->tempDir . '/views';
        $bladeCompiler = new BladeCompiler($filesystem, $compiledPath, shouldCache: false);

        $application->allows('getNamespace')->returns('App\\');
        $filesystem->ensureDirectoryExists($compiledPath);

        $resolver->register('blade', fn () => new CompilerEngine($bladeCompiler, $filesystem));
        $resolver->register('file', fn () => new FileEngine($filesystem));
        $resolver->register('php', fn () => new PhpEngine($filesystem));

        $factory = new ViewFactory(
            $resolver,
            new FileViewFinder($filesystem, [$this->markdownViewsPath()]),
            new Dispatcher($container)
        );

        $factory->setContainer($container);
        $container->instance(ApplicationContract::class, $application->instance());
        $container->instance(ViewFactory::class, $factory);
        $container->instance(ViewFactoryContract::class, $factory);
        Container::setInstance($container);

        return $factory;
    }

    protected function markdownViewsPath(): string
    {
        return __DIR__ . '/Fixtures/Markdown/views';
    }

    protected function markdownComponentsPath(): string
    {
        return __DIR__ . '/Fixtures/Markdown/components';
    }
}

class MarkdownTestViewFactory implements ViewFactoryContract
{
    protected array $cachedViews = [];

    protected BladeCompiler|MarkdownTestBladeCompiler $bladeCompiler;

    public function __construct(
        protected Closure $renderer,
        protected ?Closure $themeRenderer = null,
        BladeCompiler|MarkdownTestBladeCompiler|null $bladeCompiler = null
    ) {
        $this->bladeCompiler = $bladeCompiler ?? new MarkdownTestBladeCompiler;
    }

    public function exists(string $view): bool
    {
        return false;
    }

    public function file(string $path, Arrayable|array $data = [], array $mergeData = []): ViewContract
    {
        return $this->make($path, $data, $mergeData);
    }

    public function make(string $view, Arrayable|array $data = [], array $mergeData = []): ViewContract
    {
        if (str_starts_with($view, 'mail::themes.')) {
            return new MarkdownTestView(fn () => is_null($this->themeRenderer)
                ? ''
                : call_user_func($this->themeRenderer, $view));
        }

        return new MarkdownTestView($this->renderer);
    }

    public function first(array $views, Arrayable|array $data = [], array $mergeData = []): ViewContract
    {
        return $this->make($views[0], $data, $mergeData);
    }

    public function renderWhen(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string
    {
        return $condition ? $this->make($view, $data, $mergeData)->render() : '';
    }

    public function renderUnless(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string
    {
        return $this->renderWhen(! $condition, $view, $data, $mergeData);
    }

    public function renderEach(string $view, array $data, string $iterator, string $empty = 'raw|'): string
    {
        return '';
    }

    public function share(array|string $key, mixed $value = null): mixed
    {
        return null;
    }

    public function shared(string $key, mixed $default = null): mixed
    {
        return $default;
    }

    public function getShared(): array
    {
        return [];
    }

    public function composer(array|string $views, Closure|string $callback): array
    {
        return [];
    }

    public function composers(array $composers): array
    {
        return [];
    }

    public function creator(array|string $views, Closure|string $callback): array
    {
        return [];
    }

    public function addLocation(string $location): void
    {
    }

    public function prependLocation(string $location): void
    {
    }

    public function addNamespace(string $namespace, string|array $hints): static
    {
        return $this;
    }

    public function prependNamespace(string $namespace, string|array $hints): static
    {
        return $this;
    }

    public function replaceNamespace(string $namespace, string|array $hints): static
    {
        return $this;
    }

    public function addExtension(string $extension, string $engine, ?Closure $resolver = null): void
    {
    }

    public function flushFinderCache(): void
    {
        $this->cachedViews = [];
    }

    public function getEngineResolver(): MarkdownTestEngineResolver
    {
        return new MarkdownTestEngineResolver($this->bladeCompiler);
    }

    public function cacheView(string $name, string $path): void
    {
        $this->cachedViews[$name] = $path;
    }

    public function cachedView(string $name): ?string
    {
        return $this->cachedViews[$name] ?? null;
    }
}

class MarkdownTestEngineResolver
{
    public function __construct(protected BladeCompiler|MarkdownTestBladeCompiler $bladeCompiler)
    {
    }

    public function resolve(string $engine): MarkdownTestCompilerEngine
    {
        return new MarkdownTestCompilerEngine($this->bladeCompiler);
    }
}

class MarkdownTestCompilerEngine
{
    public function __construct(protected BladeCompiler|MarkdownTestBladeCompiler $bladeCompiler)
    {
    }

    public function getCompiler(): BladeCompiler|MarkdownTestBladeCompiler
    {
        return $this->bladeCompiler;
    }
}

class MarkdownTestBladeCompiler
{
    public function usingEchoFormat(string $format, callable $callback): string
    {
        return $callback();
    }
}

class MarkdownTestView implements ViewContract
{
    public function __construct(protected Closure $renderer)
    {
    }

    public function render(): string
    {
        return call_user_func($this->renderer);
    }

    public function name(): string
    {
        return 'view';
    }

    public function with(string|array $key, mixed $value = null): static
    {
        return $this;
    }

    public function withErrors(MessageProvider|array|string $provider, string $bag = 'default'): static
    {
        return $this;
    }

    public function fragment(string $fragment): HtmlString
    {
        return new HtmlString('');
    }

    public function fragments(?array $fragments = null): string
    {
        return '';
    }

    public function fragmentIf(bool $boolean, string $fragment): string|Htmlable
    {
        return $boolean ? $this->fragment($fragment) : $this->render();
    }

    public function fragmentsIf(bool $boolean, ?array $fragments = null): string
    {
        return $boolean ? $this->fragments($fragments) : $this->render();
    }

    public function getData(): array
    {
        return [];
    }

    /**
     * Get the data used to render the view.
     */
    public function gatherData(): array
    {
        return $this->getData();
    }

    public function getPath(): string
    {
        return __FILE__;
    }

    public function toHtml(): string
    {
        return $this->render();
    }

    public function __toString(): string
    {
        return $this->render();
    }
}

class MarkdownPassthroughInliner
{
    public function convert(string $html, string $css): string
    {
        return $css === '' ? $html : "{$html}|theme:{$css}";
    }
}

class ThemeProbeMarkdown extends Markdown
{
    public function __construct()
    {
    }

    public function render(string $view, array $data = [], mixed $inliner = null, ?string $theme = null): HtmlString
    {
        $before = $theme ?? $this->getTheme();
        usleep(5000);

        return new HtmlString($before . ':' . ($theme ?? $this->getTheme()));
    }

    public function renderText(string $view, array $data = []): HtmlString
    {
        return new HtmlString('text');
    }
}

class ThemeProbeMailable extends Mailable
{
    public ?string $markdown = 'message';

    public function __construct(string $theme)
    {
        $this->theme = $theme;
    }

    public function renderProbe(): string
    {
        return $this->buildMarkdownHtml([])([])->toHtml();
    }
}

class ThemeProbeMailChannel extends MailChannel
{
    public function renderHtml(NotificationMailMessage $message): string
    {
        return $this->buildMarkdownHtml($message)([])->toHtml();
    }
}
