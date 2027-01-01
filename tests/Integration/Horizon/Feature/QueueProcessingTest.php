<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Hypervel\Contracts\Queue\ShouldQueueAfterCommit;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Events\JobDeleted;
use Hypervel\Horizon\Events\JobPending;
use Hypervel\Horizon\Events\JobPushed;
use Hypervel\Horizon\Events\JobReleased;
use Hypervel\Horizon\Events\JobReserved;
use Hypervel\Horizon\Events\JobsMigrated;
use Hypervel\Horizon\Events\RedisEvent;
use Hypervel\Horizon\RedisQueue;
use Hypervel\Horizon\Stopwatch;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobExceptionOccurred;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Events\JobReleasedAfterException;
use Hypervel\Queue\Jobs\RedisJob;
use Hypervel\Queue\Queue as BaseQueue;
use Hypervel\Redis\Exceptions\LuaScriptException;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Redis;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Jobs\BasicJob;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Jobs\FailingJob;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Jobs\LegacyJob;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use Hypervel\Tests\Queue\Fixtures\IntegerQueueName;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use RuntimeException;
use WeakReference;

use function array_column;
use function json_decode;
use function json_encode;
use function microtime;

class QueueProcessingTest extends IntegrationTestCase
{
    public function testLegacyJobsCanBeProcessedWithoutErrors(): void
    {
        Queue::push(LegacyJob::class);
        $this->work();
    }

    public function testCompletedJobsAreNotNormallyStoredInCompletedDatabase(): void
    {
        Queue::push(new BasicJob);
        $this->work();
        $this->assertSame(0, $this->monitoredJobs('first'));
        $this->assertSame(0, $this->monitoredJobs('second'));
    }

    public function testPendingJobsAreStoredInPendingJobDatabase(): void
    {
        $id = Queue::push(new BasicJob);
        $this->assertSame(1, $this->recentJobs());
        $this->assertSame('pending', Redis::connection('horizon')->hget($id, 'status'));
    }

    public function testPendingDelayedJobsAreStoredInPendingJobDatabase(): void
    {
        $id = Queue::later(1, new BasicJob);
        $this->assertSame(1, $this->recentJobs());
        $this->assertSame('pending', Redis::connection('horizon')->hget($id, 'status'));
    }

    public function testPendingDelayedJobsAreStoredWithTheirDelay(): void
    {
        $id = Queue::later(60, new BasicJob);
        $payload = json_decode(Redis::connection('horizon')->hget($id, 'payload'), true);
        $this->assertSame(60, $payload['delay']);
    }

    public function testImmediateAndDelayedPayloadHooksReceiveTheResolvedQueue(): void
    {
        $queues = [];
        BaseQueue::createPayloadUsing(function (string $connection, string $queue) use (&$queues): array {
            $queues[] = $queue;

            return [];
        });

        try {
            /** @var RedisQueue $queue */
            $queue = Queue::connection('redis');
            $queue->push(new BasicJob, queue: IntegerQueueName::Zero);
            $queue->later(1, new BasicJob, queue: IntegerQueueName::Zero);
        } finally {
            BaseQueue::createPayloadUsing(null);
        }

        $this->assertSame(['queues:0', 'queues:0'], $queues);
    }

    public function testDirectRawPushDoesNotInheritThePreviousJob(): void
    {
        Queue::push(new BasicJob);

        /** @var RedisQueue $queue */
        $queue = Queue::connection('redis');
        $queue->pushRaw('{"id":"raw-id","displayName":"Raw Job"}');

        $payload = json_decode(Redis::connection('horizon')->hget('raw-id', 'payload'), true);
        $this->assertSame([], $payload['tags']);
    }

    public function testForwardedJobsKeepTheirWorkerQueueAndReportTheirDestination(): void
    {
        Queue::forward(['0' => 'processing', 'processing' => 'archive']);
        $events = [];

        Event::listen([JobPushed::class, JobReserved::class, JobReleased::class, JobDeleted::class], function (RedisEvent $event) use (&$events): void {
            $events[] = [$event::class, $event->queue];
        });

        $id = Queue::push(new BasicJob, queue: IntegerQueueName::Zero);
        $job = Queue::pop(IntegerQueueName::Zero);
        $this->assertInstanceOf(RedisJob::class, $job);
        $this->assertSame('0', $job->getQueue());
        $this->assertSame('processing', Redis::connection('horizon')->hget($id, 'queue'));

        $job->release(0);
        $options = $this->workerOptions();
        $options->maxTries = 2;
        $this->worker()->runNextJob('redis', '0', $options);

        $this->assertSame('completed', Redis::connection('horizon')->hget($id, 'status'));
        $this->assertSame([
            [JobPushed::class, 'processing'],
            [JobReserved::class, 'processing'],
            [JobReleased::class, 'processing'],
            [JobReserved::class, 'processing'],
            [JobDeleted::class, 'processing'],
        ], $events);
    }

    public function testDirectRawPushPreservesExistingHorizonClassification(): void
    {
        /** @var RedisQueue $queue */
        $queue = Queue::connection('redis');
        $queue->pushRaw(json_encode([
            'id' => 'classified-raw-id',
            'displayName' => 'Classified Raw Job',
            'type' => 'event',
            'tags' => ['stored-tag'],
            'silenced' => true,
            'pushedAt' => '1.0',
        ]));

        $payload = json_decode(Redis::connection('horizon')->hget('classified-raw-id', 'payload'), true);
        $this->assertSame('event', $payload['type']);
        $this->assertSame(['stored-tag'], $payload['tags']);
        $this->assertTrue($payload['silenced']);
        $this->assertNotSame('1.0', $payload['pushedAt']);
    }

    public function testAfterCommitJobsAreStampedWhenTheyReachRedis(): void
    {
        /** @var DatabaseTransactionsManager $transactions */
        $transactions = $this->app->make('db.transactions');
        $transactions->begin('horizon-test', 1);

        /** @var RedisQueue $queue */
        $queue = Queue::connection('redis');
        $queue->push(new AfterCommitHorizonJob);
        $queue->later(60, new AfterCommitHorizonJob);

        $queueKey = $this->getQueueRedisKey($queue);
        $this->assertSame(0, Redis::connection('default')->lLen($queueKey));
        $this->assertSame(0, Redis::connection('default')->zCard($queueKey . ':delayed'));

        $publishedAfter = (float) (string) microtime(true);
        $transactions->commit('horizon-test', 1, 0);

        $immediate = json_decode(Redis::connection('default')->lIndex($queueKey, 0), true);
        $delayed = json_decode(Redis::connection('default')->zRange($queueKey . ':delayed', 0, 0)[0], true);
        $this->assertGreaterThanOrEqual($publishedAfter, (float) $immediate['pushedAt']);
        $this->assertGreaterThanOrEqual($publishedAfter, (float) $delayed['pushedAt']);
        $this->assertSame(['first', 'second'], $immediate['tags']);
        $this->assertSame(['first', 'second'], $delayed['tags']);
    }

    public function testBulkEventsSurroundConfirmedRedisStorage(): void
    {
        $events = [];
        Event::listen(JobPending::class, function (JobPending $event) use (&$events): void {
            $events[] = ['pending', $event->payload->id()];
        });
        Event::listen(JobPushed::class, function (JobPushed $event) use (&$events): void {
            $events[] = ['pushed', $event->payload->id()];
        });

        /** @var RedisQueue $queue */
        $queue = Queue::connection('redis');
        $queue->bulk([
            new BasicJob,
            new BasicJob,
        ]);

        $this->assertSame(
            ['pending', 'pending', 'pushed', 'pushed'],
            array_column($events, 0),
        );
        $this->assertSame($events[0][1], $events[2][1]);
        $this->assertSame($events[1][1], $events[3][1]);
        $this->assertNotSame($events[0][1], $events[1][1]);
    }

    public function testFailedBulkDoesNotRaisePushedEvents(): void
    {
        $pending = 0;
        $pushed = 0;
        Event::listen(JobPending::class, function () use (&$pending): void {
            ++$pending;
        });
        Event::listen(JobPushed::class, function () use (&$pushed): void {
            ++$pushed;
        });

        /** @var RedisQueue $queue */
        $queue = Queue::connection('redis');
        Redis::connection('default')->set($this->getQueueRedisKey($queue), 'wrong-type');

        try {
            $queue->bulk([
                new BasicJob,
                new BasicJob,
            ]);
            $this->fail('Expected the Redis batch to fail.');
        } catch (LuaScriptException) {
        }

        $this->assertSame(2, $pending);
        $this->assertSame(0, $pushed);
    }

    public function testPendingJobsAreStoredWithTheirTags(): void
    {
        $id = Queue::push(new BasicJob);
        $payload = json_decode(Redis::connection('horizon')->hget($id, 'payload'), true);
        $this->assertEquals(['first', 'second'], $payload['tags']);
    }

    public function testPendingJobsAreStoredWithTheirType(): void
    {
        $id = Queue::push(new BasicJob);
        $payload = json_decode(Redis::connection('horizon')->hget($id, 'payload'), true);
        $this->assertSame('job', $payload['type']);
    }

    public function testPendingJobsAreNoLongerInPendingDatabaseAfterBeingWorked(): void
    {
        Queue::push(new BasicJob);
        $this->work();

        $recent = resolve(JobRepository::class)->getRecent();
        $this->assertSame('completed', $recent[0]->status);
    }

    public function testPendingJobIsMarkedAsReservedDuringProcessing(): void
    {
        $id = Queue::push(new BasicJob);

        $status = null;
        Event::listen(JobReserved::class, function (JobReserved $event) use ($id, &$status): void {
            $status = Redis::connection('horizon')->hget($id, 'status');
        });

        $this->work();

        $this->assertSame('reserved', $status);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnExpiredWorkerCannotPublishAnOutcomeForTheNewReservation(bool $fail): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());
        $id = Queue::push(new BasicJob);
        $expired = Queue::pop();
        CarbonImmutable::setTestNow($now->addSeconds(91));
        $current = Queue::pop();
        $this->assertInstanceOf(RedisJob::class, $current);
        $outcomes = [];
        Event::listen([JobProcessed::class, JobFailed::class, JobDeleted::class, JobAttempted::class], static function ($event) use (&$outcomes): void {
            $outcomes[] = $event;
        });
        if ($fail) {
            Event::listen(JobProcessing::class, static function (JobProcessing $event): void {
                $event->job->fail(new RuntimeException('Old attempt failed.'));
            });
        }

        $this->worker()->process('redis', $expired, $this->workerOptions());

        $this->assertTrue($expired->hasLostReservation());
        $this->assertCount(1, $outcomes);
        $this->assertInstanceOf(JobAttempted::class, $outcomes[0]);
        $this->assertFalse($outcomes[0]->successful());
        $this->assertSame('reserved', Redis::connection('horizon')->hget($id, 'status'));
        $this->assertNotNull($this->app->make(Stopwatch::class)->check($current));
        $current->delete();
        $this->assertSame('completed', Redis::connection('horizon')->hget($id, 'status'));
    }

    public function testWorkerReportsReservationLossWhenTheQueueIsClearedDuringExecution(): void
    {
        Queue::push(new BasicJob);
        Event::listen(JobProcessing::class, static function (): void {
            Queue::connection('redis')->clear();
        });

        $this->artisan('queue:work', ['--once' => true, '--json' => true, '--memory' => 1024])
            ->assertSuccessful()
            ->assertOutputContains('"status":"reservation_lost","result":"reservation_lost"')
            ->assertOutputMissing('"status":"success"');
    }

    public function testExceptionAfterReservationLossReportsTheErrorWithoutAnnouncingARelease(): void
    {
        Queue::push(new FailingJob);
        Event::listen(JobProcessing::class, static function (): void {
            Queue::connection('redis')->clear();
        });
        $events = [];
        Event::listen([JobExceptionOccurred::class, JobReleasedAfterException::class, JobAttempted::class], static function ($event) use (&$events): void {
            $events[] = $event;
        });

        $this->artisan('queue:work', ['--once' => true, '--tries' => 2, '--memory' => 1024])
            ->assertSuccessful()
            ->assertOutputContains('RESERVATION LOST');
        $this->assertCount(2, $events);
        $this->assertInstanceOf(JobExceptionOccurred::class, $events[0]);
        $this->assertInstanceOf(JobAttempted::class, $events[1]);
        $this->assertSame($events[0]->exception, $events[1]->exception);
        $this->assertFalse($events[1]->successful());
    }

    public function testReleasedJobsDoNotLeaveATimerBehind(): void
    {
        Queue::push(new BasicJob);

        $job = Queue::pop();
        $stopwatch = $this->app->make(Stopwatch::class);

        $this->assertNotNull($stopwatch->check($job));
        $reference = WeakReference::create($job);

        $job->release(0);
        unset($job);

        $this->assertNull($reference->get());
    }

    public function testStaleReservedJobsAreMarkedAsPendingAfterMigrating(): void
    {
        $id = Queue::later(CarbonImmutable::now()->addSeconds(0), new BasicJob);

        Redis::connection('horizon')->hset($id, 'status', 'reserved');

        $status = null;
        $queue = null;
        Event::listen(JobsMigrated::class, function (JobsMigrated $event) use ($id, &$status, &$queue): void {
            $status = Redis::connection('horizon')->hget($id, 'status');
            $queue = $event->queue;
        });

        $this->work();

        $this->assertSame('pending', $status);
        $this->assertSame('default', $queue);
    }

    public function testInvalidRawPayloadIsTerminallyRemovedWithoutHorizonTelemetryFailure(): void
    {
        /** @var RedisQueue $queue */
        $queue = Queue::connection('redis');
        $queueKey = $this->getQueueRedisKey($queue);
        Redis::connection('default')->rpush($queueKey, '{invalid');
        Redis::connection('default')->rpush("{$queueKey}:notify", 1);

        $this->work();

        $this->assertSame(0, Redis::connection('default')->llen($queueKey));
        $this->assertSame(0, Redis::connection('default')->zcard("{$queueKey}:reserved"));
        $this->assertSame(0, Redis::connection('default')->llen("{$queueKey}:notify"));
    }

    public function testMigratedJobsAreReportedBeforeTheReservedJob(): void
    {
        /** @var RedisQueue $queue */
        $queue = Queue::connection('redis');
        $queueKey = $this->getQueueRedisKey($queue);
        $expired = Queue::push(new BasicJob);
        $queue->pop();
        $reserved = Redis::connection('default')->zrange("{$queueKey}:reserved", 0, 0)[0];
        Redis::connection('default')->zadd("{$queueKey}:reserved", 0, $reserved);
        $delayed = Queue::later(CarbonImmutable::now()->addSeconds(0), new BasicJob);

        $events = [];
        Event::listen(JobsMigrated::class, function (JobsMigrated $event) use (&$events): void {
            $events[] = ['migrated', $event->payloads->map->id()->all()];
        });
        Event::listen(JobReserved::class, function (JobReserved $event) use (&$events): void {
            $events[] = ['reserved', $event->payload->id()];
        });

        $queue->pop();

        $this->assertSame([
            ['migrated', [$delayed]],
            ['migrated', [$expired]],
            ['reserved', $delayed],
        ], $events);
    }

    public function testMigrationListenerFailureLeavesTheJobReserved(): void
    {
        $queue = Queue::connection('redis');
        $queue->push(new BasicJob);
        $failure = new RuntimeException('Migration listener failed.');
        Event::listen(JobsMigrated::class, static fn () => throw $failure);

        $this->assertThrows(fn () => $queue->pop(), static fn (RuntimeException $caught) => $caught === $failure);

        $this->assertSame(0, $queue->pendingSize());
        $this->assertSame(1, $queue->reservedSize());
    }

    public function testMigratedTelemetryRetainsValidPayloadsFromMixedInput(): void
    {
        $event = new JobsMigrated([
            '{"id":"valid"}',
            '{invalid',
            '{"id":1}',
        ]);

        $this->assertCount(1, $event->payloads);
        $this->assertSame('valid', $event->payloads->first()->id());
    }

    /**
     * Resolve the physical Redis key for the queue.
     */
    private function getQueueRedisKey(RedisQueue $queue, ?string $name = null): string
    {
        return (new ReflectionMethod($queue, 'getQueueRedisKey'))->invoke($queue, $name);
    }
}

class AfterCommitHorizonJob extends BasicJob implements ShouldQueueAfterCommit
{
}
