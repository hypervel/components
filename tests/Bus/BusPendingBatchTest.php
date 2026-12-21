<?php

declare(strict_types=1);

namespace Hypervel\Tests\Bus;

use Hypervel\Bus\Batch;
use Hypervel\Bus\Batchable;
use Hypervel\Bus\BatchRepository;
use Hypervel\Bus\ChainedBatch;
use Hypervel\Bus\Events\BatchDispatched;
use Hypervel\Bus\PendingBatch;
use Hypervel\Bus\Queueable;
use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcher;
use Hypervel\Contracts\Bus\QueueingDispatcher;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Events\Dispatcher as EventsDispatcher;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Support\Collection;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

class BusPendingBatchTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith(['direct'])]
    #[TestWith(['wrapped'])]
    #[TestWith(['deletion failure'])]
    #[TestWith(['after response'])]
    #[TestWith(['reporting'])]
    public function testBeforeCallbackCancellationStopsBatchDispatch(string $scenario): void
    {
        $deleteThrows = $scenario === 'deletion failure';
        $reporting = $scenario === 'reporting';
        $cancellation = new CanceledException;
        $failure = $scenario === 'direct' ? $cancellation : new RuntimeException('Before cleanup failed.', previous: $cancellation);
        $container = new Container;
        $repository = Double::for(BatchRepository::class)->strict();
        $batch = Double::for(Batch::class)->strict();
        $batch->id = 'batch';
        $batch->expects('add')->never();
        $repository->expects('store')->returns($batch);
        $deletionFailure = new RuntimeException('Batch deletion failed.');
        $deletion = $repository->expects('delete')->with('batch');
        $deleteThrows ? $deletion->throws($deletionFailure) : $deletion->returns(null);
        $container->instance(BatchRepository::class, $repository);
        if ($reporting) {
            $handler = Double::for(ExceptionHandler::class)->strict();
            $handler->expects('report')->throws($failure);
            $container->instance(ExceptionHandler::class, $handler);
            Container::setInstance($container);
        }
        $callbackFailure = $reporting ? new RuntimeException('Before callback failed.') : $failure;
        $pending = (new PendingBatch($container, new Collection))->before(static fn () => throw $callbackFailure);
        $caught = null;

        try {
            $scenario === 'after response' ? $pending->dispatchAfterResponse() : $pending->dispatch();
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($deleteThrows ? $deletionFailure : $failure, $caught);
        if ($deleteThrows) {
            $this->assertSame($failure, $caught->getPrevious());
        }
    }

    #[TestWith([false], 'new batch')]
    #[TestWith([true], 'stored batch')]
    public function testDeletionFailureRetainsDispatchCancellation(bool $stored): void
    {
        $cancellation = new CanceledException;
        $cleanup = new RuntimeException('Batch deletion failed.');
        $container = new Container;
        $repository = Double::for(BatchRepository::class)->strict();
        $batch = Double::for(Batch::class)->strict();
        $batch->id = 'batch';
        $batch->expects('add')->throws($cancellation);
        $container->instance(BatchRepository::class, $repository);

        if ($stored) {
            $batch->expects('delete')->throws($cleanup);
        } else {
            $repository->expects('store')->returns($batch);
            $repository->expects('delete')->with('batch')->throws($cleanup);
        }

        $pending = new class($container, new Collection) extends PendingBatch {
            /**
             * Exercise the same stored-batch dispatch used after a response.
             */
            public function dispatchStored(Batch $batch): void
            {
                $this->dispatchExistingBatch($batch);
            }
        };
        $caught = null;

        try {
            $stored ? $pending->dispatchStored($batch) : $pending->dispatch();
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cleanup, $caught);
        $this->assertSame($cancellation, $caught->getPrevious());
        $this->assertTrue(Coroutine::causedByCancellation($caught));
    }

    public function testPendingBatchNormalizesEnumConnectionAndQueueIdentifiers(): void
    {
        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch(new Container, new Collection([$job]));

        $pendingBatch
            ->onConnection(PendingBatchIntegerIdentifier::Zero)
            ->onQueue(PendingBatchUnitIdentifier::Primary);

        $this->assertSame('0', $pendingBatch->connection());
        $this->assertSame('Primary', $pendingBatch->queue());
    }

    public function testChainedBatchPreservesZeroConnectionAndQueueIdentifiers(): void
    {
        $container = new Container;
        Container::setInstance($container);

        $job = new class {
            use Batchable;
        };

        $source = (new PendingBatch($container, new Collection([$job])))
            ->onConnection(PendingBatchIntegerIdentifier::Zero)
            ->onQueue(PendingBatchIntegerIdentifier::Zero);

        $dispatcher = Double::for(QueueingDispatcher::class)->strict();
        $dispatcher->expects('batch')
            ->resolves(fn (Collection $jobs): PendingBatch => new PendingBatch($container, $jobs));
        $container->instance(BusDispatcher::class, $dispatcher);

        $pendingBatch = (new ChainedBatch($source))->toPendingBatch();

        $this->assertSame('0', $pendingBatch->connection());
        $this->assertSame('0', $pendingBatch->queue());
    }

    public function testDirectlyRoutedChainedBatchPreservesZeroConnectionAndQueueIdentifiers(): void
    {
        $container = new Container;
        Container::setInstance($container);

        $job = new class {
            use Batchable;
        };

        $source = new PendingBatch($container, new Collection([$job]));
        $chainedBatch = (new ChainedBatch($source))
            ->onConnection('0')
            ->onQueue('0');

        $dispatcher = Double::for(QueueingDispatcher::class)->strict();
        $dispatcher->expects('batch')
            ->resolves(fn (Collection $jobs): PendingBatch => new PendingBatch($container, $jobs));
        $container->instance(BusDispatcher::class, $dispatcher);

        $pendingBatch = $chainedBatch->toPendingBatch();

        $this->assertSame('0', $pendingBatch->connection());
        $this->assertSame('0', $pendingBatch->queue());
    }

    public function testChainedBatchPreservesSourceEmptyConnectionAndQueueOptions(): void
    {
        $container = new Container;
        Container::setInstance($container);

        $job = new class {
            use Batchable;
        };

        $source = (new PendingBatch($container, new Collection([$job])))
            ->onConnection('')
            ->onQueue('');

        $dispatcher = Double::for(QueueingDispatcher::class)->strict();
        $dispatcher->expects('batch')
            ->resolves(fn (Collection $jobs): PendingBatch => new PendingBatch($container, $jobs));
        $container->instance(BusDispatcher::class, $dispatcher);

        $pendingBatch = (new ChainedBatch($source))->toPendingBatch();

        $this->assertSame('', $pendingBatch->connection());
        $this->assertSame('', $pendingBatch->queue());
    }

    public function testChainedBatchRemainderInheritsEmptyIdentifiersAndPreservesZeroIdentifiers(): void
    {
        foreach ([['', 'chain-connection', 'chain-queue'], ['0', '0', '0']] as [$route, $expectedConnection, $expectedQueue]) {
            $container = new Container;
            Container::setInstance($container);

            $sourceJob = new BatchableJob;
            $chainedBatch = new TestableChainedBatch(
                new PendingBatch($container, new Collection([$sourceJob]))
            );
            $chainedBatch->chain([
                (new ChainedBatchQueueableJob)->onConnection($route)->onQueue($route),
            ]);
            $chainedBatch->chainConnection = 'chain-connection';
            $chainedBatch->chainQueue = 'chain-queue';

            $dispatcher = Double::for(BusDispatcher::class)->strict();
            $dispatcher->expects('dispatch')->with(Argument::capture($job));
            $container->instance(BusDispatcher::class, $dispatcher);

            $pendingBatch = $chainedBatch->attachRemainder(
                new PendingBatch($container, new Collection([$sourceJob]))
            );

            $callbacks = $pendingBatch->finallyCallbacks();
            $this->assertCount(1, $callbacks);

            $batch = Double::for(Batch::class)->strict();
            $batch->expects('cancelled')->returns(false);
            $callbacks[0]($batch);

            $this->assertInstanceOf(ChainedBatchQueueableJob::class, $job);
            $this->assertSame($expectedConnection, $job->connection);
            $this->assertSame($expectedQueue, $job->queue);
        }
    }

    public function testChainedBatchRemainderKeepsJobAttributesOverChainDefaults(): void
    {
        $container = new Container;
        Container::setInstance($container);

        $sourceJob = new BatchableJob;
        $chainedBatch = new TestableChainedBatch(new PendingBatch($container, new Collection([$sourceJob])));
        $chainedBatch->chain([new AttributedChainedBatchQueueableJob]);
        $chainedBatch->chainConnection = 'chain-connection';
        $chainedBatch->chainQueue = 'chain-queue';

        $dispatcher = Double::for(BusDispatcher::class)->strict();
        $dispatcher->expects('dispatch')->with(Argument::capture($job));
        $container->instance(BusDispatcher::class, $dispatcher);

        $callbacks = $chainedBatch->attachRemainder(new PendingBatch($container, new Collection([$sourceJob])))
            ->finallyCallbacks();

        $batch = Double::for(Batch::class)->strict();
        $batch->expects('cancelled')->returns(false);
        $callbacks[0]($batch);

        $this->assertInstanceOf(AttributedChainedBatchQueueableJob::class, $job);
        $this->assertNull($job->connection);
        $this->assertNull($job->queue);
        $this->assertSame('chain-connection', $job->chainConnection);
        $this->assertSame('chain-queue', $job->chainQueue);
    }

    public function testPendingBatchMayBeConfiguredAndDispatched(): void
    {
        $container = new Container;

        $eventDispatcher = new EventFake(new EventsDispatcher);
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $pendingBatch = $pendingBatch->before(function (): void {
        })->progress(function (): void {
        })->then(function (): void {
        })->catch(function (): void {
        })->allowFailures()->onConnection('test-connection')->onQueue('test-queue')->withOption('extra-option', 123);

        $this->assertSame('test-connection', $pendingBatch->connection());
        $this->assertSame('test-queue', $pendingBatch->queue());
        $this->assertCount(1, $pendingBatch->beforeCallbacks());
        $this->assertCount(1, $pendingBatch->progressCallbacks());
        $this->assertCount(1, $pendingBatch->thenCallbacks());
        $this->assertCount(1, $pendingBatch->catchCallbacks());
        $this->assertArrayHasKey('extra-option', $pendingBatch->options);
        $this->assertSame(123, $pendingBatch->options['extra-option']);

        $repository = Double::for(BatchRepository::class)->strict();
        $storedBatch = Double::for(Batch::class)->strict();
        $repository->expects('store')->with(Argument::same($pendingBatch))->returns($storedBatch);
        $batch = Double::for(Batch::class)->strict();
        $batch->expects('loadMissingJobCounts')->returns($batch);
        $storedBatch->expects('add')->with(Argument::type(Collection::class))->returns($batch);

        $container->instance(BatchRepository::class, $repository);

        $pendingBatch->dispatch();

        $eventDispatcher->assertDispatchedOnce(BatchDispatched::class);
    }

    public function testBatchDispatchedEventIsSkippedWithoutListeners(): void
    {
        $container = new Container;

        $eventDispatcher = Double::for(Dispatcher::class)->strict();
        $eventDispatcher->expects('hasListeners')->with(BatchDispatched::class)->returns(false);
        $eventDispatcher->expects('dispatch')->never();
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $repository = Double::for(BatchRepository::class)->strict();
        $batch = Double::for(Batch::class)->strict();
        $repository->expects('store')->with(Argument::same($pendingBatch))->returns($batch);
        $batch->expects('add')->with(Argument::type(Collection::class))->returns($batch);
        $container->instance(BatchRepository::class, $repository);

        $this->assertSame($batch, $pendingBatch->dispatch());
    }

    public function testBatchDispatchedEventIsDispatchedAfterResponse(): void
    {
        $container = new Container;

        $eventDispatcher = Double::for(Dispatcher::class)->strict();
        $eventDispatcher->expects('hasListeners')->with(BatchDispatched::class)->returns(true);
        $eventDispatcher->expects('dispatch')->with(Argument::type(BatchDispatched::class));
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $repository = Double::for(BatchRepository::class)->strict();
        $batch = Double::for(Batch::class)->strict();
        $batch->expects('loadMissingJobCounts')->returns($batch);
        $repository->expects('store')->with(Argument::same($pendingBatch))->returns($batch);
        $batch->expects('add')->with(Argument::type(Collection::class))->returns($batch);
        $container->instance(BatchRepository::class, $repository);

        $this->assertSame($batch, $pendingBatch->dispatchAfterResponse());
    }

    public function testBatchIsDeletedFromStorageIfExceptionThrownDuringBatching(): void
    {
        $this->expectException(RuntimeException::class);

        $container = new Container;

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $repository = Double::for(BatchRepository::class)->strict();

        $batch = Double::for(Batch::class)->strict();
        $repository->expects('store')->with(Argument::same($pendingBatch))->returns($batch);

        $batch->id = 'test-id';

        $batch->expects('add')->resolves(function (): never {
            throw new RuntimeException('Failed to add jobs...');
        });

        $repository->expects('delete')->with('test-id');

        $container->instance(BatchRepository::class, $repository);

        $pendingBatch->dispatch();
    }

    public function testBatchIsDispatchedWhenDispatchifIsTrue(): void
    {
        $container = new Container;

        $eventDispatcher = new EventFake(new EventsDispatcher);
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $repository = Double::for(BatchRepository::class)->strict();
        $storedBatch = Double::for(Batch::class)->strict();
        $repository->expects('store')->returns($storedBatch);
        $batch = Double::for(Batch::class)->strict();
        $batch->expects('loadMissingJobCounts')->returns($batch);
        $storedBatch->expects('add')->returns($batch);

        $container->instance(BatchRepository::class, $repository);

        $result = $pendingBatch->dispatchIf(true);

        $this->assertInstanceOf(Batch::class, $result);

        $eventDispatcher->assertDispatchedOnce(BatchDispatched::class);
    }

    public function testBatchIsNotDispatchedWhenDispatchifIsFalse(): void
    {
        $container = new Container;

        $eventDispatcher = new EventFake(new EventsDispatcher);
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $repository = Double::for(BatchRepository::class)->strict();
        $container->instance(BatchRepository::class, $repository);

        $result = $pendingBatch->dispatchIf(false);

        $this->assertNull($result);

        $eventDispatcher->assertNothingDispatched();
        $repository->unused();
    }

    public function testBatchIsDispatchedWhenDispatchunlessIsFalse(): void
    {
        $container = new Container;

        $eventDispatcher = new EventFake(new EventsDispatcher);
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $repository = Double::for(BatchRepository::class)->strict();
        $storedBatch = Double::for(Batch::class)->strict();
        $repository->expects('store')->returns($storedBatch);
        $batch = Double::for(Batch::class)->strict();
        $batch->expects('loadMissingJobCounts')->returns($batch);
        $storedBatch->expects('add')->returns($batch);

        $container->instance(BatchRepository::class, $repository);

        $result = $pendingBatch->dispatchUnless(false);

        $this->assertInstanceOf(Batch::class, $result);

        $eventDispatcher->assertDispatchedOnce(BatchDispatched::class);
    }

    public function testBatchIsNotDispatchedWhenDispatchunlessIsTrue(): void
    {
        $container = new Container;

        $eventDispatcher = new EventFake(new EventsDispatcher);
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $repository = Double::for(BatchRepository::class)->strict();
        $container->instance(BatchRepository::class, $repository);

        $result = $pendingBatch->dispatchUnless(true);

        $this->assertNull($result);

        $eventDispatcher->assertNothingDispatched();
        $repository->unused();
    }

    public function testBatchBeforeEventIsCalled(): void
    {
        $container = new Container;

        $eventDispatcher = new EventFake(new EventsDispatcher);
        $container->instance(Dispatcher::class, $eventDispatcher);

        $job = new class {
            use Batchable;
        };

        $beforeCalled = false;

        $pendingBatch = new PendingBatch($container, new Collection([$job]));

        $pendingBatch = $pendingBatch->before(function () use (&$beforeCalled): void {
            $beforeCalled = true;
        })->onConnection('test-connection')->onQueue('test-queue');

        $repository = Double::for(BatchRepository::class)->strict();
        $storedBatch = Double::for(Batch::class)->strict();
        $repository->expects('store')->with(Argument::same($pendingBatch))->returns($storedBatch);
        $batch = Double::for(Batch::class)->strict();
        $batch->expects('loadMissingJobCounts')->returns($batch);
        $storedBatch->expects('add')->with(Argument::type(Collection::class))->returns($batch);

        $container->instance(BatchRepository::class, $repository);

        $pendingBatch->dispatch();

        $this->assertTrue($beforeCalled);

        $eventDispatcher->assertDispatchedOnce(BatchDispatched::class);
    }

    public function testItThrowsExceptionIfBatchedJobIsNotBatchable(): void
    {
        $nonBatchableJob = new class {
        };

        $this->expectException(RuntimeException::class);

        new PendingBatch(new Container, new Collection([$nonBatchableJob]));
    }

    public function testItThrowsAnExceptionIfBatchedJobContainsBatchWithNonbatchableJob(): void
    {
        $this->expectException(RuntimeException::class);

        $container = new Container;
        new PendingBatch(
            $container,
            new Collection(
                [new PendingBatch($container, new Collection([new BatchableJob, new class {
                }]))]
            )
        );
    }

    public function testItThrowsExceptionIfChainedJobAfterClosureIsNotBatchable(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not use the Batchable trait');

        new PendingBatch(new Container, new Collection([
            [
                function (): void {
                },
                new class {
                },
            ],
        ]));
    }

    public function testItCanBatchAClosure(): void
    {
        new PendingBatch(
            new Container,
            new Collection([
                function (): void {
                },
            ])
        );
        $this->expectNotToPerformAssertions();
    }

    public function testAllowFailuresWithBooleanTrueEnablesFailureTolerance(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $result = $batch->allowFailures(true);

        $this->assertSame($batch, $result);
        $this->assertTrue($batch->options['allowFailures']);
        $this->assertEmpty($batch->failureCallbacks());
    }

    public function testAllowFailuresWithBooleanFalseDisablesFailureTolerance(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $result = $batch->allowFailures(false);

        $this->assertSame($batch, $result);
        $this->assertFalse($batch->options['allowFailures']);
        $this->assertEmpty($batch->failureCallbacks());
    }

    public function testAllowFailuresWithSingleClosureRegistersCallback(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $result = $batch->allowFailures(static fn (): true => true);

        $this->assertSame($batch, $result);
        $this->assertTrue($batch->options['allowFailures']);
        $this->assertCount(1, $batch->failureCallbacks());
    }

    public function testAllowFailuresWithSingleCallableRegistersCallback(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $result = $batch->allowFailures('strlen');

        $this->assertSame($batch, $result);
        $this->assertTrue($batch->options['allowFailures']);
        $this->assertCount(1, $batch->failureCallbacks());

        $batch->allowFailures([$batch, 'failureCallbacks']);

        $this->assertSame(['strlen', [$batch, 'failureCallbacks']], $batch->failureCallbacks());
    }

    public function testAllowFailuresWithArrayOfCallablesRegistersMultipleCallbacks(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $result = $batch->allowFailures([
            static fn (): true => true,
            'strlen',
            [$batch, 'failureCallbacks'],
            strlen(...),
        ]);

        $this->assertSame($batch, $result);
        $this->assertTrue($batch->options['allowFailures']);
        $this->assertCount(4, $batch->failureCallbacks());
    }

    public function testAllowFailuresRegistersOnlyValidCallbacks(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $result = $batch->allowFailures([
            // 3 valid
            static fn (): true => true,
            'strlen',
            [$batch, 'failureCallbacks'],
            // 5 invalid
            'invalid_function_name',
            123,
            null,
            [],
            new stdClass,
        ]);

        $this->assertSame($batch, $result);
        $this->assertTrue($batch->options['allowFailures']);
        $this->assertCount(3, $batch->failureCallbacks());
    }

    public function testAllowFailuresWithEmptyArrayEnablesToleranceWithoutCallbacks(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $result = $batch->allowFailures([]);

        $this->assertSame($batch, $result);
        $this->assertTrue($batch->options['allowFailures']);
        $this->assertEmpty($batch->failureCallbacks());
    }

    public function testAllowFailuresIsChainable(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $this->assertSame($batch, $batch->allowFailures(true));
        $this->assertSame($batch, $batch->allowFailures(false));
        $this->assertSame($batch, $batch->allowFailures(static fn (): true => true));
        $this->assertSame($batch, $batch->allowFailures('strlen'));
        $this->assertSame($batch, $batch->allowFailures([static fn (): true => true, 'strlen']));
        $this->assertSame($batch, $batch->allowFailures([]));
    }

    public function testFailureCallbacksAccessorReturnsRegisteredCallbacks(): void
    {
        $batch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $this->assertEmpty($batch->failureCallbacks());

        $batch->allowFailures(
            static fn (): true => true
        );

        $this->assertCount(1, $batch->failureCallbacks());

        $freshBatch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $freshBatch->allowFailures([
            'strlen',
            [$freshBatch, 'failureCallbacks'],
        ]);

        $this->assertCount(2, $freshBatch->failureCallbacks());

        $anotherBatch = new PendingBatch(new Container, new Collection([new BatchableJob]));

        $anotherBatch->allowFailures([
            static fn (): false => false,
            'trim',
            123,
            'invalid_function',
        ]);

        $this->assertCount(2, $anotherBatch->failureCallbacks());
    }
}

enum PendingBatchIntegerIdentifier: int
{
    case Zero = 0;
}

enum PendingBatchUnitIdentifier
{
    case Primary;
}

class BatchableJob
{
    use Batchable;
}

class ChainedBatchQueueableJob
{
    use Queueable;
}

#[Connection('job-connection')]
#[QueueAttribute('job-queue')]
class AttributedChainedBatchQueueableJob
{
    use Queueable;
}

class TestableChainedBatch extends ChainedBatch
{
    /**
     * Attach the remaining chain to the batch's final callback.
     */
    public function attachRemainder(PendingBatch $batch): PendingBatch
    {
        return $this->attachRemainderOfChainToEndOfBatch($batch);
    }
}
