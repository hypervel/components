<?php

declare(strict_types=1);

namespace Hypervel\Tests\View;

use ArrayAccess;
use BadMethodCallException;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Renderable;
use Hypervel\Contracts\View\Engine;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Tests\TestCase;
use Hypervel\View\Engines\EngineResolver;
use Hypervel\View\Factory;
use Hypervel\View\View;
use Hypervel\View\ViewFinderInterface;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_keys;

class ViewTest extends TestCase
{
    use VerifiesDoubles;

    public function testDataCanBeSetOnView(): void
    {
        $view = $this->getView();
        $view->with('foo', 'bar');
        $view->with(['baz' => 'boom']);
        $this->assertEquals(['foo' => 'bar', 'baz' => 'boom'], $view->getData());

        $view = $this->getView();
        $view->withFoo('bar')->withBaz('boom');
        $this->assertEquals(['foo' => 'bar', 'baz' => 'boom'], $view->getData());
    }

    public function testRenderProperlyRendersView(): void
    {
        $view = $this->getView(['foo' => 'bar']);
        $view->getFactory()->expects('incrementRender')->ordered();
        $view->getFactory()->expects('callComposer')->ordered()->with(Argument::same($view));
        $view->getFactory()->expects('notifyRendering')->ordered()->with(Argument::same($view));
        $view->getFactory()->expects('notifyRendered')->never();
        $view->getFactory()->expects('mergeSharedData')->with(['foo' => 'bar'])->returns(['foo' => 'bar', 'shared' => 'foo']);
        $view->getEngine()->expects('get')->with('path', ['foo' => 'bar', 'shared' => 'foo'])->returns('contents');
        $view->getFactory()->expects('decrementRender')->ordered();
        $view->getFactory()->expects('flushStateIfDoneRendering');

        $callback = function (View $rendered, string $contents) use ($view): ?string {
            $this->assertEquals($view, $rendered);
            $this->assertSame('contents', $contents);

            return null;
        };

        $this->assertSame('contents', $view->render($callback));
    }

    public function testRenderPreservesCancellationWhileFlushingFactoryState(): void
    {
        $cancellation = new CanceledException;
        $view = $this->getView();
        $view->getFactory()->expects('incrementRender');
        $view->getFactory()->expects('callComposer')->with(Argument::same($view));
        $view->getFactory()->expects('notifyRendering')->with(Argument::same($view));
        $view->getFactory()->expects('mergeSharedData')->with([])->returns([]);
        $view->getEngine()->expects('get')->with('path', [])->throws($cancellation);
        $view->getFactory()->expects('flushState');

        try {
            $view->render();
            $this->fail('Expected cancellation to propagate.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testRenderHandlingCallbackReturnValues(): void
    {
        $view = $this->getView();
        $view->getFactory()->expects('incrementRender')->times(4);
        $view->getFactory()->expects('callComposer')->times(4);
        $view->getFactory()->expects('notifyRendering')->times(4)->with(Argument::same($view));
        $view->getFactory()->expects('mergeSharedData')->times(4)->with([])->returns(['shared' => 'foo']);
        $view->getEngine()->expects('get')->times(4)->returns('contents');
        $view->getFactory()->expects('decrementRender')->times(4);
        $view->getFactory()->expects('flushStateIfDoneRendering')->times(4);

        $this->assertSame('new contents', $view->render(function (): string {
            return 'new contents';
        }));

        $this->assertSame('', $view->render(function (): string {
            return '';
        }));

        $this->assertSame('0', $view->render(function (): string {
            return '0';
        }));

        $this->assertSame('contents', $view->render(function (): ?string {
            return null;
        }));
    }

    public function testRenderSectionsReturnsEnvironmentSections(): void
    {
        $view = new TestView(
            $factory = Double::for(Factory::class)->strict(),
            Double::for(Engine::class)->strict(),
            'view',
            'path',
            [],
        );

        $factory->expects('getSections')->with()->returns($sections = ['foo' => 'bar']);
        $factory->expects('flushStateIfDoneRendering')->with();

        $this->assertEquals($sections, $view->renderSections());
    }

    public function testSectionsAreNotFlushedWhenNotDoneRendering(): void
    {
        $view = $this->getView(['foo' => 'bar']);
        $view->getFactory()->expects('incrementRender')->times(2);
        $view->getFactory()->expects('callComposer')->times(2)->with(Argument::same($view));
        $view->getFactory()->expects('notifyRendering')->times(2)->with(Argument::same($view));
        $view->getFactory()->expects('mergeSharedData')->times(2)->with(['foo' => 'bar'])->returns(['foo' => 'bar', 'shared' => 'foo']);
        $view->getEngine()->expects('get')->times(2)->with('path', ['foo' => 'bar', 'shared' => 'foo'])->returns('contents');
        $view->getFactory()->expects('decrementRender')->times(2);
        $view->getFactory()->expects('flushStateIfDoneRendering')->times(2);

        $this->assertSame('contents', $view->render());
        $this->assertSame('contents', (string) $view);
    }

    public function testViewNestBindsASubView(): void
    {
        $view = $this->getView();
        $view->getFactory()->expects('make')->with('foo', ['data']);
        $result = $view->nest('key', 'foo', ['data']);

        $this->assertInstanceOf(View::class, $result);
    }

    public function testViewAcceptsArrayableImplementations(): void
    {
        $arrayable = new class implements Arrayable {
            /**
             * Get the instance as an array.
             */
            public function toArray(): array
            {
                return ['foo' => 'bar', 'baz' => ['qux', 'corge']];
            }
        };

        $view = $this->getView($arrayable);

        $this->assertSame('bar', $view->foo);
        $this->assertEquals(['qux', 'corge'], $view->baz);
    }

    public function testViewGettersSetters(): void
    {
        $view = $this->getView(['foo' => 'bar']);
        $this->assertSame('view', $view->name());
        $this->assertSame('path', $view->getPath());
        $data = $view->getData();
        $this->assertSame('bar', $data['foo']);
        $view->setPath('newPath');
        $this->assertSame('newPath', $view->getPath());
    }

    public function testViewArrayAccess(): void
    {
        $view = $this->getView(['foo' => 'bar']);
        $this->assertInstanceOf(ArrayAccess::class, $view);
        $this->assertTrue($view->offsetExists(offset: 'foo'));
        $this->assertSame('bar', $view->offsetGet(offset: 'foo'));
        $view->offsetSet(offset: 'foo', value: 'baz');
        $this->assertSame('baz', $view->offsetGet(offset: 'foo'));
        $view->offsetUnset(offset: 'foo');
        $this->assertFalse($view->offsetExists(offset: 'foo'));
    }

    public function testViewConstructedWithObjectData(): void
    {
        $view = $this->getView(new DataObjectStub);
        $this->assertInstanceOf(ArrayAccess::class, $view);
        $this->assertTrue($view->offsetExists('foo'));
        $this->assertSame('bar', $view->offsetGet('foo'));
        $view->offsetSet('foo', 'baz');
        $this->assertSame('baz', $view->offsetGet('foo'));
        $view->offsetUnset('foo');
        $this->assertFalse($view->offsetExists('foo'));
    }

    public function testViewMagicMethods(): void
    {
        $view = $this->getView(['foo' => 'bar']);
        $this->assertTrue(isset($view->foo));
        $this->assertSame('bar', $view->foo);
        $view->foo = 'baz';
        $this->assertSame('baz', $view->foo);
        $this->assertEquals($view['foo'], $view->foo);
        unset($view->foo);
        $this->assertFalse(isset($view->foo));
        $this->assertFalse($view->offsetExists('foo'));
    }

    public function testViewBadMethod(): void
    {
        $this->expectExceptionObject(new BadMethodCallException('Method Hypervel\View\View::badMethodCall does not exist.'));

        $view = $this->getView();
        $view->badMethodCall();
    }

    public function testViewGatherDataWithRenderable(): void
    {
        $view = $this->getView();
        $view->getFactory()->expects('incrementRender')->ordered();
        $view->getFactory()->expects('callComposer')->ordered()->with(Argument::same($view));
        $view->getFactory()->expects('notifyRendering')->ordered()->with(Argument::same($view));
        $view->getEngine()->expects('get')->returns('contents');
        $view->getFactory()->expects('decrementRender')->ordered();
        $view->getFactory()->expects('flushStateIfDoneRendering');

        $view->renderable = Double::for(Renderable::class)->strict();
        $view->renderable->expects('render')->returns('text');
        $view->getFactory()->expects('mergeSharedData')->with(['renderable' => $view->renderable])->returns([
            'shared' => 'foo',
            'renderable' => $view->renderable,
        ]);
        $this->assertSame('contents', $view->render());
    }

    public function testViewRenderSections(): void
    {
        $view = $this->getView();
        $view->getFactory()->expects('incrementRender')->ordered();
        $view->getFactory()->expects('callComposer')->ordered()->with(Argument::same($view));
        $view->getFactory()->expects('notifyRendering')->ordered()->with(Argument::same($view));
        $view->getFactory()->expects('mergeSharedData')->with([])->returns(['shared' => 'foo']);
        $view->getEngine()->expects('get')->returns('contents');
        $view->getFactory()->expects('decrementRender')->ordered();
        $view->getFactory()->expects('flushStateIfDoneRendering');

        $view->getFactory()->expects('getSections')->returns(['foo', 'bar']);
        $sections = $view->renderSections();
        $this->assertSame('foo', $sections[0]);
        $this->assertSame('bar', $sections[1]);
    }

    public function testWithErrors(): void
    {
        $view = $this->getView();
        $shared = (new ViewErrorBag)->put('profile', new MessageBag(['name' => 'Required']));
        $view->getFactory()->allows('shared')->with('errors')->returns($shared);
        $errors = ['foo' => 'bar', 'qu' => 'ux'];
        $this->assertSame($view, $view->withErrors($errors));
        $this->assertInstanceOf(ViewErrorBag::class, $view->errors);
        $foo = $view->errors->get('foo');
        $this->assertSame('bar', $foo[0]);
        $qu = $view->errors->get('qu');
        $this->assertSame('ux', $qu[0]);
        $data = ['foo' => 'baz'];
        $this->assertSame($view, $view->withErrors(new MessageBag($data)));
        $foo = $view->errors->get('foo');
        $this->assertSame('baz', $foo[0]);
        $foo = $view->errors->getBag('default')->get('foo');
        $this->assertSame('baz', $foo[0]);
        $this->assertSame($view, $view->withErrors(new MessageBag($data), 'login'));
        $this->assertSame(['baz'], $view->errors->getBag('default')->get('foo'));
        $this->assertSame(['Required'], $view->errors->getBag('profile')->get('name'));
        $this->assertSame(['profile'], array_keys($shared->getBags()));
        $foo = $view->errors->getBag('login')->get('foo');
        $this->assertSame('baz', $foo[0]);
    }

    public function testRenderingObserverIsCalled(): void
    {
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $observedView = null;
        $factory->observeRendering(function ($view) use (&$observedView) {
            $observedView = $view;
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->returns('contents');
        $events->allows('hasListeners')->returns(false);

        $view = new View($factory, $engine, 'test', 'path');
        $view->render();

        $this->assertSame($view, $observedView);
    }

    public function testRenderingObserversNotClearedByFlushState(): void
    {
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $observerCalled = false;
        $factory->observeRendering(function () use (&$observerCalled) {
            $observerCalled = true;
        });

        $factory->flushState();

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->returns('contents');
        $events->allows('hasListeners')->returns(false);

        $view = new View($factory, $engine, 'test', 'path');
        $view->render();

        $this->assertTrue($observerCalled);
    }

    public function testMultipleRenderingObserversAreAllCalled(): void
    {
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $order = [];
        $factory->observeRendering(function () use (&$order) {
            $order[] = 'first';
        });
        $factory->observeRendering(function () use (&$order) {
            $order[] = 'second';
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->returns('contents');
        $events->allows('hasListeners')->returns(false);

        $view = new View($factory, $engine, 'test', 'path');
        $view->render();

        $this->assertSame(['first', 'second'], $order);
    }

    public function testRenderedObserverRunsAfterEngineAtTheSameRenderDepth(): void
    {
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $order = [];
        $observedView = null;
        $observedException = null;
        $factory->observeRendering(function () use (&$order): void {
            $order[] = 'rendering';
        });
        $factory->observeRendered(function ($view, $exception) use ($factory, &$order, &$observedView, &$observedException): void {
            $order[] = 'rendered';
            $observedView = $view;
            $observedException = $exception;

            $this->assertFalse($factory->doneRendering());
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->resolves(function () use (&$order): string {
            $order[] = 'engine';

            return 'contents';
        });
        $events->allows('hasListeners')->returns(false);

        $view = new View($factory, $engine, 'test', 'path');

        $this->assertSame('contents', $view->render());
        $this->assertSame(['rendering', 'engine', 'rendered'], $order);
        $this->assertSame($view, $observedView);
        $this->assertNull($observedException);
        $this->assertTrue($factory->doneRendering());
    }

    public function testRenderSectionsUsesCompletionObservers(): void
    {
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $order = [];
        $factory->observeRendering(function () use (&$order): void {
            $order[] = 'rendering';
        });
        $factory->observeRendered(function (View $view, ?Throwable $exception) use (&$order): void {
            $order[] = 'rendered';

            $this->assertSame('test', $view->name());
            $this->assertNull($exception);
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->resolves(function () use (&$order): string {
            $order[] = 'engine';

            return 'contents';
        });
        $events->allows('hasListeners')->returns(false);

        $this->assertSame([], (new View($factory, $engine, 'test', 'path'))->renderSections());
        $this->assertSame(['rendering', 'engine', 'rendered'], $order);
    }

    #[TestWith([false])]
    #[TestWith([true], 'second observer rethrows the rendering failure')]
    public function testRenderingFailureRemainsPrimaryAfterEveryRenderedObserverRuns(bool $rethrow): void
    {
        $renderingException = new RuntimeException('rendering failed');
        $completionException = new RuntimeException('completion failed');
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $observed = [];
        $factory->observeRendering(function () use ($renderingException): never {
            throw $renderingException;
        });
        $factory->observeRendered(function (View $view, ?Throwable $exception) use ($completionException, &$observed): never {
            $observed['first'] = $exception;

            throw $completionException;
        });
        $factory->observeRendered(function (View $view, ?Throwable $exception) use ($rethrow, &$observed): void {
            $observed['second'] = $exception;

            if ($rethrow && $exception !== null) {
                throw $exception;
            }
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->never();
        $events->allows('hasListeners')->returns(false);
        $reported = [];
        $this->bindReportingHandler()->allows('report')->resolves(function (Throwable $throwable) use (&$reported): void {
            $reported[] = $throwable;
        });

        try {
            (new View($factory, $engine, 'test', 'path'))->render();
            $this->fail('Expected rendering to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($renderingException, $exception);
        }

        $this->assertSame(['first' => $renderingException, 'second' => $renderingException], $observed);
        $this->assertSame([$completionException], $reported);
        $this->assertTrue($factory->doneRendering());
    }

    public function testEngineFailureIsPassedToRenderedObservers(): void
    {
        $renderingException = new RuntimeException('engine failed');
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $observedException = null;
        $factory->observeRendered(function (View $view, ?Throwable $exception) use (&$observedException): void {
            $observedException = $exception;
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->throws($renderingException);
        $events->allows('hasListeners')->returns(false);

        try {
            (new View($factory, $engine, 'test', 'path'))->render();
            $this->fail('Expected rendering to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($renderingException, $exception);
        }

        $this->assertSame($renderingException, $observedException);
    }

    public function testFirstRenderedObserverFailureIsThrownAfterEveryObserverRunsAndLaterFailuresAreReported(): void
    {
        $firstException = new RuntimeException('first completion failed');
        $secondException = new RuntimeException('second completion failed');
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $order = [];
        $factory->observeRendered(function () use ($firstException, &$order): never {
            $order[] = 'first';

            throw $firstException;
        });
        $factory->observeRendered(function () use ($secondException, &$order): never {
            $order[] = 'second';

            throw $secondException;
        });
        $factory->observeRendered(function () use (&$order): void {
            $order[] = 'third';
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->returns('contents');
        $events->allows('hasListeners')->returns(false);
        $this->bindReportingHandler()->expects('report')->with(Argument::same($secondException));

        try {
            (new View($factory, $engine, 'test', 'path'))->render();
            $this->fail('Expected a completion observer to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($firstException, $exception);
        }

        $this->assertSame(['first', 'second', 'third'], $order);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPreRenderCancellationIsPassedToCompletionObserversAndClearsState(bool $wrapped): void
    {
        $cancellation = new CanceledException;
        if ($wrapped) {
            $cancellation = new RuntimeException('Render cleanup failed.', previous: $cancellation);
        }
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $factory->inject('content', 'value');
        $factory->startPush('scripts', 'script');
        $factory->observeRendering(function () use ($cancellation): never {
            throw $cancellation;
        });
        $observed = null;
        $factory->observeRendered(function (View $view, ?Throwable $exception) use (&$observed): void {
            $observed = $exception;
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->never();
        $events->allows('hasListeners')->returns(false);

        try {
            (new View($factory, $engine, 'test', 'path'))->render();
            $this->fail('Expected rendering to be cancelled.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertFalse($factory->hasSection('content'));
        $this->assertSame('', $factory->yieldPushContent('scripts'));
        $this->assertTrue($factory->doneRendering());
        $this->assertSame($cancellation, $observed);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRenderSectionsEngineCancellationIsPassedToCompletionObservers(bool $wrapped): void
    {
        $cancellation = new CanceledException;
        if ($wrapped) {
            $cancellation = new RuntimeException('Engine cleanup failed.', previous: $cancellation);
        }
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $observed = null;
        $factory->observeRendered(function (View $view, ?Throwable $exception) use (&$observed): void {
            $observed = $exception;
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->throws($cancellation);
        $events->allows('hasListeners')->returns(false);

        try {
            (new View($factory, $engine, 'test', 'path'))->renderSections();
            $this->fail('Expected rendering to be cancelled.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertTrue($factory->doneRendering());
        $this->assertSame($cancellation, $observed);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRenderedObserverCancellationNotifiesRemainingObserversAndReportsTheDisplacedFailure(bool $wrapped): void
    {
        $cancellation = new CanceledException;
        if ($wrapped) {
            $cancellation = new RuntimeException('Observer cleanup failed.', previous: $cancellation);
        }
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $order = [];
        $earlierFailure = new RuntimeException('Earlier observer failed.');
        $factory->observeRendered(static fn () => throw $earlierFailure);
        $factory->observeRendered(function () use ($cancellation, &$order): never {
            $order[] = 'first';

            throw $cancellation;
        });
        $factory->observeRendered(function () use (&$order): void {
            $order[] = 'second';
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->returns('contents');
        $events->allows('hasListeners')->returns(false);
        $this->bindReportingHandler()->expects('report')->with(Argument::same($earlierFailure));

        try {
            (new View($factory, $engine, 'test', 'path'))->render();
            $this->fail('Expected completion to be cancelled.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(['first', 'second'], $order);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRenderedObserverCancellationSupersedesAndReportsTheRenderingFailure(bool $wrapped): void
    {
        $renderingException = new RuntimeException('rendering failed');
        $cancellation = new CanceledException;
        if ($wrapped) {
            $cancellation = new RuntimeException('Observer cleanup failed.', previous: $cancellation);
        }
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $factory->observeRendering(function () use ($renderingException): never {
            throw $renderingException;
        });
        $factory->observeRendered(function (View $view, ?Throwable $exception) use ($renderingException, $cancellation): never {
            $this->assertSame($renderingException, $exception);

            throw $cancellation;
        });

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->never();
        $events->allows('hasListeners')->returns(false);
        $this->bindReportingHandler()->expects('report')->with(Argument::same($renderingException));

        try {
            (new View($factory, $engine, 'test', 'path'))->render();
            $this->fail('Expected completion to be cancelled.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testRenderedObserversAreNotClearedByFlushState(): void
    {
        $factory = new Factory(
            Double::for(EngineResolver::class)->strict(),
            Double::for(ViewFinderInterface::class)->strict(),
            $events = Double::for(Dispatcher::class)->strict(),
        );

        $observerCalled = false;
        $factory->observeRendered(function () use (&$observerCalled): void {
            $observerCalled = true;
        });
        $factory->flushState();

        $engine = Double::for(Engine::class)->strict();
        $engine->expects('get')->returns('contents');
        $events->allows('hasListeners')->returns(false);

        (new View($factory, $engine, 'test', 'path'))->render();

        $this->assertTrue($observerCalled);
    }

    /**
     * Create a view with mocked dependencies.
     */
    protected function getView(mixed $data = []): View
    {
        $factory = Double::for(Factory::class)->strict();
        $factory->allows('hasRenderedObservers')->returns(false);

        return new View(
            $factory,
            Double::for(Engine::class)->strict(),
            'view',
            'path',
            $data
        );
    }

    /**
     * Bind a mocked exception handler for displaced failure reports.
     */
    private function bindReportingHandler(): ExceptionHandler&DoubleInterface
    {
        $container = new Container;
        Container::setInstance($container);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $container->instance(ExceptionHandler::class, $handler);

        return $handler;
    }
}

class DataObjectStub
{
    public string $foo = 'bar';
}

class TestView extends View
{
    /**
     * Render empty contents without invoking the engine.
     */
    protected function renderContents(): string
    {
        return '';
    }
}
