<?php

declare(strict_types=1);

use Hypervel\Bus\Dispatcher as BusDispatcher;
use Hypervel\Bus\Queueable;
use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcherContract;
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
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobTimedOut;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Queue\Failed\DatabaseUuidFailedJobProvider;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\TimeoutExceededException;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use JMac\Testing\Double;
use Swoole\Coroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * Exercise the real database job lifecycle without booting an application server.
 */
class TimeoutWorkerJob
{
    public static ?Channel $neighborInterrupted = null;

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

        if ($data['mode'] === 'failed-blocks') {
            throw new RuntimeException('Job failed before its timeout.');
        }

        if ($data['mode'] === 'processed-blocks') {
            $job->delete();

            return;
        }

        if ($data['mode'] === 'blocked-return') {
            try {
                while (true);
            } catch (CanceledException) {
                return;
            }
        }

        if ($data['mode'] === 'cleanup-blocks') {
            try {
                Coroutine::sleep(30);
            } finally {
                while (true);
            }
        }

        if ($data['mode'] === 'blocked-unwind') {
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
            // Start the second PHP loop only after recovery has interrupted the first.
            self::$neighborInterrupted->pop();
        }

        if (in_array($data['mode'], ['blocked', 'blocked-pair', 'blocked-slow-failure'], true)) {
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
        if ($data['mode'] === 'failed-blocks') {
            while (true);
        }

        Coroutine::sleep(match ($data['mode']) {
            'blocked-slow-failure' => 8,
            'yielding' => 4,
            default => 0.02,
        });
        echo "failed-finished\n";
    }
}

/**
 * Block the loop as a queued command, which the worker notifies of its timeout.
 */
class TimeoutWorkerCommand implements Interruptible, ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * Catch a timeout and return as if processing had succeeded.
     */
    public function handle(): void
    {
        echo 'attempt:', $this->job->attempts(), "\n";

        try {
            while (true);
        } catch (CanceledException) {
            // Let a second job block the loop while this attempt waits for notification.
            TimeoutWorkerJob::$neighborInterrupted?->push(true);
        }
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

class ReturningTimeoutCommand implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public static ?int $finishingCoroutineId = null;

    /**
     * Configure how this command returns to the queued handler.
     */
    public function __construct(private string $mode)
    {
    }

    /**
     * Return to the handler after interruption or when notification starts.
     */
    public function handle(): void
    {
        if ($this->mode === 'command-finishes') {
            self::$finishingCoroutineId = Coroutine::getCid();
            Coroutine::yield();

            return;
        }

        try {
            if ($this->mode === 'command-blocks') {
                while (true);
            }

            Coroutine::sleep(30);
        } catch (CanceledException) {
            echo "caught\n";
            if ($this->mode === 'command-deletes') {
                $this->delete();
            }
        }
    }
}

class YieldingCommandLookup extends CallQueuedHandler
{
    /**
     * Simulate a lookup that lets other coroutines run.
     */
    public function getRunningCommand(): mixed
    {
        if (($coroutineId = ReturningTimeoutCommand::$finishingCoroutineId) !== null) {
            // Let the command and its chain publication finish before the worker can cancel it.
            Coroutine::resume($coroutineId);
            if (Coroutine::exists($coroutineId)) {
                Coroutine::join([$coroutineId]);
            }
        } else {
            Coroutine::sleep(0.02);
        }

        return parent::getRunningCommand();
    }
}

Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

[$script, $databasePath, $mode] = $argv;
Worker::$killOnTimeout = $mode !== 'command-retries';
$container = new Container;
Container::setInstance($container);
$events = new Dispatcher($container);
$container->instance('events', $events);
$container->instance(DispatcherContract::class, $events);
$manager = Double::for(Factory::class)->strict();
$exceptions = Double::for(ExceptionHandler::class)->strict();
$exceptions->allows('shouldStopRetries')->returns(false);
$exceptions->allows('report')->resolves(static function (Throwable $exception) use ($mode): void {
    if ($mode === 'command-retries' && $exception instanceof TimeoutExceededException) {
        echo "reported-timeout\n";
        return;
    }

    if ($mode === 'failed-blocks' && $exception instanceof RuntimeException && $exception->getMessage() === 'Job failed before its timeout.') {
        echo "reported-failure\n";
        return;
    }

    fwrite(STDERR, (string) $exception);
});
$worker = new Worker($manager, $events, $exceptions, static fn (): bool => false, CoordinationCache::make());

$run = static fn () => Coroutine\run(static function () use ($container, $events, $manager, $worker, $databasePath, $mode): void {
    if ($mode === 'blocked-pair') {
        TimeoutWorkerJob::$neighborInterrupted = new Channel(1);
    }

    $database = new Manager($container);
    // Disk syncs can consume the worker's entire grace period before it records the failure.
    $database->addConnection(['driver' => 'sqlite', 'database' => $databasePath, 'synchronous' => 'off']);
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
    if (in_array($mode, ['processed-blocks', 'blocked-return'], true)) {
        $events->listen(JobProcessed::class, static function () use ($mode): void {
            echo "processed\n";

            if ($mode === 'processed-blocks') {
                while (true);
            }
        });
    }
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
    $bus = new BusDispatcher($container, static fn () => $queue);
    $container->instance(BusDispatcherContract::class, $bus);
    $container->instance(CallQueuedHandler::class, new YieldingCommandLookup($bus, $container));
    $command = str_starts_with($mode, 'command-') ? new ReturningTimeoutCommand($mode) : new TimeoutWorkerCommand;
    $command->chain([new TimeoutWorkerCommand]);
    $commandData = ['commandName' => $command::class, 'command' => serialize($command)];
    [$handler, $data] = $command instanceof ReturningTimeoutCommand || $mode === 'blocked-command'
        ? [CallQueuedHandler::class . '@call', $commandData]
        : [TimeoutWorkerJob::class . '@fire', ['mode' => $mode]];

    if ($mode !== 'finish') {
        $queue->pushRaw(json_encode([
            'uuid' => 'timeout-worker-job',
            'job' => $handler,
            'data' => $data,
            'maxTries' => $mode === 'failed-blocks' ? 1 : 3,
            'timeout' => 1,
            'failOnTimeout' => ! in_array($mode, ['retry', 'command-retries'], true),
        ], JSON_THROW_ON_ERROR));
    }

    $concurrency = 1;
    $jobs = 1;

    if (in_array($mode, ['blocked-neighbor', 'blocked-pair', 'processed-blocks', 'failed-blocks'], true)) {
        // With one worker slot this job must stay queued. With two it can block its neighbor's timeout.
        $queue->pushRaw(json_encode([
            'uuid' => 'neighbor-job',
            'job' => CallQueuedHandler::class . '@call',
            'data' => $commandData,
            'maxTries' => 3,
            'timeout' => 30,
        ], JSON_THROW_ON_ERROR));
        $jobs = 2;
        $concurrency = in_array($mode, ['blocked-neighbor', 'blocked-pair'], true) ? 2 : 1;
    }

    $worker->daemon('database', 'default', new WorkerOptions(memory: 0, sleep: 0.01, maxTries: 3, maxJobs: $jobs, concurrency: $concurrency));
    echo "finished\n";
});

// Like the work command, start blocked-loop recovery before entering the coroutine runtime.
$worker->withBlockedLoopRecovery($run);
