<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Features;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Sentry\Tracing\ViewObserver;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Sentry\TestCase;
use Hypervel\View\Factory;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_filter;
use function compact;
use function end;
use function Hypervel\Coroutine\parallel;
use function usleep;

class ViewObserverTest extends TestCase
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
        $this->viewPath = ParallelTesting::tempDir('SentryViewObserverTest');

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

    public function testNestedViewDataGetsAChildSpanAndKeepsTheOuterName(): void
    {
        $factory = $this->app->make(Factory::class);
        $this->filesystem->put($this->viewPath . '/outer.blade.php', 'Hello {{ $inner }}');
        $factory->addNamespace('sentrytest', $this->viewPath);
        $inner = $factory->uncachedView('World', []);
        $transaction = $this->startTransaction();

        $this->assertSame('Hello World', $factory->make('sentrytest::outer', ['inner' => $inner])->render());

        $spans = $transaction->getSpanRecorder()->getSpans();
        $this->assertCount(3, $spans);
        $this->assertSame('sentrytest::outer', $spans[1]->getDescription());
        $this->assertSame($inner->name(), $spans[2]->getDescription());
        $this->assertSame($spans[1]->getSpanId(), $spans[2]->getParentSpanId());
        $this->assertSame($transaction, SentrySdk::getCurrentHub()->getSpan());
    }

    public function testUnsampledViewDoesNotStartASpan(): void
    {
        $transaction = $this->startTransaction();
        $transaction->setSampled(false);

        $this->blade('Hello')->assertSee('Hello');

        $this->assertCount(1, $transaction->getSpanRecorder()->getSpans());
        $this->assertSame($transaction, SentrySdk::getCurrentHub()->getSpan());
    }

    public function testFailureBeforeStartingAnInnerSpanKeepsTheOuterSpanOpen(): void
    {
        $transaction = $this->startTransaction();
        $factory = $this->app->make(Factory::class);
        $outer = $factory->uncachedView('Outer', []);
        $inner = $factory->uncachedView('Inner', []);
        $observer = new ViewObserver($this->app);

        $observer->start($outer);
        $span = SentrySdk::getCurrentHub()->getSpan();
        $observer->finish($inner, new RuntimeException('Earlier observer failed'));

        $this->assertSame($span, SentrySdk::getCurrentHub()->getSpan());
        $this->assertNull($span->getEndTimestamp());
        $observer->finish($outer, null);
        $this->assertSame($transaction, SentrySdk::getCurrentHub()->getSpan());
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

        $path = $this->viewPath . '/failure.php';
        $this->filesystem->put($path, '<?php throw $failure;');
        $caught = null;

        try {
            $this->app->make('view')->file($path, ['failure' => $expected])->render();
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

        $path = $this->viewPath . '/status.php';
        $this->filesystem->put($path, '<?php $fail();');
        $fail = static function (): never {
            SentrySdk::getCurrentHub()->getSpan()->setStatus(SpanStatus::notFound());

            throw new RuntimeException('View rendering failed');
        };

        try {
            $this->app->make('view')->file($path, compact('fail'))->render();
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
