<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Bus\Dispatcher as BusDispatcher;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\QueueableEntity;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Queue\ShouldQueueAfterCommit;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Events\Dispatcher as EventsDispatcher;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobExceptionOccurred;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Events\JobQueueingFailed;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\SyncJob;
use Hypervel\Queue\SyncQueue;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;
use UnitEnum;

use function func_get_args;
use function json_encode;

class QueueSyncQueueTest extends TestCase
{
    use VerifiesDoubles;

    public function testEncryptedJobRequiresAnEncrypterEvenInStandaloneQueues(): void
    {
        $queue = (new SyncQueue)->setContainer(new Container)->setConnectionName('sync');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Encrypter::class);
        $queue->push((object) ['shouldBeEncrypted' => true]);
    }

    public function testBatchingCallsACustomBulkOverrideOnceAndRetainsAnUnacknowledgedSend(): void
    {
        $queue = new class extends SyncQueue {
            public array $calls = [];

            public function bulk(array $jobs, mixed $data = '', UnitEnum|string|null $queue = null): mixed
            {
                $this->calls[] = [$jobs, $queue];
                throw new RuntimeException('Lost the transport reply.');
            }
        };
        $jobs = ['first', 'second'];
        $result = $queue->bulkForBatch($jobs, static fn () => null, queue: 'imports');

        $this->assertSame([[$jobs, 'imports']], $queue->calls);
        $this->assertSame('Lost the transport reply.', $result->failure?->getMessage());
        $this->assertSame([0, 1], $result->unknown);
        $this->assertSame([], $result->rejected);
    }

    public function testCustomBulkReleasesDeferredJobsWhenTheQueueCannotBeReacquired(): void
    {
        $queue = new class extends SyncQueue {
        };
        $container = new Container;
        $transactions = new DatabaseTransactionsManager;
        $container->instance('db.transactions', $transactions);
        $queue->setContainer($container);
        $failure = new RuntimeException('Queue unavailable.');
        $queue->setAfterCommitDispatcher(static fn () => throw $failure);
        $transactions->begin('owner', 1);
        $rejected = [];
        $queue->bulkForBatch(['first', 'second'], static function (array $offsets) use (&$rejected): void {
            $rejected = $offsets;
        }, batchTransactionConnection: 'owner');
        try {
            $transactions->commit('owner', 1, 0);
            $this->fail('Expected queue reacquisition to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertSame([0, 1], $rejected);
    }

    public function testInspectionReturnsEmptyCollections(): void
    {
        $queue = new SyncQueue;

        $this->assertTrue($queue->pendingJobs()->isEmpty());
        $this->assertTrue($queue->delayedJobs()->isEmpty());
        $this->assertTrue($queue->reservedJobs()->isEmpty());
        $this->assertTrue($queue->allPendingJobs()->isEmpty());
        $this->assertTrue($queue->allDelayedJobs()->isEmpty());
        $this->assertTrue($queue->allReservedJobs()->isEmpty());
    }

    public function testBatchDispatchHonorsACustomPushAfterTheOwningCommit(): void
    {
        $queue = new class extends SyncQueue {
            public array $sent = [];

            public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
            {
                $this->sent[] = $job;
                return null;
            }
        };
        $container = new Container;
        $transactions = new DatabaseTransactionsManager;
        $container->instance('db.transactions', $transactions);
        $queue->setContainer($container);
        $transactions->begin('owner', 1);

        $result = $queue->bulkForBatch(['first', 'second'], static fn () => null, batchTransactionConnection: 'owner');
        $this->assertNull($result->failure);
        $this->assertSame([], $queue->sent);
        $transactions->commit('owner', 1, 0);
        $this->assertSame(['first', 'second'], $queue->sent);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('beforeCommit()');
        $queue->ensureBatchCanBeEnqueued([(object) ['afterCommit' => false]], 'owner', true);
    }

    public function testPushShouldFireJobInstantly(): void
    {
        unset($_SERVER['__sync.test']);

        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $sync->setContainer($container);

        $sync->push(SyncQueueTestHandler::class, ['foo' => 'bar']);
        $this->assertInstanceOf(SyncJob::class, $_SERVER['__sync.test'][0]);
        $this->assertEquals(['foo' => 'bar'], $_SERVER['__sync.test'][1]);
    }

    public function testPushResolvesEnumQueueNames(): void
    {
        unset($_SERVER['__sync.test']);

        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $sync->setContainer($this->getContainer());

        $queues = [];

        SyncQueue::createPayloadUsing(function (string $connection, ?string $queue) use (&$queues): array {
            $queues[] = $queue;

            return [];
        });

        $sync->push(SyncQueueTestHandler::class, ['foo' => 'bar'], SyncQueueName::High);

        $this->assertSame(['high'], $queues);
    }

    public function testPushRawExecutesPayloadInstantly(): void
    {
        unset($_SERVER['__sync.test']);

        $sync = new SyncQueue;
        $sync->setContainer($this->getContainer());
        $sync->setConnectionName('sync');

        $result = $sync->pushRaw(json_encode([
            'uuid' => 'raw-job',
            'job' => SyncQueueTestHandler::class,
            'data' => ['foo' => 'raw'],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(0, $result);
        $this->assertInstanceOf(SyncJob::class, $_SERVER['__sync.test'][0]);
        $this->assertSame(['foo' => 'raw'], $_SERVER['__sync.test'][1]);
    }

    public function testJobsReportTheirResolvedQueueName(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync-connection');
        $container = $this->getContainer();
        $events = new EventsDispatcher($container);
        $observed = [];

        $events->listen(JobProcessing::class, static function (JobProcessing $event) use (&$observed): void {
            $observed[] = [$event->connectionName, $event->job->getQueue()];
        });

        $container->instance('events', $events);
        $container->instance(EventDispatcher::class, $events);
        $sync->setContainer($container);

        foreach ([
            [null, 'sync'],
            ['', 'sync'],
            ['emails', 'emails'],
            // A queue named "0" is valid and must not be treated as empty.
            ['0', '0'],
        ] as [$queue, $expected]) {
            $observed = [];
            $sync->push(SyncQueueTestHandler::class, queue: $queue);
            $this->assertSame([['sync-connection', $expected]], $observed);
        }
    }

    public function testLifecycleEventsAreNotDispatchedWithoutListeners(): void
    {
        unset($_SERVER['__sync.test']);

        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $events = Double::for(EventDispatcher::class)->strict();
        $events->expects('hasListeners')->with(JobProcessing::class)->returns(false);
        $events->expects('hasListeners')->with(JobProcessed::class)->returns(false);
        $events->expects('hasListeners')->with(JobAttempted::class)->returns(false);
        $events->expects('dispatch')->never();
        $container->instance('events', $events);
        $container->instance(EventDispatcher::class, $events);
        $sync->setContainer($container);

        $sync->push(SyncQueueTestHandler::class, ['foo' => 'bar']);

        $this->assertInstanceOf(SyncJob::class, $_SERVER['__sync.test'][0]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedJobGetsHandledWhenAnExceptionIsThrown(bool $releaseFirst): void
    {
        unset($_SERVER['__sync.failed']);

        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $events = new EventsDispatcher($container);
        $dispatched = [];
        $events->listen('Hypervel\Queue\Events\*', function (string $event) use (&$dispatched): void {
            $dispatched[] = $event;
        });
        $container->instance('events', $events);
        $container->instance(EventDispatcher::class, $events);
        $sync->setContainer($container);

        try {
            $sync->push(FailingSyncQueueTestHandler::class, ['release' => $releaseFirst]);
            $this->fail('The synchronous job did not throw.');
        } catch (LogicException $exception) {
            if ($releaseFirst) {
                $this->assertStringContainsString('cannot release jobs', $exception->getMessage());
            }
            $this->assertTrue($_SERVER['__sync.failed'] ?? false);
        }

        $this->assertSame([
            JobProcessing::class,
            JobExceptionOccurred::class,
            JobFailed::class,
            JobAttempted::class,
        ], $dispatched);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testProcessingListenerCanFinishTheJobBeforeItsHandlerRuns(bool $fail): void
    {
        unset($_SERVER['__sync.test']);
        $container = $this->getContainer();
        $events = $container->make(EventDispatcher::class);
        $container->instance('events', $events);
        $events->listen(JobProcessing::class, static function (JobProcessing $event) use ($fail): void {
            if ($fail) {
                $event->job->fail();
            } else {
                $event->job->delete();
            }
        });
        $outcomes = [];
        $events->listen([JobProcessed::class, JobFailed::class, JobAttempted::class], static function ($event) use (&$outcomes): void {
            $outcomes[] = $event::class;
        });

        (new SyncQueue)->setContainer($container)->setConnectionName('sync')->push(SyncQueueTestHandler::class);

        $this->assertArrayNotHasKey('__sync.test', $_SERVER);
        $this->assertSame([$fail ? JobFailed::class : JobProcessed::class, JobAttempted::class], $outcomes);
    }

    public function testDurationIsPassedToJobEvents(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $events = new EventsDispatcher($container);
        $dispatched = [];
        $events->listen([JobProcessed::class, JobAttempted::class], function (JobProcessed|JobAttempted $event) use (&$dispatched): void {
            $dispatched[$event::class] = $event;
        });
        $container->instance('events', $events);
        $container->instance(EventDispatcher::class, $events);
        $sync->setContainer($container);

        $sync->push(SyncQueueTestHandler::class, ['foo' => 'bar']);

        $this->assertIsFloat($dispatched[JobProcessed::class]->duration);
        $this->assertIsFloat($dispatched[JobAttempted::class]->duration);
        $this->assertTrue($dispatched[JobAttempted::class]->successful());
    }

    public function testProcessingAndAttemptedEventsSurroundSuccessfulSyncJob(): void
    {
        SyncQueueEventOrder::reset();

        try {
            $sync = new SyncQueue;
            $sync->setConnectionName('sync');
            $container = $this->getContainer();
            $events = new EventsDispatcher($container);
            $events->listen(JobProcessing::class, function (): void {
                SyncQueueEventOrder::$events[] = 'processing';
            });
            $events->listen(JobAttempted::class, function (JobAttempted $event): void {
                SyncQueueEventOrder::$events[] = 'attempted';
                SyncQueueEventOrder::$attempted = $event;
            });
            $container->instance('events', $events);
            $container->instance(EventDispatcher::class, $events);
            $sync->setContainer($container);

            $sync->push(OrderedSyncQueueTestHandler::class);

            $this->assertSame(['processing', 'fire', 'attempted'], SyncQueueEventOrder::$events);
            $this->assertNotNull(SyncQueueEventOrder::$attempted);
            $this->assertNull(SyncQueueEventOrder::$attempted->exception);
            $this->assertNull(SyncQueueEventOrder::$attempted->memoryUsage);
            $this->assertTrue(SyncQueueEventOrder::$attempted->successful());
        } finally {
            SyncQueueEventOrder::reset();
        }
    }

    public function testAttemptedEventRunsAfterThrownSyncJob(): void
    {
        SyncQueueEventOrder::reset();

        try {
            $sync = new SyncQueue;
            $sync->setConnectionName('sync');
            $container = $this->getContainer();
            $events = new EventsDispatcher($container);
            $events->listen(JobProcessing::class, function (): void {
                SyncQueueEventOrder::$events[] = 'processing';
            });
            $events->listen(JobAttempted::class, function (JobAttempted $event): void {
                SyncQueueEventOrder::$events[] = 'attempted';
                SyncQueueEventOrder::$attempted = $event;
            });
            $container->instance('events', $events);
            $container->instance(EventDispatcher::class, $events);
            $sync->setContainer($container);

            try {
                $sync->push(FailingOrderedSyncQueueTestHandler::class);
                $this->fail('Expected sync job exception was not thrown.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Sync job failed.', $exception->getMessage());
            }

            $this->assertSame(['processing', 'fire', 'attempted'], SyncQueueEventOrder::$events);
            $this->assertNotNull(SyncQueueEventOrder::$attempted);
            $this->assertInstanceOf(RuntimeException::class, SyncQueueEventOrder::$attempted->exception);
            $this->assertSame('Sync job failed.', SyncQueueEventOrder::$attempted->exception->getMessage());
            $this->assertFalse(SyncQueueEventOrder::$attempted->successful());
        } finally {
            SyncQueueEventOrder::reset();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationEscapesWithACanceledAttemptAndNoFailedOrCompletionEvent(bool $cleanupThrows): void
    {
        CancelingSyncQueueTestHandler::reset();
        $gate = $this->armCurrentCoroutineCancellation();
        CancelingSyncQueueTestHandler::$gate = $gate;
        $cleanupException = $cleanupThrows ? new RuntimeException('Sync job cleanup failed.') : null;
        CancelingSyncQueueTestHandler::$cleanupException = $cleanupException;
        $dispatched = [];
        $attempted = null;
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $events = new EventsDispatcher($container);

        foreach ([JobProcessing::class, JobProcessed::class, JobExceptionOccurred::class, JobAttempted::class, JobQueueingFailed::class] as $event) {
            $events->listen($event, static function (object $event) use (&$dispatched, &$attempted): void {
                $dispatched[] = $event::class;
                $attempted = $event instanceof JobAttempted ? $event : $attempted;
            });
        }

        $container->instance('events', $events);
        $container->instance(EventDispatcher::class, $events);
        $sync->setContainer($container);

        try {
            $sync->push(CancelingSyncQueueTestHandler::class);
            $this->fail('Expected cancellation to escape the sync queue.');
        } catch (Throwable $exception) {
            if ($cleanupThrows) {
                $this->assertSame($cleanupException, $exception);
                $this->assertInstanceOf(CanceledException::class, $exception->getPrevious());
            } else {
                $this->assertInstanceOf(CanceledException::class, $exception);
            }
            $this->assertSame([JobProcessing::class, JobAttempted::class], $dispatched);
            $this->assertTrue($attempted->canceled);
            $this->assertSame($exception, $attempted->exception);
            $this->assertFalse($attempted->successful());
            $this->assertFalse(CancelingSyncQueueTestHandler::$failed);
        } finally {
            CancelingSyncQueueTestHandler::reset();
        }
    }

    public function testCanceledAttemptListenerFailureIsReportedWithoutReplacingTheCancellation(): void
    {
        CancelingSyncQueueTestHandler::reset();
        CancelingSyncQueueTestHandler::$gate = $this->armCurrentCoroutineCancellation();
        $listenerFailure = new RuntimeException('Attempt listener failed.');
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $events = new EventsDispatcher($container);
        $events->listen(JobAttempted::class, static function () use ($listenerFailure): never {
            throw $listenerFailure;
        });
        $container->instance('events', $events);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($listenerFailure));
        $container->instance(ExceptionHandler::class, $handler);
        $sync->setContainer($container);

        try {
            $sync->push(CancelingSyncQueueTestHandler::class);
            $this->fail('Expected cancellation to escape the sync queue.');
        } catch (CanceledException) {
        } finally {
            CancelingSyncQueueTestHandler::reset();
        }
    }

    public function testWrappedCancellationDuringFailureObservationSkipsFailureAndPublishesACanceledAttempt(): void
    {
        $cleanupException = new RuntimeException('Failure observer cleanup failed.');
        $jobFailure = new RuntimeException('Job failed.');
        $gate = $this->armCurrentCoroutineCancellation();
        $events = Double::for(EventDispatcher::class)->strict();
        $events->allows('hasListeners')->with(JobProcessing::class)->returns(false);
        $events->allows('hasListeners')->with(JobExceptionOccurred::class)->returns(true);
        $events->allows('hasListeners')->with(JobAttempted::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(JobExceptionOccurred::class))->resolves(static function () use ($gate, $cleanupException): never {
            try {
                $gate->push(true);
                throw new RuntimeException('Cancellation was not delivered.');
            } finally {
                Coroutine::sleep(0.001);
                throw $cleanupException;
            }
        });
        $events->expects('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => $event instanceof JobAttempted && $event->canceled && $event->exception === $jobFailure,
        ));
        $container = $this->getContainer();
        $container->instance('events', $events);
        $job = Double::for(SyncJob::class)->strict();
        $job->allows('isDeleted')->returns(false);
        $job->allows('hasFailed')->returns(false);
        $job->expects('fire')->throws($jobFailure);
        $job->expects('fail')->never();
        $sync = Double::for(SyncQueue::class)->passthru(new SyncQueue);
        $sync->allows('resolveJob')->returns($job);
        $sync->setConnectionName('sync');
        $sync->setContainer($container);

        try {
            $sync->pushRaw('{}');
            $this->fail('Expected the cleanup error to escape.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cleanupException, $exception);
            $this->assertInstanceOf(CanceledException::class, $exception->getPrevious());
        }
    }

    public function testCancellationDuringSerializationIsNotWrapped(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $sync->setContainer($this->getContainer());
        CancelingSerializationJob::$gate = $this->armCurrentCoroutineCancellation();

        try {
            $this->expectException(CanceledException::class);
            $sync->push(new CancelingSerializationJob);
        } finally {
            CancelingSerializationJob::$gate = null;
        }
    }

    public function testFailedJobHasAccessToJobInstance(): void
    {
        unset($_SERVER['__sync.failed']);

        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $events = new EventsDispatcher($container);
        $container->instance('events', $events);
        $container->instance(EventDispatcher::class, $events);
        $container->instance(DispatcherContract::class, new BusDispatcher($container));
        $sync->setContainer($container);

        SyncQueue::createPayloadUsing(function (string $connection, ?string $queue, array $payload): array {
            return ['data' => ['extra' => 'extraValue']];
        });

        try {
            $sync->push(new FailingSyncQueueJob);
        } catch (LogicException) {
            $this->assertSame('extraValue', $_SERVER['__sync.failed']);

            return;
        }

        $this->fail('The failed job did not throw its exception.');
    }

    public function testCreatesPayloadObject(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $events = new EventsDispatcher($container);
        $container->instance('events', $events);
        $container->instance(EventDispatcher::class, $events);
        $container->instance(DispatcherContract::class, new BusDispatcher($container));
        $sync->setContainer($container);

        SyncQueue::createPayloadUsing(function (string $connection, ?string $queue, array $payload): array {
            return ['data' => ['extra' => 'extraValue']];
        });

        $this->expectExceptionObject(new LogicException('extraValue'));

        $sync->push(new SyncQueueJob);
    }

    public function testItAddsATransactionCallbackForAfterCommitJobs(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $transactionManager = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactionManager->expects('hasApplicableTransaction')->with(null)->returns(true);
        $transactionManager->expects('addCallback')->returns(null);
        $transactionManager->expects('addCallbackForRollback')->never();
        $container->instance('db.transactions', $transactionManager);

        $sync->setContainer($container);
        $sync->push(new SyncQueueAfterCommitJob);
    }

    public function testItAddsATransactionCallbackForInterfaceBasedAfterCommitJobs(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $transactionManager = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactionManager->expects('hasApplicableTransaction')->with(null)->returns(true);
        $transactionManager->expects('addCallback')->returns(null);
        $transactionManager->expects('addCallbackForRollback')->never();
        $container->instance('db.transactions', $transactionManager);

        $sync->setContainer($container);
        $sync->push(new SyncQueueAfterCommitInterfaceJob);
    }

    public function testItAddsATransactionCallbackForAfterCommitUniqueJobs(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $transactionManager = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactionManager->expects('hasApplicableTransaction')->with(null)->returns(true);
        $transactionManager->expects('addCallback')->returns(null);
        $transactionManager->expects('addCallbackForRollback')->returns(null);
        $container->instance('db.transactions', $transactionManager);

        $job = new SyncQueueAfterCommitUniqueJob;
        DispatchLockContext::registerUnique($job, $container->make(Cache::class), null, 'unique-key', 'owner');

        $sync->setContainer($container);
        $sync->push($job);
    }

    public function testItAddsATransactionRollbackCallbackForAfterCommitDebouncedJobs(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $transactionManager = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactionManager->expects('hasApplicableTransaction')->with(null)->returns(true);
        $transactionManager->expects('addCallback')->returns(null);
        $transactionManager->expects('addCallbackForRollback')->returns(null);
        $container->instance('db.transactions', $transactionManager);

        $job = new SyncQueueAfterCommitDebouncedJob;
        DispatchLockContext::registerDebounce($job, $container->make(Cache::class), 'debounce-key', 'owner');

        $sync->setContainer($container);
        $sync->push($job);
    }

    public function testItAddsATransactionCallbackForInterfaceBasedAfterCommitUniqueJobs(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $transactionManager = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactionManager->expects('hasApplicableTransaction')->with(null)->returns(true);
        $transactionManager->expects('addCallback')->returns(null);
        $transactionManager->expects('addCallbackForRollback')->returns(null);
        $container->instance('db.transactions', $transactionManager);

        $job = new SyncQueueAfterCommitInterfaceUniqueJob;
        DispatchLockContext::registerUnique($job, $container->make(Cache::class), null, 'unique-key', 'owner');

        $sync->setContainer($container);
        $sync->push($job);
    }

    public function testAfterCommitUniqueJobWithoutDispatchOwnershipDoesNotAddRollbackCallback(): void
    {
        $sync = new SyncQueue;
        $sync->setConnectionName('sync');
        $container = $this->getContainer();
        $transactionManager = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactionManager->expects('hasApplicableTransaction')->with(null)->returns(true);
        $transactionManager->expects('addCallback')->returns(null);
        $transactionManager->expects('addCallbackForRollback')->never();
        $container->instance('db.transactions', $transactionManager);

        $sync->setContainer($container);
        $sync->push(new SyncQueueAfterCommitUniqueJob);
    }

    /**
     * Arm exact cancellation of the current coroutine at a controlled channel handoff.
     */
    private function armCurrentCoroutineCancellation(): Channel
    {
        $gate = new Channel(1);
        $coroutineId = EngineCoroutine::id();

        EngineCoroutine::create(static function () use ($coroutineId, $gate): void {
            if ($gate->pop(5)) {
                EngineCoroutine::cancelById($coroutineId, throwException: true);
            }
        });

        return $gate;
    }

    /**
     * Create the container used by synchronous jobs.
     */
    protected function getContainer(): Container
    {
        $container = new Container;
        $container->instance(Cache::class, Double::for(Cache::class)->strict());
        $container->instance(EventDispatcher::class, new EventsDispatcher($container));
        $container->instance(ContainerContract::class, $container);
        Container::setInstance($container);

        return $container;
    }
}

enum SyncQueueName: string
{
    case High = 'high';
}

class SyncQueueTestEntity implements QueueableEntity
{
    /**
     * Get the queueable identity.
     */
    public function getQueueableId(): mixed
    {
        return 1;
    }

    /**
     * Get the queueable connection.
     */
    public function getQueueableConnection(): ?string
    {
        return null;
    }

    /**
     * Get the queueable relationships.
     */
    public function getQueueableRelations(): array
    {
        return [];
    }
}

class SyncQueueTestHandler
{
    /**
     * Record the job and its data.
     */
    public function fire(SyncJob $job, array|string $data): void
    {
        $_SERVER['__sync.test'] = func_get_args();
    }
}

class FailingSyncQueueTestHandler
{
    /**
     * Fail the synchronous job.
     */
    public function fire(Job $job, array $data): never
    {
        if ($data['release']) {
            $job->release();
        }

        throw new LogicException;
    }

    /**
     * Record the job failure.
     */
    public function failed(): void
    {
        $_SERVER['__sync.failed'] = true;
    }
}

class CancelingSyncQueueTestHandler
{
    public static ?Channel $gate = null;

    public static ?RuntimeException $cleanupException = null;

    public static bool $failed = false;

    /**
     * Yield until the test cancels the job.
     */
    public function fire(): never
    {
        try {
            static::$gate?->push(true);

            throw new RuntimeException('Cancellation was not delivered.');
        } finally {
            if (static::$cleanupException !== null) {
                Coroutine::sleep(0.001);
                throw static::$cleanupException;
            }
        }
    }

    /**
     * Record an unexpected job failure.
     */
    public function failed(): void
    {
        static::$failed = true;
    }

    /**
     * Reset the cancellation fixture.
     */
    public static function reset(): void
    {
        static::$gate = null;
        static::$cleanupException = null;
        static::$failed = false;
    }
}

class CancelingSerializationJob
{
    public static ?Channel $gate = null;

    /**
     * Yield until the test cancels serialization.
     */
    public function __serialize(): array
    {
        static::$gate?->push(true);

        throw new RuntimeException('Cancellation was not delivered.');
    }
}

class FailingOrderedSyncQueueTestHandler
{
    /**
     * Record execution before failing the job.
     */
    public function fire(): never
    {
        SyncQueueEventOrder::$events[] = 'fire';

        throw new RuntimeException('Sync job failed.');
    }

    /**
     * Handle the expected job failure.
     */
    public function failed(): void
    {
    }
}

class OrderedSyncQueueTestHandler
{
    /**
     * Record the job execution.
     */
    public function fire(): void
    {
        SyncQueueEventOrder::$events[] = 'fire';
    }
}

class SyncQueueEventOrder
{
    /** @var list<string> */
    public static array $events = [];

    public static ?JobAttempted $attempted = null;

    /**
     * Reset the recorded job events.
     */
    public static function reset(): void
    {
        self::$events = [];
        self::$attempted = null;
    }
}

class FailingSyncQueueJob implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Fail the job.
     */
    public function handle(): void
    {
        throw new LogicException;
    }

    /**
     * Record the extra payload data from the failed job.
     */
    public function failed(): void
    {
        $payload = $this->job->payload();

        $_SERVER['__sync.failed'] = $payload['data']['extra'];
    }
}

class SyncQueueJob implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Expose the payload value through the job exception.
     */
    public function handle(): never
    {
        throw new LogicException($this->getValueFromJob('extra'));
    }

    /**
     * Get a value from the job payload.
     */
    public function getValueFromJob(string $key): mixed
    {
        $payload = $this->job->payload();

        return $payload['data'][$key] ?? null;
    }
}

class SyncQueueAfterCommitJob
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }
}

class SyncQueueAfterCommitInterfaceJob implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }
}

class SyncQueueAfterCommitUniqueJob implements ShouldBeUnique
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }
}

class SyncQueueAfterCommitDebouncedJob
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public string $debounceOwner = 'owner-token';

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }
}

class SyncQueueAfterCommitInterfaceUniqueJob implements ShouldBeUnique, ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }
}
