<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\EncodedHtmlString;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Str;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use RuntimeException;
use Stringable;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

use function array_diff_key;
use function array_map;
use function array_merge;
use function array_unique;
use function html_entity_decode;
use function preg_last_error_msg;
use function preg_replace;
use function str_contains;
use function str_replace;
use function strtr;

class Markdown
{
    /**
     * References that keep interpolated punctuation out of Markdown and HTML syntax.
     *
     * Unlike Laravel, ampersands and quotes are encoded too, as the default encoder does, so secured
     * encoding never lets a value break out of an HTML attribute or turn literal entity text into a character.
     */
    protected const array ENCODED_CHARACTERS = [
        '\\' => '&#0000092;',
        '[' => '&#0000091;',
        ']' => '&#0000093;',
        '<' => '&#0000060;',
        '>' => '&#0000062;',
        '&' => '&#0000038;',
        '"' => '&#0000034;',
        "'" => '&#0000039;',
    ];

    /**
     * Restore references left escaped in code or unchanged in raw HTML.
     *
     * Zero padding keeps ordinary entity examples and literal backslashes intact. Angle brackets,
     * ampersands and quotes remain escaped so restoration cannot introduce HTML tags, attributes or entities.
     */
    protected const array DECODED_CHARACTERS = [
        '&amp;#0000092;' => '\\',
        '&amp;#0000091;' => '[',
        '&amp;#0000093;' => ']',
        '&amp;#0000060;' => '&lt;',
        '&amp;#0000062;' => '&gt;',
        '&amp;#0000038;' => '&amp;',
        '&amp;#0000034;' => '&quot;',
        '&amp;#0000039;' => '&#039;',
        '&#0000092;' => '\\',
        '&#0000091;' => '[',
        '&#0000093;' => ']',
        '&#0000060;' => '&lt;',
        '&#0000062;' => '&gt;',
        '&#0000038;' => '&amp;',
        '&#0000034;' => '&quot;',
        '&#0000039;' => '&#039;',
    ];

    /**
     * The current theme being used when generating emails.
     */
    protected string $theme = 'default';

    /**
     * The registered component paths.
     *
     * @var array<int, string>
     */
    protected array $componentPaths = [];

    /**
     * Indicates if secure encoding should be enabled.
     */
    protected static bool $withSecuredEncoding = false;

    /**
     * The registered CommonMark extensions.
     *
     * @var array<int, class-string<ExtensionInterface>>
     */
    protected static array $extensions = [];

    /**
     * Create a new Markdown renderer instance.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(
        protected ViewFactory $view,
        array $options = []
    ) {
        $this->theme = $options['theme'] ?? 'default';
        $this->loadComponentsFrom($options['paths'] ?? []);

        static::$extensions = $options['extensions'] ?? [];
    }

    /**
     * Render the Markdown template into HTML.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $view, array $data = [], mixed $inliner = null, ?string $theme = null): HtmlString
    {
        $viewFactory = $this->viewFactoryWithMailNamespace($this->htmlComponentPaths());

        $bladeCompiler = $viewFactory
            ->getEngineResolver() // @phpstan-ignore method.notFound (view Factory method outside the contract)
            ->resolve('blade')
            ->getCompiler();

        $contents = $bladeCompiler->usingEchoFormat(
            'new \Hypervel\Support\EncodedHtmlString(%s)',
            function () use ($viewFactory, $view, $data) {
                // @phpstan-ignore argument.type (the application names the view)
                $render = fn () => $viewFactory->make($view, $data)->render();

                if (static::$withSecuredEncoding === false) {
                    return $render();
                }

                return EncodedHtmlString::withEncoding(static::encode(...), $render);
            }
        );

        $theme ??= $this->theme;

        if ($viewFactory->exists($customTheme = Str::start($theme, 'mail.'))) {
            $theme = $customTheme;
        } else {
            $theme = str_contains($theme, '::')
                ? $theme
                : 'mail::themes.' . $theme;
        }

        if (static::$withSecuredEncoding === true) {
            $contents = strtr($contents, static::DECODED_CHARACTERS);
        }

        return new HtmlString(($inliner ?: new CssToInlineStyles)->convert(
            $contents,
            // @phpstan-ignore argument.type (the application names the view)
            $viewFactory->make($theme, $data)->render()
        ));
    }

    /**
     * Render the Markdown template into text.
     *
     * @param array<string, mixed> $data
     */
    public function renderText(string $view, array $data = []): HtmlString
    {
        $contents = $this->viewFactoryWithMailNamespace($this->textComponentPaths())
            // @phpstan-ignore argument.type (the application names the view)
            ->make($view, $data)
            ->render();

        return new HtmlString(
            html_entity_decode(preg_replace("/[\r\n]{2,}/", "\n\n", $contents) ?? throw new RuntimeException(preg_last_error_msg()), ENT_QUOTES, 'UTF-8')
        );
    }

    /**
     * Parse the given Markdown text into HTML.
     */
    public static function parse(Stringable|string $text, bool $encoded = false): HtmlString
    {
        if ($encoded === false) {
            return new HtmlString(static::converter()->convert((string) $text)->getContent());
        }

        $contents = EncodedHtmlString::withEncoding(
            function ($value, $doubleEncode) {
                $html = static::encode($value, $doubleEncode);

                return static::converter([
                    'html_input' => 'escape',
                ])->convert($html)->getContent();
            },
            fn () => static::converter()->convert((string) $text)->getContent()
        );

        return new HtmlString(strtr($contents, static::DECODED_CHARACTERS));
    }

    /**
     * Encode an interpolated value for secured Markdown.
     */
    protected static function encode(mixed $value, bool $doubleEncode = true): string
    {
        if ($doubleEncode) {
            return strtr((string) $value, static::ENCODED_CHARACTERS);
        }

        // Existing entities are kept, so only a literal ampersand is encoded.
        $html = EncodedHtmlString::convert(
            strtr((string) $value, array_diff_key(static::ENCODED_CHARACTERS, ['&' => true])),
            doubleEncode: false,
        );

        return str_replace('&amp;', static::ENCODED_CHARACTERS['&'], $html);
    }

    /**
     * Get a Markdown converter instance.
     *
     * @internal
     *
     * @param array<string, mixed> $config
     */
    public static function converter(array $config = []): MarkdownConverter
    {
        $environment = new Environment(array_merge([
            'allow_unsafe_links' => false,
        ], $config));

        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new TableExtension);

        foreach (static::$extensions as $extensionClass) {
            $environment->addExtension(new $extensionClass);
        }

        return new MarkdownConverter($environment);
    }

    /**
     * Get the HTML component paths.
     *
     * @return array<int, string>
     */
    public function htmlComponentPaths(): array
    {
        return array_map(function ($path) {
            return $path . '/html';
        }, $this->componentPaths());
    }

    /**
     * Get the text component paths.
     *
     * @return array<int, string>
     */
    public function textComponentPaths(): array
    {
        return array_map(function ($path) {
            return $path . '/text';
        }, $this->componentPaths());
    }

    /**
     * Clone the view factory with render-local mail component paths.
     *
     * @param array<int, string> $paths
     */
    protected function viewFactoryWithMailNamespace(array $paths): ViewFactory
    {
        // Markdown swaps mail:: between HTML and text component paths while
        // rendering. Keep that namespace change on a short-lived clone so the
        // singleton view finder stays untouched for concurrent coroutines.
        $viewFactory = clone $this->view;
        $viewFactory->replaceNamespace('mail', $paths);

        return $viewFactory;
    }

    /**
     * Get the component paths.
     *
     * @return array<int, string>
     */
    protected function componentPaths(): array
    {
        return array_unique(array_merge($this->componentPaths, [
            __DIR__ . '/../resources/views',
        ]));
    }

    /**
     * Register new mail component paths.
     *
     * Mutates the shared Markdown renderer's component paths; use scoped
     * view namespaces for per-render component path changes.
     *
     * @param array<int, string> $paths
     */
    #[BootOnly(whenShared: true)]
    public function loadComponentsFrom(array $paths = []): void
    {
        $this->componentPaths = $paths;
    }

    /**
     * Set the default theme to be used.
     *
     * Mutates the shared Markdown renderer's default theme; pass a per-render
     * theme to render() for message-specific themes.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function theme(string $theme): static
    {
        $this->theme = $theme;

        return $this;
    }

    /**
     * Get the theme currently being used by the renderer.
     */
    public function getTheme(): string
    {
        return $this->theme;
    }

    /**
     * Enable secured encoding when parsing Markdown.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every subsequent Markdown render across all coroutines.
     */
    #[BootOnly]
    public static function withSecuredEncoding(): void
    {
        static::$withSecuredEncoding = true;
    }

    /**
     * Disable secured encoding when parsing Markdown.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every subsequent Markdown render across all coroutines.
     */
    #[BootOnly]
    public static function withoutSecuredEncoding(): void
    {
        static::$withSecuredEncoding = false;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$withSecuredEncoding = false;
        static::$extensions = [];
    }
}
