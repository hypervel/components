<?php

declare(strict_types=1);

namespace Hypervel\Tests\View;

use Closure;
use Hypervel\Config\Repository as Config;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory as FactoryContract;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\HtmlString;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Hypervel\View\Component;
use Hypervel\View\ComponentSlot;
use Hypervel\View\Factory;
use Hypervel\View\RawTemplate;
use Hypervel\View\View;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function file_get_contents;
use function file_put_contents;
use function filesize;
use function hash;
use function sprintf;
use function str_replace;
use function strlen;

class ComponentTest extends TestCase
{
    use VerifiesDoubles;

    protected Factory&DoubleInterface $viewFactory;

    protected Config&DoubleInterface $config;

    protected Filesystem $filesystem;

    protected string $compiledPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewFactory = Double::for(Factory::class)->strict();
        $this->config = Double::for(Config::class)->strict();
        $this->filesystem = new Filesystem;
        $this->compiledPath = ParallelTesting::tempDir('ViewComponentTest');
        $this->filesystem->deleteDirectory($this->compiledPath);
        $this->filesystem->makeDirectory($this->compiledPath);

        $container = new Container;
        $container->instance('config', $this->config);
        $container->instance('view', $this->viewFactory);
        $container->instance(FactoryContract::class, $this->viewFactory);
        $container->instance(Filesystem::class, $this->filesystem);

        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->compiledPath);

        parent::tearDown();
    }

    public function testInlineViewsGetCreated(): void
    {
        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->returns(false);
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new TestInlineViewComponent;
        $this->assertSame('__components::57b7a54afa0eb51fd9b88eec031c9e9e', $component->resolveView());
    }

    public function testInlineViewsUseAtomicFilesystemPublication(): void
    {
        $contents = 'Atomically published';
        $viewFile = $this->compiledPath . '/' . hash('xxh128', $contents) . '.blade.php';
        $filesystem = Double::for(Filesystem::class)->strict();

        $filesystem->expects('exists')->with($viewFile)->returns(false);
        $filesystem->expects('ensureDirectoryExists')->with($this->compiledPath);
        $filesystem->expects('replace')->with($viewFile, $contents);

        Container::getInstance()->instance(Filesystem::class, $filesystem);

        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->with($contents)->returns(false);
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new TestAtomicallyPublishedInlineViewComponent;

        $this->assertSame('__components::' . hash('xxh128', $contents), $component->resolveView());
    }

    public function testCompleteInlineViewsAreNotRepublished(): void
    {
        $contents = 'Already published';
        $viewFile = $this->compiledPath . '/' . hash('xxh128', $contents) . '.blade.php';
        $filesystem = Double::for(Filesystem::class)->strict();

        $filesystem->expects('exists')->with($viewFile)->returns(true);
        $filesystem->expects('size')->with($viewFile)->returns(strlen($contents));
        $filesystem->expects('ensureDirectoryExists')->never();
        $filesystem->expects('replace')->never();

        Container::getInstance()->instance(Filesystem::class, $filesystem);

        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->with($contents)->returns(false);
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new TestCompleteInlineViewComponent;

        $this->assertSame('__components::' . hash('xxh128', $contents), $component->resolveView());
    }

    public function testEmptyInlineViewsArePublished(): void
    {
        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->with('')->returns(false);
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new TestEmptyInlineViewComponent;
        $viewName = $component->resolveView();
        $viewFile = $this->compiledPath . '/' . str_replace('__components::', '', $viewName) . '.blade.php';

        $this->assertFileExists($viewFile);
        $this->assertSame(0, filesize($viewFile));
    }

    public function testTruncatedInlineViewsAreReplaced(): void
    {
        $contents = 'Hello {{ $title }}';
        $viewFile = $this->compiledPath . '/' . hash('xxh128', $contents) . '.blade.php';
        file_put_contents($viewFile, 'truncated');

        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->with($contents)->returns(false);
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new TestInlineViewComponent;

        $this->assertSame('__components::' . hash('xxh128', $contents), $component->resolveView());
        $this->assertSame($contents, file_get_contents($viewFile));
    }

    public function testRawTemplatesGetCreated(): void
    {
        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->never();
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new TestRawTemplateComponent;

        $this->assertSame('__components::' . hash('xxh128', 'Hello {{ $title }}'), $component->resolveView());
    }

    public function testRawTemplatesAreNeverResolvedAsViewNames(): void
    {
        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->never();
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new class extends Component {
            /**
             * Get the view that represents the component.
             */
            public function render(): RawTemplate
            {
                return new RawTemplate('alert');
            }
        };

        $viewPath = $component->resolveView();

        $this->assertSame('__components::' . hash('xxh128', 'alert'), $viewPath);
        $this->assertSame('alert', file_get_contents($this->compiledPath . '/' . hash('xxh128', 'alert') . '.blade.php'));
    }

    public function testRenderingRawTemplateClosureFromComponent(): void
    {
        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->never();
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new class extends Component {
            /**
             * Get the view that represents the component.
             */
            public function render(): Closure
            {
                return function (array $data): RawTemplate {
                    return new RawTemplate('<p>Hello {{ $title }}</p>');
                };
            }
        };

        $closure = $component->resolveView();

        $this->assertInstanceOf(Closure::class, $closure);

        $viewPath = $closure([]);

        $hash = hash('xxh128', '<p>Hello {{ $title }}</p>');
        $this->assertSame("__components::{$hash}", $viewPath);
        $this->assertSame('<p>Hello {{ $title }}</p>', file_get_contents("{$this->compiledPath}/{$hash}.blade.php"));
    }

    public function testBladeViewCacheWithRawTemplateComponent(): void
    {
        $component = new TestRawTemplateComponent;

        $this->viewFactory->expects('exists')->never();
        $this->config->expects('string')->times(2)->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('replaceNamespace')
            ->with('__components', $this->compiledPath)
            ->times(2)
            ->returns($this->viewFactory);

        $compiledViewName = '__components::' . hash('xxh128', 'Hello {{ $title }}');

        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());

        $cache = (fn () => $component::$rawTemplateViewCache)->call($component);
        $this->assertSame([hash('xxh128', $component::class . '::Hello {{ $title }}') => $compiledViewName], $cache);

        $component::flushCache();

        $cache = (fn () => $component::$rawTemplateViewCache)->call($component);
        $this->assertSame([], $cache);

        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());
    }

    public function testRawTemplatesDoNotShareCacheWithViewNames(): void
    {
        $this->viewFactory->expects('exists')->times(1)->with('alert')->returns(true);
        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $this->assertSame('alert', (new TestViewNameOrRawTemplateComponent('alert'))->resolveView());

        $this->assertSame(
            '__components::' . hash('xxh128', 'alert'),
            (new TestViewNameOrRawTemplateComponent(new RawTemplate('alert')))->resolveView()
        );
    }

    public function testRegularViewsGetReturnedUsingViewHelper(): void
    {
        $view = Double::for(View::class)->strict();
        $this->viewFactory->expects('make')->with('alert', [], [])->returns($view);

        $component = new TestRegularViewComponentUsingViewHelper;

        $this->assertSame($view, $component->resolveView());
    }

    public function testRenderingStringClosureFromComponent(): void
    {
        $this->config->expects('string')->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('exists')->returns(false);
        $this->viewFactory->expects('replaceNamespace')->with('__components', $this->compiledPath)->returns($this->viewFactory);

        $component = new class extends Component {
            /**
             * Create a component with a greeting title.
             */
            public function __construct(protected string $title = 'World')
            {
            }

            /**
             * Get the view that represents the component.
             */
            public function render(): ViewContract|Htmlable|Closure|string
            {
                return function (array $data): string {
                    return "<p>Hello {$this->title}</p>";
                };
            }
        };

        $closure = $component->resolveView();

        $viewPath = $closure([]);

        $this->assertInstanceOf(Closure::class, $closure);
        $this->assertSame('__components::9cc08f5001b343c093ee1a396da820dc', $viewPath);

        $hash = str_replace('__components::', '', $viewPath);
        $this->assertSame('<p>Hello World</p>', file_get_contents("{$this->compiledPath}/{$hash}.blade.php"));
    }

    public function testRenderingViewClosureFromComponent(): void
    {
        $view = Double::for(View::class)->strict();

        $component = new class($view) extends Component {
            /**
             * Create a component that renders the given view.
             */
            public function __construct(protected ViewContract $view)
            {
            }

            /**
             * Get the view that represents the component.
             */
            public function render(): ViewContract|Htmlable|Closure|string
            {
                return fn (array $data): ViewContract => $this->view;
            }
        };

        $this->assertSame($view, $component->resolveView()([]));
    }

    public function testRegularViewsGetReturnedUsingViewMethod(): void
    {
        $view = Double::for(View::class)->strict();
        $this->viewFactory->expects('make')->with('alert', [], [])->returns($view);

        $component = new TestRegularViewComponentUsingViewMethod;

        $this->assertSame($view, $component->resolveView());
    }

    public function testRegularViewNamesGetReturned(): void
    {
        $this->viewFactory->expects('exists')->returns(true);
        $this->viewFactory->expects('replaceNamespace')->never();

        $component = new TestRegularViewNameViewComponent;

        $this->assertSame('alert', $component->resolveView());
    }

    public function testHtmlableGetReturned(): void
    {
        $component = new TestHtmlableReturningViewComponent;

        $view = $component->resolveView();

        $this->assertInstanceOf(Htmlable::class, $view);
        $this->assertSame('<p>Hello foo</p>', $view->toHtml());
    }

    public function testResolveWithUnresolvableDependency(): void
    {
        $this->expectExceptionObject(new BindingResolutionException('Unresolvable dependency resolving'));

        TestInlineViewComponentWhereRenderDependsOnProps::resolve([]);
    }

    public function testResolveDependenciesWithoutContainer(): void
    {
        $component = TestInlineViewComponentWhereRenderDependsOnProps::resolve(['content' => 'foo']);
        $this->assertSame('foo', $component->render());

        $component = new class extends Component {
            public $content;

            public function __construct($a = null, $b = null)
            {
                $this->content = $a . $b;
            }

            public function render(): ViewContract|Htmlable|Closure|string
            {
                return $this->content;
            }
        };

        $component = $component::resolve(['a' => 'a', 'b' => 'b']);
        $this->assertSame('ab', $component->render());

        $component = $component::resolve(['b' => 'b', 'a' => 'a']);
        $this->assertSame('ab', $component->render());

        $component = $component::resolve(['id' => 'extra', 'a' => null, 'b' => 'b']);
        $this->assertSame('b', $component->render());
    }

    public function testAttributeExclusionsUseTheDeclaredConstructorWhenResolutionIsCustomized(): void
    {
        $component = new class extends TestInlineViewComponent {
            /**
             * Always use the default title.
             */
            protected static function extractConstructorParameters(): array
            {
                return [];
            }
        };

        $this->assertSame('foo', $component::resolve(['title' => 'custom'])->title);
        $this->assertSame(['title'], $component::ignoredParameterNames());
    }

    public function testResolveDependenciesWithContainerIfNecessary(): void
    {
        $component = TestInlineViewComponentWithContainerDependencies::resolve([]);
        $this->assertSame($this->viewFactory, $component->dependency);

        $component = TestInlineViewComponentWithContainerDependenciesAndProps::resolve(['content' => 'foo']);
        $this->assertSame($this->viewFactory, $component->dependency);
        $this->assertSame('foo', $component->render());
    }

    public function testResolveReturnsFreshInstancesAcrossCalls(): void
    {
        // Components capture per-render state in their constructors, so resolve()
        // must hand back a fresh instance every time — even when the constructor
        // has parameters with defaults and no data is supplied.
        TestStatefulInlineComponent::$constructed = 0;

        $first = TestStatefulInlineComponent::resolve([]);
        $second = TestStatefulInlineComponent::resolve([]);

        $this->assertNotSame($first, $second);
        $this->assertSame(2, TestStatefulInlineComponent::$constructed);
    }

    public function testResolveComponentsUsing(): void
    {
        $component = new TestInlineViewComponent;

        Component::resolveComponentsUsing(function ($class, $data) use ($component) {
            $this->assertSame(Component::class, $class, 'It takes the component class name as the first parameter.');
            $this->assertSame(['foo' => 'bar'], $data, 'It takes the given data as the second parameter.');

            return $component;
        });

        $this->assertSame($component, Component::resolve(['foo' => 'bar']));
    }

    public function testBladeViewCacheWithRegularViewNameViewComponent(): void
    {
        $component = new TestRegularViewNameViewComponent;

        $this->viewFactory->expects('exists')->times(2)->returns(true);

        $this->assertSame('alert', $component->resolveView());
        $this->assertSame('alert', $component->resolveView());
        $this->assertSame('alert', $component->resolveView());
        $this->assertSame('alert', $component->resolveView());

        $cache = (fn () => $component::$bladeViewCache)->call($component);
        $cacheKey = hash('xxh128', sprintf('%s::%s', $component::class, 'alert'));
        $this->assertSame([$cacheKey => 'alert'], $cache);

        $component::flushCache();

        $cache = (fn () => $component::$bladeViewCache)->call($component);
        $this->assertSame([], $cache);

        $this->assertSame('alert', $component->resolveView());
        $this->assertSame('alert', $component->resolveView());
        $this->assertSame('alert', $component->resolveView());
        $this->assertSame('alert', $component->resolveView());
    }

    public function testBladeViewCacheWithInlineViewComponent(): void
    {
        $component = new TestInlineViewComponent;

        $this->viewFactory->expects('exists')->times(2)->returns(false);

        $this->config->expects('string')->times(2)->with('view.compiled')->returns($this->compiledPath);

        $this->viewFactory->expects('replaceNamespace')
            ->with('__components', $this->compiledPath)
            ->times(2)
            ->returns($this->viewFactory);

        $compiledViewName = '__components::57b7a54afa0eb51fd9b88eec031c9e9e';
        $contents = 'Hello {{ $title }}';
        $cacheKey = hash('xxh128', sprintf('%s::%s', $component::class, $contents));

        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());

        $cache = (fn () => $component::$bladeViewCache)->call($component);
        $this->assertSame([$cacheKey => $compiledViewName], $cache);
        $this->assertSame(32, strlen($cacheKey));
        $this->assertStringNotContainsString($contents, $cacheKey);

        $component::flushCache();

        $cache = (fn () => $component::$bladeViewCache)->call($component);
        $this->assertSame([], $cache);

        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());
        $this->assertSame($compiledViewName, $component->resolveView());
    }

    public function testBladeViewCacheWithInlineViewComponentWhereRenderDependsOnProps(): void
    {
        $componentA = new TestInlineViewComponentWhereRenderDependsOnProps('A');
        $componentB = new TestInlineViewComponentWhereRenderDependsOnProps('B');

        $this->viewFactory->expects('exists')->times(2)->returns(false);

        $this->config->expects('string')->times(2)->with('view.compiled')->returns($this->compiledPath);

        $this->viewFactory->expects('replaceNamespace')
            ->with('__components', $this->compiledPath)
            ->times(2)
            ->returns($this->viewFactory);

        $compiledViewNameA = '__components::9b0498cbe3839becd0d496e05c553485';
        $compiledViewNameB = '__components::9d1b9bc4078a3e7274d3766ca02423f3';
        $cacheAKey = hash('xxh128', sprintf('%s::%s', $componentA::class, 'A'));
        $cacheBKey = hash('xxh128', sprintf('%s::%s', $componentB::class, 'B'));

        $this->assertSame($compiledViewNameA, $componentA->resolveView());
        $this->assertSame($compiledViewNameA, $componentA->resolveView());
        $this->assertSame($compiledViewNameB, $componentB->resolveView());
        $this->assertSame($compiledViewNameB, $componentB->resolveView());

        $cacheA = (fn () => $componentA::$bladeViewCache)->call($componentA);
        $cacheB = (fn () => $componentB::$bladeViewCache)->call($componentB);
        $this->assertSame($cacheA, $cacheB);
        $this->assertSame([
            $cacheAKey => $compiledViewNameA,
            $cacheBKey => $compiledViewNameB,
        ], $cacheA);

        $componentA::flushCache();

        $cacheA = (fn () => $componentA::$bladeViewCache)->call($componentA);
        $cacheB = (fn () => $componentB::$bladeViewCache)->call($componentB);
        $this->assertSame($cacheA, $cacheB);
        $this->assertSame([], $cacheA);
    }

    public function testBladeViewCacheCanForgetOneInlineViewWithoutFlushingOtherVariants(): void
    {
        $componentA = new TestInlineViewComponentWhereRenderDependsOnProps('A');
        $componentB = new TestInlineViewComponentWhereRenderDependsOnProps('B');

        $this->viewFactory->expects('exists')->times(3)->returns(false);
        $this->config->expects('string')->times(3)->with('view.compiled')->returns($this->compiledPath);
        $this->viewFactory->expects('replaceNamespace')
            ->with('__components', $this->compiledPath)
            ->times(3)
            ->returns($this->viewFactory);

        $compiledViewNameA = '__components::9b0498cbe3839becd0d496e05c553485';
        $compiledViewNameB = '__components::9d1b9bc4078a3e7274d3766ca02423f3';
        $cacheAKey = hash('xxh128', sprintf('%s::%s', $componentA::class, 'A'));
        $cacheBKey = hash('xxh128', sprintf('%s::%s', $componentB::class, 'B'));

        $this->assertSame($compiledViewNameA, $componentA->resolveView());
        $this->assertSame($compiledViewNameB, $componentB->resolveView());

        $componentA::forgetBladeView('A');

        $cache = (fn () => $componentA::$bladeViewCache)->call($componentA);
        $this->assertSame([$cacheBKey => $compiledViewNameB], $cache);
        $this->assertSame(
            [hash('xxh128', 'B') => 'B'],
            (fn () => $componentA::$inlineViewSources)->call($componentA)
        );

        $this->assertSame($compiledViewNameB, $componentB->resolveView());
        $this->assertSame($compiledViewNameA, $componentA->resolveView());

        $cache = (fn () => $componentA::$bladeViewCache)->call($componentA);
        $this->assertSame([
            $cacheBKey => $compiledViewNameB,
            $cacheAKey => $compiledViewNameA,
        ], $cache);
    }

    public function testFactoryGetsSharedBetweenComponents(): void
    {
        $regular = new TestRegularViewNameViewComponent;
        $inline = new TestInlineViewComponent;

        $getFactory = fn ($component) => (fn () => $component->factory())->call($component);

        $this->assertSame($this->viewFactory, $getFactory($regular));

        $replacement = Double::for(Factory::class)->strict();
        Container::getInstance()->instance(FactoryContract::class, $replacement);

        $this->assertSame($this->viewFactory, $getFactory($inline));

        Component::forgetFactory();

        $this->assertSame($replacement, $getFactory($inline));
    }

    public function testComponentSlotIsEmpty(): void
    {
        $slot = new ComponentSlot;

        $this->assertTrue((bool) $slot->isEmpty());
    }

    public function testComponentSlotSanitizedEmpty(): void
    {
        // default sanitizer should remove all html tags
        $slot = new ComponentSlot('<!-- test -->');

        $linebreakingSlot = new ComponentSlot("\n  \t");

        $moreComplexSlot = new ComponentSlot('<!--
        <p>commented HTML</p>
        <img border="0" src="" alt="">
        -->');

        $this->assertFalse((bool) $slot->hasActualContent());
        $this->assertFalse((bool) $linebreakingSlot->hasActualContent('trim'));
        $this->assertFalse((bool) $moreComplexSlot->hasActualContent());
    }

    public function testComponentSlotSanitizedNotEmpty(): void
    {
        // default sanitizer should remove all html tags
        $slot = new ComponentSlot('<!-- test -->not empty');

        $linebreakingSlot = new ComponentSlot("\ntest  \t");

        $moreComplexSlot = new ComponentSlot('before<!--
        <p>commented HTML</p>
        <img border="0" src="" alt="">
        -->after');

        $this->assertTrue((bool) $slot->hasActualContent());
        $this->assertTrue((bool) $linebreakingSlot->hasActualContent('trim'));
        $this->assertTrue((bool) $moreComplexSlot->hasActualContent());
    }

    public function testComponentSlotIsNotEmpty(): void
    {
        $slot = new ComponentSlot('test');

        $anotherSlot = new ComponentSlot('test<!-- test -->');

        $moreComplexSlot = new ComponentSlot('t<!--
        <p>Look at this cool image:</p>
        <img border="0" src="pic_trulli.jpg" alt="Trulli">
        -->est');

        $this->assertTrue((bool) $slot->hasActualContent());
        $this->assertTrue((bool) $anotherSlot->hasActualContent());
        $this->assertTrue((bool) $moreComplexSlot->hasActualContent());
    }

    public function testDataOnlyIncludesNonStaticNonIgnoredPublicProperties(): void
    {
        $component = new TestComponentWithStaticAndIgnoredProperties;

        $data = $component->data();

        $this->assertSame('bar', $data['visible']);
        $this->assertArrayNotHasKey('staticProp', $data);
        $this->assertArrayNotHasKey('__hidden', $data);
    }
}

class TestComponentWithStaticAndIgnoredProperties extends Component
{
    public static string $staticProp = 'static';

    public string $__hidden = 'hidden';

    public string $visible = 'bar';

    /**
     * Get the view that represents the component.
     */
    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'Hello';
    }
}

class TestInlineViewComponent extends Component
{
    public function __construct(public $title = 'foo')
    {
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'Hello {{ $title }}';
    }
}

class TestAtomicallyPublishedInlineViewComponent extends Component
{
    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'Atomically published';
    }
}

class TestCompleteInlineViewComponent extends Component
{
    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'Already published';
    }
}

class TestEmptyInlineViewComponent extends Component
{
    public function render(): ViewContract|Htmlable|Closure|string
    {
        return '';
    }
}

class TestRawTemplateComponent extends Component
{
    /**
     * Create a new component instance.
     */
    public function __construct(public string $title = 'foo')
    {
    }

    /**
     * Get the view that represents the component.
     */
    public function render(): RawTemplate
    {
        return new RawTemplate('Hello {{ $title }}');
    }
}

class TestViewNameOrRawTemplateComponent extends Component
{
    /**
     * Create a new component instance.
     */
    public function __construct(protected RawTemplate|string $view)
    {
    }

    /**
     * Get the view that represents the component.
     */
    public function render(): RawTemplate|string
    {
        return $this->view;
    }
}

class TestInlineViewComponentWithContainerDependencies extends Component
{
    public $dependency;

    public function __construct(FactoryContract $dependency)
    {
        $this->dependency = $dependency;
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return '';
    }
}

class TestInlineViewComponentWithContainerDependenciesAndProps extends Component
{
    public $content;

    public $dependency;

    public function __construct(FactoryContract $dependency, $content)
    {
        $this->content = $content;
        $this->dependency = $dependency;
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return $this->content;
    }
}

class TestStatefulInlineComponent extends Component
{
    public static int $constructed = 0;

    public function __construct(public string $title = 'foo')
    {
        ++self::$constructed;
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return '';
    }
}

class TestInlineViewComponentWhereRenderDependsOnProps extends Component
{
    public function __construct(public $content)
    {
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return $this->content;
    }
}

class TestRegularViewComponentUsingViewHelper extends Component
{
    public function __construct(public $title = 'foo')
    {
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return view('alert');
    }
}

class TestRegularViewComponentUsingViewMethod extends Component
{
    public function __construct(public $title = 'foo')
    {
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return $this->view('alert');
    }
}

class TestRegularViewNameViewComponent extends Component
{
    public function __construct(public $title = 'foo')
    {
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'alert';
    }
}

class TestHtmlableReturningViewComponent extends Component
{
    public function __construct(protected $title = 'foo')
    {
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return new HtmlString("<p>Hello {$this->title}</p>");
    }
}
