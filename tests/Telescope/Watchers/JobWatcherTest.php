<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Closure;
use Exception;
use Hypervel\Bus\Batch;
use Hypervel\Bus\BatchRepository;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Queue\ShouldBeEncrypted;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Auth\User;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Queue\Events\JobFailed as QueueJobFailed;
use Hypervel\Queue\Events\JobProcessed as QueueJobProcessed;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Jobs\Job;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\SerializesModels;
use Hypervel\Support\Str;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\JobWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\Factories\UserFactory;
use Hypervel\Tests\Telescope\FeatureTestCase;
use JMac\Testing\Double;
use JsonSerializable;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;

use function get_class;
use function sprintf;

#[WithMigration('queue')]
#[WithConfig('queue.failed.database', 'testing')]
#[WithConfig('logging.default', 'null')]
#[WithConfig('telescope.watchers', [
    JobWatcher::class => true,
])]
class JobWatcherTest extends FeatureTestCase
{
    public function testJobRegistersEntry(): void
    {
        $this->app->make(Dispatcher::class)->dispatch(new MyDatabaseJob('Awesome Laravel'));

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'on-demand',
        ])->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::JOB, $entry->type);
        $this->assertSame('processed', $entry->content['status']);
        $this->assertSame('database', $entry->content['connection']);
        $this->assertSame(MyDatabaseJob::class, $entry->content['name']);
        $this->assertSame('on-demand', $entry->content['queue']);
        $this->assertSame('Awesome Laravel', $entry->content['data']['payload']);
    }

    public function testJobRegistersEntryWithBatchIdInPayload(): void
    {
        $this->app->make(Dispatcher::class)->dispatch(new MockedBatchableJob($batchId = (string) Str::orderedUuid()));

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'on-demand',
        ])->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::JOB, $entry->type);
        $this->assertSame('processed', $entry->content['status']);
        $this->assertSame('database', $entry->content['connection']);
        $this->assertSame(MockedBatchableJob::class, $entry->content['name']);
        $this->assertSame('on-demand', $entry->content['queue']);
        $this->assertSame($batchId, $entry->content['data']['batchId']);
    }

    public function testFailedJobsRegisterEntry(): void
    {
        $this->app->make(Dispatcher::class)->dispatch(
            new MyFailedDatabaseJob('I never watched Star Wars.')
        );

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
        ])->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::JOB, $entry->type);
        $this->assertSame('failed', $entry->content['status']);
        $this->assertSame('database', $entry->content['connection']);
        $this->assertSame(MyFailedDatabaseJob::class, $entry->content['name']);
        $this->assertSame('default', $entry->content['queue']);
        $this->assertSame('I never watched Star Wars.', $entry->content['data']['message']);
        $this->assertArrayHasKey('exception', $entry->content);

        $this->assertArrayNotHasKey('args', $entry->content['exception']['trace'][0]);
        $this->assertSame(MyFailedDatabaseJob::class, $entry->content['exception']['trace'][0]['class']);
        $this->assertSame('handle', $entry->content['exception']['trace'][0]['function']);
    }

    public function testProcessedJobClearsStaleFailureStateLeftByADuplicateReservation(): void
    {
        // A long-running job whose runtime exceeds the queue's retry_after can be
        // reserved twice: a second worker fails it with MaxAttemptsExceededException
        // (JobFailed) while the original worker eventually completes it (JobProcessed).
        // Both events target the same telescope_uuid, so the processed update must not
        // leave behind the failure's exception payload or "failed" tag.
        $watcher = new JobWatcher;

        $entry = $watcher->recordJob('redis', 'default', [
            'job' => 'Hypervel\Queue\CallQueuedHandler@call',
            'displayName' => MyDatabaseJob::class,
            'maxTries' => 1,
            'timeout' => 30,
            'data' => ['payload' => 'long-running'],
        ]);

        $job = Double::for(Job::class)->strict();
        $job->allows('payload')->returns(['telescope_uuid' => $entry->uuid]);

        $watcher->recordFailedJob(new QueueJobFailed(
            'redis',
            $job,
            new Exception(MyDatabaseJob::class . ' has been attempted too many times.')
        ));

        $watcher->recordProcessedJob(new QueueJobProcessed('redis', $job));

        $stored = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::JOB, $stored->type);
        $this->assertSame('processed', $stored->content['status']);
        $this->assertNull($stored->content['exception']);

        $hasFailedTag = $this->app->make('db')->connection('testing')
            ->table('telescope_entries_tags')
            ->where('entry_uuid', $entry->uuid)
            ->where('tag', 'failed')
            ->exists();

        $this->assertFalse($hasFailedTag, 'The "failed" tag must be removed once the job is processed.');
    }

    public function testItHandlesPushedJobs(): void
    {
        $queueExceptions = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$queueExceptions) {
            $queueExceptions[] = $e;
        });

        $this->app->make(QueueManager::class)
            ->connection('database')
            ->push(MyPushedJobClass::class, ['framework' => 'Laravel']);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
        ])->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();
        $this->assertCount(1, $queueExceptions);
        $this->assertInstanceOf(PushedJobFailedException::class, $queueExceptions[0]);
        $this->assertSame(EntryType::JOB, $entry->type);
        $this->assertSame('failed', $entry->content['status']);
        $this->assertSame('database', $entry->content['connection']);
        $this->assertSame(MyPushedJobClass::class, $entry->content['name']);
        $this->assertSame('default', $entry->content['queue']);
        $this->assertSame(['framework' => 'Laravel'], $entry->content['data']);
    }

    #[TestWith([
        ['command' => 'backup:run', 'commandName' => 'backup:run', 'batchId' => ['external' => 42]],
        ['command' => 'backup:run', 'commandName' => 'backup:run', 'batchId' => ['external' => 42]],
    ], 'caller metadata names')]
    #[TestWith(['', ['']], 'default string data')]
    #[TestWith([new PushedJobData, ['command' => 'backup:run']], 'JSON serializable data')]
    public function testStringJobsPreserveCallerDataWithoutInterpretingItAsMetadata(mixed $data, array $expectedData): void
    {
        $this->app->make(QueueManager::class)
            ->connection('database')
            ->push(MyPushedJobClass::class . '@handle', $data);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
        ])->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();
        $this->assertSame(EntryType::JOB, $entry->type);
        $this->assertSame('processed', $entry->content['status']);
        $this->assertSame('database', $entry->content['connection']);
        $this->assertSame(MyPushedJobClass::class, $entry->content['name']);
        $this->assertSame('default', $entry->content['queue']);
        $this->assertSame($expectedData, $entry->content['data']);
        $this->assertNull($entry->family_hash);
    }

    public function testJobCanHandleDeletedSerializedModel(): void
    {
        $user = UserFactory::new()->create();

        $this->app->make(Dispatcher::class)->dispatch(
            new MockedDeleteUserJob($user)
        );

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
        ])->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::JOB, $entry->type);
        $this->assertSame('processed', $entry->content['status']);
        $this->assertSame('database', $entry->content['connection']);
        $this->assertSame(MockedDeleteUserJob::class, $entry->content['name']);
        $this->assertSame('default', $entry->content['queue']);

        $this->assertSame(sprintf('%s:%s', get_class($user), $user->getKey()), $entry->content['data']['user']);
    }

    public function testEncryptedJobKeepsBatchLinkWithoutExposingPropertiesOrTags(): void
    {
        EncryptedBatchJob::dispatch('batch-id');

        $entry = $this->loadTelescopeEntries()->first();
        $this->assertSame('processed', $entry->content['status']);
        $this->assertSame('batch-id', $entry->family_hash);
        $this->assertSame([], $entry->content['data']);
        $this->assertDatabaseMissing('telescope_entries_tags', [
            'entry_uuid' => $entry->uuid,
            'tag' => 'private-tag',
        ], 'testing');
    }

    public function testJobRegistersProcessingEntryWithBatchFamilyHash(): void
    {
        $batch = Double::for(Batch::class)->strict();
        $batch->expects('loadMissingJobCounts')->returns($batch);
        $batch->expects('toArray')->returns(['foo' => 'bar']);
        $batchRepository = Double::for(BatchRepository::class)->strict();
        $batchRepository->expects('find')
            ->with('batch-id')
            ->returns($batch);

        $this->app->instance(BatchRepository::class, $batchRepository);

        MockedSyncBatchableJob::dispatch('batch-id');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::JOB, $entry->type);
        $this->assertSame('batch-id', $entry->family_hash);
        $this->assertSame('processed', $entry->content['status']);
        $this->assertSame('sync', $entry->content['connection']);
        $this->assertSame('default', $entry->content['queue']);
        $this->assertSame(MockedSyncBatchableJob::class, $entry->content['name']);
    }

    public function testJobRecordsDispatchTimeContextInDataHiddenShape(): void
    {
        ContextRepository::getInstance()->add('trace_id', 'abc-123');
        ContextRepository::getInstance()->addHidden('api_key', 'secret');

        MockedSimpleJob::dispatch();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertIsArray($entry->content['context']);
        $this->assertSame(['trace_id' => 'abc-123'], $entry->content['context']['data']);
        $this->assertSame(['api_key' => 'secret'], $entry->content['context']['hidden']);
    }

    public function testJobProcessedUpdateOverwritesDispatchTimeContext(): void
    {
        ContextRepository::getInstance()->add('dispatch_key', 'dispatch_value');

        MockedContextJob::$runtimeCallback = function () {
            ContextRepository::getInstance()->flush();
            ContextRepository::getInstance()->add('runtime_key', 'runtime_value');
        };

        MockedContextJob::dispatch();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(['runtime_key' => 'runtime_value'], $entry->content['context']['data']);
        $this->assertArrayNotHasKey('dispatch_key', $entry->content['context']['data']);
    }

    public function testJobEmptyRuntimeContextClearsDispatchTimeContext(): void
    {
        ContextRepository::getInstance()->add('dispatch_key', 'dispatch_value');

        MockedContextJob::$runtimeCallback = function () {
            ContextRepository::getInstance()->flush();
        };

        MockedContextJob::dispatch();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNull($entry->content['context']);
    }

    public function testJobHiddenOnlyContextIsPreserved(): void
    {
        ContextRepository::getInstance()->addHidden('secret_key', 'secret_value');

        MockedSimpleJob::dispatch();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertIsArray($entry->content['context']);
        $this->assertSame([], $entry->content['context']['data']);
        $this->assertSame(['secret_key' => 'secret_value'], $entry->content['context']['hidden']);
    }

    public function testJobPreservesFalsyFields(): void
    {
        MockedZeroValuesJob::dispatch();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertArrayHasKey('data', $entry->content);
        $this->assertArrayHasKey('connection', $entry->content);
        $this->assertArrayHasKey('queue', $entry->content);
        $this->assertArrayHasKey('tries', $entry->content);
        $this->assertArrayHasKey('timeout', $entry->content);
        $this->assertSame('0', $entry->content['queue']);
        $this->assertSame(0, $entry->content['tries']);
        $this->assertSame(0, $entry->content['timeout']);
    }

    public function testInvalidFailedPayloadIsIgnoredWithoutASecondRead(): void
    {
        $exception = new InvalidPayloadException('Invalid queue payload.', '{invalid');
        $job = new InvalidTelescopeQueueJob($exception);

        $this->app->make(JobWatcher::class)->recordFailedJob(
            new QueueJobFailed('redis', $job, $exception),
        );

        $this->assertSame(1, $job->payloadReads);
        $this->assertCount(0, $this->loadTelescopeEntries());
    }

    public function testBatchLookupFailurePreservesRecordingState(): void
    {
        $failure = new RuntimeException('batch lookup failed');
        $repository = Double::for(BatchRepository::class)->strict();
        $repository->expects('find')->with('batch-id')->throws($failure);
        $this->app->instance(BatchRepository::class, $repository);
        $job = new TelescopeQueueJob([
            'telescope_uuid' => (string) Str::orderedUuid(),
            'data' => ['command' => 'serialized-command', 'batchId' => 'batch-id'],
        ]);

        try {
            $this->app->make(JobWatcher::class)->recordProcessedJob(new QueueJobProcessed('database', $job));
            $this->fail('The batch ID failure was not propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue(Telescope::isRecording());
    }
}

class MockedBatchableJob implements ShouldQueue
{
    public $connection = 'database';

    public $queue = 'on-demand';

    public $batchId;

    public function __construct($batchId)
    {
        $this->batchId = $batchId;
    }

    public function handle()
    {
    }
}

class MockedSyncBatchableJob implements ShouldQueue
{
    use Dispatchable;

    public $batchId;

    public function __construct($batchId)
    {
        $this->batchId = $batchId;
    }

    public function handle()
    {
    }
}

class EncryptedBatchJob extends MockedSyncBatchableJob implements ShouldBeEncrypted
{
    public string $secret = 'private-value';

    public function tags(): array
    {
        return ['private-tag'];
    }
}

class MockedDeleteUserJob implements ShouldQueue
{
    use SerializesModels;

    public $connection = 'database';

    public $deleteWhenMissingModels = true;

    public $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function handle()
    {
        $this->user->delete();
    }
}

class MyDatabaseJob implements ShouldQueue
{
    public $connection = 'database';

    public $queue = 'on-demand';

    private $payload;

    public function __construct($payload)
    {
        $this->payload = $payload;
    }

    public function handle()
    {
    }
}

class MyFailedDatabaseJob implements ShouldQueue
{
    public $connection = 'database';

    public $tries = 1;

    private $message;

    public function __construct($message)
    {
        $this->message = $message;
    }

    public function handle()
    {
        throw new Exception($this->message);
    }
}

class MyPushedJobClass
{
    public $tries = 1;

    public function fire(Job $job, array $data)
    {
        throw new PushedJobFailedException;
    }

    /**
     * Handle a string job successfully.
     */
    public function handle(Job $job, mixed $data): void
    {
    }
}

class PushedJobData implements JsonSerializable
{
    /**
     * Publish caller data independently of the object's properties.
     */
    public function jsonSerialize(): array
    {
        return ['command' => 'backup:run'];
    }
}

class PushedJobFailedException extends Exception
{
}

class MockedSimpleJob implements ShouldQueue
{
    use Dispatchable;

    public function handle()
    {
    }
}

class MockedContextJob implements ShouldQueue
{
    use Dispatchable;

    public static ?Closure $runtimeCallback = null;

    public function handle()
    {
        if (static::$runtimeCallback) {
            (static::$runtimeCallback)();
            static::$runtimeCallback = null;
        }
    }
}

class MockedZeroValuesJob implements ShouldQueue
{
    use Dispatchable;

    public string $queue = '0';

    public int $tries = 0;

    public int $timeout = 0;

    public function handle()
    {
    }
}

class InvalidTelescopeQueueJob extends Job
{
    public int $payloadReads = 0;

    public function __construct(
        protected InvalidPayloadException $payloadFailure,
    ) {
    }

    public function payload(): array
    {
        ++$this->payloadReads;

        throw $this->payloadFailure;
    }

    public function getJobId(): int|string|null
    {
        return null;
    }

    public function getRawBody(): string
    {
        return '{invalid';
    }

    public function attempts(): int
    {
        return 1;
    }
}

class TelescopeQueueJob extends Job
{
    public function __construct(
        protected array $telescopePayload,
    ) {
    }

    public function payload(): array
    {
        return $this->telescopePayload;
    }

    public function getJobId(): int|string|null
    {
        return null;
    }

    public function getRawBody(): string
    {
        return '{}';
    }

    public function attempts(): int
    {
        return 1;
    }
}
