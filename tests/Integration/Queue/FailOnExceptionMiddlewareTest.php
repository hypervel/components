<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue;

use Hypervel\Bus\Dispatcher;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Queue\Middleware\FailOnException;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function serialize;
use function unserialize;

class FailOnExceptionMiddlewareTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        FailOnExceptionMiddlewareTestJob::$_middleware = [];
    }

    #[DataProvider('middlewareDataProvider')]
    public function testMiddleware(string $thrown, FailOnException $middleware, bool $expectedToFail): void
    {
        FailOnExceptionMiddlewareTestJob::$_middleware = [$middleware];

        $job = new FailOnExceptionMiddlewareTestJob($thrown);
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $fakeJob = new FakeJob;
        $job->setJob($fakeJob);

        $caughtException = null;

        try {
            $instance->call($fakeJob, [
                'command' => serialize($job),
            ]);
        } catch (Throwable $exception) {
            $caughtException = $exception;
        }

        $this->assertInstanceOf($thrown, $caughtException);

        $expectedToFail ? $job->assertFailed() : $job->assertNotFailed();
    }

    #[DataProvider('middlewareDataProvider')]
    public function testMiddlewareCanBeSerialized(
        string $thrown,
        FailOnException $middleware,
        bool $expectedToFail
    ): void {
        $this->testMiddleware($thrown, unserialize(serialize($middleware)), $expectedToFail);
    }

    /**
     * Provide exceptions and their failure predicates.
     *
     * @return array<string, array{class-string<Throwable>, FailOnException, bool}>
     */
    public static function middlewareDataProvider(): array
    {
        return [
            'exception is in list' => [
                InvalidArgumentException::class,
                new FailOnException([InvalidArgumentException::class]),
                true,
            ],
            'exception is not in list' => [
                LogicException::class,
                new FailOnException([InvalidArgumentException::class]),
                false,
            ],
        ];
    }

    #[TestWith(['abc', true])]
    #[TestWith(['tots', false])]
    public function testMiddlewareWithClosureCanBeSerialized(mixed $value, bool $expectedToFail): void
    {
        $expected = 'abc';

        FailOnExceptionMiddlewareTestJob::$_middleware = [
            unserialize(serialize(new FailOnException(fn (Throwable $thrown, FailOnExceptionMiddlewareTestJob $job): bool => $job->value === $expected))),
        ];

        $job = new FailOnExceptionMiddlewareTestJob(InvalidArgumentException::class, $value);
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $fakeJob = new FakeJob;
        $job->setJob($fakeJob);

        $caughtException = null;

        try {
            $instance->call($fakeJob, [
                'command' => serialize($job),
            ]);
        } catch (InvalidArgumentException $exception) {
            $caughtException = $exception;
        }

        $this->assertInstanceOf(InvalidArgumentException::class, $caughtException, 'Did not throw expected exception');

        $expectedToFail ? $job->assertFailed() : $job->assertNotFailed();
    }

    #[TestWith(['abc', true])]
    #[TestWith(['tots', false])]
    public function testCanTestAgainstJobProperties(mixed $value, bool $expectedToFail): void
    {
        FailOnExceptionMiddlewareTestJob::$_middleware = [
            new FailOnException(fn (Throwable $thrown, FailOnExceptionMiddlewareTestJob $job): bool => $job->value === 'abc'),
        ];

        $job = new FailOnExceptionMiddlewareTestJob(InvalidArgumentException::class, $value);
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $fakeJob = new FakeJob;
        $job->setJob($fakeJob);

        $caughtException = null;

        try {
            $instance->call($fakeJob, [
                'command' => serialize($job),
            ]);
        } catch (InvalidArgumentException $exception) {
            $caughtException = $exception;
        }

        $this->assertInstanceOf(InvalidArgumentException::class, $caughtException, 'Did not throw expected exception');

        $expectedToFail ? $job->assertFailed() : $job->assertNotFailed();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationBypassesTheFailurePredicateAndJobFailure(bool $cleanupThrows): void
    {
        $predicateCalled = false;
        $middleware = new FailOnException(
            static function () use (&$predicateCalled): bool {
                $predicateCalled = true;

                return true;
            },
        );
        $job = Double::for(FailOnExceptionMiddlewareTestJob::class)->strict();
        $job->expects('fail')->never();
        $gate = $this->armCurrentCoroutineCancellation();
        $cleanupException = new LogicException('Cleanup failed.');

        try {
            $middleware->handle($job, static function () use ($gate, $cleanupThrows, $cleanupException): never {
                try {
                    $gate->push(true);

                    throw new LogicException('Cancellation was not delivered.');
                } finally {
                    if ($cleanupThrows) {
                        throw $cleanupException;
                    }
                }
            });
            $this->fail('Expected cancellation to escape the middleware.');
        } catch (Throwable $exception) {
            if ($cleanupThrows) {
                $this->assertSame($cleanupException, $exception);
                $this->assertInstanceOf(CanceledException::class, $exception->getPrevious());
            } else {
                $this->assertInstanceOf(CanceledException::class, $exception);
            }

            $this->assertFalse($predicateCalled);
        }
    }

    public function testIndependentChildCancellationAppliesTheFailurePolicy(): void
    {
        $job = (new FailOnExceptionMiddlewareTestJob(LogicException::class))->withFakeQueueInteractions();
        $failure = new ChildCancellationException(previous: new CanceledException);
        $middleware = new FailOnException([ChildCancellationException::class]);

        try {
            $middleware->handle($job, static fn () => throw $failure);
            $this->fail('Expected the child failure.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($failure, $exception);
        }

        $job->assertFailedWith($failure)->assertNotReleased();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReleasedJobIsNotFailedEvenWhenThePredicateReleasesIt(bool $releaseInPredicate): void
    {
        $job = (new FailOnExceptionMiddlewareTestJob(LogicException::class))->withFakeQueueInteractions();
        $exception = new LogicException('Job failed after release.');
        $middleware = new FailOnException(static function () use ($job, $releaseInPredicate): bool {
            if ($releaseInPredicate) {
                $job->release(30);
            }

            return true;
        });

        try {
            $middleware->handle($job, static function () use ($job, $releaseInPredicate, $exception): never {
                if (! $releaseInPredicate) {
                    $job->release(30);
                }

                throw $exception;
            });
            $this->fail('Expected the original exception.');
        } catch (LogicException $caught) {
            $this->assertSame($exception, $caught);
        }

        $job->assertReleased(30)->assertNotFailed();
    }

    /**
     * Arm exact cancellation of the current coroutine at a controlled channel handoff.
     */
    private function armCurrentCoroutineCancellation(): Channel
    {
        $gate = new Channel(1);
        $coroutineId = EngineCoroutine::id();

        EngineCoroutine::create(static function () use ($coroutineId, $gate): void {
            $gate->pop();
            EngineCoroutine::cancelById($coroutineId, throwException: true);
        });

        return $gate;
    }
}

class FailOnExceptionMiddlewareTestJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static array $_middleware = [];

    public int $tries = 2;

    /**
     * Create a new job instance.
     *
     * @param class-string<Throwable> $throws
     */
    public function __construct(
        private string $throws,
        public mixed $value = null,
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        throw new $this->throws;
    }

    /**
     * Get the middleware the job should pass through.
     */
    public function middleware(): array
    {
        return self::$_middleware;
    }
}
