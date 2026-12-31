<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Queue\Factory;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Database\Capsule\Manager;
use Hypervel\Events\Dispatcher;
use Hypervel\Queue\DatabaseQueue;
use Hypervel\Queue\Events\WorkerInterrupted;
use Hypervel\Queue\Events\WorkerPausing;
use Hypervel\Queue\Events\WorkerResuming;
use Hypervel\Queue\Events\WorkerStarting;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use JMac\Testing\Double;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * Run a real worker so control signals reach it through the process, not a direct handler call.
 */
class SignalWorkerJob
{
    public static Channel $signalObserved;

    /**
     * Keep the first job running until the worker observes the control signal.
     */
    public function fire(Job $job, array $data): void
    {
        echo 'started:', $data['name'], "\n";
        if ($data['name'] === 'first' && self::$signalObserved->pop(5) === false) {
            throw new RuntimeException('The worker did not observe the control signal.');
        }

        $job->delete();
        echo 'finished:', $data['name'], "\n";
    }
}

Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

$container = new Container;
Container::setInstance($container);
$events = new Dispatcher($container);
$container->instance('events', $events);
$container->instance(DispatcherContract::class, $events);
$manager = Double::for(Factory::class)->strict();
$exceptions = Double::for(ExceptionHandler::class)->strict();
$exceptions->allows('shouldStopRetries')->returns(false);
$exceptions->allows('report')->resolves(static function (Throwable $exception): void {
    fwrite(STDERR, (string) $exception);
});
$worker = new Worker($manager, $events, $exceptions, static fn (): bool => false, CoordinationCache::make());

// Like the work command, start blocked-loop recovery before entering the coroutine runtime.
$worker->withBlockedLoopRecovery(static fn () => Coroutine\run(static function () use ($argv, $container, $events, $manager, $worker): void {
    [$script, $databasePath, $jobs] = $argv;
    SignalWorkerJob::$signalObserved = new Channel(1);
    $database = new Manager($container);
    $database->addConnection(['driver' => 'sqlite', 'database' => $databasePath]);
    $connection = $database->getConnection();
    $connection->statement('CREATE TABLE IF NOT EXISTS jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT, payload TEXT, attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)');
    $queue = (new DatabaseQueue($container->make('db.resolver'), 'default', 'jobs', retryAfter: 10))
        ->setContainer($container)
        ->setConnectionName('database');

    // The worker registers its signal handlers before it raises this event.
    $events->listen(WorkerStarting::class, static function (): void {
        echo "starting\n";
    });
    $events->listen(WorkerInterrupted::class, static function (WorkerInterrupted $event): void {
        echo 'interrupted:', $event->signal, "\n";
        SignalWorkerJob::$signalObserved->push(true);
    });
    $events->listen(WorkerPausing::class, static function (): void {
        echo "pausing\n";
        SignalWorkerJob::$signalObserved->push(true);
    });
    $events->listen(WorkerResuming::class, static function (): void {
        echo "resuming\n";
    });
    $events->listen(WorkerStopping::class, static function (): void {
        echo "stopping\n";
    });
    Worker::$pausable = false;
    Worker::$restartable = false;

    foreach (explode(',', $jobs) as $name) {
        $queue->pushRaw(json_encode([
            'uuid' => 'signal-worker-job-' . $name,
            'job' => SignalWorkerJob::class . '@fire',
            'data' => ['name' => $name],
            'maxTries' => 1,
            'timeout' => 10,
        ], JSON_THROW_ON_ERROR));
    }

    $manager->allows('connection')->returns($queue);
    $status = $worker->daemon('database', 'default', new WorkerOptions(memory: 0, sleep: 0.01));
    echo 'stopped:', $status, "\n";
}));
