<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Exception;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Events\JobPushed;
use Hypervel\Horizon\Http\Controllers\BatchesController;
use Hypervel\Horizon\Http\Controllers\FailedJobsController;
use Hypervel\Horizon\JobPayload;
use Hypervel\Horizon\Jobs\MonitorTag;
use Hypervel\Horizon\Jobs\RetryFailedJob;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Redis;
use Hypervel\Support\Testing\Fakes\BatchRepositoryFake;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Jobs\ConditionallyFailingJob;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Jobs\FailingJob;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;

use function Hypervel\Coroutine\parallel;
use function json_decode;
use function json_encode;
use function serialize;

class RetryJobTest extends IntegrationTestCase
{
    /**
     * Clear the conditional job failure flag before the test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        unset($_SERVER['horizon.fail']);
    }

    /**
     * Clear the conditional job failure flag after the test.
     */
    protected function tearDown(): void
    {
        unset($_SERVER['horizon.fail']);

        parent::tearDown();
    }

    public function testNothingHappensForFailedJobThatDoesntExist(): void
    {
        dispatch(new RetryFailedJob('12345'));
    }

    public function testFailedJobCanBeRetriedSuccessfullyWithAFreshId(): void
    {
        $_SERVER['horizon.fail'] = true;
        $id = Queue::push(new ConditionallyFailingJob);
        $this->work();
        $this->assertSame(1, $this->failedJobs());

        // Monitor the tag so the job is stored in the completed table...
        dispatch(new MonitorTag('first'));

        unset($_SERVER['horizon.fail']);
        dispatch(new RetryFailedJob($id));

        // Test status is set to pending...
        $retried = Redis::connection('horizon')->hget($id, 'retried_by');
        $retried = json_decode($retried, true);
        $this->assertSame('pending', $retried[0]['status']);

        // Work the now-passing job...
        $this->work();

        $this->assertSame(1, $this->failedJobs());
        $this->assertSame(1, $this->monitoredJobs('first'));

        // Test that retry job ID reference is stored on original failed job...
        $retried = Redis::connection('horizon')->hget($id, 'retried_by');
        $retried = json_decode($retried, true);
        $this->assertCount(1, $retried);
        $this->assertNotNull($retried[0]['id']);
        $this->assertNotNull($retried[0]['retried_at']);

        // Test status is now completed on the retry...
        $this->assertSame('completed', $retried[0]['status']);
    }

    public function testRetryCanFinishBeforeThePushReturns(): void
    {
        $_SERVER['horizon.fail'] = true;
        $id = Queue::push(new ConditionallyFailingJob);
        $this->work();
        unset($_SERVER['horizon.fail']);

        Event::listen(JobPushed::class, fn () => $this->work());
        dispatch(new RetryFailedJob($id));

        $history = $this->app->make(FailedJobsController::class)->show($id)['retried_by'];
        $this->assertSame('completed', $history->sole()->status);
    }

    public function testConcurrentRetryResultsAreKeptInNewestFirstOrder(): void
    {
        $id = Queue::push(new FailingJob);
        $this->work();
        dispatch(new RetryFailedJob($id));
        dispatch(new RetryFailedJob($id));

        $jobs = $this->app->make(JobRepository::class);
        $redis = Redis::connection('horizon');
        $history = json_decode($redis->hget($id, 'retried_by'));
        $first = new JobPayload($redis->hget($history[0]->id, 'payload'));
        $second = new JobPayload($redis->hget($history[1]->id, 'payload'));

        // Opening the second connection during the writes can serialize the two completions.
        $redis->withConnection(fn () => $redis->hget($id, 'id'));
        parallel([
            fn () => $jobs->completed($first),
            fn () => $jobs->completed($second, true),
        ]);

        $history = $this->app->make(FailedJobsController::class)->show($id)['retried_by'];
        $this->assertSame(['failed', 'completed'], $history->pluck('status')->all());
    }

    public function testRetryDoesNotRecreateAForgottenJob(): void
    {
        $id = Queue::push(new FailingJob);
        $this->work();
        $jobs = $this->app->make(JobRepository::class);
        Event::listen(JobPushed::class, fn () => $jobs->deleteFailed($id));

        dispatch(new RetryFailedJob($id));
        $this->work();

        $this->assertSame(0, Redis::connection('horizon')->exists($id));
    }

    public function testStatusIsUpdatedForDoubleFailingJobs(): void
    {
        $_SERVER['horizon.fail'] = true;
        $id = Queue::push(new ConditionallyFailingJob);
        $this->work();
        dispatch(new RetryFailedJob($id));
        $this->work();

        // Test that retry job ID reference is stored on original failed job...
        $retried = Redis::connection('horizon')->hget($id, 'retried_by');
        $retried = json_decode($retried, true);

        // Test status is now failed on the retry...
        $this->assertSame('failed', $retried[0]['status']);
    }

    public function testRetryingFailedJobWithRetryUntilAndWithoutPushedAt(): void
    {
        $repository = $this->app->make(JobRepository::class);

        $job = new FailingJob;
        $payload = new JobPayload(
            json_encode([
                'id' => '1',
                'displayName' => 'foo',
                'type' => 'event',
                'tags' => ['stored-tag'],
                'silenced' => true,
                'retryUntil' => now()->addMinutes(3)->timestamp,
                'job' => 'Hypervel\Queue\CallQueuedHandler@call',
                'data' => [
                    'commandName' => FailingJob::class,
                    'command' => serialize($job),
                ],
            ])
        );

        $repository->failed(new Exception('Failed Job'), 'redis', 'default', $payload);

        dispatch(new RetryFailedJob('1'));
        $this->work();

        $retried = Redis::connection('horizon')->hGet('1', 'retried_by');
        $retried = json_decode($retried, true);

        $this->assertSame('pending', $retried[0]['status']);

        $payload = json_decode(Redis::connection('horizon')->hGet($retried[0]['id'], 'payload'), true);
        $this->assertSame('event', $payload['type']);
        $this->assertSame(['stored-tag'], $payload['tags']);
        $this->assertTrue($payload['silenced']);
        $this->assertIsNumeric($payload['pushedAt']);
        $this->assertArrayNotHasKey('batchJobId', $payload);
    }

    public function testDashboardCanRetryAFailedBatchRetryWithItsOriginalCountingIdentity(): void
    {
        $batches = new BatchRepositoryFake;
        $batch = $batches->store(Bus::batch([]));
        $repository = $this->app->make(JobRepository::class);

        $repository->failed(new Exception('Failed Job'), 'redis', 'default', new JobPayload(json_encode([
            'id' => 'original-id',
            'uuid' => 'original-id',
            'displayName' => 'foo',
            'job' => 'Hypervel\Queue\CallQueuedHandler@call',
            'data' => [
                'commandName' => FailingJob::class,
                'command' => serialize(new FailingJob),
                'batchId' => $batch->id,
                'batchPositionId' => 'position',
            ],
        ])));

        dispatch(new RetryFailedJob('original-id'));
        $this->work();

        $firstRetryId = json_decode(Redis::connection('horizon')->hGet('original-id', 'retried_by'), true)[0]['id'];
        $firstRetry = Redis::connection('horizon')->hGet($firstRetryId, 'payload');

        $this->assertSame('original-id', json_decode($firstRetry, true)['batchJobId']);

        $repository->failed(new Exception('Failed Job'), 'redis', 'default', new JobPayload($firstRetry));

        $batch->failedJobIds = [$firstRetryId];
        (new BatchesController($batches))->retry($batch->id);
        $this->assertSame(1, Queue::size());
        $this->work();

        $secondRetryId = json_decode(Redis::connection('horizon')->hGet($firstRetryId, 'retried_by'), true)[0]['id'];
        $secondRetry = json_decode(Redis::connection('horizon')->hGet($secondRetryId, 'payload'), true);

        $this->assertNotSame($firstRetryId, $secondRetry['uuid']);
        $this->assertSame($firstRetryId, $secondRetry['retry_of']);
        $this->assertSame('original-id', $secondRetry['batchJobId']);
        $this->assertSame('position', $secondRetry['data']['batchPositionId']);
    }
}
