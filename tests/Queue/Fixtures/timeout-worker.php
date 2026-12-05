<?php

declare(strict_types=1);

use Hypervel\Bus\Dispatcher as BusDispatcher;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Queue\Factory;
use Hypervel\Contracts\Queue\Interruptible;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Database\Capsule\Manager;
use Hypervel\Events\Dispatcher;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\DatabaseQueue;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobTimedOut;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Queue\Failed\DatabaseUuidFailedJobProvider;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use JMac\Testing\Double;
use Swoole\Coroutine;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * Exercise the real database job lifecycle without booting an application server.
 */
class TimeoutWorkerJob
{
    /**
     * Time out or block the loop on the first attempt and complete a subsequent delivery.
     */
    public function fire(Job $job, array $data): void
    {
        echo 'attempt:', $job->attempts(), "\n";

        if ($job->attempts() > 1) {
            $job->delete();
            echo "retried\n";

            return;
        }

        if ($data['mode'] === 'suspended') {
            Coroutine::yield();

            throw new RuntimeException('The suspended attempt was unexpectedly resumed.');
        }

        if ($data['mode'] === 'released-timeout') {
            $job->release(30);
            echo "released\n";
            Coroutine::sleep(30);

            return;
        }

        if ($data['mode'] === 'catch-release') {
            try {
                Coroutine::sleep(30);
            } catch (Exception) {
                $job->release(30);
                echo "released\n";
            }

            return;
        }

        if (in_array($data['mode'], ['unwind', 'unwind-stall'], true)) {
            try {
                Coroutine::sleep(30);
            } finally {
                echo "unwind-start\n";
                Coroutine::sleep($data['mode'] === 'unwind-stall' ? 30 : 0.02);
                echo "unwind-finished\n";
            }

            return;
        }

        if (in_array($data['mode'], ['blocked-unwind', 'blocked-after-nested-recovery'], true)) {
            try {
                while (true);
            } finally {
                echo "unwind-start\n";
                Coroutine::sleep(0.02);
                echo "unwind-finished\n";
            }
        }

        if ($data['mode'] === 'blocked-child') {
            Coroutine::create(static function (): void {
                while (true);
            });
        }

        if ($data['mode'] === 'blocked-pair') {
            // Become runnable only once the neighbor that blocks the loop is interrupted.
            Coroutine::sleep(0.05);
        }

        if (in_array($data['mode'], ['blocked', 'blocked-pair'], true)) {
            while (true);
        }

        Coroutine::sleep(30);
    }

    /**
     * Require coroutine-aware failure cleanup before recording completion.
     */
    public function failed(array $data, Throwable $exception, string $uuid, Job $job): void
    {
        echo "failed-start\n";
        Coroutine::sleep($data['mode'] === 'yielding' ? 4 : 0.02);
        echo "failed-finished\n";
    }
}

/**
 * Block the loop as a queued command, which the worker notifies of its timeout.
 */
class TimeoutWorkerCommand implements Interruptible, ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Block the event loop.
     */
    public function handle(): void
    {
        echo 'attempt:', $this->job->attempts(), "\n";

        while (true);
    }

    /**
     * Release the attempt when the worker reports its timeout.
     */
    public function interrupted(int $signal): void
    {
        $this->release(30);
        echo "released\n";
    }
}

Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

[$script, $databasePath, $mode] = $argv;
$container = new Container;
Container::setInstance($container);
$events = new Dispatcher($container);
$container->instance('events', $events);
$container->instance(DispatcherContract::class, $events);
$manager = Double::for(Factory::class)->strict();
$exceptions = Double::for(ExceptionHandler::class)->strict();
$exceptions->allows('report')->resolves(static function (Throwable $exception): void {
    fwrite(STDERR, (string) $exception);
});
$worker = new Worker($manager, $events, $exceptions, static fn (): bool => false);

$run = static fn () => Coroutine\run(static function () use ($container, $events, $manager, $worker, $databasePath, $mode): void {
    $database = new Manager($container);
    $database->addConnection(['driver' => 'sqlite', 'database' => $databasePath]);
    $connection = $database->getConnection();
    $connection->statement('CREATE TABLE IF NOT EXISTS jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT, payload TEXT, attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)');
    $connection->statement('CREATE TABLE IF NOT EXISTS failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, connection TEXT, queue TEXT, payload TEXT, exception TEXT, failed_at TEXT)');
    $container->make('config')->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'default']);
    $resolver = $container->make('db.resolver');
    $queue = (new DatabaseQueue($resolver, 'default', 'jobs', retryAfter: 10))
        ->setContainer($container)
        ->setConnectionName('database');
    $manager->allows('connection')->returns($queue);
    $failures = new DatabaseUuidFailedJobProvider($resolver, 'default', 'failed_jobs');

    $events->listen(JobFailed::class, static function (JobFailed $event) use ($failures): void {
        $failures->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        echo "failure-recorded\n";
    });
    $events->listen(JobTimedOut::class, static function () use ($mode): void {
        echo "timed-out\n";

        if ($mode === 'blocked-cleanup') {
            while (true);
        }
    });
    $events->listen(WorkerStopping::class, static function (): void {
        echo "stopping\n";
    });
    Worker::killUsing(static function (): void {
        echo "kill-callback\n";
    });
    Worker::$pausable = false;
    Worker::$restartable = false;

    // A queued command runs through the handler that tracks it for worker notifications.
    $container->instance(CallQueuedHandler::class, new CallQueuedHandler(new BusDispatcher($container), $container));
    [$handler, $data] = $mode === 'blocked-command'
        ? [CallQueuedHandler::class . '@call', ['commandName' => TimeoutWorkerCommand::class, 'command' => serialize(new TimeoutWorkerCommand)]]
        : [TimeoutWorkerJob::class . '@fire', ['mode' => $mode]];

    if ($mode !== 'finish') {
        $queue->pushRaw(json_encode([
            'uuid' => 'timeout-worker-job',
            'job' => $handler,
            'data' => $data,
            'maxTries' => 3,
            'timeout' => 1,
            'failOnTimeout' => $mode !== 'retry',
        ], JSON_THROW_ON_ERROR));
    }

    $jobs = 1;

    if (in_array($mode, ['blocked-neighbor', 'blocked-pair'], true)) {
        // A second attempt with time to spare keeps the loop from the first one's timeout.
        $queue->pushRaw(json_encode([
            'uuid' => 'neighbor-job',
            'job' => TimeoutWorkerJob::class . '@fire',
            'data' => ['mode' => 'blocked'],
            'maxTries' => 3,
            'timeout' => 30,
        ], JSON_THROW_ON_ERROR));
        $jobs = 2;
    }

    $worker->daemon('database', 'default', new WorkerOptions(memory: 0, sleep: 0.01, maxTries: 3, maxJobs: $jobs, concurrency: $jobs));
    echo "finished\n";
});

// Like the work command, start blocked-loop recovery before entering the coroutine runtime.
$worker->withBlockedLoopRecovery($mode !== 'blocked-after-nested-recovery' ? $run : static function () use ($worker, $run): void {
    // Another worker's recovery ends inside this one before the daemon starts.
    (clone $worker)->withBlockedLoopRecovery(static fn (): null => null);
    $run();
});
