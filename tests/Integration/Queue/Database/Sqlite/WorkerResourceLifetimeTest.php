<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\Database\Sqlite;

use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Queue\Factory as QueueManager;
use Hypervel\Contracts\Queue\Job as JobContract;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Coordinator\Timer;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Waiter;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Engine\Channel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Queue\Events\JobPopping;
use Hypervel\Queue\Events\Looping;
use Hypervel\Queue\Events\WorkerIdle;
use Hypervel\Queue\Events\WorkerPausing;
use Hypervel\Queue\Events\WorkerStarting;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function touch;

class WorkerResourceLifetimeTest extends TestCase
{
    use VerifiesDoubles;

    protected string $databaseDirectory;

    /**
     * Create the database owned by the worker lifecycle test.
     */
    protected function setUp(): void
    {
        $this->databaseDirectory = ParallelTesting::tempDir('WorkerResourceLifetimeTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->databaseDirectory);
        $files->ensureDirectoryExists($this->databaseDirectory);
        touch($this->databaseDirectory . '/database.sqlite');

        parent::setUp();
    }

    /**
     * Close the application before removing its database.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            (new Filesystem)->deleteDirectory($this->databaseDirectory);
        }
    }

    /**
     * Configure an isolated pooled SQLite connection.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $config->set('database.default', 'worker_resource');
        $config->set('database.connections.worker_resource', [
            'driver' => 'sqlite',
            'database' => $this->databaseDirectory . '/database.sqlite',
            'prefix' => '',
            'pool' => [
                'testing_enabled' => true,
                'min_retained_connections' => 1,
                'max_connections' => 1,
            ],
        ]);
    }

    public function testLifecycleCallbacksReleasePooledConnectionsBeforeTheDaemonAdvances(): void
    {
        $connectionName = $this->app->make('config')->string('database.default');
        $poolManager = $this->app->make(PoolManager::class);
        $events = $this->app->make(EventDispatcher::class);
        $observed = [];

        $events->listen(WorkerStarting::class, static function () use (&$observed): void {
            DB::selectOne('SELECT 1');
            $observed[] = 'starting';
        });
        $events->listen(Looping::class, function () use ($poolManager, $connectionName, &$observed): void {
            $this->assertSame(1, $poolManager->pool($connectionName)->getIdleCount());
            DB::selectOne('SELECT 1');
            $observed[] = 'looping';
        });
        $events->listen(JobPopping::class, function () use ($poolManager, $connectionName, &$observed): void {
            $this->assertSame(1, $poolManager->pool($connectionName)->getIdleCount());
            DB::selectOne('SELECT 1');
            $observed[] = 'popping';
        });
        $events->listen(WorkerIdle::class, function () use ($poolManager, $connectionName, &$observed): void {
            $this->assertSame(0, $poolManager->pool($connectionName)->getIdleCount());
            DB::selectOne('SELECT 1');
            $observed[] = 'idle';
        });
        $events->listen(WorkerStopping::class, function () use ($poolManager, $connectionName, &$observed): void {
            $this->assertSame(1, $poolManager->pool($connectionName)->getIdleCount());
            $observed[] = 'stopping';
        });

        $connection = Double::for(Queue::class)->strict();
        $connection->expects('getConnectionName')->times(2)->returns('default');
        $connection->expects('pop')->with('queue')->returns(null);
        $manager = Double::for(QueueManager::class)->strict();
        $manager->expects('connection')->with('default')->returns($connection);
        $worker = new class($manager, $events, $this->app->make(ExceptionHandlerContract::class), static fn (): bool => false) extends Worker {
            protected function supportsAsyncSignals(): bool
            {
                return false;
            }
        };

        $this->assertSame(
            Worker::EXIT_SUCCESS,
            $worker->daemon('default', 'queue', new WorkerOptions(stopWhenEmpty: true, memory: 1024)),
        );
        $this->assertSame(['starting', 'looping', 'popping', 'idle', 'stopping'], $observed);
        $this->assertSame(1, $poolManager->pool($connectionName)->getIdleCount());
    }

    public function testStoppingWaitsForAdmittedJobDeferredCleanup(): void
    {
        $connectionName = $this->app->make('config')->string('database.default');
        $pool = $this->app->make(PoolManager::class)->pool($connectionName);
        $events = $this->app->make(EventDispatcher::class);
        $stopped = false;

        $events->listen(WorkerStopping::class, function () use ($pool, &$stopped): void {
            $this->assertSame(1, $pool->getIdleCount());
            DB::selectOne('SELECT 1');
            $stopped = true;
        });

        $job = Double::for(JobContract::class)->strict();
        $job->expects('payload')->times(2)->returns([]);
        $job->expects('maxTries')->returns(null);
        $job->expects('retryUntil')->returns(null);
        $job->expects('attempts')->returns(1);
        $job->expects('isDeleted')->returns(false);
        $job->expects('isReleased')->returns(false);
        $job->expects('timeout')->returns(null);
        $job->expects('fire')->resolves(static function (): void {
            DB::selectOne('SELECT 1');
        });

        $connection = Double::for(Queue::class)->strict();
        $connection->expects('getConnectionName')->times(3)->returns('default');
        $connection->expects('pop')->with('queue')->returns($job);
        $manager = Double::for(QueueManager::class)->strict();
        $manager->expects('connection')->with('default')->returns($connection);
        $worker = new class($manager, $events, $this->app->make(ExceptionHandlerContract::class), static fn (): bool => false) extends Worker {
            protected function supportsAsyncSignals(): bool
            {
                return false;
            }
        };

        $this->assertSame(
            Worker::EXIT_SUCCESS,
            $worker->daemon('default', 'queue', new WorkerOptions(maxJobs: 1, memory: 1024)),
        );
        $this->assertTrue($stopped);
    }

    public function testDaemonJobsHaveIndependentRecordModificationState(): void
    {
        (new Waiter(-1))->wait(static fn (): bool => DB::statement('CREATE TABLE records (id INTEGER)'));
        $modificationStates = [];
        $jobs = [];

        foreach ([
            static function () use (&$modificationStates): void {
                DB::table('records')->insert(['id' => 1]);
                $modificationStates[] = DB::connection()->hasModifiedRecords();
            },
            static function () use (&$modificationStates): void {
                $modificationStates[] = DB::connection()->hasModifiedRecords();
            },
        ] as $handler) {
            $job = Double::for(JobContract::class)->strict();
            $job->expects('payload')->times(2)->returns([]);
            $job->expects('maxTries')->returns(null);
            $job->expects('retryUntil')->returns(null);
            $job->expects('attempts')->returns(1);
            $job->expects('isDeleted')->returns(false);
            $job->expects('isReleased')->returns(false);
            $job->expects('timeout')->returns(null);
            $job->expects('fire')->resolves($handler);
            $jobs[] = $job;
        }

        $connection = Double::for(Queue::class)->strict();
        $connection->expects('getConnectionName')->times(6)->returns('default');
        $connection->expects('pop')->times(2)->with('queue')->returns(...$jobs);
        $manager = Double::for(QueueManager::class)->strict();
        $manager->expects('connection')->times(2)->with('default')->returns($connection);
        $worker = new class($manager, $this->app->make(EventDispatcher::class), $this->app->make(ExceptionHandlerContract::class), static fn (): bool => false) extends Worker {
            protected function supportsAsyncSignals(): bool
            {
                return false;
            }
        };

        $this->assertSame(
            Worker::EXIT_SUCCESS,
            $worker->daemon('default', 'queue', new WorkerOptions(maxJobs: 2, memory: 1024)),
        );
        $this->assertSame([true, false], $modificationStates);
    }

    public function testTimeoutAndSignalCallbacksReleasePooledConnectionsAfterEachBatch(): void
    {
        $connectionName = $this->app->make('config')->string('database.default');
        $pool = $this->app->make(PoolManager::class)->pool($connectionName);
        $events = $this->app->make(EventDispatcher::class);
        $timer = new Timer;
        $events->listen(WorkerPausing::class, static function (): void {
            DB::selectOne('SELECT 1');
        });
        $worker = new class(Double::for(QueueManager::class)->strict(), $events, $this->app->make(ExceptionHandlerContract::class), static fn (): bool => false, $timer) extends Worker {
            public Channel $completed;

            /**
             * Start the timeout monitor.
             */
            public function startMonitorForTest(WorkerOptions $options): void
            {
                $this->monitorTimeoutJobs($options, 'default', 'queue');
            }

            /**
             * Dispatch and drain a pause signal.
             */
            public function pauseForTest(WorkerOptions $options): void
            {
                $this->handlePauseSignal('default', 'queue', $options);
                $this->drainPendingSignals(new Waiter(-1));
            }

            /**
             * Borrow a connection and signal after deferred cleanup.
             */
            protected function terminateTimeoutJobs(WorkerOptions $options): void
            {
                $succeeded = false;
                Coroutine::defer(function () use (&$succeeded): void {
                    $this->completed->push($succeeded);
                });
                DB::selectOne('SELECT 1');
                $succeeded = true;
            }
        };
        $worker->completed = new Channel(1);
        $options = new WorkerOptions(monitorInterval: 0);

        try {
            $worker->startMonitorForTest($options);
            $this->assertTrue($worker->completed->pop(1.0));
            $this->assertSame(1, $pool->getIdleCount());
        } finally {
            $timer->clearAll();
        }

        $worker->pauseForTest($options);
        $this->assertSame(1, $pool->getIdleCount());
    }
}
