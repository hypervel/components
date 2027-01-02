<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\Redis\RedisQueueTest;

use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Events\Dispatcher as EventsDispatcher;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Horizon\Events\JobPending;
use Hypervel\Horizon\RedisQueue as HorizonRedisQueue;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Events\JobPayloadFinalizing;
use Hypervel\Queue\Events\JobQueued;
use Hypervel\Queue\Events\JobQueueing;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\JobProcessingMarker;
use Hypervel\Queue\Jobs\InspectedJob;
use Hypervel\Queue\Jobs\RedisJob;
use Hypervel\Queue\LuaScripts;
use Hypervel\Queue\Outbox\OutboxMessage;
use Hypervel\Queue\Queue;
use Hypervel\Queue\QueueRoutes;
use Hypervel\Queue\RedisQueue;
use Hypervel\Redis\Exceptions\LuaScriptException;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Redis;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Queue\Fixtures\IntegerQueueName;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis as PhpRedis;
use RedisCluster;
use ReflectionMethod;

use function array_fill;
use function array_key_first;
use function array_map;
use function Hypervel\Coroutine\parallel;
use function json_decode;
use function reset;
use function sort;
use function ucfirst;
use function unserialize;
use function usleep;

class RedisQueueTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithTime;
    use VerifiesDoubles;

    private RedisQueue $queue;

    public function testRawPushCanBeQueuedButPopRequiresAnImmediateReply(): void
    {
        $this->setQueue();
        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $job = $this->queue->pop();
        $this->redisConnection()->transaction(function () use ($job): void {
            $this->assertSame('queued', $this->queue->pushRaw('{"id":"queued"}'));
            $this->assertThrows(fn () => $this->queue->deleteReserved('default', $job), LogicException::class, 'immediate Redis reply');
            $this->assertThrows(fn () => $this->queue->deleteAndRelease('default', $job, 0), LogicException::class, 'immediate Redis reply');

            try {
                $this->queue->pop();
                $this->fail('Expected the queued reservation to be rejected.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immediate Redis reply', $exception->getMessage());
            }
        });

        $this->assertSame(1, $this->queue->pendingSize());
        $this->assertSame(1, $this->queue->reservedSize());
        $job->delete();
        $this->assertSame(0, $this->queue->reservedSize());
    }

    public function testOpenTransactionRejectsHorizonOperationsBeforeQueueingEvents(): void
    {
        $queue = new HorizonRedisQueue($this->app->make(RedisFactory::class), 'default', 'default');
        $queue->setContainer($this->app);
        $queue->setConnectionName('redis');
        $events = [];
        $this->app->make(Dispatcher::class)->listen([JobQueueing::class, JobPending::class], static function ($event) use (&$events): void {
            $events[] = $event;
        });

        $results = $this->redisConnection()->transaction(function () use ($queue): void {
            $this->assertThrows(fn () => $queue->readyNow(), LogicException::class, 'immediate Redis reply');
            $this->assertThrows(fn () => $queue->bulk([new RedisQueueIntegrationTestJob(1)]), LogicException::class, 'immediate Redis reply');
            $message = new OutboxMessage(1, 'uuid', 'lease', 1, 'redis', 'default', '{}', [], null, 0, 0);
            $result = $queue->publishOutboxMessages([$message]);
            $this->assertInstanceOf(LogicException::class, $result->failure);
            $this->assertSame([], $result->accepted);
        });

        $this->assertSame([], $events);
        $this->assertSame([], $results);
    }

    public function testExpiredJobsArePopped(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default);

        $jobs = [
            new RedisQueueIntegrationTestJob(0),
            new RedisQueueIntegrationTestJob(1),
            new RedisQueueIntegrationTestJob(2),
            new RedisQueueIntegrationTestJob(3),
        ];

        $this->queue->later(1000, $jobs[0]);
        $this->queue->later(-200, $jobs[1]);
        $this->queue->later(-300, $jobs[2]);
        $this->queue->later(-100, $jobs[3]);

        $this->assertEquals($jobs[2], unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $this->assertEquals($jobs[1], unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $this->assertEquals($jobs[3], unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $this->assertNull($this->queue->pop());

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:delayed"));
        $this->assertSame(3, $this->redisConnection()->zcard("{$redisKey}:reserved"));
    }

    public function testPopMigratesEachSetInOrderUpToItsOwnBatchLimit(): void
    {
        $this->setQueue(migrationBatchSize: 101);
        $key = $this->getQueueRedisKey();
        $redis = $this->redisConnection();
        $ready = $this->queue->push(new RedisQueueIntegrationTestJob(10));

        $expected = [];

        foreach (['delayed', 'reserved'] as $set) {
            for ($i = 1; $i <= 102; ++$i) {
                $redis->zadd("{$key}:{$set}", $i, "{$set}-{$i}");

                if ($i <= 101) {
                    $expected[] = "{$set}-{$i}";
                }
            }
        }

        $this->assertSame($ready, $this->queue->pop()?->getJobId());
        $this->assertSame($expected, $redis->lrange($key, 0, -1));
        $this->assertSame(202, $redis->llen("{$key}:notify"));
        $this->assertSame(1, $this->queue->delayedSize());
        $this->assertSame(2, $this->queue->reservedSize());
    }

    public function testZeroRetryAfterImmediatelyRetriesTheReservedJob(): void
    {
        $this->setQueue(retryAfter: 0);
        $this->queue->push(new RedisQueueIntegrationTestJob(10));

        $this->assertSame(1, $this->queue->pop()?->attempts());
        $this->assertSame(2, $this->queue->pop()?->attempts());
    }

    public function testBlockingPop(): void
    {
        $this->setQueue($this->defaultQueueName(), blockFor: 10);

        [$job] = parallel([
            fn (): ?RedisJob => $this->queue->pop(),
            function (): void {
                usleep(100_000);
                $this->queue->push(new RedisQueueIntegrationTestJob(12));
            },
        ]);

        $this->assertInstanceOf(RedisJob::class, $job);
        $this->assertSame(12, unserialize(json_decode($job->getRawBody())->data->command)->i);
    }

    public function testFractionalDelayedAndReservedJobsDoNotMigrateEarly(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1000.900000'));
        $default = $this->defaultQueueName();
        $this->setQueue($default, retryAfter: 1);
        $job = new RedisQueueIntegrationTestJob(10);

        $this->queue->later(1, $job);

        $redisKey = $this->getQueueRedisKey($default);
        $delayed = $this->redisConnection()->zrangebyscore("{$redisKey}:delayed", -INF, INF, ['withscores' => true]);
        $this->assertSame(1002.0, (float) reset($delayed));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1001.900000'));

        $this->assertNull($this->queue->pop());

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1002.000000'));

        $reservedJob = $this->queue->pop();
        $this->assertInstanceOf(RedisJob::class, $reservedJob);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1002.900000'));

        $this->assertNull($this->queue->pop());

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1003.000000'));

        $this->assertInstanceOf(RedisJob::class, $this->queue->pop());
    }

    public function testPopProperlyPopsJobOffOfRedis(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default);

        $job = new RedisQueueIntegrationTestJob(10);
        $this->queue->push($job);

        $before = $this->currentTime();
        /** @var RedisJob $redisJob */
        $redisJob = $this->queue->pop();
        $after = $this->currentTime();

        $this->assertEquals($job, unserialize(json_decode($redisJob->getRawBody())->data->command));
        $this->assertSame(1, $redisJob->attempts());
        $this->assertEquals($job, unserialize(json_decode($redisJob->getReservedJob())->data->command));
        $this->assertSame(1, json_decode($redisJob->getReservedJob())->attempts);
        $this->assertSame($redisJob->getJobId(), json_decode($redisJob->getReservedJob())->id);

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:reserved"));
        $result = $this->redisConnection()->zrangebyscore("{$redisKey}:reserved", -INF, INF, ['withscores' => true]);
        $reservedJob = array_key_first($result);
        $score = (int) $result[$reservedJob];
        $this->assertLessThanOrEqual($score, $before + 60);
        $this->assertGreaterThanOrEqual($score, $after + 61);
        $this->assertEquals($job, unserialize(json_decode($reservedJob)->data->command));
    }

    #[DataProvider('invalidRawPayloads')]
    public function testInvalidRawPayloadIsReservedWithoutMutation(
        string $payload,
        ?string $expectedId,
        string $expectedMessage,
    ): void {
        $default = $this->defaultQueueName();
        $this->setQueue($default);

        $this->queue->pushRaw($payload);

        $job = $this->queue->pop();

        $this->assertInstanceOf(RedisJob::class, $job);
        $this->assertSame($payload, $job->getRawBody());
        $this->assertSame($payload, $job->getReservedJob());
        $this->assertSame($expectedId, $job->getJobId());
        $this->assertSame(1, $job->attempts());
        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(
            [$payload],
            $this->redisConnection()->zrange("{$redisKey}:reserved", 0, -1),
        );
        $this->assertSame(0, $this->redisConnection()->llen("{$redisKey}:notify"));

        try {
            $job->payload();
            $this->fail('Expected the payload to be rejected.');
        } catch (InvalidPayloadException $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
            $this->assertSame($payload, $e->value);
        }

        $job->delete();

        $this->assertSame(0, $this->redisConnection()->zcard("{$redisKey}:reserved"));
    }

    /**
     * Provide invalid raw job payloads.
     */
    public static function invalidRawPayloads(): array
    {
        return [
            'malformed JSON' => ['{invalid', null, 'Unable to decode the queue job payload'],
            'scalar JSON' => ['true', null, 'does not contain a valid job and data'],
            'array JSON' => ['[]', null, 'does not contain a valid job and data'],
            'raw zero' => ['0', null, 'does not contain a valid job and data'],
            'missing attempts' => ['{"id":"job-id","job":"foo","data":[]}', 'job-id', 'does not contain a valid attempts count'],
            'nonnumeric attempts' => ['{"id":"job-id","job":"foo","data":[],"attempts":"invalid"}', 'job-id', 'does not contain a valid attempts count'],
        ];
    }

    public function testNumericStringAttemptsAreIncrementedAtomically(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);

        $this->queue->pushRaw('{"id":"job-id","job":"foo","data":[],"attempts":"2"}');

        $job = $this->queue->pop();

        $this->assertInstanceOf(RedisJob::class, $job);
        $this->assertSame(3, $job->attempts());
        $this->assertSame(3, json_decode($job->getReservedJob(), true, flags: JSON_THROW_ON_ERROR)['attempts']);
        $this->assertSame('job-id', $job->getJobId());
        $this->assertSame('foo', $job->payload()['job']);
    }

    public function testFractionalAttemptsReachPhpAsAnInteger(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);

        $this->queue->pushRaw('{"id":"job-id","job":"foo","data":[],"attempts":1.5}');

        $job = $this->queue->pop();

        $this->assertInstanceOf(RedisJob::class, $job);
        $this->assertSame(2, $job->attempts());
        $this->assertSame(2.5, json_decode($job->getReservedJob(), true, flags: JSON_THROW_ON_ERROR)['attempts']);
    }

    public function testPopProperlyPopsDelayedJobOffOfRedis(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default);

        $job = new RedisQueueIntegrationTestJob(10);
        $this->queue->later(-10, $job);

        $before = $this->currentTime();
        $this->assertEquals($job, unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $after = $this->currentTime();

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:reserved"));
        $result = $this->redisConnection()->zrangebyscore("{$redisKey}:reserved", -INF, INF, ['withscores' => true]);
        $reservedJob = array_key_first($result);
        $score = (int) $result[$reservedJob];
        $this->assertLessThanOrEqual($score, $before + 60);
        $this->assertGreaterThanOrEqual($score, $after + 61);
        $this->assertEquals($job, unserialize(json_decode($reservedJob)->data->command));
    }

    public function testPopPopsDelayedJobOffOfRedisWhenExpireNull(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default, retryAfter: null);

        $job = new RedisQueueIntegrationTestJob(10);
        $this->queue->later(-10, $job);

        $before = $this->currentTime();
        $this->assertEquals($job, unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $after = $this->currentTime();

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:reserved"));
        $result = $this->redisConnection()->zrangebyscore("{$redisKey}:reserved", -INF, INF, ['withscores' => true]);
        $reservedJob = array_key_first($result);
        $score = (int) $result[$reservedJob];
        $this->assertLessThanOrEqual($score, $before);
        $this->assertGreaterThanOrEqual($score, $after);
        $this->assertEquals($job, unserialize(json_decode($reservedJob)->data->command));
        $this->assertNull($this->queue->pop());
    }

    public function testBlockingPopProperlyPopsJobOffOfRedis(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default, blockFor: 5);

        $job = new RedisQueueIntegrationTestJob(10);
        $this->queue->push($job);

        /** @var RedisJob $redisJob */
        $redisJob = $this->queue->pop();

        $this->assertNotNull($redisJob);
        $this->assertEquals($job, unserialize(json_decode($redisJob->getReservedJob())->data->command));
    }

    public function testBlockingPopProperlyPopsExpiredJobs(): void
    {
        Str::createUuidsUsing(fn (): string => '00000000-0000-0000-0000-000000000000');

        $default = $this->defaultQueueName();

        $this->setQueue($default, blockFor: 5);

        $jobs = [
            new RedisQueueIntegrationTestJob(0),
            new RedisQueueIntegrationTestJob(1),
        ];

        try {
            $this->queue->later(-200, $jobs[0]);
            $this->queue->later(-200, $jobs[1]);

            $this->assertEquals($jobs[0], unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
            $this->assertEquals($jobs[1], unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));

            $redisKey = $this->getQueueRedisKey($default);
            $this->assertSame(0, $this->redisConnection()->llen("{$redisKey}:notify"));
            $this->assertSame(0, $this->redisConnection()->zcard("{$redisKey}:delayed"));
            $this->assertSame(2, $this->redisConnection()->zcard("{$redisKey}:reserved"));
        } finally {
            Str::createUuidsNormally();
        }
    }

    public function testNotExpireJobsWhenExpireNull(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default, retryAfter: null);

        $failed = new RedisQueueIntegrationTestJob(-20);
        $this->queue->push($failed);

        $beforeFailPop = $this->currentTime();
        $this->queue->pop();
        $afterFailPop = $this->currentTime();

        $job = new RedisQueueIntegrationTestJob(10);
        $this->queue->push($job);

        $before = $this->currentTime();
        $this->assertEquals($job, unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $after = $this->currentTime();

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(2, $this->redisConnection()->zcard("{$redisKey}:reserved"));
        $result = $this->redisConnection()->zrangebyscore("{$redisKey}:reserved", -INF, INF, ['withscores' => true]);

        foreach ($result as $payload => $score) {
            $command = unserialize(json_decode($payload)->data->command);

            $this->assertInstanceOf(RedisQueueIntegrationTestJob::class, $command);
            $this->assertContains($command->i, [10, -20]);

            $score = (int) $score;

            if ($command->i === 10) {
                $this->assertLessThanOrEqual($score, $before);
                $this->assertGreaterThanOrEqual($score, $after);
            } else {
                $this->assertLessThanOrEqual($score, $beforeFailPop);
                $this->assertGreaterThanOrEqual($score, $afterFailPop);
            }
        }
    }

    public function testExpireJobsWhenExpireSet(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default, retryAfter: 30);

        $job = new RedisQueueIntegrationTestJob(10);
        $this->queue->push($job);

        $before = $this->currentTime();
        $this->assertEquals($job, unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $after = $this->currentTime();

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:reserved"));
        $result = $this->redisConnection()->zrangebyscore("{$redisKey}:reserved", -INF, INF, ['withscores' => true]);
        $reservedJob = array_key_first($result);
        $score = (int) $result[$reservedJob];
        $this->assertLessThanOrEqual($score, $before + 30);
        $this->assertGreaterThanOrEqual($score, $after + 31);
        $this->assertEquals($job, unserialize(json_decode($reservedJob)->data->command));
    }

    public function testRelease(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default);

        $job = new RedisQueueIntegrationTestJob(30);
        $this->queue->push($job);

        /** @var RedisJob $redisJob */
        $redisJob = $this->queue->pop();
        $before = $this->currentTime();
        $redisJob->release(1000);
        $after = $this->currentTime();

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:delayed"));

        $results = $this->redisConnection()->zrangebyscore("{$redisKey}:delayed", -INF, INF, ['withscores' => true]);
        $payload = array_key_first($results);
        $score = (int) $results[$payload];

        $this->assertGreaterThanOrEqual($before + 1000, $score);
        $this->assertLessThanOrEqual($after + 1001, $score);

        $decoded = json_decode($payload);

        $this->assertSame(1, $decoded->attempts);
        $this->assertEquals($job, unserialize($decoded->data->command));
        $this->assertNull($this->queue->pop());
    }

    public function testIdenticalDeliveriesHaveIndependentReservations(): void
    {
        $this->setQueue();
        $payload = '{"id":"same","job":"Example","data":{},"attempts":0}';
        $this->queue->pushRaw($payload);
        $this->queue->pushRaw($payload);

        $first = $this->queue->pop();
        $second = $this->queue->pop();
        $this->assertSame(2, $this->queue->reservedSize());
        $first->release();
        $this->assertSame(1, $this->queue->reservedSize());
        $retry = $this->queue->pop();
        $this->assertSame(2, $retry->attempts());
        $this->assertSame(JobProcessingMarker::keys($first)[0], JobProcessingMarker::keys($retry)[1]);
        $this->assertNotSame(JobProcessingMarker::keys($second)[0], JobProcessingMarker::keys($retry)[1]);
        $second->delete();
        $this->assertSame(1, $this->queue->reservedSize());
        $retry->delete();
        $this->assertSame(0, $this->queue->size());
    }

    public function testExpiredAttemptCannotReleaseAnAlreadyCompletedJob(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());
        $this->setQueue(retryAfter: 1);
        $this->queue->push(new RedisQueueIntegrationTestJob(0));
        $first = $this->queue->pop();
        $this->assertInstanceOf(RedisJob::class, $first);

        CarbonImmutable::setTestNow($now->addSeconds(2));
        $second = $this->queue->pop();
        $this->assertInstanceOf(RedisJob::class, $second);
        $this->assertSame(2, $second->attempts());
        $second->delete();
        $first->release();

        $this->assertTrue($first->hasLostReservation());
        $this->assertNull($this->queue->pop());
    }

    public function testReleaseInThePast(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default);

        $job = new RedisQueueIntegrationTestJob(30);
        $this->queue->push($job);

        /** @var RedisJob $redisJob */
        $redisJob = $this->queue->pop();
        $redisJob->release(-3);

        $this->assertInstanceOf(RedisJob::class, $this->queue->pop());
    }

    public function testDelete(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default);

        $job = new RedisQueueIntegrationTestJob(30);
        $this->queue->push($job);

        /** @var RedisJob $redisJob */
        $redisJob = $this->queue->pop();
        $redisJob->delete();

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(0, $this->redisConnection()->zcard("{$redisKey}:delayed"));
        $this->assertSame(0, $this->redisConnection()->zcard("{$redisKey}:reserved"));
        $this->assertSame(0, $this->redisConnection()->llen($redisKey));
        $this->assertNull($this->queue->pop());
    }

    public function testClear(): void
    {
        $default = $this->defaultQueueName();

        $this->setQueue($default);

        $job1 = new RedisQueueIntegrationTestJob(30);
        $job2 = new RedisQueueIntegrationTestJob(40);

        $this->queue->push($job1);
        $this->queue->push($job2);

        $this->assertSame(2, $this->queue->clear(null));
        $this->assertSame(0, $this->queue->size());
        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(0, $this->redisConnection()->llen("{$redisKey}:notify"));
    }

    public function testSize(): void
    {
        $this->setQueue($this->defaultQueueName());

        $this->assertSame(0, $this->queue->size());
        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $this->assertSame(1, $this->queue->size());
        $this->queue->later(60, new RedisQueueIntegrationTestJob(2));
        $this->assertSame(2, $this->queue->size());
        $this->queue->push(new RedisQueueIntegrationTestJob(3));
        $this->assertSame(3, $this->queue->size());

        $job = $this->queue->pop();

        $this->assertSame(3, $this->queue->size());
        $job->delete();
        $this->assertSame(2, $this->queue->size());
    }

    public function testPushJobQueueingAndJobQueuedEvents(): void
    {
        $dispatched = [];

        $events = new EventsDispatcher;
        $events->listen([JobQueueing::class, JobQueued::class], function (JobQueueing|JobQueued $event) use (&$dispatched): void {
            $dispatched[] = $event;
        });

        $container = new Container;
        $container->instance('events', $events);

        $queue = new RedisQueue($this->app->make(RedisFactory::class), $this->defaultQueueName());
        $queue->setContainer($container);
        $queue->setConnectionName('redis');

        $queue->push($job = new RedisQueueIntegrationTestJob(5));

        $this->assertCount(2, $dispatched);
        $this->assertInstanceOf(JobQueueing::class, $dispatched[0]);
        $this->assertSame($job, $dispatched[0]->job);
        $this->assertInstanceOf(JobQueued::class, $dispatched[1]);
        $this->assertSame($job, $dispatched[1]->job);
        $this->assertIsString($dispatched[1]->id);
    }

    public function testBulkJobQueuedEvent(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(JobPayloadFinalizing::class)->returns(false)->times(3);
        $events->expects('hasListeners')->with(JobQueueing::class)->returns(true)->times(3);
        $events->expects('hasListeners')->with(JobQueued::class)->returns(true)->times(3);
        $events->expects('dispatch')->with(Argument::type(JobQueueing::class))->returns(null)->times(3);
        $events->expects('dispatch')->with(Argument::type(JobQueued::class))->returns(null)->times(3);

        $container = Double::for(Container::class, override: true)->strict();
        $container->allows('bound')->with('queue.routes')->returns(false);
        $container->allows('make')->with(QueueRoutes::class)->returns(new QueueRoutes);
        $container->expects('has')->with('db.transactions')->returns(false);
        $container->expects('bound')->with('events')->returns(true)->times(9);
        $container->expects('make')->with('events')->returns($events)->times(9);

        $queue = new RedisQueue($this->app->make(RedisFactory::class), $this->defaultQueueName());
        $queue->setContainer($container->instance());
        $queue->setConnectionName('redis');

        $queue->bulk([
            new RedisQueueIntegrationTestJob(5),
            new RedisQueueIntegrationTestJob(10),
            new RedisQueueIntegrationTestJob(15),
        ]);
    }

    public function testBulkStoresImmediateAndDelayedJobsWithExactNotifications(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);

        $this->queue->bulk([
            new RedisQueueIntegrationTestJob(1),
            new RedisQueueIntegrationDelayedJob(2, 60),
            new RedisQueueIntegrationTestJob(3),
        ]);

        $redisKey = $this->getQueueRedisKey($default);
        $immediate = $this->redisConnection()->lrange($redisKey, 0, -1);
        $delayed = $this->redisConnection()->zrange("{$redisKey}:delayed", 0, -1);

        $this->assertSame([1, 3], array_map(
            static fn (string $payload): int => unserialize(json_decode($payload)->data->command)->i,
            $immediate,
        ));
        $this->assertSame([2], array_map(
            static fn (string $payload): int => unserialize(json_decode($payload)->data->command)->i,
            $delayed,
        ));
        $this->assertSame(2, $this->redisConnection()->llen("{$redisKey}:notify"));
    }

    public function testBulkScriptFailureLeavesEarlierWritesAndStopsLaterWrites(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $redisKey = $this->getQueueRedisKey($default);
        $this->redisConnection()->set($redisKey, 'not-a-list');
        $caught = null;

        try {
            $this->queue->bulk([
                new RedisQueueIntegrationDelayedJob(1, 60),
                new RedisQueueIntegrationTestJob(2),
                new RedisQueueIntegrationDelayedJob(3, 120),
            ]);
        } catch (LuaScriptException $caught) {
        }

        $this->assertInstanceOf(LuaScriptException::class, $caught);
        $delayed = $this->redisConnection()->zrange("{$redisKey}:delayed", 0, -1);
        $this->assertSame([1], array_map(
            static fn (string $payload): int => unserialize(json_decode($payload)->data->command)->i,
            $delayed,
        ));
        $this->assertSame('not-a-list', $this->redisConnection()->get($redisKey));
        $this->assertSame(0, $this->redisConnection()->llen("{$redisKey}:notify"));
    }

    public function testBulkDelayedFailurePreservesEarlierJobsAndNotifications(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $redisKey = $this->getQueueRedisKey($default);
        $this->redisConnection()->set("{$redisKey}:delayed", 'not-a-sorted-set');
        $caught = null;

        try {
            $this->queue->bulk([
                new RedisQueueIntegrationTestJob(1),
                new RedisQueueIntegrationTestJob(2),
                new RedisQueueIntegrationDelayedJob(3, 60),
                new RedisQueueIntegrationTestJob(4),
            ]);
        } catch (LuaScriptException $caught) {
        }

        $this->assertInstanceOf(LuaScriptException::class, $caught);
        $immediate = $this->redisConnection()->lrange($redisKey, 0, -1);
        $this->assertSame([1, 2], array_map(
            static fn (string $payload): int => unserialize(json_decode($payload)->data->command)->i,
            $immediate,
        ));
        $this->assertSame(2, $this->redisConnection()->llen("{$redisKey}:notify"));
    }

    public function testDelayedJobsWorkWithPhpRedisSerializationEnabled(): void
    {
        $connection = Redis::connection('default');

        $connection->withPinnedConnection(function () use ($connection): void {
            $client = $connection->withConnection(
                fn (RedisConnection $connection): PhpRedis|RedisCluster => $connection->client()
            );

            $originalSerializer = $client->getOption(PhpRedis::OPT_SERIALIZER);
            $client->setOption(PhpRedis::OPT_SERIALIZER, PhpRedis::SERIALIZER_PHP);

            try {
                $this->setQueue($this->defaultQueueName());

                $job = new RedisQueueIntegrationTestJob(42);
                $this->queue->later(-10, $job);

                $poppedJob = $this->queue->pop();

                $this->assertNotNull($poppedJob, 'Delayed job should be retrievable after delay expires');

                $rawBody = $poppedJob->getRawBody();
                $decoded = json_decode($rawBody);

                $this->assertNotNull($decoded, 'Job payload should be valid JSON');
                $this->assertObjectHasProperty('data', $decoded, 'Decoded payload should have data property');

                $command = unserialize($decoded->data->command);
                $this->assertEquals($job, $command, 'Unserialized job should match original');
                $this->assertSame(42, $command->i, 'Job property should be preserved');
            } finally {
                $client->setOption(PhpRedis::OPT_SERIALIZER, $originalSerializer);
            }
        });
    }

    public function testPendingJobs(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $this->queue->push(new RedisQueueIntegrationTestJob(99));

        $job = $this->queue->pendingJobs()->sole();

        $this->assertInspectedJob($job, $default, 0);
    }

    public function testDelayedJobs(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $this->queue->later(60, new RedisQueueIntegrationTestJob(99));

        $job = $this->queue->delayedJobs()->sole();

        $this->assertInspectedJob($job, $default, 0);
    }

    public function testReservedJobs(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $this->queue->push(new RedisQueueIntegrationTestJob(99));
        $this->queue->pop();

        $job = $this->queue->reservedJobs()->sole();

        $this->assertInspectedJob($job, $default, 1);
    }

    public function testAllPendingJobs(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $this->queue->pushOn('emails', new RedisQueueIntegrationTestJob(2));

        $jobs = $this->queue->allPendingJobs();

        $this->assertCount(2, $jobs);
        $this->assertSame([$default, 'emails'], $jobs->pluck('queue')->sort()->values()->all());
        $jobs->each(fn (InspectedJob $job): null => $this->assertInspectedJob($job, $job->queue, 0));
    }

    public function testAllPendingJobsReportExplicitHashTaggedNamesByTopology(): void
    {
        $this->setQueue('{orders}');
        $this->queue->push(new RedisQueueIntegrationTestJob(1));

        $this->assertInspectedJob($this->queue->pendingJobs()->sole(), '{orders}', 0);
        $this->assertInspectedJob(
            $this->queue->allPendingJobs()->sole(),
            $this->usingRedisCluster() ? 'orders' : '{orders}',
            0,
        );
        $this->assertSame(1, $this->queue->totalSize());
        $this->assertSame(1, $this->queue->totalPendingSize());
    }

    public function testAllDelayedJobs(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $this->queue->later(60, new RedisQueueIntegrationTestJob(1));
        $this->queue->laterOn('emails', 60, new RedisQueueIntegrationTestJob(2));

        $jobs = $this->queue->allDelayedJobs();

        $this->assertCount(2, $jobs);
        $this->assertSame([$default, 'emails'], $jobs->pluck('queue')->sort()->values()->all());
        $jobs->each(fn (InspectedJob $job): null => $this->assertInspectedJob($job, $job->queue, 0));
    }

    public function testAllReservedJobs(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);
        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $this->queue->pushOn('emails', new RedisQueueIntegrationTestJob(2));
        $this->queue->pop();
        $this->queue->pop('emails');

        $jobs = $this->queue->allReservedJobs();

        $this->assertCount(2, $jobs);
        $this->assertSame([$default, 'emails'], $jobs->pluck('queue')->sort()->values()->all());
        $jobs->each(fn (InspectedJob $job): null => $this->assertInspectedJob($job, $job->queue, 1));
    }

    public function testTotalSize(): void
    {
        $this->setQueue($this->defaultQueueName());

        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $this->queue->pushOn('emails', new RedisQueueIntegrationTestJob(2));
        $this->queue->later(60, new RedisQueueIntegrationTestJob(3));

        $this->assertSame(3, $this->queue->totalSize());
    }

    public function testTotalPendingSize(): void
    {
        $this->setQueue($this->defaultQueueName());

        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $this->queue->pushOn('emails', new RedisQueueIntegrationTestJob(2));

        $this->assertSame(2, $this->queue->totalPendingSize());
    }

    public function testTotalDelayedSize(): void
    {
        $this->setQueue($this->defaultQueueName());

        $this->queue->later(60, new RedisQueueIntegrationTestJob(1));
        $this->queue->laterOn('emails', 60, new RedisQueueIntegrationTestJob(2));

        $this->assertSame(2, $this->queue->totalDelayedSize());
    }

    public function testTotalReservedSize(): void
    {
        $this->setQueue($this->defaultQueueName());

        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $this->queue->pushOn('emails', new RedisQueueIntegrationTestJob(2));
        $this->queue->pop();
        $this->queue->pop('emails');

        $this->assertSame(2, $this->queue->totalReservedSize());
    }

    public function testBulkPushesAllJobsOntoQueue(): void
    {
        $this->setQueue('default');

        $this->queue->bulk([
            new RedisQueueIntegrationTestJob(1),
            new RedisQueueIntegrationTestJob(2),
            new RedisQueueIntegrationTestJob(3),
        ], '', 'bulk-test');

        $this->assertSame(3, $this->queue->size('bulk-test'));

        $seen = [];

        for ($i = 0; $i < 3; ++$i) {
            $seen[] = unserialize(json_decode($this->queue->pop('bulk-test')->getRawBody())->data->command)->i;
        }

        sort($seen);

        $this->assertSame([1, 2, 3], $seen);
        $this->assertNull($this->queue->pop('bulk-test'));
    }

    public function testPayloadHooksAreAppliedToTheQueuedPayload(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);

        $receivedQueue = null;

        Queue::createPayloadUsing(function (string $connection, ?string $queue, array $payload) use (&$receivedQueue): array {
            $receivedQueue = $queue;

            return ['custom' => 'taylor'];
        });

        Queue::createPayloadUsing(function (string $connection, ?string $queue, array $payload): array {
            return ['bar' => 'foo'];
        });

        $this->queue->push('foo', ['data']);

        $payload = json_decode($this->queue->pop()->getRawBody(), true);

        $this->assertSame('foo', $payload['job']);
        $this->assertSame(['data'], $payload['data']);
        $this->assertSame('taylor', $payload['custom']);
        $this->assertSame('foo', $payload['bar']);

        // The hook sees the queue name as configured, without any cluster hash tags...
        $this->assertSame('queues:' . $default, $receivedQueue);
    }

    public function testLaterAcceptsADateTimeDelay(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);

        $due = new RedisQueueIntegrationTestJob(1);
        $notDue = new RedisQueueIntegrationTestJob(2);

        $this->queue->later(CarbonImmutable::now()->subSeconds(100), $due);
        $this->queue->later(CarbonImmutable::now()->addSeconds(1000), $notDue);

        $this->assertEquals($due, unserialize(json_decode($this->queue->pop()->getRawBody())->data->command));
        $this->assertNull($this->queue->pop());

        $redisKey = $this->getQueueRedisKey($default);
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:delayed"));
    }

    public function testQueueNamesCanBeEnums(): void
    {
        $this->setQueue('default');

        $this->queue->push(new RedisQueueIntegrationTestJob(1), '', 'emails');
        $this->queue->push(new RedisQueueIntegrationTestJob(2), '', 'emails');
        $this->queue->push(new RedisQueueIntegrationTestJob(3), '', 'other');

        $this->assertSame(2, $this->queue->size(RedisQueueIntegrationTestQueue::Emails));
        $this->assertSame(2, $this->queue->pendingJobs(RedisQueueIntegrationTestQueue::Emails)->count());
        $this->assertSame('emails', $this->queue->pendingJobs(RedisQueueIntegrationTestQueue::Emails)->first()->queue);
    }

    public function testBulkPushesDelayedJobsOntoDelayedQueue(): void
    {
        $this->setQueue('default');

        $this->queue->bulk([
            new RedisQueueIntegrationTestJob(1),
            new RedisQueueIntegrationTestDelayedJob(2),
        ], '', 'bulk-delay');

        $redisKey = $this->getQueueRedisKey('bulk-delay');

        $this->assertSame(1, $this->redisConnection()->llen($redisKey));
        $this->assertSame(1, $this->redisConnection()->zcard("{$redisKey}:delayed"));
    }

    public function testBulkPushesManyJobsOntoQueue(): void
    {
        $this->setQueue('default');

        $jobs = [];

        for ($i = 0; $i < 1050; ++$i) {
            $jobs[] = new RedisQueueIntegrationTestJob($i);
        }

        $this->queue->bulk($jobs, '', 'bulk-many');

        $redisKey = $this->getQueueRedisKey('bulk-many');

        $this->assertSame(1050, $this->queue->size('bulk-many'));
        $this->assertSame(1050, $this->redisConnection()->llen("{$redisKey}:notify"));
    }

    #[DataProvider('bulkPushNotificationCountProvider')]
    public function testBulkPushScriptCreatesOneNotificationPerJob(int $count): void
    {
        $connection = $this->redisConnection();
        $key = "queues:{bulk-script-{$count}}";
        $payloads = [];
        $arguments = [];

        for ($i = 0; $i < $count; ++$i) {
            $payloads[] = "job-{$i}";
            $arguments[] = 'i';
            $arguments[] = "job-{$i}";
        }

        $stored = $connection->eval(LuaScripts::bulk(), 3, $key, "{$key}:notify", "{$key}:delayed", ...$arguments);

        $this->assertSame($count, $stored);
        $this->assertSame($payloads, $connection->lrange($key, 0, -1));
        $this->assertSame(array_fill(0, $count, '1'), $connection->lrange("{$key}:notify", 0, -1));
    }

    /**
     * Provide bulk sizes around the notification chunk boundary.
     */
    public static function bulkPushNotificationCountProvider(): array
    {
        return [
            'empty' => [0],
            'single' => [1],
            'before chunk boundary' => [99],
            'at chunk boundary' => [100],
            'after chunk boundary' => [101],
            'multiple chunks' => [250],
            'full bulk' => [1000],
        ];
    }

    public function testAllQueueNamesStripsClusterBraces(): void
    {
        $default = $this->defaultQueueName();
        $this->setQueue($default);

        $this->queue->push(new RedisQueueIntegrationTestJob(1));
        $this->queue->later(60, new RedisQueueIntegrationTestJob(4));
        $this->queue->pushOn('emails', new RedisQueueIntegrationTestJob(2));
        $this->queue->pushOn('notifications', new RedisQueueIntegrationTestJob(3));

        $names = (new ReflectionMethod($this->queue, 'allQueueNames'))
            ->invoke($this->queue)
            ->sort()
            ->values()
            ->all();

        $this->assertSame([$default, 'emails', 'notifications'], $names);
    }

    #[DataProvider('scanRetryOptions')]
    public function testScanningQueueNamesDoesNotDoublePrefixTheMatchPattern(bool $retryScan): void
    {
        $connectionName = $this->createRedisConnectionWithOptions('queue-scan-prefix', [
            'prefix' => 'test_',
            'scan_prefix' => true,
        ]);
        $this->setQueue('default', $connectionName);
        $redis = Redis::connection($connectionName);

        $redis->withPinnedConnection(function () use ($redis, $retryScan): void {
            if ($retryScan) {
                $redis->withConnection(function (RedisConnection $connection): void {
                    $connection->setOption(PhpRedis::OPT_SCAN, PhpRedis::SCAN_RETRY);
                });
            }

            $this->queue->push(new RedisQueueIntegrationTestJob(1));

            $this->assertSame(
                ['default'],
                (new ReflectionMethod($this->queue, 'allQueueNames'))->invoke($this->queue)->all(),
            );
        });
    }

    /**
     * Provide the retry settings used alongside scan prefixing.
     */
    public static function scanRetryOptions(): array
    {
        return [
            'prefix only' => [false],
            'prefix and retry' => [true],
        ];
    }

    public function testTotalSizesPreserveQueueNamesAcrossEveryState(): void
    {
        $this->setQueue();

        foreach (['reports:high', '0'] as $name) {
            $this->queue->pushOn($name, new RedisQueueIntegrationTestJob(1));
            $this->queue->pop($name);
            $this->queue->pushOn($name, new RedisQueueIntegrationTestJob(2));
            $this->queue->laterOn($name, 60, new RedisQueueIntegrationTestJob(3));
        }

        $this->assertSame(6, $this->queue->totalSize());
        $this->assertSame(2, $this->queue->totalPendingSize());
        $this->assertSame(2, $this->queue->totalDelayedSize());
        $this->assertSame(2, $this->queue->totalReservedSize());
    }

    public function testGlobalInspectionAndTotalsDoNotForwardPhysicalQueueNames(): void
    {
        $this->setQueue();

        foreach (['reports' => 1, 'archive' => 2] as $name => $count) {
            for ($index = 0; $index < $count; ++$index) {
                $this->queue->pushOn($name, new RedisQueueIntegrationTestJob($index));
                $this->queue->pop($name);
            }

            for ($index = 0; $index < $count; ++$index) {
                $this->queue->pushOn($name, new RedisQueueIntegrationTestJob($index));
                $this->queue->laterOn($name, 60, new RedisQueueIntegrationTestJob($index));
            }
        }

        $this->app->make('queue.routes')->forward('reports', 'archive');

        $this->assertSame(9, $this->queue->totalSize());
        $this->assertSame(3, $this->queue->totalPendingSize());
        $this->assertSame(3, $this->queue->totalDelayedSize());
        $this->assertSame(3, $this->queue->totalReservedSize());

        foreach (['pendingJobs', 'delayedJobs', 'reservedJobs'] as $method) {
            $jobs = $this->queue->{'all' . ucfirst($method)}();

            $this->assertSame(['archive', 'archive', 'reports'], $jobs->pluck('queue')->sort()->values()->all());
            $this->assertCount(3, $jobs->unique('uuid'));
            $this->assertSame(['reports', 'reports'], $this->queue->{$method}('reports')->pluck('queue')->all());
        }
    }

    public function testForwardedJobIsReleasedToTheSameDestination(): void
    {
        $this->setQueue('default');
        $destinationKey = $this->getQueueRedisKey('processing');
        $otherKey = $this->getQueueRedisKey('archive');
        $this->app->make('queue.routes')->forward(['0' => 'processing', 'processing' => 'archive']);

        $this->queue->push(new RedisQueueIntegrationTestJob(10), queue: IntegerQueueName::Zero);
        $job = $this->queue->pop(IntegerQueueName::Zero);

        $this->assertInstanceOf(RedisJob::class, $job);
        $this->assertSame('0', $job->getQueue());
        $job->release(0);

        $this->assertSame(1, $this->redisConnection()->zcard($destinationKey . ':delayed'));
        $this->assertSame(0, $this->redisConnection()->zcard($otherKey . ':delayed'));
        $retried = $this->queue->pop(IntegerQueueName::Zero);
        $this->assertInstanceOf(RedisJob::class, $retried);
        $this->assertSame($job->getJobId(), $retried->getJobId());
        $this->assertSame(2, $retried->attempts());
    }

    public function testInvalidInspectedPayloadRetainsItsRedisRemovalMember(): void
    {
        $this->setQueue('poison');
        $this->queue->pushRaw('not-json', 'poison');

        try {
            $this->queue->pendingJobs('poison');
            $this->fail('Expected the invalid payload to be rejected.');
        } catch (InvalidPayloadException $exception) {
            $this->assertStringContainsString('on queue [poison]', $exception->getMessage());
            $this->assertSame('not-json', $exception->value);
            $this->assertSame(
                1,
                $this->redisConnection()->lrem($this->getQueueRedisKey('poison'), 1, 'not-json'),
            );
        }

        $this->assertSame(0, $this->redisConnection()->llen($this->getQueueRedisKey('poison')));
    }

    /**
     * Assert the inspected job retains its queue metadata.
     */
    private function assertInspectedJob(InspectedJob $job, ?string $queue, int $attempts): void
    {
        $this->assertSame(RedisQueueIntegrationTestJob::class, $job->name);
        $this->assertSame($queue, $job->queue);
        $this->assertSame($attempts, $job->attempts);
        $this->assertNotNull($job->uuid);
        $this->assertInstanceOf(CarbonImmutable::class, $job->createdAt);
    }

    /**
     * Get the default queue name.
     */
    private function defaultQueueName(): string
    {
        return $this->app->make('config')->string('queue.connections.redis.queue');
    }

    /**
     * Set up the queue connection.
     */
    private function setQueue(
        ?string $default = null,
        ?string $connection = null,
        ?int $retryAfter = 60,
        ?int $blockFor = null,
        int $migrationBatchSize = RedisQueue::DEFAULT_MIGRATION_BATCH_SIZE,
    ): void {
        $this->queue = new RedisQueue(
            $this->app->make(RedisFactory::class),
            $default ?? $this->defaultQueueName(),
            $connection,
            $retryAfter,
            $blockFor,
            migrationBatchSize: $migrationBatchSize,
        );
        $this->queue->setContainer($this->app);
        $this->queue->setConnectionName('redis');
    }

    /**
     * Get the Redis key for the queue.
     */
    private function getQueueRedisKey(?string $queue = null): string
    {
        return (new ReflectionMethod($this->queue, 'getQueueRedisKey'))->invoke($this->queue, $queue);
    }

    /**
     * Get the Redis connection used by the queue.
     */
    private function redisConnection(): RedisProxy
    {
        return Redis::connection('default');
    }
}

class RedisQueueIntegrationTestJob
{
    /**
     * Create a test job.
     */
    public function __construct(
        public int $i,
    ) {
    }

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }
}

#[Delay(60)]
class RedisQueueIntegrationTestDelayedJob
{
    /**
     * Create a delayed test job.
     */
    public function __construct(
        public int $i,
    ) {
    }

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }
}

class RedisQueueIntegrationDelayedJob extends RedisQueueIntegrationTestJob
{
    /**
     * Create a test job with a delay.
     */
    public function __construct(int $i, public int $delay)
    {
        parent::__construct($i);
    }
}

enum RedisQueueIntegrationTestQueue: string
{
    case Emails = 'emails';
}
