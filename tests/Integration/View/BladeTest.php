<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\View;

use ArgumentCountError;
use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Contracts\View\ViewCompilationException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Blade;
use Hypervel\Support\Facades\View;
use Hypervel\Support\HtmlString;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\View\Compilers\Compiler;
use Hypervel\View\Component;
use Hypervel\View\ComponentAttributeBag;
use Hypervel\View\Factory;
use Hypervel\View\RawTemplate;
use Hypervel\View\ViewException;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Override;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

use function compact;
use function hash;
use function Hypervel\Filesystem\join_paths;
use function ob_get_clean;
use function ob_start;
use function realpath;
use function str_contains;
use function str_repeat;
use function str_replace;
use function trim;

class BladeTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Clear compiled views after the test.
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->artisan('view:clear')->assertSuccessful();

        parent::tearDown();
    }

    public function testRenderingBladeString(): void
    {
        $this->assertSame('Hello Taylor', Blade::render('Hello {{ $name }}', ['name' => 'Taylor']));
    }

    public function testFragmentSelectionRendersOnceInRequestedOrder(): void
    {
        $renders = 0;
        $view = $this->app->make(Factory::class)->inlineView(
            '@fragment("first"){{ $next() }}@endfragment @fragment("empty")@endfragment @fragment("last"){{ "0" }}@endfragment',
            ['next' => static function () use (&$renders): int {
                return ++$renders;
            }],
        );

        $this->assertSame('010', $view->fragmentsIf(true, ['last', 'empty', 'first', 'last']));
        $this->assertSame(1, $renders);
        $this->assertSame('', $view->fragments([]));
        $this->assertSame('20', $view->fragments());
        $this->assertSame('', $view->fragment('empty')->toHtml());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('missing');
        $view->fragment('missing');
    }

    public function testNestedFragmentSelectionsStayWithTheirOwnView(): void
    {
        $factory = $this->app->make(Factory::class);
        $inner = $factory->inlineView('@fragment("inner"){{ "child" }}@endfragment', []);
        $outer = $factory->inlineView('@fragment("outer"){{ "parent" }}@endfragment @fragment("selected"){{ $select() }}@endfragment', [
            'select' => $inner->fragments(...),
        ]);

        $this->assertSame('parentchild', $outer->fragments());
    }

    public function testClassDirectiveEscapesAttributeValue(): void
    {
        $html = Blade::render('<div @class(["bg-$theme-500" => true, "font-bold"])></div>', [
            'theme' => '"><script>alert(1)</script>',
        ]);

        $this->assertSame('<div class="bg-&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;-500 font-bold"></div>', $html);
    }

    public function testClassDirectiveDoesNotDoubleEncodeEscapedValues(): void
    {
        $html = Blade::render('<div @class([e($theme)])></div>', ['theme' => 'a&b']);

        $this->assertSame('<div class="a&amp;b"></div>', $html);
    }

    public function testStyleDirectiveEscapesAttributeValue(): void
    {
        $html = Blade::render('<div @style(["background-color: $color"])></div>', [
            'color' => '"><script>alert(1)</script>',
        ]);

        $this->assertSame('<div style="background-color: &quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;;"></div>', $html);
    }

    public function testStyleDirectiveKeepsQuotedValuesInsideAttribute(): void
    {
        $html = Blade::render(<<<'BLADE'
<div @style(['font-family: "Fira Code", monospace'])></div>
BLADE);

        $this->assertSame('<div style="font-family: &quot;Fira Code&quot;, monospace;"></div>', $html);
    }

    public function testMethodDirectiveEscapesAttributeValue(): void
    {
        $this->assertSame(
            '<input type="hidden" name="_method" value="PUT">',
            Blade::render('@method("PUT")')
        );

        $this->assertSame(
            '<input type="hidden" name="_method" value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;">',
            Blade::render('@method($method)', ['method' => '"><script>alert(1)</script>'])
        );
    }

    public function testCaughtRenderFailureRestoresParentLoopAndOnceBlocks(): void
    {
        $render = function (): string {
            $fail = static fn () => view('renderable-exception', ['exception' => new RuntimeException('nested failure')])->renderSections();

            try {
                return Blade::render(<<<'BLADE'
                    @once("child")discarded @endonce
                    @section("title")child @overwrite
                    @push("scripts", "child")
                    @foreach ([1] as $item){{ $fail() }}@endforeach
                    BLADE, compact('fail'));
            } catch (ViewException $exception) {
                $this->assertStringContainsString('nested failure', $exception->getMessage());

                return 'fallback';
            }
        };

        $output = Blade::render(<<<'BLADE'
            @section("title", "parent")
            @push("scripts", "parent")
            @once("42")before;@endonce
            @foreach ([1, 2] as $item){{ $render() }}:{{ $loop->iteration }};@endforeach
            @once("42")duplicate;@endonce
            @once("child")after;@endonce
            @yield("title")/@stack("scripts")
            BLADE, compact('render'));

        $this->assertSame('before;fallback:1;fallback:2;after;parent/parent', $output);
        $this->assertSame('next;', Blade::render('@once("42")next;@endonce'));
    }

    #[DefineEnvironment('withViewCacheDisabled')]
    public function testOnceIdsSurviveRecompilationAndNestedDirectives(): void
    {
        Blade::directive('insertOnce', static fn (): string => Blade::compileString('@once<i></i>@endonce'));
        $render = static fn (): string => Blade::render('@insertOnce @insertOnce @once<b></b>@endonce');

        $this->assertSame('<i></i> <i></i> <b></b>|', Blade::render('{!! $render() !!}|{!! trim($render()) !!}', compact('render')));
    }

    public function testOnceChecksAndRecordsTheSameId(): void
    {
        $calls = 0;
        $next = static function () use (&$calls): string {
            return 'key' . ++$calls;
        };

        $this->assertSame('first', trim(Blade::render('@once($next())first @endonce @once("key1")duplicate @endonce', compact('next'))));
        $this->assertSame(1, $calls);
    }

    public function testPrecompilerCanNestCompiledComponentsLoopsAndVerbatimBlocks(): void
    {
        Blade::precompiler(static function (string $template): string {
            if (! str_contains($template, '<extra/>')) {
                return $template;
            }

            $inner = Blade::compileString('@forelse([] as $item) x @empty<x-link href="/">Home</x-link>@endforelse');

            return Blade::compileString('<x-slot-panel title="Page">@verbatim inner@endverbatim' . str_replace('<extra/>', $inner, $template) . '</x-slot-panel>');
        });

        $html = Blade::render('@verbatim outer@endverbatim @forelse([1] as $item)<extra/>@empty outer-empty @endforelse');

        $this->assertSame('<div >Page|inner outer <a href="/">Home</a>|hidden</div>', trim($html));
    }

    public function testCaughtComponentFailureRestoresConsumableData(): void
    {
        $outer = function (): HtmlString {
            View::startComponent('renderable-exception', ['theme' => 'inner', 'exception' => new RuntimeException('failed')]);

            try {
                View::renderComponent();
            } catch (ViewException $exception) {
                $this->assertStringContainsString('failed', $exception->getMessage());

                return new HtmlString(View::getConsumableComponentData('theme'));
            }

            $this->fail('Expected the inner component to fail.');
        };

        $this->assertSame('outer', Blade::render('@component($outer, ["theme" => "outer"]) @endcomponent', compact('outer')));
    }

    public function testNestedTranslationBlocksKeepTheirOwnReplacements(): void
    {
        $this->assertSame('Hello outer Hi inner', Blade::render(
            '@lang(["name" => "outer"])Hello :name @lang(["name" => "inner"])Hi :name @endlang @endlang'
        ));
    }

    public function testRenderingBladeStringDoesNotResolveOrDeleteAMatchingNamedView(): void
    {
        $files = new Filesystem;
        $directory = ParallelTesting::tempDir('BladeRawTemplateCollision');
        $viewPath = $directory . '/literal-collision.blade.php';

        try {
            $files->deleteDirectory($directory);
            $files->ensureDirectoryExists($directory);
            $files->put($viewPath, 'Named application view');
            View::addLocation($directory);

            $this->assertTrue(View::exists('literal-collision'));
            $this->assertSame('literal-collision', Blade::renderUncached('literal-collision'));
            $this->assertTrue($files->exists($viewPath));
            $this->assertSame('Named application view', View::make('literal-collision')->render());
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    #[DefineEnvironment('withViewCacheEnabled')]
    public function testRenderingSameUncachedBladeStringTwiceWithViewCacheEnabled(): void
    {
        $this->assertSame('Hello Taylor', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Taylor']));
        $this->assertSame('Hello Taylor', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Taylor']));
    }

    #[DefineEnvironment('withViewCacheDisabled')]
    public function testRenderingSameUncachedBladeStringTwiceWithViewCacheDisabled(): void
    {
        $this->assertSame('Hello Taylor', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Taylor']));
        $this->assertSame('Hello Taylor', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Taylor']));
    }

    public function testRenderRejectsTheFormerDeletionFlag(): void
    {
        $this->expectException(ArgumentCountError::class);
        $this->expectExceptionMessageIsOrContains('renderUncached');

        Blade::render('hello', [], true);
    }

    public function testUncachedRendersLeaveNoRememberedCompiledPaths(): void
    {
        $compiler = $this->app->make('blade.compiler');
        $remembered = new ReflectionProperty(Compiler::class, 'compiledPaths');

        $this->assertSame('Hello Taylor', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Taylor']));

        try {
            $inner = "start\n{{ throw new \\RuntimeException(\"failed\") }}";
            $outer = '{{ $render() }}';
            Blade::renderUncached($outer, ['render' => static fn (): string => Blade::renderUncached($inner)]);
            $this->fail('Expected the render to fail.');
        } catch (ViewException $exception) {
            $this->assertSame(2, $exception->getLine());
            $this->assertSame(
                'failed (View: __components::' . hash('xxh128', $inner) . ') (View: __components::' . hash('xxh128', $outer) . ')',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], $remembered->getValue($compiler));
    }

    #[DefineEnvironment('withViewCacheDisabled')]
    public function testUncachedRenderDoesNotBreakOtherRendersOfTheSameTemplate(): void
    {
        $component = new HelloComponent('Taylor');
        $compiledFiles = fn (): array => scandir(config('view.compiled'));

        $this->assertSame('Hello Taylor', Blade::renderComponent($component));
        $files = $compiledFiles();
        $this->assertSame('Hello Ana', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Ana']));
        $this->assertSame('Hello Taylor', Blade::renderComponent($component));

        $overlapped = false;
        View::composer('__components::*', function () use (&$overlapped): void {
            if (! $overlapped) {
                $overlapped = true;
                $this->assertSame('Hello Ben', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Ben']));
            }
        });

        $this->assertSame('Hello Ana', Blade::renderUncached('Hello {{ $name }}', ['name' => 'Ana']));
        $this->assertTrue($overlapped);
        $this->assertSame($files, $compiledFiles());
    }

    public function testRenderingBladeLongMaxpathlenString(): void
    {
        $longString = str_repeat('a', PHP_MAXPATHLEN);

        $result = Blade::render($longString . '{{ $name }}', ['name' => 'a']);

        $this->assertSame($longString . 'a', $result);
    }

    #[RunInSeparateProcess]
    public function testRenderingBladeLongMaxpathlenStringWithExactLength(): void
    {
        for ($i = PHP_MAXPATHLEN - 200; $i <= PHP_MAXPATHLEN + 1; ++$i) {
            $longString = str_repeat('x', $i);

            $result = Blade::render($longString);

            $this->assertSame($longString, $result);
        }
    }

    public function testRenderingBladeComponentInstance(): void
    {
        $component = new HelloComponent('Taylor');

        $this->assertSame('Hello Taylor', Blade::renderComponent($component));
    }

    public function testComponentDataReachesViewsReturnedDirectlyOrByClosure(): void
    {
        $component = new class extends Component {
            public string $name = 'Taylor';

            public bool $deferred = false;

            public function render(): ViewContract|Closure
            {
                return $this->deferred ? static fn (): ViewContract => view('hello') : view('hello');
            }
        };

        $this->assertSame('Hello Taylor', trim(Blade::renderComponent($component)));
        $component->deferred = true;
        $component->name = 'Ashley';
        $this->assertSame('Hello Ashley', trim(Blade::renderComponent($component)));
    }

    public function testMissingComponentViewFailsUntilTheViewExists(): void
    {
        $component = new class extends Component {
            public function render(): string
            {
                return 'greeting';
            }
        };

        try {
            Blade::renderComponent($component);
            $this->fail('A missing component view must not render its name as text.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('View [greeting] not found', $exception->getMessage());
        }

        $directory = ParallelTesting::tempDir('ComponentGreeting');
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory);
        try {
            $files->put($directory . '/greeting.blade.php', 'Hello');
            View::addLocation($directory);
            $this->assertSame('Hello', Blade::renderComponent($component));
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    public function testComponentClosureCanChooseNamedAndInlineViewsWithTheSameText(): void
    {
        $component = new class extends Component {
            public string $name = 'World';

            public bool $inline = false;

            public function render(): Closure
            {
                return static fn (array $data): RawTemplate|string => $data['inline'] ? new RawTemplate('hello') : 'hello';
            }
        };

        $this->assertSame('Hello World', trim(Blade::renderComponent($component)));
        $component->inline = true;
        $this->assertSame('hello', Blade::renderComponent($component));
        $component->inline = false;
        $this->assertSame('Hello World', trim(Blade::renderComponent($component)));
    }

    public function testRenderingRawTemplateClosureComponentInstance(): void
    {
        $component = new RawTemplateClosureComponent('Taylor');

        $this->assertSame('Hello Taylor', Blade::renderComponent($component));
    }

    public function testRawTemplateIsNeverResolvedAsAViewName(): void
    {
        $this->assertTrue(View::exists('hello'));

        $component = new RawTemplateViewNameComponent;

        $this->assertSame('hello', Blade::renderComponent($component));
    }

    public function testBasicBladeRendering(): void
    {
        $view = View::make('hello', ['name' => 'Taylor'])->render();

        $this->assertSame('Hello Taylor', trim($view));
    }

    public function testRenderingAComponent(): void
    {
        $view = View::make('uses-panel', ['name' => 'Taylor'])->render();

        $this->assertSame('<div class="ml-2">
    Hello Taylor
</div>', trim($view));
    }

    public function testRenderingADynamicComponent(): void
    {
        $view = View::make('uses-panel-dynamically', ['name' => 'Taylor'])->render();

        $this->assertSame('<div class="ml-2" wire:model="foo" wire:model.lazy="bar">
    Hello Taylor
</div>', trim($view));
    }

    public function testRenderingTheSameDynamicComponentWithDifferentAttributes(): void
    {
        $view = View::make('varied-dynamic-calls')->render();

        $this->assertSame('<span class="text-medium">
    Hello Taylor
</span>
<span >
    Hello Samuel
</span>', trim($view));
    }

    public function testInlineLinkTypeAttributesDontAddExtraSpacingAtEnd(): void
    {
        $view = View::make('uses-link')->render();

        $this->assertSame('This is a sentence with a <a href="https://hypervel.org">link</a>.', trim($view));
    }

    public function testAppendableAttributes(): void
    {
        $view = View::make('uses-appendable-panel', ['name' => 'Taylor', 'withInjectedValue' => true])->render();

        $this->assertSame('<div class="mt-4 bg-gray-100" data-controller="inside-controller outside-controller" foo="bar">
    Hello Taylor
</div>', trim($view));

        $view = View::make('uses-appendable-panel', ['name' => 'Taylor', 'withInjectedValue' => false])->render();

        $this->assertSame('<div class="mt-4 bg-gray-100" data-controller="inside-controller" foo="bar">
    Hello Taylor
</div>', trim($view));
    }

    public function testNestedAnonymousAttributeProxyingWorksCorrectly(): void
    {
        $view = View::make('uses-child-input')->render();

        $this->assertSame('<input class="disabled-class" foo="bar" type="text" disabled />', trim($view));
    }

    public function testConsumeDefaults(): void
    {
        $view = View::make('consume')->render();

        $this->assertSame('<h1>Menu</h1>
<div>Slot: A, Color: orange, Default: foo</div>
<div>Slot: B, Color: red, Default: foo</div>
<div>Slot: C, Color: blue, Default: foo</div>
<div>Slot: D, Color: red, Default: foo</div>
<div>Slot: E, Color: red, Default: foo</div>
<div>Slot: F, Color: yellow, Default: foo</div>', trim($view));
    }

    public function testConsumeWithProps(): void
    {
        $view = View::make('consume', ['color' => 'rebeccapurple'])->render();

        $this->assertSame('<h1>Menu</h1>
<div>Slot: A, Color: orange, Default: foo</div>
<div>Slot: B, Color: rebeccapurple, Default: foo</div>
<div>Slot: C, Color: blue, Default: foo</div>
<div>Slot: D, Color: rebeccapurple, Default: foo</div>
<div>Slot: E, Color: rebeccapurple, Default: foo</div>
<div>Slot: F, Color: yellow, Default: foo</div>', trim($view));
    }

    public function testAwareReadsTheNearestExplicitInputDuringSlotCaptureAndDirectRendering(): void
    {
        $component = new class extends Component {
            public string $color = 'green';

            public function render(): RawTemplate
            {
                return new RawTemplate('<x-link href="/" color="blue"><x-menu-item>A</x-menu-item></x-link><x-menu-item>B</x-menu-item>');
            }
        };

        $this->assertSame(
            '<a href="/"><div>Slot: A, Color: blue, Default: foo</div></a><div>Slot: B, Color: green, Default: foo</div>',
            trim(Blade::renderComponent($component))
        );
    }

    public function testAnonymousAttributesStayInTheBagAndCannotReplaceSlots(): void
    {
        $content = Blade::render(<<<'BLADE'
            <x-slot-panel title="hint" slot="header" data-foo="value" __env="wrong"><x-slot:title>Title</x-slot:title>Body</x-slot-panel>
            BLADE);

        $this->assertSame('<div slot="header" data-foo="value" __env="wrong">Title|Body|hidden</div>', trim($content));
    }

    public function testNameAttributeCanBeUsedIfUsingShortSlotNames(): void
    {
        $content = Blade::render('<x-input-with-slot>
    <x-slot:input name="my_form_field" class="text-input-lg" data-test="data">Test</x-slot:input>
</x-input-with-slot>');

        $this->assertSame('<div>
    <input type="text" class="input text-input-lg" name="my_form_field" data-test="data" />
</div>', trim($content));
    }

    public function testNameAttributeCantBeUsedIfNotUsingShortSlotNames(): void
    {
        $content = Blade::render('<x-input-with-slot>
    <x-slot name="input" class="text-input-lg" data-test="data">Test</x-slot>
</x-input-with-slot>');

        $this->assertSame('<div>
    <input type="text" class="input text-input-lg" data-test="data" />
</div>', trim($content));
    }

    public function testBoundNameAttributeCanBeUsedIfUsingShortSlotNames(): void
    {
        $content = Blade::render('<x-input-with-slot>
    <x-slot:input :name="\'my_form_field\'" class="text-input-lg" data-test="data">Test</x-slot:input>
</x-input-with-slot>');

        $this->assertSame('<div>
    <input type="text" class="input text-input-lg" name="my_form_field" data-test="data" />
</div>', trim($content));
    }

    public function testBoundNameAttributeCanBeUsedIfUsingShortSlotNamesAndNotFirstAttribute(): void
    {
        $content = Blade::render('<x-input-with-slot>
    <x-slot:input class="text-input-lg" :name="\'my_form_field\'" data-test="data">Test</x-slot:input>
</x-input-with-slot>');

        $this->assertSame('<div>
    <input type="text" class="input text-input-lg" name="my_form_field" data-test="data" />
</div>', trim($content));
    }

    public function testDynamicComponentForwardsTextAndNullSlots(): void
    {
        $template = '<x-dynamic-component component="slot-panel" title="fallback">@slot("title", $title)Body</x-dynamic-component>';

        $this->assertSame('<div >&lt;Title&gt;|Body|hidden</div>', trim(Blade::render($template, ['title' => '<Title>'])));
        $this->assertSame('<div >|Body|hidden</div>', trim(Blade::render($template, ['title' => null])));
    }

    public function testDynamicComponentSlotAttributesAreNotCompiledAsBlade(): void
    {
        $payload = '{{ 7191 * 2 }}';

        $static = Blade::render('<x-input-with-slot>
    <x-slot:input :data-x="$payload">Test</x-slot:input>
</x-input-with-slot>', ['payload' => $payload]);

        $dynamic = Blade::render('<x-dynamic-component component="input-with-slot">
    <x-slot:input :data-x="$payload">Test</x-slot:input>
</x-dynamic-component>', ['payload' => $payload]);

        $this->assertStringContainsString('data-x="{{ 7191 * 2 }}"', $static);
        $this->assertStringNotContainsString('14382', $dynamic);
        $this->assertSame(trim($static), trim($dynamic));
    }

    #[DefineEnvironment('withViewCacheDisabled')]
    public function testDynamicComponentUsesUpdatedRegistration(): void
    {
        Blade::component('greeting', HelloComponent::class);
        $template = '<x-dynamic-component component="greeting" name="Sam" />';
        $this->assertSame('Hello Sam', trim(Blade::render($template)));

        Blade::component('greeting', AttributesHelloComponent::class);
        $this->assertSame('<div >Hello Sam</div>', trim(Blade::render($template)));
    }

    public function testDynamicComponentRendersBoundAttributesLikeClassComponentTag(): void
    {
        Blade::component('attributes-hello', AttributesHelloComponent::class);

        $data = [
            'name' => 'Taylor & Co',
            'title' => '"Quotes" & <tags>',
            'bag' => new ComponentAttributeBag(['class' => 'a&amp;b']),
        ];

        foreach ([':title="$title"', 'title="{{ $title }}"', ':class="$title" :attributes="$bag"'] as $attributes) {
            $static = Blade::render('<x-attributes-hello :name="$name" ' . $attributes . ' />', $data);
            $dynamic = Blade::render('<x-dynamic-component component="attributes-hello" :name="$name" ' . $attributes . ' />', $data);

            $this->assertSame(trim($static), trim($dynamic));
        }

        $this->assertSame(
            '<div title="&quot;Quotes&quot; &amp; &lt;tags&gt;">Hello Taylor &amp; Co</div>',
            trim(Blade::render('<x-dynamic-component component="attributes-hello" :name="$name" :title="$title" />', $data))
        );
    }

    public function testForwardingSeparatesPropsAndEvaluatesExpressionsInTheParentScopeOnce(): void
    {
        Blade::component('item', NestedItemComponent::class);
        $attributes = new ComponentAttributeBag(['icon-name' => 'ambient', 'extra' => 'other']);
        $calls = 0;
        $next = static function () use (&$calls): string {
            ++$calls;

            return 'Sam & Pat';
        };

        $rendered = Blade::render(<<<'BLADE'
            <x-item><x-item {{ $attributes->only("icon-name") }} :data-parent="$component->iconName" />{{ $component->iconName }}</x-item>
            <x-item :icon-name="null" :attributes="$attributes" />
            <x-dynamic-component component="item" :attributes="$attributes" />
            <x-panel :name="$next()" />
            BLADE, compact('attributes', 'next'));

        $this->assertStringContainsString('[default ][ambient data-parent="default"]default', $rendered);
        $this->assertStringContainsString('[null extra="other"]', $rendered);
        $this->assertStringContainsString('[ambient extra="other"]', $rendered);
        $this->assertStringContainsString('Hello Sam &amp; Pat', $rendered);
        $this->assertSame(1, $calls);
    }

    public function testQuotedComponentAttributesPreserveLiteralAndRuntimeText(): void
    {
        Blade::stringable(static fn (HtmlString $label): string => 'A & ' . $label->toHtml());

        $rendered = Blade::render(<<<'BLADE'
            <x-panel @click="save()" @error="fail()" :name="'<x-panel />'" :title="'{{ name }}</x-slot>'" data-note="@verbatim O'Brien@endverbatim" />
            <x-panel name="one" title="C:\files\&quot; {{ $label }}" data-label="{!! $label !!}" data-example="&lbrace;&lbrace; text &rbrace;&rbrace;" />
            BLADE, ['label' => new HtmlString('B &amp; C')]);

        $this->assertStringContainsString('title="C:\files\&quot; A &amp; B &amp;amp; C"', $rendered);
        $this->assertStringContainsString('data-label="A &amp; B &amp;amp; C"', $rendered);
        $this->assertStringContainsString('data-example="{{ text }}"', $rendered);
        $this->assertStringContainsString('@click="save()" @error="fail()" title="{{ name }}&lt;/x-slot&gt;" data-note=" O&#039;Brien"', $rendered);
        $this->assertStringContainsString('Hello &lt;x-panel /&gt;', $rendered);
    }

    public function testDuplicateBagsCannotSilentlyDiscardAttributes(): void
    {
        $this->expectException(ViewCompilationException::class);
        Blade::compileString('<x-panel {{ $attributes }} :attributes="$other" />');
    }

    public function testDynamicComponentNamesAreNotCompiledAsBlade(): void
    {
        $cases = [
            ['<x-dynamic-component :component="$payload" />', 'mail::a{{ 7191 * 2 }}'],
            ['<x-dynamic-component component="link" href="#"><x-slot :name="$payload">inner</x-slot></x-dynamic-component>', 'h"><?php echo 7191 * 2; ?>'],
            ['<x-dynamic-component component="panel" :attributes="new \Hypervel\View\ComponentAttributeBag([\'name\' => \'Sam\', $payload => 1])" />', "y'])?><?=7191*2?><?php if(0):?>"],
            ['<x-dynamic-component :component="$payload" />', "link\n"],
            ['<x-dynamic-component component="link" href="#"><x-slot :name="$payload">inner</x-slot></x-dynamic-component>', "title\n"],
            ['<x-dynamic-component component="panel" :attributes="new \Hypervel\View\ComponentAttributeBag([\'name\' => \'Sam\', $payload => 1])" />', "data\n"],
        ];

        foreach ($cases as [$template, $payload]) {
            ob_start();

            try {
                Blade::render($template, ['payload' => $payload]);
                $this->fail('Expected the invalid name to be rejected.');
            } catch (ViewException $e) {
                while ($e instanceof ViewException) {
                    $e = $e->getPrevious();
                }

                $this->assertInstanceOf(InvalidArgumentException::class, $e);
            } finally {
                $this->assertStringNotContainsString('14382', ob_get_clean());
            }
        }
    }

    public function testNoNamePassedToSlotUsesDefaultName(): void
    {
        $content = Blade::render('<x-link href="#"><x-slot>default slot</x-slot></x-link>');

        $this->assertSame('<a href="#">default slot</a>', trim($content));
    }

    public function testViewCacheCommandHandlesConfiguredBladeExtensions(): void
    {
        View::addExtension('sh', 'blade');
        $this->artisan('view:cache')->assertSuccessful();

        $compiledFiles = Finder::create()->in(config('view.compiled'))->files();
        $found = collect($compiledFiles)
            ->contains(fn (SplFileInfo $file) => str_contains($file->getContents(), 'echo "<?php echo e($scriptMessage); ?>" > output.log'));
        $this->assertTrue($found);
    }

    public function testIncludeScopedDoesNotInheritParentScope(): void
    {
        // Regular @include passes parent scope variables
        $regularInclude = View::make('uses-include-regular', [
            'parentVar' => 'parent-value',
            'explicitVar' => 'explicit-value',
        ])->render();

        $this->assertSame('Parent: parent-value, Explicit: explicit-value', trim($regularInclude));

        // @includeIsolated does not pass parent scope variables.
        $scopedInclude = View::make('uses-include-scoped', [
            'parentVar' => 'parent-value',
            'explicitVar' => 'explicit-value',
        ])->render();

        $this->assertSame('Parent: undefined, Explicit: explicit-value', trim($scopedInclude));
    }

    public function testViewCacheCommandDeduplicatesPathsBeforeCompiling(): void
    {
        View::addNamespace('templates', join_paths(__DIR__, 'Fixtures', 'templates'));
        View::addNamespace('components', join_paths(__DIR__, 'Fixtures', 'templates', 'components'));

        $path = realpath(__DIR__ . '/Fixtures/templates/components/panel.blade.php');
        $compiler = Double::for(Blade::getFacadeRoot())->passthru();
        Blade::swap($compiler);

        $this->artisan('view:cache')->assertSuccessful();

        $compiler->received('compile')->with($path)->times(1);
    }

    public function testViewCacheCommandCompilesNamespacedViewsAtThePathTheyRenderFrom(): void
    {
        View::addNamespace('components', join_paths(__DIR__, 'Fixtures', 'templates', 'components', '..', 'components'));

        $this->artisan('view:cache')->assertSuccessful();

        $this->assertFileExists(Blade::getCompiledPath(View::getFinder()->find('components::panel')));
    }

    /**
     * Configure the Blade fixture templates.
     */
    #[Override]
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('view.paths', [__DIR__ . '/Fixtures/templates']);
    }

    /**
     * Enable compiled view caching.
     */
    protected function withViewCacheEnabled(ApplicationContract $app): void
    {
        $app->make('config')->set('view.cache', true);
    }

    /**
     * Disable compiled view caching.
     */
    protected function withViewCacheDisabled(ApplicationContract $app): void
    {
        $app->make('config')->set('view.cache', false);
    }
}

final class NestedItemComponent extends Component
{
    public function __construct(public ?string $iconName = 'default')
    {
    }

    public function render(): RawTemplate
    {
        return new RawTemplate('[{{ $iconName ?? "null" }} {{ $attributes }}]{{ $slot }}');
    }
}

class HelloComponent extends Component
{
    public string $name;

    /**
     * Create a greeting component.
     */
    public function __construct(string $name)
    {
        $this->name = $name;
    }

    /**
     * Get the greeting template.
     */
    public function render(): RawTemplate
    {
        return new RawTemplate('Hello {{ $name }}');
    }
}

class AttributesHelloComponent extends Component
{
    /**
     * Create a greeting component.
     */
    public function __construct(public string $name)
    {
    }

    /**
     * Get the greeting template with the component attributes.
     */
    public function render(): RawTemplate
    {
        return new RawTemplate('<div {{ $attributes }}>Hello {{ $name }}</div>');
    }
}

class RawTemplateClosureComponent extends Component
{
    /**
     * Create a greeting component.
     */
    public function __construct(public string $name)
    {
    }

    /**
     * Get a closure that returns the greeting template.
     */
    public function render(): Closure
    {
        return function (array $data): RawTemplate {
            return new RawTemplate('Hello {{ $name }}');
        };
    }
}

class RawTemplateViewNameComponent extends Component
{
    /**
     * Get a template that matches an application view name.
     */
    public function render(): RawTemplate
    {
        return new RawTemplate('hello');
    }
}
