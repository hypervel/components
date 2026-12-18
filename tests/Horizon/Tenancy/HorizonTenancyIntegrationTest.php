<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Contracts\TagRepository;
use Hypervel\Horizon\Horizon;
use Hypervel\Horizon\HorizonServiceProvider;
use Hypervel\Horizon\JobPayload;
use Hypervel\Horizon\Jobs\RetryFailedJob;
use Hypervel\Horizon\RedisQueue;
use Hypervel\Queue\Queue;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use UnitEnum;

class HorizonTenancyIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    private bool $withTenancy = true;

    private bool $registerHorizonFirst = false;

    protected function getPackageProviders(Application $app): array
    {
        if (! $this->withTenancy) {
            return [HorizonServiceProvider::class];
        }

        return $this->registerHorizonFirst
            ? [
                HorizonServiceProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ]
            : [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                HorizonServiceProvider::class,
            ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'tenancy.cache.store' => 'array',
            'queue.connections.central-redis' => [
                'driver' => 'redis',
                'connection' => 'default',
                'queue' => 'default',
                'central' => true,
            ],
        ]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTagsTenantJobsAndMergesExistingTagsWithoutDuplicatingInBothProviderOrders(bool $horizonFirst): void
    {
        $this->registerHorizonFirst = $horizonFirst;
        $this->rebootApplication();

        $tenant = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $queue = $this->recordingQueue();

        // Appends tenant tag alongside application tags.
        $queue->push(new HorizonTaggedJob(['billing', 'priority:high']));
        $this->assertSame(
            ['billing', 'priority:high', 'tenant:' . $tenant->id],
            (new JobPayload($queue->pushed[0]))->tags(),
        );

        // Does not duplicate when the job's own tags() already includes the same tenant tag.
        $queue->push(new HorizonTaggedJob(['tenant:' . $tenant->id, 'custom']));
        $this->assertSame(
            ['tenant:' . $tenant->id, 'custom'],
            (new JobPayload($queue->pushed[1]))->tags(),
        );

        // Merges automatic model tags alongside the tenant tag.
        $model = new HorizonTaggedModel;
        $model->id = 42;
        $queue->push(new HorizonModelJob($model));
        $this->assertSame(
            [HorizonTaggedModel::class . ':42', 'tenant:' . $tenant->id],
            (new JobPayload($queue->pushed[2]))->tags(),
        );
    }

    public function testCentralNotTenantAwareAndCentralConnectionJobsOmitTenantTag(): void
    {
        $tenant = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');
        $tenancy = $this->app->make(TenancyManager::class);

        $queue = $this->recordingQueue();
        $queue->push(new HorizonTaggedJob(['custom']));
        $this->assertSame(['custom'], (new JobPayload($queue->pushed[0]))->tags());

        $tenancy->setTenant($tenant);

        $queue->push(new HorizonNotTenantAwareJob(['custom']));
        $this->assertSame(['custom'], (new JobPayload($queue->pushed[1]))->tags());

        $centralQueue = $this->recordingQueue('central-redis');
        $centralQueue->push(new HorizonTaggedJob(['custom']));
        $this->assertSame(['custom'], (new JobPayload($centralQueue->pushed[0]))->tags());
    }

    public function testRetryOfStoredPayloadPreservesOriginalTenantTagAcrossContexts(): void
    {
        $tenantA = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');
        $tenantB = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d2');
        $tenancy = $this->app->make(TenancyManager::class);

        $queue = $this->recordingQueue();
        $tenancy->setTenant($tenantA);
        $queue->push(new HorizonTaggedJob(['custom']));
        $storedPayload = $queue->pushed[0];
        $rawNonHorizonPayload = $queue->rawPayload(new HorizonTaggedJob(['custom']));

        $failedRecord = (object) [
            'connection' => 'redis',
            'queue' => 'default',
            'payload' => $storedPayload,
        ];

        $jobs = Double::for(JobRepository::class)->strict();
        $jobs->allows('pushed');
        $jobs->expects('findFailed')->with('failed-1')->times(2)->returns($failedRecord);
        $jobs->expects('storeRetryReference')->times(2);
        $this->app->instance(JobRepository::class, $jobs);

        $queueFactory = Double::for(QueueFactory::class)->strict();
        $queueFactory->expects('connection')->with('redis')->times(2)->returns($queue);

        // Retry centrally: keeps tenant A's tag.
        $tenancy->forgetTenant();
        (new RetryFailedJob('failed-1'))->handle($queueFactory, $jobs);
        $this->assertSame(
            ['custom', 'tenant:' . $tenantA->id],
            (new JobPayload($queue->pushed[1]))->tags(),
        );

        // Retry while tenant B is active: preserves tenant A's tag without replacing or duplicating.
        $tenancy->setTenant($tenantB);
        (new RetryFailedJob('failed-1'))->handle($queueFactory, $jobs);
        $this->assertSame(
            ['custom', 'tenant:' . $tenantA->id],
            (new JobPayload($queue->pushed[2]))->tags(),
        );

        // A raw non-Horizon payload (no 'type') retried while tenant B is active reads tenant A from the payload.
        $queue->pushRaw($rawNonHorizonPayload);
        $this->assertSame(
            ['tenant:' . $tenantA->id],
            (new JobPayload($queue->pushed[3]))->tags(),
        );
    }

    public function testOutboxStagedJobRetainsOriginTenantTagWhenPublishedCentrally(): void
    {
        $tenantA = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');
        $tenantB = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d2');
        $tenancy = $this->app->make(TenancyManager::class);

        $queue = $this->recordingQueue();
        $tenancy->setTenant($tenantA);
        $staged = $queue->stageForOutbox(new HorizonTaggedJob(['custom']));
        $this->assertSame(['custom', 'tenant:' . $tenantA->id], (new JobPayload($staged))->tags());

        $tenancy->forgetTenant();
        $publishedCentrally = new JobPayload($queue->publishStagedOutbox($staged));
        $this->assertSame(['custom', 'tenant:' . $tenantA->id], $publishedCentrally->tags());
        $this->assertArrayHasKey('pushedAt', $publishedCentrally->decoded);

        $tenancy->setTenant($tenantB);
        $publishedUnderB = new JobPayload($queue->publishStagedOutbox($staged));
        $this->assertSame(['custom', 'tenant:' . $tenantA->id], $publishedUnderB->tags());
    }

    public function testStandaloneHorizonWithoutTenancyLeavesIntegrationUnregistered(): void
    {
        $this->withTenancy = false;
        $this->rebootApplication();

        $this->assertNull(Horizon::tenancyIntegration());

        $payload = (new JobPayload('{"id":"1"}'))->prepare(new HorizonTaggedJob(['custom']));
        $this->assertSame(['custom'], $payload->tags());
    }

    private function rebootApplication(): void
    {
        Horizon::flushState();
        Queue::flushState();
        $this->refreshApplication();
    }

    private function makeTenant(string $id): Tenant
    {
        return (new Tenant)->forceFill([
            'id' => $id,
            'status' => TenantStatus::Active,
        ]);
    }

    private function recordingQueue(string $connectionName = 'redis'): RecordingHorizonRedisQueue
    {
        $jobs = Double::for(JobRepository::class)->strict();
        $jobs->allows('pushed');
        $this->app->instance(JobRepository::class, $jobs);

        $tags = Double::for(TagRepository::class)->strict();
        $tags->allows('monitored')->returns([]);
        $this->app->instance(TagRepository::class, $tags);

        $redis = Double::for(RedisFactory::class)->strict();
        $queue = new RecordingHorizonRedisQueue($redis, 'default', 'default');
        $queue->setContainer($this->app);
        $queue->setConnectionName($connectionName);

        return $queue;
    }
}

class RecordingHorizonRedisQueue extends RedisQueue
{
    /** @var list<string> */
    public array $pushed = [];

    public function rawPayload(object $job, string $queue = 'default'): string
    {
        return $this->createPayload($job, $queue);
    }

    public function stageForOutbox(object $job, string $queue = 'default'): string
    {
        return $this->preparePayloadForOutbox($job, $this->createPayload($job, $queue));
    }

    public function publishStagedOutbox(string $payload, string $queue = 'default'): string
    {
        return $this->preparePayloadForOutboxPublication($payload, $queue);
    }

    #[Override]
    protected function pushPreparedPayload(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        $this->pushed[] = $payload;

        return (new JobPayload($payload))->id();
    }
}

class HorizonTaggedJob
{
    /**
     * @param list<string> $jobTags
     */
    public function __construct(
        private readonly array $jobTags,
    ) {
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return $this->jobTags;
    }
}

class HorizonNotTenantAwareJob extends HorizonTaggedJob implements NotTenantAware
{
}

class HorizonTaggedModel extends Model
{
}

class HorizonModelJob
{
    public function __construct(
        public HorizonTaggedModel $model,
    ) {
    }
}
