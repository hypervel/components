<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Concurrency;

use ArrayObject;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\ActivityLog\TestCase;

use function Hypervel\Coroutine\parallel;
use function spl_object_id;
use function strtolower;
use function touch;
use function usleep;

class ActivityLogPooledPersistenceTest extends TestCase
{
    protected static string $databaseDirectory;

    protected static string $databasePath;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $filesystem = new Filesystem;
        static::$databaseDirectory = ParallelTesting::tempDir(
            'ActivityLogPooledPersistenceTest',
        );
        $filesystem->deleteDirectory(static::$databaseDirectory);
        $filesystem->ensureDirectoryExists(static::$databaseDirectory);

        static::$databasePath = static::$databaseDirectory . '/database.sqlite';
        touch(static::$databasePath);
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem)->deleteDirectory(static::$databaseDirectory);

        parent::tearDownAfterClass();
    }

    /**
     * Define a file-backed pooled database for concurrent persistence.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => static::$databasePath,
            'busy_timeout' => 5000,
            'pool' => [
                'testing_enabled' => true,
                'min_retained_connections' => 1,
                'max_connections' => 3,
                'heartbeat_interval' => null,
            ],
        ]);
    }

    public function testWriteAliasRollbackDiscardsBufferedActivities(): void
    {
        config(['activity-log.buffer.enabled' => true]);

        DB::usingConnection('sqlite::write', function (): void {
            $connection = (new Activity)->getConnection();
            $connection->beginTransaction();

            try {
                activity()->log('rolled back');
            } finally {
                $connection->rollBack();
            }
        });

        ActivityBuffer::finalizeCurrent();
        $this->assertSame(0, Activity::query()->count());
    }

    public function testSiblingBuffersPersistThroughTheirBorrowedConnections(): void
    {
        $firstQueries = new ArrayObject;
        $secondQueries = new ArrayObject;

        $results = parallel([
            'first' => fn (): array => $this->bufferInCurrentCoroutine(
                'first coroutine',
                $firstQueries,
            ),
            'second' => fn (): array => $this->bufferInCurrentCoroutine(
                'second coroutine',
                $secondQueries,
            ),
        ]);

        $this->assertNotSame($results['first']['buffer_id'], $results['second']['buffer_id']);
        $this->assertSame(1, $results['first']['count']);
        $this->assertSame(1, $results['second']['count']);
        $this->assertActivityInsertWasObserved($firstQueries);
        $this->assertActivityInsertWasObserved($secondQueries);
        $this->assertSame([
            'first coroutine',
            'second coroutine',
        ], Activity::query()->orderBy('description')->pluck('description')->all());
    }

    /**
     * Add one row and retain its connection query log through finalization.
     *
     * @return array{buffer_id: int, count: int}
     */
    protected function bufferInCurrentCoroutine(
        string $description,
        ArrayObject $queries,
    ): array {
        $configuration = $this->app->make(ActivityLogConfiguration::class);
        $activity = $configuration->activityModelInstance();
        $connection = $activity->getConnection();
        $connection->beforeExecuting(static function (string $query) use ($queries): void {
            $queries[] = $query;
        });

        $activity->setAttribute('description', $description);
        $buffer = $this->app->make(ActivityBuffer::class);
        $buffer->add($activity);
        usleep(1000);

        return [
            'buffer_id' => spl_object_id($buffer),
            'count' => $buffer->count(),
        ];
    }

    /**
     * Assert finalization inserted into the activity table before pool release.
     */
    protected function assertActivityInsertWasObserved(ArrayObject $queries): void
    {
        $this->assertCount(1, $queries);
        $this->assertStringStartsWith(
            'insert into "activity_log"',
            strtolower((string) $queries[0]),
        );
    }
}
