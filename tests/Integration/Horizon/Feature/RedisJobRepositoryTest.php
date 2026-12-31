<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Exception;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\JobPayload;
use Hypervel\Horizon\Repositories\RedisJobRepository;
use Hypervel\Support\Facades\Redis;
use Hypervel\Support\Redactor;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Redis as PhpRedis;

use function json_decode;
use function json_encode;
use function setlocale;
use function str_repeat;

class RedisJobRepositoryTest extends IntegrationTestCase
{
    public function testAQueuedJobIdIsRejectedBeforeItIncrementsTheCounter(): void
    {
        $repository = $this->app->make(JobRepository::class);
        Redis::connection('horizon')->transaction(function () use ($repository): void {
            try {
                $repository->nextJobId();
                $this->fail('Expected job ID generation to reject the open transaction.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immediate Redis reply', $exception->getMessage());
            }
        });

        $this->assertSame('1', $repository->nextJobId());
    }

    public function testOmittedRetentionSettingsUseRepositoryDefaults(): void
    {
        config()->set('horizon.trim', []);

        $repository = $this->app->make(JobRepository::class);

        $this->assertInstanceOf(RedisJobRepository::class, $repository);
        $this->assertSame(RedisJobRepository::DEFAULT_RECENT_JOB_RETENTION, $repository->recentJobExpires);
        $this->assertSame(60, $repository->pendingJobExpires);
        $this->assertSame(60, $repository->completedJobExpires);
        $this->assertSame(RedisJobRepository::DEFAULT_FAILED_JOB_RETENTION, $repository->failedJobExpires);
        $this->assertSame($repository->failedJobExpires, $repository->recentFailedJobExpires);
        $this->assertSame(RedisJobRepository::DEFAULT_MONITORED_JOB_RETENTION, $repository->monitoredJobExpires);
    }

    #[TestWith([32])]
    #[TestWith([70_000])]
    public function testSerializedJobsKeepTheirPayloadAndIndexesThroughCompletion(int $size): void
    {
        config()->set('database.redis.horizon.options.serializer', PhpRedis::SERIALIZER_PHP);
        $redis = Redis::connection('horizon');
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => '0', 'displayName' => 'foo', 'data' => str_repeat('a', $size)]));

        $redis->withPinnedConnection(function () use ($redis, $repository, $payload): void {
            $this->assertSame(PhpRedis::SERIALIZER_PHP, $redis->getOption(PhpRedis::OPT_SERIALIZER));
            $repository->pushed('redis', 'default', $payload);
            $this->assertLessThan(0, $redis->zscore('pending_jobs', '0'));

            $repository->completed($payload);
            $this->assertSame(0, $repository->countPending());
            $this->assertSame($payload->value, $repository->getCompleted()->sole()->payload);
        });
    }

    public function testCustomJobIndexesAreUpdatedOnCompletion(): void
    {
        $repository = new class($this->app->make('redis'), $this->app->make(Redactor::class)) extends RedisJobRepository {
            protected function storeJobReference(mixed $pipe, string $key, JobPayload $payload): void
            {
                parent::storeJobReference($pipe, 'custom:' . $key, $payload);
            }

            protected function removeJobReference(mixed $pipe, string $key, JobPayload $payload): void
            {
                parent::removeJobReference($pipe, 'custom:' . $key, $payload);
            }
        };

        $redis = Redis::connection('horizon');
        $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));
        $repository->pushed('redis', 'default', $payload);
        $this->assertSame(['1'], $redis->zrange('custom:pending_jobs', 0, -1));

        $repository->completed($payload);
        $this->assertSame([], $redis->zrange('custom:pending_jobs', 0, -1));
        $this->assertSame(['1'], $redis->zrange('custom:completed_jobs', 0, -1));
    }

    public function testItCanFindAFailedJobByItsId(): void
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));

        $exception = new class extends Exception {
            public function context(): array
            {
                return ['order' => 42, 'auth' => ['token' => 'secret']];
            }
        };

        $repository->failed($exception, 'redis', 'default', $payload);

        $job = $repository->findFailed('1');
        $this->assertSame('1', $job->id);
        $this->assertSame(['order' => 42, 'auth' => ['token' => 'REDACTED']], json_decode($job->context, true));
    }

    public function testItWillNotFindAFailedJobIfTheJobHasNotFailed(): void
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);

        $this->assertNull($repository->findFailed('1'));
    }

    public function testItSavesMicrosecondsAsAFloatAndDisregardsTheLocale(): void
    {
        $originalLocale = setlocale(LC_NUMERIC, '0');

        setlocale(LC_NUMERIC, 'fr_FR');

        try {
            $repository = $this->app->make(JobRepository::class);
            $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));

            $repository->pushed('redis', 'default', $payload);
            $repository->reserved('redis', 'default', $payload);

            $result = $repository->getRecent()[0];

            $this->assertEquals('1', $result->id);
            $this->assertStringNotContainsString(',', $result->reserved_at);
        } finally {
            setlocale(LC_NUMERIC, $originalLocale);
        }
    }

    public function testItRemovesRecentJobsWhenQueueIsPurged(): void
    {
        $repository = $this->app->make(JobRepository::class);

        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => '1', 'displayName' => 'first'])));
        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => '2', 'displayName' => 'second'])));
        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => '3', 'displayName' => 'third'])));
        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => '4', 'displayName' => 'fourth'])));
        $repository->pushed('other', 'email-processing', new JobPayload(json_encode(['id' => '5', 'displayName' => 'fifth'])));

        $repository->completed(new JobPayload(json_encode(['id' => '1', 'displayName' => 'first'])));
        $repository->completed(new JobPayload(json_encode(['id' => '2', 'displayName' => 'second'])));

        $this->assertEquals(3, $repository->purge('email-processing'));
        $this->assertEquals(2, $repository->countRecent());
        $this->assertEquals(0, $repository->countPending());
        $this->assertEquals(2, $repository->countCompleted());

        $recent = collect($repository->getRecent());
        $this->assertNotNull($recent->firstWhere('id', 1));
        $this->assertNotNull($recent->firstWhere('id', 2));
        $this->assertCount(2, $repository->getJobs(['1', '2', '3', '4', '5']));
    }

    public function testPurgingOneConnectionPreservesOtherConnectionsAndCompletedJobs(): void
    {
        $repository = $this->app->make(JobRepository::class);
        $payloads = [];

        foreach (['pending' => '0', 'reserved' => '0', 'completed' => '0', 'other' => '1'] as $id => $connection) {
            $payloads[$id] = new JobPayload(json_encode(['id' => $id, 'displayName' => $id]));
            $repository->pushed($connection, 'email-processing', $payloads[$id]);
        }

        $repository->reserved('0', 'email-processing', $payloads['reserved']);
        $repository->completed($payloads['completed']);

        $this->assertSame(2, $repository->purge('email-processing', '0'));
        $this->assertSame(['completed', 'other'], $repository->getRecent()->pluck('id')->sort()->values()->all());
        $this->assertSame(['other'], $repository->getPending()->pluck('id')->all());
    }

    public function testItWillDeleteAFailedJob(): void
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));

        $repository->failed(new Exception('Failed Job'), 'redis', 'default', $payload);

        $this->assertEquals('foo', $repository->findFailed('1')->name);

        $result = $repository->deleteFailed('1');

        $this->assertSame(1, $result);
        $this->assertNull($repository->findFailed('1'));
    }

    public function testItWillNotDeleteAJobIfTheJobHasNotFailed(): void
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);

        $result = $repository->deleteFailed('1');

        $this->assertSame(0, $result);
        $this->assertSame('1', $repository->getRecent()[0]->id);
    }

    public function testItStoresDelayWhenJobIsReleased(): void
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);
        $repository->reserved('redis', 'default', $payload);
        $repository->released('redis', 'default', $payload, 60);

        $job = $repository->getJobs(['1'])[0];

        $this->assertSame('pending', $job->status);
        $this->assertSame('60', $job->delay);
    }

    public function testItClearsDelayWhenJobIsMigrated(): void
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => '1', 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);
        $repository->reserved('redis', 'default', $payload);
        $repository->released('redis', 'default', $payload, 60);
        $repository->migrated('redis', 'default', collect([$payload]));

        $job = $repository->getJobs(['1'])[0];

        $this->assertSame('pending', $job->status);
        $this->assertSame('0', $job->delay);
    }
}
