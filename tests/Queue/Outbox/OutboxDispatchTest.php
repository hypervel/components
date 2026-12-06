<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue\Outbox;

use Aws\Sqs\SqsClient;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\Queue as QueueContract;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Contracts\Redis\Factory;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Queue\BeanstalkdQueue;
use Hypervel\Queue\DatabaseQueue;
use Hypervel\Queue\Events\JobPayloadFinalizing;
use Hypervel\Queue\Events\JobQueued;
use Hypervel\Queue\Events\JobQueueing;
use Hypervel\Queue\Events\JobQueueingCanceled;
use Hypervel\Queue\Events\JobQueueingFailed;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Outbox\DatabaseOutboxRepository;
use Hypervel\Queue\Outbox\OutboxDispatcher;
use Hypervel\Queue\Queue;
use Hypervel\Queue\RedisQueue;
use Hypervel\Queue\SqsQueue;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;
use UnitEnum;

use function array_column;
use function array_combine;
use function array_filter;
use function array_map;
use function dirname;
use function json_decode;
use function json_encode;
use function range;
use function str_starts_with;

#[ResetRefreshDatabaseState]
class OutboxDispatchTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    protected bool $migrateRefresh = true;

    /**
     * Configure the outbox source for the test database.
     */
    protected function defineEnvironment(Application $app): void
    {
        $config = $app->make('config');
        $config->set('queue.outbox.databases', [$config->string('database.default')]);
    }

    /**
     * Load only the shipped outbox migration.
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--realpath' => true,
            '--path' => dirname(__DIR__, 3) . '/src/testbench/hypervel/migrations/0001_01_01_000009_testbench_create_job_outbox_table.php',
        ];
    }

    public function testSingleStagingPreservesFinalizedPayloadAndLifecycle(): void
    {
        $queue = $this->queue();
        $events = $this->app->make('events');
        $finalized = 0;
        $observed = [];
        $events->listen(JobPayloadFinalizing::class, function (JobPayloadFinalizing $event) use (&$finalized): void {
            ++$finalized;
            $event->payload = json_encode([...json_decode($event->payload, true), 'custom' => 'retained']);
        });
        $events->listen(JobQueueing::class, function (JobQueueing $event) use (&$observed): void {
            $observed[] = $event->payload;
        });
        $events->listen(JobQueued::class, function (JobQueued $event) use (&$observed): void {
            $observed[] = $event->payload;
        });

        $id = $queue->push((new OutboxDispatchJob)->viaOutbox()->beforeCommit());
        $row = DB::table('job_outbox')->sole();

        $this->assertSame($row->uuid, $id);
        $this->assertSame($id, json_decode($row->payload, true)['uuid']);
        $this->assertSame([$row->payload, $row->payload], $observed);
        $this->assertSame(1, $finalized);
        $this->assertSame('redis', $row->connection);
        $this->assertSame('orders', $row->queue);
        $this->assertNull($row->options);
        $this->assertSame([], $queue->published);
    }

    public function testSelectionPrecedenceAndDirectDispatchAvoidOutboxResolution(): void
    {
        $queue = $this->queue();
        $this->assertFalse($this->app->resolved(OutboxDispatcher::class));
        $queue->push(new OutboxDispatchJob);
        $queue->push((new MarkedOutboxDispatchJob)->withoutOutbox());
        $queue->setConfig(['outbox' => true]);
        $queue->push((new OutboxDispatchJob)->withoutOutbox());
        $this->assertFalse($this->app->resolved(OutboxDispatcher::class));
        $this->assertCount(3, $queue->published);

        $queue->push(new OutboxDispatchJob);
        $queue->setConfig([]);
        $queue->push(new MarkedOutboxDispatchJob);
        $queue->push((new OutboxDispatchJob)->viaOutbox());

        $this->assertSame(3, DB::table('job_outbox')->count());
        $this->assertCount(3, $queue->published);
    }

    public function testRawPublicationNeverStages(): void
    {
        $queue = $this->queue()->setConfig(['outbox' => true]);
        $queue->pushRaw('{"uuid":"raw"}');

        $this->assertFalse($this->app->resolved(OutboxDispatcher::class));
        $this->assertSame(['{"uuid":"raw"}'], $queue->published);
    }

    public function testBulkStagingUsesOneInsertAndFinalizesEachPayloadOnce(): void
    {
        $queue = $this->queue();
        $finalized = 0;
        $this->app->make('events')->listen(JobPayloadFinalizing::class, function () use (&$finalized): void {
            ++$finalized;
        });
        $jobs = array_map(static fn (): OutboxDispatchJob => (new OutboxDispatchJob)->viaOutbox(), range(1, 100));
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        $this->assertNull($queue->bulk($jobs));
        $inserts = array_filter($connection->getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'insert into'));
        $connection->disableQueryLog();

        $this->assertCount(1, $inserts);
        $this->assertSame(100, $finalized);
        $this->assertSame(100, DB::table('job_outbox')->count());
        $this->assertSame([], $queue->published);
    }

    #[DataProvider('baseBulkDrivers')]
    public function testBaseBulkStagesOneInsertAndKeepsTheDirectPartition(bool $beanstalk): void
    {
        $queue = $beanstalk
            ? Double::for(new BeanstalkdQueue(
                Double::for(PheanstalkManagerInterface::class, PheanstalkPublisherInterface::class, PheanstalkSubscriberInterface::class)->strict(),
                'orders',
                60,
            ))->passthru()
            : Double::for(OutboxDispatchBaseQueue::class)->passthru();
        $queue->setContainer($this->app)->setConnectionName($beanstalk ? 'beanstalkd' : 'custom');
        $direct = (new OutboxDispatchJob)->withoutOutbox();
        $queue->expects('push')->with(Argument::same($direct), '', 'orders')->returns('direct');
        $jobs = array_map(static fn (): OutboxDispatchJob => (new OutboxDispatchJob)->viaOutbox(), range(1, 100));
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        try {
            $queue->bulk([...$jobs, $direct], queue: 'orders');
            $inserts = array_filter($connection->getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'insert into'));
        } finally {
            $connection->disableQueryLog();
        }

        $this->assertCount(1, $inserts);
        $this->assertSame(100, DB::table('job_outbox')->count());
        $this->assertSame(['orders'], DB::table('job_outbox')->distinct()->pluck('queue')->all());
    }

    /**
     * Cover the first-party and custom users of the shared bulk implementation.
     */
    public static function baseBulkDrivers(): array
    {
        return [[true], [false]];
    }

    public function testBulkPreparationFailureStoresNothingAndTerminatesEveryMember(): void
    {
        $queue = $this->queue();
        $failure = new RuntimeException('Finalization failed');
        $finalized = 0;
        $failed = [];
        $this->app->make('events')->listen(JobPayloadFinalizing::class, function () use (&$finalized, $failure): void {
            if (++$finalized === 2) {
                throw $failure;
            }
        });
        $this->app->make('events')->listen(JobQueueingFailed::class, function (JobQueueingFailed $event) use (&$failed): void {
            $failed[] = $event;
        });
        $jobs = [(new OutboxDispatchJob)->viaOutbox(), (new OutboxDispatchJob)->viaOutbox(), (new OutboxDispatchJob)->viaOutbox()];

        try {
            $queue->bulk(array_combine(['first', 'second', 'third'], $jobs));
            $this->fail('Expected finalization to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($jobs, array_column($failed, 'job'));
        $this->assertSame([false, false, false], array_column($failed, 'sendAttempted'));
        $this->assertSame(0, DB::table('job_outbox')->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStorageFailureTerminatesEveryMemberAsAttempted(bool $bulk): void
    {
        $queue = $this->queue();
        $failure = new RuntimeException('Storage failed');
        $dispatcher = Double::for(new OutboxDispatcher(
            $this->app->make(DatabaseOutboxRepository::class),
            $this->app->make(ConnectionResolverInterface::class),
            $this->app->make('db.transactions'),
        ))->passthru();
        $dispatcher->expects('store')->throws($failure);
        $this->app->instance(OutboxDispatcher::class, $dispatcher);
        $failed = [];
        $this->app->make('events')->listen(JobQueueingFailed::class, function (JobQueueingFailed $event) use (&$failed): void {
            $failed[] = $event;
        });
        $jobs = $bulk ? [(new OutboxDispatchJob)->viaOutbox(), (new OutboxDispatchJob)->viaOutbox()] : [(new OutboxDispatchJob)->viaOutbox()];

        try {
            $bulk ? $queue->bulk($jobs) : $queue->push($jobs[0]);
            $this->fail('Expected storage to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($jobs, array_column($failed, 'job'));

        foreach ($failed as $event) {
            $this->assertSame($failure, $event->exception);
            $this->assertTrue($event->sendAttempted);
        }
    }

    public function testBulkFailureIsNotReplacedByAFailingFailureListener(): void
    {
        $queue = $this->queue();
        $failure = new RuntimeException('Finalization failed');
        $listener = new RuntimeException('Listener failed');
        $failed = [];
        $this->app->make('events')->listen(JobPayloadFinalizing::class, static fn () => throw $failure);
        $this->app->make('events')->listen(JobQueueingFailed::class, function (JobQueueingFailed $event) use (&$failed): void {
            $failed[] = $event->job;
        });
        $this->app->make('events')->listen(JobQueueingFailed::class, static fn () => throw $listener);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($listener));
        $this->app->instance(ExceptionHandler::class, $handler);
        $jobs = [(new OutboxDispatchJob)->viaOutbox(), (new OutboxDispatchJob)->viaOutbox()];

        try {
            $queue->bulk($jobs);
            $this->fail('Expected finalization to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($jobs, $failed);
        $this->assertSame(0, DB::table('job_outbox')->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStagingCancellationPublishesCanceledEventsWithoutFailureOrStorage(bool $bulk): void
    {
        $queue = $this->queue();
        $cancellation = new RuntimeException('Finalization cleanup failed.', previous: new CanceledException);
        $events = $this->app->make('events');
        $events->listen(JobPayloadFinalizing::class, static fn () => throw $cancellation);
        $failed = [];
        $events->listen(JobQueueingFailed::class, static function (JobQueueingFailed $event) use (&$failed): void {
            $failed[] = $event;
        });
        $canceled = [];
        $events->listen(JobQueueingCanceled::class, static function (JobQueueingCanceled $event) use (&$canceled): void {
            $canceled[] = $event;
        });
        $job = (new OutboxDispatchJob)->viaOutbox();
        $jobs = $bulk ? [$job, clone $job] : [$job];

        try {
            $bulk ? $queue->bulk($jobs) : $queue->push($job);
            $this->fail('Expected staging cancellation to propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame([], $failed);
        $this->assertSame($jobs, array_column($canceled, 'job'));

        foreach ($canceled as $event) {
            $this->assertSame($cancellation, $event->cancellation);
            $this->assertFalse($event->sendAttempted);
        }

        $this->assertSame(0, DB::table('job_outbox')->count());
    }

    public function testAcceptedBulkIsNotFailedWhenItsQueuedListenerThrows(): void
    {
        $queue = $this->queue();
        $failure = new RuntimeException('Observer failed');
        $notified = 0;
        $failed = 0;
        $this->app->make('events')->listen(JobQueued::class, function () use (&$notified, $failure): void {
            ++$notified;
            throw $failure;
        });
        $this->app->make('events')->listen(JobQueueingFailed::class, function () use (&$failed): void {
            ++$failed;
        });

        try {
            $queue->bulk([(new OutboxDispatchJob)->viaOutbox(), (new OutboxDispatchJob)->viaOutbox()]);
            $this->fail('Expected the observer error.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(2, $notified);
        $this->assertSame(0, $failed);
        $this->assertSame(2, DB::table('job_outbox')->count());
    }

    #[DataProvider('deliveryTimes')]
    public function testStagingRetainsRequestedTimersWithoutPublishingBeforeTheyAreDue(string $kind, ?int $offset): void
    {
        Date::setTestNow('2040-01-01 12:00:00.500000');
        $queue = $this->queue();
        $delay = match ($kind) {
            'none' => null,
            'zero' => 0,
            'past' => Date::now()->subSecond(),
            'future' => Date::now()->addMilliseconds(250),
        };
        $job = (new OutboxDispatchJob)->viaOutbox();
        $delay === null ? $queue->push($job) : $queue->later($delay, $job);
        $row = DB::table('job_outbox')->sole();

        $this->assertSame($offset === null ? null : Date::now()->getTimestamp() + $offset, $row->deliver_at === null ? null : (int) $row->deliver_at);
        $this->assertSame(Date::now()->getTimestamp(), (int) $row->available_at);
    }

    /**
     * Provide timer selection and absolute deadline normalization cases.
     */
    public static function deliveryTimes(): array
    {
        return [['none', null], ['zero', null], ['past', 0], ['future', 1]];
    }

    public function testInvalidDirectFifoDelayFailsBeforeStagingOtherJobs(): void
    {
        $queue = new SqsQueue(Double::for(SqsClient::class)->strict(), 'orders.fifo');
        $queue->setContainer($this->app)->setConnectionName('sqs');
        try {
            $queue->bulk([(new OutboxDispatchJob)->viaOutbox()->delay(5), (new OutboxDispatchJob)->withoutOutbox()->delay(5)]);
            $this->fail('Expected the direct FIFO delay to be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame('SQS FIFO queues do not support per-message delays.', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('job_outbox')->count());
    }

    #[DataProvider('sqsDelays')]
    public function testSqsStagingCapturesOptionsOnceAndWaitsForItsTransportWindow(string $method, bool $fifo, int $eligibleDelay): void
    {
        Date::setTestNow('2040-01-01 12:00:00');
        $queue = new SqsQueue(Double::for(SqsClient::class)->strict(), $fifo ? 'orders.fifo' : 'orders');
        $queue->setContainer($this->app)->setConnectionName('sqs');
        $job = (new OutboxFifoDispatchJob)->viaOutbox()->onGroup('tenant:17')->delay(1200);

        $method === 'bulk' ? $queue->bulk([$job]) : $queue->later(1200, $job);
        $row = DB::table('job_outbox')->sole();
        $options = json_decode($row->options, true)['transport']['sqs'];

        $this->assertSame(Date::now()->getTimestamp() + 1200, (int) $row->deliver_at);
        $this->assertSame(Date::now()->getTimestamp() + $eligibleDelay, (int) $row->available_at);
        $this->assertSame('tenant:17', $options['MessageGroupId']);
        $this->assertArrayNotHasKey('DelaySeconds', $options);
        $this->assertSame($fifo ? 1 : 0, $job->deduplications);

        if ($fifo) {
            $this->assertSame('captured-' . $row->uuid, $options['MessageDeduplicationId']);
        }
    }

    /**
     * Exercise both SQS entry points and their distinct eligibility rules.
     */
    public static function sqsDelays(): array
    {
        return [['later', false, 300], ['bulk', false, 300], ['later', true, 1200], ['bulk', true, 1200]];
    }

    public function testInvalidFinalUuidFailsBeforeStorage(): void
    {
        $this->app->make('events')->listen(JobPayloadFinalizing::class, function (JobPayloadFinalizing $event): void {
            $event->payload = '{"uuid":"not-a-uuid"}';
        });

        try {
            $this->queue()->push((new OutboxDispatchJob)->viaOutbox());
            $this->fail('Expected an invalid payload.');
        } catch (InvalidPayloadException $exception) {
            $this->assertSame('The outbox payload must contain a valid job UUID.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('job_outbox')->count());
    }

    public function testDatabaseFastPathResolutionFailureEmitsTheFailedLifecycle(): void
    {
        $queue = new DatabaseQueue($this->app->make(ConnectionResolverInterface::class), null, 'jobs');
        $queue->setContainer($this->app)->setConnectionName('database');
        $job = (new OutboxDispatchJob)->onOutboxDatabase('missing-owner');
        $failed = [];
        $this->app->make('events')->listen(JobQueueingFailed::class, function (JobQueueingFailed $event) use (&$failed): void {
            $failed[] = $event;
        });

        DB::beginTransaction();

        try {
            $queue->push($job);
            $this->fail('Expected the invalid database configuration to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertCount(1, $failed);
            $this->assertSame($job, $failed[0]->job);
            $this->assertSame($exception, $failed[0]->exception);
            $this->assertFalse($failed[0]->sendAttempted);
        } finally {
            DB::rollBack();
        }

        $this->assertFalse($this->app->resolved(OutboxDispatcher::class));
        $this->assertSame(0, DB::table('job_outbox')->count());
    }

    /**
     * Create a Redis queue that records direct publication without network access.
     */
    protected function queue(): RecordingOutboxRedisQueue
    {
        $queue = new RecordingOutboxRedisQueue(Double::for(Factory::class)->strict(), 'orders');
        $queue->setContainer($this->app)->setConnectionName('redis');

        return $queue;
    }
}

abstract class OutboxDispatchBaseQueue extends Queue implements QueueContract
{
}

class OutboxDispatchJob
{
    use Queueable;
}

class MarkedOutboxDispatchJob extends OutboxDispatchJob implements ShouldQueueViaOutbox
{
}

class OutboxFifoDispatchJob extends OutboxDispatchJob
{
    public int $deduplications = 0;

    /**
     * Capture the finalized UUID while the original job is available.
     */
    public function deduplicationId(string $payload, string $queue): string
    {
        ++$this->deduplications;

        return 'captured-' . json_decode($payload, true)['uuid'];
    }
}

class RecordingOutboxRedisQueue extends RedisQueue
{
    public array $published = [];

    /**
     * Record a direct raw publication.
     */
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        $this->published[] = $payload;

        return json_decode($payload, true)['uuid'];
    }
}
