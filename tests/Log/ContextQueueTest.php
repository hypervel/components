<?php

declare(strict_types=1);

namespace Hypervel\Tests\Log;

use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\UniqueLock;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Queue\Job as JobContract;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Engine\Channel;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Log\Context\Repository;
use Hypervel\Queue\BackgroundQueue;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Queue;
use Hypervel\Queue\SyncQueue;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;

use function serialize;
use function unserialize;

class ContextQueueTest extends TestCase
{
    use VerifiesDoubles;

    public function testContextIsIncludedInJobPayload(): void
    {
        Repository::getInstance()->add('trace_id', 'abc-123');

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        $this->assertArrayHasKey('hypervel:log:context', $payload);
        $this->assertArrayHasKey('data', $payload['hypervel:log:context']);
        $this->assertArrayHasKey('trace_id', $payload['hypervel:log:context']['data']);
    }

    public function testEmptyContextDoesNotAddToPayload(): void
    {
        // Access context but don't add anything
        Repository::getInstance();

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        $this->assertArrayNotHasKey('hypervel:log:context', $payload);
    }

    public function testPayloadHookSkipsWhenNoContextExists(): void
    {
        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        $this->assertArrayNotHasKey('hypervel:log:context', $payload);
        $this->assertFalse(Repository::hasInstance());
    }

    public function testHiddenContextIsIncludedInJobPayload(): void
    {
        Repository::getInstance()->addHidden('api_key', 'secret-token');

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        $this->assertArrayHasKey('hypervel:log:context', $payload);
        $this->assertArrayHasKey('hidden', $payload['hypervel:log:context']);
        $this->assertArrayHasKey('api_key', $payload['hypervel:log:context']['hidden']);
    }

    public function testUniqueJobMetadataIsScopedToItsPayloadWithoutReplacingExistingContext(): void
    {
        $context = Repository::getInstance()
            ->add('trace_id', 'abc-123')
            ->addHidden('persistent', 'value');

        $job = new ContextQueueUniqueJob('unique-id');
        $this->acquireUniqueJob($job);

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload($job, null);

        $this->assertSame('unique', unserialize($payload['hypervel:log:context']['hidden']['hypervel:queue:unique:cache-store']));
        $this->assertSame(
            'hypervel:queue:unique:' . ContextQueueUniqueJob::class . ':unique-id',
            unserialize($payload['hypervel:log:context']['hidden']['hypervel:queue:unique:key'])
        );
        $this->assertNotSame('', unserialize($payload['hypervel:log:context']['hidden']['hypervel:queue:unique:owner']));
        $this->assertSame('value', unserialize($payload['hypervel:log:context']['hidden']['persistent']));
        $this->assertSame('abc-123', $context->get('trace_id'));
        $this->assertSame(['persistent' => 'value'], $context->allHidden());
        $this->assertNotNull(DispatchLockContext::peekPayloadMetadata($job));
    }

    public function testLaterPayloadHookCanComposeWithContextAndLiveJobMetadata(): void
    {
        Repository::getInstance()
            ->add('trace_id', 'original')
            ->add('request_id', 'request-123')
            ->addHidden('persistent', 'hidden-value');

        $job = new ContextQueueUniqueJob('composed-payload');
        $this->acquireUniqueJob($job);

        $observedCommandName = null;
        $observedCommand = null;

        Queue::createPayloadUsing(function (
            string $connection,
            ?string $queue,
            array $payload,
        ) use (&$observedCommandName, &$observedCommand): array {
            $observedCommandName = $payload['data']['commandName'];
            $observedCommand = $payload['data']['command'];
            $context = $payload['hypervel:log:context'];
            $context['data']['trace_id'] = serialize('updated');

            return ['hypervel:log:context' => $context];
        });

        $payload = $this->createSyncQueue()->testCreatePayload($job, null);
        $context = $payload['hypervel:log:context'];

        $this->assertSame($job, $observedCommandName);
        $this->assertSame($job, $observedCommand);
        $this->assertSame('updated', unserialize($context['data']['trace_id']));
        $this->assertSame('request-123', unserialize($context['data']['request_id']));
        $this->assertSame('hidden-value', unserialize($context['hidden']['persistent']));
        $this->assertSame('unique', unserialize($context['hidden']['hypervel:queue:unique:cache-store']));
        $this->assertSame(
            'hypervel:queue:unique:' . ContextQueueUniqueJob::class . ':composed-payload',
            unserialize($context['hidden']['hypervel:queue:unique:key']),
        );
        $this->assertNotSame('', unserialize($context['hidden']['hypervel:queue:unique:owner']));
        $this->assertSame(ContextQueueUniqueJob::class, $payload['data']['commandName']);
        $this->assertInstanceOf(ContextQueueUniqueJob::class, unserialize($payload['data']['command']));
        $this->assertNotNull(DispatchLockContext::peekPayloadMetadata($job));
    }

    public function testUniqueJobMetadataScopeIsRestoredWhenAPayloadHookThrows(): void
    {
        $context = Repository::getInstance()->addHidden('persistent', 'value');
        $job = new ContextQueueUniqueJob('failing-payload');
        $this->acquireUniqueJob($job);

        $throw = true;
        Queue::createPayloadUsing(function (string $connection, ?string $queue, array $payload) use (&$throw): array {
            if (($payload['data']['commandName'] ?? null) instanceof ContextQueueUniqueJob && $throw) {
                throw new RuntimeException('Payload hook failed.');
            }

            return [];
        });

        $queue = $this->createSyncQueue();

        try {
            $queue->testCreatePayload($job, null);
            $this->fail('The payload hook should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Payload hook failed.', $exception->getMessage());
        }

        $this->assertSame(['persistent' => 'value'], $context->allHidden());
        $this->assertNotNull(DispatchLockContext::peekPayloadMetadata($job));

        DispatchLockContext::release($job);

        $this->assertNull(DispatchLockContext::peekPayloadMetadata($job));

        $throw = false;
        $payload = $queue->testCreatePayload(new ContextQueueTestJob, null);

        $this->assertArrayNotHasKey(
            'hypervel:queue:unique:cache-store',
            $payload['hypervel:log:context']['hidden']
        );
        $this->assertArrayNotHasKey(
            'hypervel:queue:unique:key',
            $payload['hypervel:log:context']['hidden']
        );
    }

    public function testContextIsHydratedWhenJobProcesses(): void
    {
        // Build a payload with context
        Repository::getInstance()->add('trace_id', 'abc-123');
        Repository::getInstance()->addHidden('secret', 'token');

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        // Clear context to simulate a fresh coroutine
        CoroutineContext::flush();
        $this->assertFalse(Repository::hasInstance());

        // Simulate JobProcessing event with the payload
        $job = Double::for(JobContract::class)->strict();
        $job->allows('payload')->returns($payload);

        $event = new JobProcessing('sync', $job);
        $this->app->make('events')->dispatch($event);

        // Context should now be hydrated
        $this->assertSame('abc-123', Repository::getInstance()->get('trace_id'));
        $this->assertSame('token', Repository::getInstance()->getHidden('secret'));
    }

    public function testHydrateSkipsWhenPayloadHasNoContext(): void
    {
        $job = Double::for(JobContract::class)->strict();
        $job->allows('payload')->returns(['job' => 'SomeJob']);

        $event = new JobProcessing('sync', $job);
        $this->app->make('events')->dispatch($event);

        // No context Repository should have been allocated
        $this->assertFalse(Repository::hasInstance());
    }

    public function testPayloadWithoutContextFlushesAnExistingRepository(): void
    {
        $repository = Repository::getInstance();
        $repository->add('stale', 'value');
        $repository->addHidden('secret', 'value');

        $job = Double::for(JobContract::class)->strict();
        $job->allows('payload')->returns(['job' => 'SomeJob']);

        $this->app->make('events')->dispatch(new JobProcessing('sync', $job));

        $this->assertSame($repository, Repository::getInstance());
        $this->assertSame([], $repository->all());
        $this->assertSame([], $repository->allHidden());
    }

    public function testDehydratingHookFiresBeforeJobDispatch(): void
    {
        $called = false;

        Repository::getInstance()->add('trace_id', 'abc-123');
        Repository::getInstance()->dehydrating(function (Repository $context) use (&$called) {
            $called = true;
            // Callback can modify context before serialization
            $context->add('dehydrated_at', 'test-timestamp');
        });

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        $this->assertTrue($called);
        // The dehydrating callback's addition should be in the payload
        $this->assertArrayHasKey('dehydrated_at', $payload['hypervel:log:context']['data']);
    }

    public function testDehydratingHookContributesContextInAFreshCoroutine(): void
    {
        Repository::getInstance()->dehydrating(static function (Repository $context): void {
            $context->addHidden('locale', 'en');
        });

        $queue = $this->createSyncQueue();
        $result = new Channel(1);

        Coroutine::create(static function () use ($queue, $result): void {
            $result->push($queue->testCreatePayload('SomeJob', null));
        });

        $payload = $result->pop(1);

        $this->assertSame(serialize('en'), $payload['hypervel:log:context']['hidden']['locale']);
    }

    public function testHydratedHookFiresWhenJobProcesses(): void
    {
        $called = false;

        // Build a payload with context
        Repository::getInstance()->add('trace_id', 'abc-123');
        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        // Clear and set up hydrated callback
        CoroutineContext::flush();
        Repository::getInstance()->hydrated(function (Repository $context) use (&$called) {
            $called = true;
        });

        // Simulate JobProcessing
        $job = Double::for(JobContract::class)->strict();
        $job->allows('payload')->returns($payload);

        $this->app->make('events')->dispatch(new JobProcessing('sync', $job));

        $this->assertTrue($called);
    }

    public function testHydratedHookRunsWithoutPayloadContextInAFreshCoroutine(): void
    {
        Repository::getInstance()->hydrated(static function (Repository $context): void {
            $context->add('hydrated', true);
        });

        $events = $this->app->make('events');
        $job = Double::for(JobContract::class)->strict();
        $job->expects('payload')->returns(['job' => 'SomeJob']);
        $channel = new Channel(1);

        Coroutine::create(static function () use ($events, $job, $channel): void {
            $events->dispatch(new JobProcessing('sync', $job));
            $channel->push(Repository::getInstance()->get('hydrated'));
        });

        $this->assertTrue($channel->pop(1));
    }

    public function testDehydratingCallbackCanModifyWithoutAffectingOriginal(): void
    {
        Repository::getInstance()->add('trace_id', 'abc-123');
        Repository::getInstance()->dehydrating(function (Repository $context) {
            $context->add('extra', 'injected');
            $context->forget('trace_id');
        });

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        // Payload should reflect the dehydrating callback's modifications
        $this->assertArrayHasKey('extra', $payload['hypervel:log:context']['data']);
        $this->assertArrayNotHasKey('trace_id', $payload['hypervel:log:context']['data']);

        // Original context should be untouched
        $this->assertSame('abc-123', Repository::getInstance()->get('trace_id'));
        $this->assertNull(Repository::getInstance()->get('extra'));
    }

    public function testRoundTripPreservesVariousDataTypes(): void
    {
        Repository::getInstance()->add('string', 'hello');
        Repository::getInstance()->add('integer', 42);
        Repository::getInstance()->add('float', 3.14);
        Repository::getInstance()->add('bool_true', true);
        Repository::getInstance()->add('bool_false', false);
        Repository::getInstance()->add('null_value', null);
        Repository::getInstance()->add('array', ['nested' => ['deep' => true]]);
        Repository::getInstance()->addHidden('secret', 'hidden-value');

        $queue = $this->createSyncQueue();
        $payload = $queue->testCreatePayload('SomeJob', null);

        // Clear context to simulate fresh coroutine
        CoroutineContext::flush();

        // Hydrate from the payload
        $job = Double::for(JobContract::class)->strict();
        $job->allows('payload')->returns($payload);
        $this->app->make('events')->dispatch(new JobProcessing('sync', $job));

        // Verify all types survived the round trip
        $this->assertSame('hello', Repository::getInstance()->get('string'));
        $this->assertSame(42, Repository::getInstance()->get('integer'));
        $this->assertSame(3.14, Repository::getInstance()->get('float'));
        $this->assertTrue(Repository::getInstance()->get('bool_true'));
        $this->assertFalse(Repository::getInstance()->get('bool_false'));
        $this->assertNull(Repository::getInstance()->get('null_value'));
        $this->assertTrue(Repository::getInstance()->has('null_value'));
        $this->assertSame(['nested' => ['deep' => true]], Repository::getInstance()->get('array'));
        $this->assertSame('hidden-value', Repository::getInstance()->getHidden('secret'));
    }

    public function testEndToEndSyncJobReceivesContext(): void
    {
        ContextQueueTestJob::$receivedTraceId = null;
        ContextQueueTestJob::$receivedSecret = null;

        Repository::getInstance()->add('trace_id', 'e2e-test-123');
        Repository::getInstance()->addHidden('secret', 'e2e-secret');

        $queue = $this->createSyncQueue();
        $queue->push(new ContextQueueTestJob);

        $this->assertSame('e2e-test-123', ContextQueueTestJob::$receivedTraceId);
        $this->assertSame('e2e-secret', ContextQueueTestJob::$receivedSecret);
        $this->assertSame('e2e-test-123', Repository::getInstance()->get('trace_id'));
        $this->assertSame('e2e-secret', Repository::getInstance()->getHidden('secret'));
    }

    public function testSyncJobDoesNotLeaveContextInACallerWithoutARepository(): void
    {
        $this->assertFalse(Repository::hasInstance());

        $this->createSyncQueue()->push(new ContextQueueTestJob);

        $this->assertFalse(Repository::hasInstance());
    }

    public function testFailingSyncJobRestoresCallerContextAfterItsLifecycleEvents(): void
    {
        $context = Repository::getInstance()->add('trace_id', 'caller')->addHidden('secret', 'caller-secret');
        $expected = ContextQueueFailingJob::$exception = new RuntimeException('Job failed.');
        $caught = null;
        $attemptedContext = null;
        $this->app->make('events')->listen(JobAttempted::class, static function () use (&$attemptedContext): void {
            $attemptedContext = Repository::getInstance()->get('trace_id');
        });

        try {
            $this->createSyncQueue()->push(new ContextQueueFailingJob);
        } catch (RuntimeException $exception) {
            $caught = $exception;
        } finally {
            ContextQueueFailingJob::$exception = null;
        }

        $this->assertSame($expected, $caught);
        $this->assertSame('job-context', $attemptedContext);
        $this->assertSame($context, Repository::getInstance());
        $this->assertSame('caller', $context->get('trace_id'));
        $this->assertSame('caller-secret', $context->getHidden('secret'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAfterCommitSyncJobCapturesDispatchContextAndWaitsForCommit(bool $commit): void
    {
        ContextQueueTestJob::$receivedTraceId = null;
        ContextQueueTestJob::$receivedSecret = null;
        $transactions = new DatabaseTransactionsManager;
        $this->app->instance('db.transactions', $transactions);
        $transactions->begin('context-test', 1);
        $context = Repository::getInstance()->add('trace_id', 'dispatch-context')->addHidden('secret', 'dispatch-secret');

        $this->createSyncQueue()->push((new ContextQueueTestJob)->afterCommit());
        $context->add('trace_id', 'commit-context')->addHidden('secret', 'commit-secret');
        $this->assertNull(ContextQueueTestJob::$receivedTraceId);

        if ($commit) {
            $transactions->commit('context-test', 1, 0);
        } else {
            $transactions->rollback('context-test', 0);
        }

        $this->assertSame($commit ? 'dispatch-context' : null, ContextQueueTestJob::$receivedTraceId);
        $this->assertSame($commit ? 'dispatch-secret' : null, ContextQueueTestJob::$receivedSecret);
        $this->assertSame($context, Repository::getInstance());
        $this->assertSame('commit-context', $context->get('trace_id'));
        $this->assertSame('commit-secret', $context->getHidden('secret'));
    }

    public function testBackgroundFailuresAreReportedWithJobContext(): void
    {
        $expected = ContextQueueFailingJob::$exception = new RuntimeException('Job failed.');
        $reported = new Channel(1);
        $queue = new BackgroundQueue;
        $queue->setContainer($this->app);
        $queue->setConnectionName('background');
        $queue->setExceptionCallback(static function (Throwable $exception) use ($reported): void {
            $context = Repository::getInstance();
            $reported->push([$exception, $context->get('trace_id'), $context->getHidden('secret')]);
        });

        try {
            $queue->push(new ContextQueueFailingJob);

            $this->assertSame([$expected, 'job-context', 'job-secret'], $reported->pop(1));
        } finally {
            ContextQueueFailingJob::$exception = null;
        }
    }

    public function testBackgroundJobPayloadCapturesParentLogContextBeforeSpawning(): void
    {
        ContextQueueBackgroundJob::$receivedTraceId = null;
        ContextQueueBackgroundJob::$completed = new Channel(1);
        Repository::getInstance()->add('trace_id', 'parent-context');

        $queue = new BackgroundQueue;
        $queue->setContainer($this->app);
        $queue->setConnectionName('background');
        $queue->push(new ContextQueueBackgroundJob);

        $this->assertTrue(ContextQueueBackgroundJob::$completed->pop(1));
        $this->assertSame('parent-context', ContextQueueBackgroundJob::$receivedTraceId);

        ContextQueueBackgroundJob::$completed = null;
    }

    /**
     * Create a SyncQueue for payload testing.
     */
    protected function createSyncQueue(): TestableSyncQueue
    {
        $queue = new TestableSyncQueue;
        $queue->setContainer($this->app);
        $queue->setConnectionName('sync');

        return $queue;
    }

    /**
     * Acquire the unique lock owned by a test dispatch.
     */
    private function acquireUniqueJob(ContextQueueUniqueJob $job): void
    {
        $this->assertTrue(
            (new UniqueLock(CoordinationCache::using(new CacheRepository(new WorkerArrayStore))))->acquireForDispatch($job)
        );
    }
}

/**
 * Expose createPayloadArray for testing.
 */
class TestableSyncQueue extends SyncQueue
{
    public function testCreatePayload(object|string $job, ?string $queue): array
    {
        return $this->createPayloadArray($job, $queue);
    }
}

class ContextQueueTestJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static ?string $receivedTraceId = null;

    public static ?string $receivedSecret = null;

    public function handle(): void
    {
        static::$receivedTraceId = Repository::getInstance()->get('trace_id');
        static::$receivedSecret = Repository::getInstance()->getHidden('secret');
        Repository::getInstance()->add('trace_id', 'job-context')->addHidden('secret', 'job-secret');
    }
}

class ContextQueueFailingJob extends ContextQueueTestJob
{
    public static ?RuntimeException $exception = null;

    public function handle(): void
    {
        parent::handle();

        throw self::$exception;
    }
}

class ContextQueueBackgroundJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static ?Channel $completed = null;

    public static ?string $receivedTraceId = null;

    public function handle(): void
    {
        static::$receivedTraceId = Repository::getInstance()->get('trace_id');
        static::$completed?->push(true);
    }
}

class ContextQueueUniqueJob implements ShouldBeUnique
{
    public function __construct(
        public string $id
    ) {
    }

    public function uniqueId(): string
    {
        return $this->id;
    }

    public function uniqueVia(): CacheRepository
    {
        return new CacheRepository(new WorkerArrayStore, ['store' => 'unique']);
    }
}
