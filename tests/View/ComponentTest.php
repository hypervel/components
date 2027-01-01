<?php

declare(strict_types=1);

namespace Hypervel\Tests\View;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory as FactoryContract;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Component;
use Hypervel\View\ComponentSlot;
use Hypervel\View\Factory;
use Hypervel\View\RawTemplate;
use Hypervel\View\View;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function file_put_contents;
use function filesize;
use function hash;
use function strlen;

class ComponentTest extends TestCase
{
    use VerifiesDoubles;

    protected Factory&DoubleInterface $viewFactory;

    protected Filesystem $filesystem;

    protected string $compiledPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewFactory = Double::for(Factory::class)->strict();
        $this->filesystem = new Filesystem;
        $this->compiledPath = ParallelTesting::tempDir('ViewComponentTest');
        $this->filesystem->deleteDirectory($this->compiledPath);
        $this->filesystem->makeDirectory($this->compiledPath);

        $container = new Container;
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

    public function testInlineViewsUseAtomicFilesystemPublication(): void
    {
        $contents = 'Atomically published';
        $viewFile = $this->compiledPath . '/' . hash('xxh128', $contents) . '.blade.php';
        $filesystem = Double::for(Filesystem::class)->strict();

        $filesystem->expects('exists')->with($viewFile)->returns(false);
        $filesystem->expects('ensureDirectoryExists')->with($this->compiledPath);
        $filesystem->expects('replace')->with($viewFile, $contents);

        $compiler = new BladeCompiler($filesystem, $this->compiledPath);
        $expected = ['__components::' . hash('xxh128', $contents), $viewFile];
        $this->assertSame($expected, $compiler->inlineViewSource($contents));
        $this->assertSame($expected, $compiler->inlineViewSource($contents));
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

        $compiler = new BladeCompiler($filesystem, $this->compiledPath);
        $expected = ['__components::' . hash('xxh128', $contents), $viewFile];
        $this->assertSame($expected, $compiler->inlineViewSource($contents));
        $this->assertSame($expected, $compiler->inlineViewSource($contents));
    }

    public function testEmptyInlineViewsArePublished(): void
    {
        [, $viewFile] = (new BladeCompiler($this->filesystem, $this->compiledPath))->inlineViewSource('');

        $this->assertFileExists($viewFile);
        $this->assertSame(0, filesize($viewFile));
    }

    public function testTruncatedInlineViewsAreReplaced(): void
    {
        $contents = 'Hello {{ $title }}';
        $viewFile = $this->compiledPath . '/' . hash('xxh128', $contents) . '.blade.php';
        file_put_contents($viewFile, 'truncated');

        (new BladeCompiler($this->filesystem, $this->compiledPath))->inlineViewSource($contents);
        $this->assertSame($contents, file_get_contents($viewFile));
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
        $compiler = new BladeCompiler($this->filesystem, $this->compiledPath);
        $compiler->component('custom', CustomResolutionComponent::class);
        $compiled = $compiler->compileString('<x-custom title="custom" id="example" />');

        $this->assertSame('foo', CustomResolutionComponent::resolve(['title' => 'custom'])->title);
        $this->assertStringContainsString("::resolve(['title' => 'custom'])", $compiled);
        $this->assertStringContainsString("->withAttributes(['id' => 'example'])", $compiled);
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

    public function testViewMethodUsesTheCurrentApplicationFactory(): void
    {
        $component = new TestRegularViewComponentUsingViewMethod;
        $first = Double::for(View::class)->strict();
        $this->viewFactory->expects('make')->with('alert', [], [])->returns($first);
        $this->assertSame($first, $component->render());

        $replacement = Double::for(Factory::class)->strict();
        $second = Double::for(View::class)->strict();
        $replacement->expects('make')->with('alert', [], [])->returns($second);
        Container::getInstance()->instance(FactoryContract::class, $replacement);

        $this->assertSame($second, $component->render());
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

    public function render(): RawTemplate
    {
        return new RawTemplate('Hello {{ $title }}');
    }
}

final class CustomResolutionComponent extends TestInlineViewComponent
{
    protected static function extractConstructorParameters(): array
    {
        return [];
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
