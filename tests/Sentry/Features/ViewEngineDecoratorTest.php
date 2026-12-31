<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Features;

use Hypervel\Contracts\View\Engine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Sentry\Tracing\ViewEngineDecorator;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Sentry\TestCase;
use Hypervel\View\Engines\EngineResolver;
use Hypervel\View\Factory;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_filter;
use function count;
use function end;
use function Hypervel\Coroutine\parallel;
use function usleep;

class ViewEngineDecoratorTest extends TestCase
{
    protected array $defaultSetupConfig = [
        'sentry.traces_sample_rate' => 1.0,
    ];

    private string $viewPath;

    private Filesystem $filesystem;

    /**
     * Set up the test environment.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->viewPath = ParallelTesting::tempDir('SentryViewEngineDecoratorTest');

        $this->filesystem->deleteDirectory($this->viewPath);
        $this->filesystem->ensureDirectoryExists($this->viewPath);
    }

    /**
     * Clean up the test environment.
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->viewPath);

        parent::tearDown();
    }

    public function testViewEngineIsDecorated(): void
    {
        /** @var EngineResolver $engineResolver */
        $engineResolver = $this->app->make('view.engine.resolver');

        foreach (['file', 'php', 'blade'] as $engineName) {
            $engine = $engineResolver->resolve($engineName);

            $this->assertInstanceOf(ViewEngineDecorator::class, $engine, "Engine `{$engineName}` should be wrapped in a ViewEngineDecorator.");
        }
    }

    public function testTracedTemporaryViewLeavesNoCompiledFile(): void
    {
        $factory = $this->app->make(Factory::class);
        $compiler = $this->app->make('blade.compiler');
        $factory->creator('__components::*', static function ($view) use (&$path, $compiler): void {
            $path = $compiler->getCompiledPath($view->getPath());
        });

        $this->blade('Hello')->assertSee('Hello');

        $this->assertFileDoesNotExist($path);
    }

    public function testViewEngineIsNotDoubleDecorated(): void
    {
        // Boot the service provider again to simulate the wrapping running a second time
        (new SentryServiceProvider($this->app))->boot();

        /** @var EngineResolver $engineResolver */
        $engineResolver = $this->app->make('view.engine.resolver');

        foreach (['file', 'php', 'blade'] as $engineName) {
            $engine = $engineResolver->resolve($engineName);

            $this->assertInstanceOf(ViewEngineDecorator::class, $engine, "Engine `{$engineName}` should be wrapped in a ViewEngineDecorator.");

            $innerEngine = $this->getInnerEngine($engine);

            $this->assertNotInstanceOf(ViewEngineDecorator::class, $innerEngine, "Engine `{$engineName}` should not be double wrapped in a ViewEngineDecorator.");
        }
    }

    public function testViewComposerIsRegisteredOnlyOnceWhenEnginesAreRecreated(): void
    {
        /** @var EngineResolver $engineResolver */
        $engineResolver = $this->app->make('view.engine.resolver');

        $engineResolver->resolve('blade');

        $before = $this->countRenderingObservers();

        $this->assertGreaterThan(0, $before);

        for ($i = 0; $i < 10; ++$i) {
            $engineResolver->forget('blade');
            $engineResolver->resolve('blade');
        }

        $this->assertSame($before, $this->countRenderingObservers());
    }

    public function testNamedViewUsesViewNameAsSpanDescription(): void
    {
        $this->filesystem->put($this->viewPath . '/hello.blade.php', 'Hello');

        /** @var Factory $viewFactory */
        $viewFactory = $this->app->make('view');
        $viewFactory->addNamespace('sentrytest', $this->viewPath);

        $transaction = $this->startTransaction();

        $viewFactory->make('sentrytest::hello')->render();

        $this->assertSame(
            'sentrytest::hello',
            $this->lastViewSpanDescription($transaction)
        );
    }

    public function testFileViewInsideBasePathHasBasePathStrippedFromSpanDescription(): void
    {
        $this->filesystem->ensureDirectoryExists($this->viewPath . '/views');
        $this->filesystem->put($this->viewPath . '/views/hello.blade.php', 'Hello');

        // Use the temporary directory as the application base path so the view file is located inside of it
        $this->app->setBasePath($this->viewPath);

        $transaction = $this->startTransaction();

        $this->app->make('view')->file($this->viewPath . '/views/hello.blade.php')->render();

        $this->assertSame('/views/hello.blade.php', $this->lastViewSpanDescription($transaction));
    }

    public function testFileViewOutsideBasePathKeepsFullPathAsSpanDescription(): void
    {
        $this->filesystem->put($this->viewPath . '/hello.blade.php', 'Hello');

        $transaction = $this->startTransaction();

        $this->app->make('view')->file($this->viewPath . '/hello.blade.php')->render();

        $this->assertSame($this->viewPath . '/hello.blade.php', $this->lastViewSpanDescription($transaction));
    }

    #[TestWith(['error'])]
    #[TestWith(['direct_cancellation'])]
    #[TestWith(['wrapped_cancellation'])]
    public function testSpanIsFinishedAndParentSpanIsRestoredWhenViewRenderingThrows(string $case): void
    {
        $transaction = $this->startTransaction();
        $expected = match ($case) {
            'direct_cancellation' => new CanceledException('View rendering canceled'),
            'wrapped_cancellation' => new RuntimeException('View cleanup failed', 0, new CanceledException('View rendering canceled')),
            default => new RuntimeException('View rendering failed'),
        };

        $throwingEngine = new class($expected) implements Engine {
            public function __construct(
                private readonly Throwable $exception,
            ) {
            }

            public function get(string $path, array $data = []): string
            {
                throw $this->exception;
            }
        };

        $decorator = new ViewEngineDecorator($throwingEngine);
        $caught = null;

        try {
            $decorator->get($this->viewPath . '/hello.blade.php');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($expected, $caught);
        $this->assertSame($transaction, SentrySdk::getCurrentHub()->getSpan());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame('view.render', $spans[1]->getOp());
        $this->assertNotNull($spans[1]->getEndTimestamp());
        $this->assertSame(
            $case === 'direct_cancellation' ? null : SpanStatus::internalError(),
            $spans[1]->getStatus(),
        );
    }

    public function testExplicitlySetSpanStatusIsKeptWhenViewRenderingThrows(): void
    {
        $transaction = $this->startTransaction();

        $throwingEngine = new class implements Engine {
            public function get(string $path, array $data = []): string
            {
                SentrySdk::getCurrentHub()->getSpan()->setStatus(SpanStatus::notFound());

                throw new RuntimeException('View rendering failed');
            }
        };

        $decorator = new ViewEngineDecorator($throwingEngine);

        try {
            $decorator->get($this->viewPath . '/hello.blade.php');
            $this->fail('Expected RuntimeException to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('View rendering failed', $exception->getMessage());
        }

        $this->assertSame(SpanStatus::notFound(), $transaction->getSpanRecorder()->getSpans()[1]->getStatus());
    }

    public function testViewNamesAreIsolatedBetweenConcurrentRenders(): void
    {
        $this->filesystem->put($this->viewPath . '/first.blade.php', 'First');
        $this->filesystem->put($this->viewPath . '/second.blade.php', 'Second');

        /** @var Factory $viewFactory */
        $viewFactory = $this->app->make('view');
        $viewFactory->addNamespace('sentryrace', $this->viewPath);

        $viewFactory->observeRendering(static function (): void {
            usleep(5000);
        });

        $results = parallel([
            'first' => function () use ($viewFactory): ?string {
                $transaction = $this->startTransaction();

                $viewFactory->make('sentryrace::first')->render();

                return $this->lastViewSpanDescription($transaction);
            },
            'second' => function () use ($viewFactory): ?string {
                $transaction = $this->startTransaction();

                $viewFactory->make('sentryrace::second')->render();

                return $this->lastViewSpanDescription($transaction);
            },
        ]);

        $this->assertSame('sentryrace::first', $results['first']);
        $this->assertSame('sentryrace::second', $results['second']);
    }

    /**
     * Count the rendering observers registered on the view factory.
     */
    private function countRenderingObservers(): int
    {
        /** @var Factory $viewFactory */
        $viewFactory = $this->app->make('view');

        $property = new ReflectionProperty($viewFactory, 'renderingObservers');

        return count($property->getValue($viewFactory));
    }

    /**
     * Get the engine wrapped by the given decorator.
     */
    private function getInnerEngine(ViewEngineDecorator $decorator): object
    {
        $property = new ReflectionProperty(ViewEngineDecorator::class, 'engine');

        return $property->getValue($decorator);
    }

    /**
     * Get the description of the last view span recorded by the given transaction.
     */
    private function lastViewSpanDescription(Transaction $transaction): ?string
    {
        $spans = array_filter(
            $transaction->getSpanRecorder()?->getSpans() ?? [],
            static fn (Span $span): bool => $span->getOp() === 'view.render'
        );

        $span = end($spans);

        return $span === false ? null : $span->getDescription();
    }
}
