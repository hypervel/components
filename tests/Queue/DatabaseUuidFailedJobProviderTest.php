<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Queue\Failed\DatabaseUuidFailedJobProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use RuntimeException;

use function array_column;
use function json_encode;

class DatabaseUuidFailedJobProviderTest extends TestCase
{
    use RefreshDatabase;

    protected ?DatabaseUuidFailedJobProvider $provider = null;

    protected ?ConnectionResolverInterface $resolver = null;

    protected bool $migrateRefresh = true;

    /**
     * Set up the test environment.
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->provider = new DatabaseUuidFailedJobProvider(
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

    public function testGettingIdsOfAllFailedJobs(): void
    {
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-2']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-3']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-4']), new RuntimeException);

        $this->assertSame(['uuid-4', 'uuid-3', 'uuid-2', 'uuid-1'], $this->provider->ids());
        $this->assertSame(['uuid-2', 'uuid-1'], $this->provider->ids('queue-1'));
        $this->assertSame(['uuid-4', 'uuid-3'], $this->provider->ids('queue-2'));
    }

    public function testGettingAllFailedJobs(): void
    {
        $this->assertEmpty($this->provider->all());

        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-2']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-3']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-4']), new RuntimeException);

        $this->assertCount(4, $this->provider->all());

        $this->assertSame(
            ['uuid-4', 'uuid-3', 'uuid-2', 'uuid-1'],
            array_column($this->provider->all(), 'id')
        );
    }

    public function testFindingFailedJobsById(): void
    {
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);

        $this->assertNull($this->provider->find('uuid-2'));
        $this->assertSame('uuid-1', $this->provider->find('uuid-1')->id);
        $this->assertSame('queue-1', $this->provider->find('uuid-1')->queue);
        $this->assertSame('connection-1', $this->provider->find('uuid-1')->connection);
    }

    public function testGeneratingIdsForPayloadsWithoutANonEmptyStringUuid(): void
    {
        foreach (['{invalid', '{}', '{"uuid":""}', '{"uuid":123}', '{"uuid":[]}'] as $payload) {
            $id = $this->provider->log('connection', 'queue', $payload, new RuntimeException);

            $this->assertIsString($id);
            $this->assertTrue(Str::isUuid($id));
            $this->assertSame($payload, $this->provider->find($id)->payload);
        }
    }

    public function testRemovingJobsById(): void
    {
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);

        $this->assertNotNull($this->provider->find('uuid-1'));

        $this->provider->forget('uuid-1');

        $this->assertNull($this->provider->find('uuid-1'));
    }

    public function testRemovingAllFailedJobs(): void
    {
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-2']), new RuntimeException);

        $this->assertCount(2, $this->provider->all());

        $this->provider->flush();

        $this->assertEmpty($this->provider->all());
    }

    public function testRemovingAllFailedJobsForAQueue(): void
    {
        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-2']), new RuntimeException);

        $this->provider->flush(queue: 'queue-1');

        $this->assertSame(['uuid-2'], $this->provider->ids());
    }

    public function testPruningFailedJobs(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromDate(2024, 4, 28));

        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-2']), new RuntimeException);

        $this->provider->prune(CarbonImmutable::createFromDate(2024, 4, 26));

        $this->assertCount(2, $this->provider->all());

        $this->provider->prune(CarbonImmutable::createFromDate(2024, 4, 30));

        $this->assertEmpty($this->provider->all());
    }

    public function testPruningFailedJobsWithRelativeHoursAndMinutes(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2025, 8, 24, 12, 30, 0));

        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => 'uuid-1']), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => 'uuid-2']), new RuntimeException);

        $this->provider->prune(CarbonImmutable::create(2025, 8, 24, 12, 30, 0));

        $this->assertCount(2, $this->provider->all());

        $this->provider->prune(CarbonImmutable::create(2025, 8, 24, 13, 0, 0));

        $this->assertEmpty($this->provider->all());
    }

    public function testJobsCanBeCounted(): void
    {
        $this->assertSame(0, $this->provider->count());

        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->assertSame(1, $this->provider->count());

        $this->provider->log('connection-1', 'queue-1', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
        $this->provider->log('connection-2', 'queue-2', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException);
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
}
