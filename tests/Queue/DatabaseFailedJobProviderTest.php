<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Exception;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Queue\Failed\DatabaseFailedJobProvider;
use Hypervel\Queue\Failed\DatabaseUuidFailedJobProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use RuntimeException;

use function array_map;
use function array_merge;
use function json_encode;
use function mb_convert_encoding;
use function range;

class DatabaseFailedJobProviderTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    protected ?DatabaseFailedJobProvider $provider = null;

    protected ?ConnectionResolverInterface $resolver = null;

    /**
     * Set up the test environment.
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->provider = new DatabaseFailedJobProvider(
            $this->resolver = $this->app->make('db'),
            null,
            'failed_jobs',
        );
    }

    /**
     * Get the migration options.
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--seed' => $this->shouldSeed(),
            '--database' => $this->getRefreshConnection(),
            '--realpath' => true,
            '--path' => __DIR__ . '/Fixtures/migrations',
        ];
    }

    public function testCanGetAllFailedJobIds(): void
    {
        $this->assertEmpty($this->provider->ids());

        array_map(fn (int $id) => $this->createFailedJobsRecord(['id' => $id]), range(1, 4));

        $this->assertCount(4, $this->provider->ids());
        $this->assertSame([4, 3, 2, 1], $this->provider->ids());
    }

    public function testRetryCannotSelectADeletedJobFromALaggingReader(): void
    {
        $writer = new PDO('sqlite::memory:');
        $reader = new PDO('sqlite::memory:');
        foreach ([$reader, $writer] as $database) {
            $database->exec('create table failed_jobs (id integer primary key, uuid text, queue text)');
        }
        $reader->exec("insert into failed_jobs values (1, 'deleted', 'emails')");
        $connection = new SQLiteConnection($writer, ':memory:');
        $connection->setReadPdo($reader);
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->with('split')->returns($connection);

        foreach ([DatabaseFailedJobProvider::class => 1, DatabaseUuidFailedJobProvider::class => 'deleted'] as $class => $id) {
            $provider = new $class($resolver, 'split', 'failed_jobs');
            $this->assertSame([], $provider->ids('emails'));
            $this->assertNull($provider->find($id));
        }
    }

    public function testNonIntegerFailedJobIdsAreCastToStrings(): void
    {
        $builder = Double::for(Builder::class)->strict();
        $builder->expects('useWritePdo')->returns($builder);
        $builder->allows('when')->returns($builder);
        $builder->allows('orderBy')->returns($builder);
        $builder->allows('pluck')->with('id')->returns(new Collection([new Stringable('4'), 3]));

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('table')->with('failed_jobs')->returns($builder);

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->with('default')->returns($connection);

        $provider = new DatabaseFailedJobProvider($resolver, 'default', 'failed_jobs');

        $this->assertSame(['4', 3], $provider->ids());
    }

    public function testCanGetAllFailedJobs(): void
    {
        $this->assertEmpty($this->provider->all());

        array_map(fn (int $id) => $this->createFailedJobsRecord(['id' => $id]), range(1, 4));

        $this->assertCount(4, $this->provider->all());
        $this->assertSame(3, $this->provider->all()[1]->id);
        $this->assertSame('default', $this->provider->all()[1]->queue);
    }

    public function testCanRetrieveFailedJobsById(): void
    {
        array_map(fn (int $id) => $this->createFailedJobsRecord(['id' => $id]), range(1, 2));

        $this->assertNotNull($this->provider->find(1));
        $this->assertNotNull($this->provider->find(2));
        $this->assertNull($this->provider->find(3));
    }

    public function testCanRemoveFailedJobsById(): void
    {
        $this->createFailedJobsRecord(['id' => 1]);

        $this->assertFalse($this->provider->forget(2));
        $this->assertSame(1, $this->failedJobsTable()->count());
        $this->assertTrue($this->provider->forget(1));
        $this->assertSame(0, $this->failedJobsTable()->count());
    }

    public function testCanPruneFailedJobs(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromDate(2024, 4, 28));

        $this->createFailedJobsRecord(['failed_at' => CarbonImmutable::createFromDate(2024, 4, 24)]);
        $this->createFailedJobsRecord(['failed_at' => CarbonImmutable::createFromDate(2024, 4, 26)]);

        $this->provider->prune(CarbonImmutable::createFromDate(2024, 4, 23));
        $this->assertSame(2, $this->failedJobsTable()->count());

        $this->provider->prune(CarbonImmutable::createFromDate(2024, 4, 25));
        $this->assertSame(1, $this->failedJobsTable()->count());

        $this->provider->prune(CarbonImmutable::createFromDate(2024, 4, 30));
        $this->assertSame(0, $this->failedJobsTable()->count());
    }

    public function testCanPruneFailedJobsWithRelativeHoursAndMinutes(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2025, 8, 24, 12, 0, 0));

        $this->createFailedJobsRecord(['failed_at' => CarbonImmutable::create(2025, 8, 24, 11, 45, 0)]);
        $this->createFailedJobsRecord(['failed_at' => CarbonImmutable::create(2025, 8, 24, 13, 0, 0)]);

        $this->provider->prune(CarbonImmutable::create(2025, 8, 24, 11, 45, 0));
        $this->assertSame(2, $this->failedJobsTable()->count());

        $this->provider->prune(CarbonImmutable::create(2025, 8, 24, 14, 0, 0));
        $this->assertSame(0, $this->failedJobsTable()->count());
    }

    public function testCanFlushFailedJobs(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        $this->createFailedJobsRecord(['failed_at' => $now->subDays(10)]);
        $this->provider->flush();
        $this->assertSame(0, $this->failedJobsTable()->count());

        $this->createFailedJobsRecord(['failed_at' => $now->subDays(10)]);
        $this->provider->flush(15 * 24);
        $this->assertSame(1, $this->failedJobsTable()->count());

        $this->createFailedJobsRecord(['failed_at' => $now->subDays(10)]);
        $this->provider->flush(10 * 24);
        $this->assertSame(0, $this->failedJobsTable()->count());
    }

    public function testCanFlushFailedJobsForASingleQueue(): void
    {
        $this->createFailedJobsRecord(['queue' => 'emails']);
        $this->createFailedJobsRecord(['queue' => 'emails']);
        $this->createFailedJobsRecord(['queue' => 'default']);

        $this->provider->flush(queue: 'emails');

        $this->assertSame(1, $this->failedJobsTable()->count());
        $this->assertSame('default', $this->failedJobsTable()->first()->queue);
    }

    public function testCanFlushFailedJobsForASingleQueueByHours(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        $this->createFailedJobsRecord(['queue' => 'emails', 'failed_at' => $now->subDays(10)]);
        $this->createFailedJobsRecord(['queue' => 'emails', 'failed_at' => $now->subDays(1)]);
        $this->createFailedJobsRecord(['queue' => 'default', 'failed_at' => $now->subDays(10)]);

        $this->provider->flush(5 * 24, 'emails');

        $this->assertSame(2, $this->failedJobsTable()->count());
        $this->assertSame(1, $this->failedJobsTable()->where('queue', 'emails')->count());
        $this->assertSame(1, $this->failedJobsTable()->where('queue', 'default')->count());
    }

    public function testCanProperlyLogFailedJob(): void
    {
        $uuid = Str::uuid();
        $exception = new Exception(mb_convert_encoding('ÐÑÙ0E\xE2\x�98\xA0World��7B¹!þÿ', 'ISO-8859-1', 'UTF-8'));

        $this->provider->log('database', 'default', json_encode(['uuid' => (string) $uuid]), $exception);

        $exception = (string) mb_convert_encoding((string) $exception, 'UTF-8');

        $this->assertSame(1, $this->failedJobsTable()->count());
        $this->assertSame($exception, $this->failedJobsTable()->first()->exception);
    }

    public function testJobsCanBeCounted(): void
    {
        $this->assertSame(0, $this->provider->count());

        $this->provider->log('database', 'default', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->assertSame(1, $this->provider->count());

        $this->provider->log('database', 'default', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('another-connection', 'another-queue', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->assertSame(3, $this->provider->count());
    }

    public function testJobsCanBeCountedByConnection(): void
    {
        $this->provider->log('connection-1', 'default', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('connection-2', 'default', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->assertSame(1, $this->provider->count('connection-1'));
        $this->assertSame(1, $this->provider->count('connection-2'));

        $this->provider->log('connection-1', 'default', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->assertSame(2, $this->provider->count('connection-1'));
        $this->assertSame(1, $this->provider->count('connection-2'));
    }

    public function testJobsCanBeCountedByQueue(): void
    {
        $this->provider->log('database', 'queue-1', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('database', 'queue-2', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->assertSame(1, $this->provider->count(queue: 'queue-1'));
        $this->assertSame(1, $this->provider->count(queue: 'queue-2'));

        $this->provider->log('database', 'queue-1', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->assertSame(2, $this->provider->count(queue: 'queue-1'));
        $this->assertSame(1, $this->provider->count(queue: 'queue-2'));
    }

    public function testJobsCanBeCountedByQueueAndConnection(): void
    {
        $this->provider->log('connection-1', 'queue-99', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('connection-1', 'queue-99', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('connection-2', 'queue-99', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('connection-2', 'queue-1', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('connection-2', 'queue-1', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);

        $this->assertSame(2, $this->provider->count('connection-1', 'queue-99'));
        $this->assertSame(1, $this->provider->count('connection-2', 'queue-99'));
        $this->assertSame(1, $this->provider->count('connection-1', 'queue-1'));
        $this->assertSame(2, $this->provider->count('connection-2', 'queue-1'));
    }

    public function testJobsCanBeCountedByExactZeroConnectionAndQueue(): void
    {
        $this->provider->log('0', '0', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('other', 'other', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);

        $this->assertSame(1, $this->provider->count('0', '0'));
    }

    /**
     * Get the failed jobs query builder.
     */
    protected function failedJobsTable(): Builder
    {
        return $this->resolver->connection()->table('failed_jobs');
    }

    /**
     * Create a failed job record.
     */
    protected function createFailedJobsRecord(array $overrides = []): bool
    {
        return $this->failedJobsTable()
            ->insert(array_merge([
                'connection' => 'default',
                'queue' => 'default',
                'payload' => json_encode(['uuid' => (string) Str::uuid()]),
                'exception' => new Exception('Whoops!'),
                'failed_at' => CarbonImmutable::now()->subDays(10),
            ], $overrides));
    }
}
