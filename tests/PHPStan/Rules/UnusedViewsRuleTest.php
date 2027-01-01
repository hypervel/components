<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Hypervel\Container\Container;
use Hypervel\Filesystem\Filesystem;
use Hypervel\PHPStan\Collectors\UsedComponentViewCollector;
use Hypervel\PHPStan\Collectors\UsedEmailAlternativeSyntaxViewCollector;
use Hypervel\PHPStan\Collectors\UsedEmailSendViewCollector;
use Hypervel\PHPStan\Collectors\UsedEmailViewCollector;
use Hypervel\PHPStan\Collectors\UsedRouteFacadeViewCollector;
use Hypervel\PHPStan\Collectors\UsedViewFacadeMakeCollector;
use Hypervel\PHPStan\Collectors\UsedViewFunctionCollector;
use Hypervel\PHPStan\Collectors\UsedViewInAnotherViewCollector;
use Hypervel\PHPStan\Collectors\UsedViewMakeCollector;
use Hypervel\PHPStan\Rules\UnusedViewsRule;
use Hypervel\PHPStan\RuntimeInputsResultCacheValueExtension;
use Hypervel\PHPStan\Support\BladeScanner;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\PHPStan\Support\ViewFileHelper;
use Hypervel\PHPStan\Support\ViewParser;
use Hypervel\Support\Facades\Blade;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\File\FileHelper;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function array_map;
use function dirname;
use function file_put_contents;
use function iterator_to_array;
use function mkdir;
use function sort;
use function str_replace;
use function symlink;
use function touch;
use function view;

/** @extends RuleTestCase<UnusedViewsRule> */
class UnusedViewsRuleTest extends RuleTestCase
{
    /** @var array{string, int, string} */
    private const array UNUSED_VIEW_ERROR = [
        'No usage of this view was found.',
        0,
        'Views rendered with a dynamic name, or only by code outside the analyzed paths, are not detected.',
    ];

    /** @var list<non-empty-string> */
    private array $viewDirectories = [
        __DIR__ . '/../application/resources/views/',
        __DIR__ . '/../../../src/foundation/src/Exceptions/views',
    ];

    private ?string $workingDirectory = null;

    protected function getRule(): Rule
    {
        $viewParser = new ViewParser($this->getContainer()->getService('currentPhpVersionSimpleDirectParser'));
        $fileHelper = $this->workingDirectory === null ? $this->getFileHelper() : new FileHelper($this->workingDirectory);
        $viewFileHelper = new ViewFileHelper($this->viewDirectories, $fileHelper, self::getContainer()->getByType(RuntimeInputs::class));

        return new UnusedViewsRule(new UsedViewInAnotherViewCollector($viewParser, new BladeScanner, $viewFileHelper, new Filesystem), $viewFileHelper);
    }

    /** @return array<Collector<Node, mixed>> */
    protected function getCollectors(): array
    {
        return [
            new UsedViewFunctionCollector($this->createReflectionProvider()),
            new UsedEmailViewCollector,
            new UsedEmailAlternativeSyntaxViewCollector,
            new UsedEmailSendViewCollector,
            new UsedViewMakeCollector,
            new UsedComponentViewCollector,
            new UsedViewFacadeMakeCollector,
            new UsedRouteFacadeViewCollector,
        ];
    }

    public function testRule(): void
    {
        // `unused.blade.php` and `components/orphan.blade.php` are referenced nowhere. The
        // `components/alert.blade.php` view IS used, but only through the `<x-alert>` Blade component tag
        // in `index.blade.php` — so it must not be reported (regression guard for component-tag detection).
        // `components/card/card.blade.php` is used the same way, through `<x-card>`.
        // The translation rule's `translation-lookups.blade.php` fixture is referenced nowhere either, and
        // `blade-directives/index.blade.php` names three views only in escaped, commented or verbatim text.
        $viewsPath = dirname(__DIR__) . '/application/resources/views/';

        $reports = array_map(
            static fn (Error $error): array => [str_replace($viewsPath, '', $error->getFile()), $error->getMessage(), $error->getLine(), $error->getTip()],
            $this->gatherAnalyserErrors([__DIR__ . '/data/FooController.php']),
        );

        sort($reports);

        $this->assertSame(array_map(static fn (string $view): array => [$view, ...self::UNUSED_VIEW_ERROR], [
            'blade-directives/commented.blade.php',
            'blade-directives/escaped.blade.php',
            'blade-directives/verbatim.blade.php',
            'components/orphan.blade.php',
            'translation-lookups.blade.php',
            'unused.blade.php',
        ]), $reports);
    }

    public function testNamespacedViewFunctionIsNotHypervelView(): void
    {
        $this->analyse([
            __DIR__ . '/data/FooController.php',
            __DIR__ . '/data/NamespacedViewFunction.php',
        ], [
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
        ]);
    }

    public function testDiscoveredViewDirectories(): void
    {
        // The booted finder's package namespace hints, such as pagination's, are scanned for usages
        // but not reported. Local module views are reported as unused unless referenced.
        $this->viewDirectories = [];

        $reports = array_map(
            static fn (Error $error): string => $error->getFile(),
            $this->gatherAnalyserErrors([__DIR__ . '/data/FooController.php']),
        );

        sort($reports);

        $viewsPath = dirname(__DIR__) . '/application/resources/views/';
        $expected = [
            $viewsPath . 'blade-directives/commented.blade.php',
            $viewsPath . 'blade-directives/escaped.blade.php',
            $viewsPath . 'blade-directives/verbatim.blade.php',
            $viewsPath . 'components/orphan.blade.php',
            $viewsPath . 'translation-lookups.blade.php',
            $viewsPath . 'unused.blade.php',
            ModuleFixtures::path('blog', 'resources/views/posts/index.blade.php'),
            ModuleFixtures::path('reports', 'resources/views/summary.blade.php'),
        ];

        sort($expected);

        $this->assertSame($expected, $reports);
    }

    public function testModuleViewsAreNamedWithModuleNamespaceAndRespectUsages(): void
    {
        $this->viewDirectories = [];
        $viewFileHelper = new ViewFileHelper([], $this->getFileHelper(), self::getContainer()->getByType(RuntimeInputs::class));
        $viewNames = iterator_to_array($viewFileHelper->getAllViewNames(), false);

        $this->assertContains('blog::posts.index', $viewNames);
        $this->assertContains('blog::components.alert', $viewNames);
        $this->assertContains('reports::summary', $viewNames);

        $root = ParallelTesting::tempDir('PHPStanUnusedModuleViews');
        (new Filesystem)->deleteDirectory($root);
        mkdir($root, 0777, true);

        $source = $root . '/UsesModuleView.php';
        file_put_contents($source, <<<'PHP'
            <?php

            declare(strict_types=1);

            function renderModuleView(): void
            {
                view('blog::posts.index');
            }
            PHP);

        $container = Container::getInstance();
        $originalRegistry = $container->make(ModuleRegistry::class);

        try {
            $reports = array_map(
                static fn (Error $error): string => $error->getFile(),
                $this->gatherAnalyserErrors([__DIR__ . '/data/FooController.php', $source]),
            );

            // blog::posts.index is rendered in PHP and blog::components.alert / badge are rendered via <x-blog::...>.
            $this->assertNotContains(ModuleFixtures::path('blog', 'resources/views/posts/index.blade.php'), $reports);
            $this->assertNotContains(ModuleFixtures::path('blog', 'resources/views/components/alert.blade.php'), $reports);
            $this->assertNotContains(ModuleFixtures::path('blog', 'resources/views/components/badge.blade.php'), $reports);
            $this->assertContains(ModuleFixtures::path('reports', 'resources/views/summary.blade.php'), $reports);

            // Vendor-installed modules stay scan-only, like other packages.
            $container->instance(ModuleRegistry::class, ModuleFixtures::registry(vendor: ['reports']));

            $vendorReports = array_map(
                static fn (Error $error): string => $error->getFile(),
                $this->gatherAnalyserErrors([__DIR__ . '/data/FooController.php', $source]),
            );

            $this->assertNotContains(ModuleFixtures::path('reports', 'resources/views/summary.blade.php'), $vendorReports);
        } finally {
            $container->instance(ModuleRegistry::class, $originalRegistry);
            (new Filesystem)->deleteDirectory($root);
        }
    }

    public function testRelativeViewDirectories(): void
    {
        // The test container's own working directory is PHPStan's package root.
        $this->workingDirectory = dirname(__DIR__, 3);
        $this->viewDirectories = ['tests/PHPStan/application/resources/views'];

        $this->analyse([__DIR__ . '/data/FooController.php'], [
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
            self::UNUSED_VIEW_ERROR,
        ]);
    }

    public function testTracksViewDirectories(): void
    {
        $tracked = [];
        $scope = $this->createStubForIntersectionOfInterfaces([Scope::class, DependencyTracker::class]);
        $scope->method('trackValueDependency')->willReturnCallback(static function (string $extension, string $key) use (&$tracked): void {
            $tracked[] = [$extension, $key];
        });

        $this->getRule()->processNode(new CollectedDataNode([], false), $scope);

        $this->assertContains([
            RuntimeInputsResultCacheValueExtension::class,
            self::getContainer()->getByType(RuntimeInputsResultCacheValueExtension::class)->createKey(linkedDirectories: [
                __DIR__ . '/../application/resources/views' => '*.blade.php',
                __DIR__ . '/../../../src/foundation/src/Exceptions/views' => '*.blade.php',
            ]),
        ], $tracked);
    }

    public function testViewsInSymlinkedDirectories(): void
    {
        $root = ParallelTesting::tempDir('PHPStanUnusedViewsRule');
        $finder = view()->getFinder();
        $paths = $finder->getPaths();

        (new Filesystem)->deleteDirectory($root);
        mkdir($root . '/views', 0777, true);
        mkdir($root . '/shared');
        file_put_contents($root . '/shared/card.blade.php', "@include('shared.badge')\n");
        touch($root . '/shared/badge.blade.php');
        touch($root . '/shared/orphan.blade.php');

        // The finder finds shared.card through the link, which links back to the views it is inside.
        symlink($root . '/shared', $root . '/views/shared');
        symlink($root . '/views', $root . '/shared/loop');

        $this->viewDirectories = [$root . '/views'];
        $finder->addLocation($root . '/views');

        try {
            $reports = array_map(
                static fn (Error $error): string => str_replace($root . '/views/', '', $error->getFile()),
                $this->gatherAnalyserErrors([__DIR__ . '/data/FooController.php']),
            );

            sort($reports);

            $this->assertSame(['shared/card.blade.php', 'shared/orphan.blade.php'], $reports);
        } finally {
            $finder->setPaths($paths);
            $finder->flush();
            (new Filesystem)->deleteDirectory($root);
        }
    }

    public function testRegisteredAnonymousComponentsAndViewsThatParseOnlyOnceCompiled(): void
    {
        $root = ParallelTesting::tempDir('PHPStanUnusedViewsRuleComponents');
        $compiler = Blade::getFacadeRoot();
        $finder = view()->getFinder();
        $paths = $finder->getPaths();
        $hints = $finder->getHints();
        $registrations = [$compiler->getAnonymousComponentPaths(), $compiler->getAnonymousComponentNamespaces()];

        (new Filesystem)->deleteDirectory($root);
        mkdir($root . '/views/dashboard', 0777, true);
        mkdir($root . '/views/widgets');
        file_put_contents($root . '/views/page.blade.php', "<x-dashboard::panel />\n<x:ui::alert>\n</x:ui::alert>\n<x-slot::notice />\n@include('mixed')\n");
        // The native if is only closed once Blade compiles @endif, so the view parses only once compiled.
        file_put_contents($root . '/views/mixed.blade.php', "<?php if (true): ?>\n@include('included')\n@endif\n");
        touch($root . '/views/included.blade.php');
        touch($root . '/views/dashboard/panel.blade.php');
        touch($root . '/views/widgets/alert.blade.php');
        touch($root . '/views/widgets/notice.blade.php');
        touch($root . '/views/widgets/orphan.blade.php');

        $this->viewDirectories = [$root . '/views'];
        $finder->addLocation($root . '/views');
        $compiler->anonymousComponentPath($root . '/views/dashboard', 'dashboard');
        $compiler->anonymousComponentNamespace('widgets', 'ui');
        $compiler->anonymousComponentNamespace('widgets', 'slot');

        try {
            $reports = array_map(
                static fn (Error $error): string => str_replace($root . '/views/', '', $error->getFile()),
                $this->gatherAnalyserErrors([__DIR__ . '/data/FooController.php']),
            );

            sort($reports);

            $this->assertSame(['page.blade.php', 'widgets/orphan.blade.php'], $reports);
        } finally {
            (fn () => [$this->anonymousComponentPaths, $this->anonymousComponentNamespaces] = $registrations)->call($compiler);
            (fn () => $this->hints = $hints)->call($finder);
            $finder->setPaths($paths);
            $finder->flush();
            (new Filesystem)->deleteDirectory($root);
        }
    }

    public function testFactoryAndFacadeRenderingHelpersAreCollected(): void
    {
        $root = ParallelTesting::tempDir('PHPStanUnusedViewsRuleHelpers');
        $finder = view()->getFinder();
        $paths = $finder->getPaths();

        (new Filesystem)->deleteDirectory($root);
        mkdir($root . '/views', 0777, true);

        foreach ([
            'first-a',
            'first-b',
            'when-factory',
            'unless-factory',
            'each-factory',
            'empty-factory',
            'first-facade',
            'when-facade',
            'unless-facade',
            'each-facade',
            'empty-facade',
            'mcp-response',
            'response-facade',
            'response-fallback',
            'response-helper',
            'response-factory',
            'response-single',
            'router',
            'component',
            'named-component',
            'component-closure',
            'mail-view',
            'mail-html',
            'mail-text',
            'mail-single',
            'unused-helper',
        ] as $name) {
            touch($root . "/views/{$name}.blade.php");
        }

        $source = $root . '/Calls.php';
        file_put_contents($source, <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Contracts\Routing\ResponseFactory;
            use Hypervel\Contracts\View\Factory;
            use Hypervel\Mail\Mailables\Content;
            use Hypervel\Mcp\Response as McpResponse;
            use Hypervel\Routing\Router;
            use Hypervel\Support\Facades\Mail;
            use Hypervel\Support\Facades\Response;
            use Hypervel\Support\Facades\View;
            use Hypervel\View\Component;

            class NamedComponent extends Component
            {
                public function render(): string
                {
                    return 'named-component';
                }
            }

            class ComponentWithClosure extends Component
            {
                public function render(): Closure
                {
                    return static fn (): string => 'component-closure';
                }
            }

            function renderViews(Factory $factory, bool $flag, array $items, string $dynamic): void
            {
                $factory->first(['first-a', 'first-b', $dynamic]);
                $factory->renderWhen($flag, 'when-factory');
                $factory->renderUnless($flag, 'unless-factory');
                $factory->renderEach('each-factory', $items, 'item', 'empty-factory');
                View::first(['first-facade']);
                View::renderWhen($flag, 'when-facade');
                View::renderUnless($flag, 'unless-facade');
                View::renderEach('each-facade', $items, 'item', 'raw|unused-helper');
                View::renderEach('each-facade', $items, 'item', 'empty-facade');
            }

            function renderResponses(ResponseFactory $responses, Router $router, Component $component, bool $flag): void
            {
                McpResponse::view('mcp-response');
                Response::view(view: ['response-facade', 'response-fallback']);
                response()->view('response-helper');
                $responses->view($flag ? ['missing', 'response-factory'] : 'response-single');
                $router->view('/page', 'router');
                $component->view('component');
            }

            function mailViews(bool $html, bool $plain): void
            {
                new Content(view: $html ? 'mail-view' : null);
                Mail::send($html ? ['html' => 'mail-html', 'text' => $plain ? 'mail-text' : null] : 'mail-single', []);
            }
            PHP);

        $this->viewDirectories = [$root . '/views'];
        $finder->addLocation($root . '/views');

        try {
            $reports = array_map(
                static fn (Error $error): string => str_replace($root . '/views/', '', $error->getFile()),
                $this->gatherAnalyserErrors([$source]),
            );

            sort($reports);

            $this->assertSame(['unused-helper.blade.php'], $reports);
        } finally {
            $finder->setPaths($paths);
            $finder->flush();
            (new Filesystem)->deleteDirectory($root);
        }
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [
            __DIR__ . '/phpstan-rules.neon',
        ];
    }
}
