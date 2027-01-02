<?php

declare(strict_types=1);

namespace Hypervel\Tests\Inertia;

use Hypervel\Context\CoroutineContext;
use Hypervel\Inertia\InertiaState;
use Hypervel\Inertia\Ssr\Gateway;
use Hypervel\Support\Facades\Blade;
use Hypervel\Support\Facades\Config;
use Hypervel\Tests\Inertia\Fixtures\FakeGateway;
use Hypervel\View\ViewException;
use JsonException;

use function glob;
use function substr_count;
use function trim;

class ComponentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(Gateway::class, FakeGateway::class);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function renderView(string $contents, array $data = []): string
    {
        $state = InertiaState::current();
        $state->page = $data['page'] ?? [];

        return Blade::renderUncached($contents, $data);
    }

    /**
     * Reset InertiaState between renders within the same test.
     */
    protected function resetInertiaState(): void
    {
        CoroutineContext::forget(InertiaState::CONTEXT_KEY);
    }

    public function testHeadComponentRendersFallbackSlotWhenSsrIsDisabled(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $view = '<x-inertia::head><title>Fallback Title</title></x-inertia::head>';

        $this->assertStringContainsString(
            '<title>Fallback Title</title>',
            $this->renderView($view, ['page' => self::EXAMPLE_PAGE_OBJECT])
        );
    }

    public function testHeadComponentRendersSsrHeadWhenSsrIsEnabled(): void
    {
        Config::set(['inertia.ssr.enabled' => true]);

        $view = '<x-inertia::head><title>Fallback Title</title></x-inertia::head>';
        $rendered = $this->renderView($view, ['page' => self::EXAMPLE_PAGE_OBJECT]);

        $this->assertStringContainsString('<title inertia>Example SSR Title</title>', $rendered);
        $this->assertStringNotContainsString('<title>Fallback Title</title>', $rendered);
    }

    public function testAppComponentRendersClientSideDivWhenSsrIsDisabled(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $view = '<x-inertia::app />';
        $rendered = $this->renderView($view, ['page' => self::EXAMPLE_PAGE_OBJECT]);

        $this->assertStringContainsString('<div id="app"></div>', $rendered);
        $this->assertStringContainsString('data-page="app"', $rendered);
    }

    public function testAppComponentEscapesHtmlTagsInThePageData(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $page = ['component' => 'Foo/Bar', 'props' => ['foo' => '</script><!--<script>'], 'url' => '/test', 'version' => ''];
        $rendered = $this->renderView('<x-inertia::app />', ['page' => $page]);

        $this->assertStringContainsString('\u003C\/script\u003E\u003C!--\u003Cscript\u003E', $rendered);
        $this->assertStringNotContainsString('<!--', $rendered);
        $this->assertSame(1, substr_count($rendered, '</script>'));
    }

    public function testAppComponentReportsPageEncodingFailures(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);
        $resource = fopen('php://memory', 'r');

        try {
            try {
                $this->renderView('<x-inertia::app />', ['page' => ['value' => $resource]]);
            } catch (ViewException $exception) {
                $this->assertInstanceOf(JsonException::class, $exception->getPrevious());

                return;
            }

            $this->fail('The unencodable page did not throw a view exception.');
        } finally {
            fclose($resource);
        }
    }

    public function testAppComponentRendersSsrBodyWhenSsrIsEnabled(): void
    {
        Config::set(['inertia.ssr.enabled' => true]);

        $view = '<x-inertia::app />';

        $this->assertSame(
            '<p>This is some example SSR content</p>',
            trim($this->renderView($view, ['page' => self::EXAMPLE_PAGE_OBJECT]))
        );
    }

    public function testAppComponentAcceptsCustomId(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $view = '<x-inertia::app id="custom" />';
        $rendered = $this->renderView($view, ['page' => self::EXAMPLE_PAGE_OBJECT]);

        $this->assertStringContainsString('<div id="custom"></div>', $rendered);
        $this->assertStringContainsString('data-page="custom"', $rendered);
    }

    public function testSsrIsOnlyDispatchedOnceWithComponents(): void
    {
        Config::set(['inertia.ssr.enabled' => true]);
        $this->app->instance(Gateway::class, $gateway = new FakeGateway);

        $view = '<x-inertia::head><title>Fallback</title></x-inertia::head><x-inertia::app />';
        $this->renderView($view, ['page' => self::EXAMPLE_PAGE_OBJECT]);

        $this->assertSame(1, $gateway->times);
    }

    public function testAppComponentMatchesDirectiveOutputWhenSsrIsDisabled(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $directive = $this->renderView('@inertia', ['page' => self::EXAMPLE_PAGE_OBJECT]);

        $this->resetInertiaState();

        $component = trim($this->renderView('<x-inertia::app />', ['page' => self::EXAMPLE_PAGE_OBJECT]));

        $this->assertSame($directive, $component);
    }

    public function testAppComponentMatchesDirectiveOutputWhenSsrIsEnabled(): void
    {
        Config::set(['inertia.ssr.enabled' => true]);
        $page = ['value' => "\xB1\x31"];

        // FakeGateway supplies the SSR result without encoding the page, proving
        // that neither rendering path performs its client-fallback encoding.
        $directive = $this->renderView('@inertia', ['page' => $page]);

        $this->resetInertiaState();

        $component = trim($this->renderView('<x-inertia::app />', ['page' => $page]));

        $this->assertSame($directive, $component);
    }

    public function testAppComponentWithCustomIdMatchesDirectiveOutput(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $directive = $this->renderView('@inertia("foo")', ['page' => self::EXAMPLE_PAGE_OBJECT]);

        $this->resetInertiaState();

        $component = trim($this->renderView('<x-inertia::app id="foo" />', ['page' => self::EXAMPLE_PAGE_OBJECT]));

        $this->assertSame($directive, $component);
    }

    public function testHeadComponentWithoutSlotMatchesDirectiveOutputWhenSsrIsDisabled(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $directive = $this->renderView('@inertiaHead', ['page' => self::EXAMPLE_PAGE_OBJECT]);

        $this->resetInertiaState();

        $component = trim($this->renderView('<x-inertia::head />', ['page' => self::EXAMPLE_PAGE_OBJECT]));

        $this->assertSame($directive, $component);
    }

    public function testHeadComponentWithoutSlotMatchesDirectiveOutputWhenSsrIsEnabled(): void
    {
        Config::set(['inertia.ssr.enabled' => true]);

        $directive = trim($this->renderView('@inertiaHead', ['page' => self::EXAMPLE_PAGE_OBJECT]));

        $this->resetInertiaState();

        $component = trim($this->renderView('<x-inertia::head />', ['page' => self::EXAMPLE_PAGE_OBJECT]));

        $this->assertSame($directive, $component);
    }

    public function testComponentsDoNotCreateCachedViewFilesPerRequest(): void
    {
        Config::set(['inertia.ssr.enabled' => true]);

        $viewCachePath = $this->app->make('config')->string('view.compiled');
        $view = '<x-inertia::head><title>Fallback</title></x-inertia::head><x-inertia::app />';

        $this->renderView($view, ['page' => self::EXAMPLE_PAGE_OBJECT]);
        $cachedViews = glob($viewCachePath . '/*.php');

        $this->resetInertiaState();

        $this->renderView($view, ['page' => ['component' => 'Different', 'props' => ['foo' => 'bar']]]);
        $this->assertSame($cachedViews, glob($viewCachePath . '/*.php'));
    }

    public function testAppComponentRendersCurrentPageNotPreviousRender(): void
    {
        Config::set(['inertia.ssr.enabled' => false]);

        $view = '<x-inertia::app />';

        $first = $this->renderView($view, ['page' => ['component' => 'FirstPage', 'props' => []]]);
        $this->assertStringContainsString('"component":"FirstPage"', $first);

        $this->resetInertiaState();

        $second = $this->renderView($view, ['page' => ['component' => 'SecondPage', 'props' => []]]);
        $this->assertStringContainsString('"component":"SecondPage"', $second);
        $this->assertStringNotContainsString('"component":"FirstPage"', $second);
    }

    public function testSsrStateIsScopedAndDoesNotLeakBetweenRequests(): void
    {
        Config::set(['inertia.ssr.enabled' => true]);

        $state1 = InertiaState::current();
        $state1->page = self::EXAMPLE_PAGE_OBJECT;
        $state1->dispatchSsr();

        $this->assertNotNull($state1->ssrResponse);

        // Simulate a request boundary by clearing the current context state.
        $this->resetInertiaState();

        $state2 = InertiaState::current();

        $this->assertNotSame($state1, $state2);
        $this->assertNull($state2->ssrResponse);
        $this->assertFalse($state2->ssrDispatched);
    }
}
