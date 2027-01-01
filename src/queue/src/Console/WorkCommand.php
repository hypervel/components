<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\Command;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Events\JobReleasedAfterException;
use Hypervel\Queue\Events\WorkerQueuePaused;
use Hypervel\Queue\Events\WorkerQueueResumed;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Queue\Failed\FailedJobProviderInterface;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Stringable;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_filter;
use function defined;
use function explode;
use function is_float;
use function is_null;
use function json_encode;
use function max;
use function mb_strlen;
use function memory_get_usage;
use function microtime;
use function round;
use function rtrim;
use function sprintf;
use function str_repeat;
use function stream_isatty;
use function Termwind\terminal;

class WorkCommand extends Command
{
    use InteractsWithTime;

    protected const string CURRENT_COMMAND_CONTEXT_KEY = '__queue.worker.current_command';

    protected const string LATEST_STARTED_AT_CONTEXT_KEY = '__queue.worker.latest_started_at';

    /**
     * The console command name.
     */
    protected ?string $signature = 'queue:work
                            {connection? : The name of the queue connection to work}
                            {--name=default : The name of the worker}
                            {--queue= : The names of the queues to work}
                            {--once : Only process the next job on the queue}
                            {--concurrency= : The number of jobs to process at once}
                            {--stop-when-empty : Stop when the queue is empty}
                            {--stop-when-empty-for=0 : Stop when no jobs have been processed for the given number of seconds}
                            {--backoff=0 : The number of seconds to wait before retrying a job that encountered an uncaught exception}
                            {--max-jobs=0 : The number of jobs to process before stopping}
                            {--max-time=0 : The maximum number of seconds the worker should run}
                            {--force : Force the worker to run even in maintenance mode}
                            {--memory=128 : The memory limit in megabytes, or as a percentage of the PHP memory limit}
                            {--sleep=3 : The number of seconds to sleep when no job is available}
                            {--rest=0 : The number of seconds to rest between jobs}
                            {--timeout=60 : The number of seconds a child process can run}
                            {--monitor-interval=1 : The time interval of seconds for monitoring timeout jobs}
                            {--tries=1 : The number of times to attempt a job before logging it failed}
                            {--json : Output the queue worker information as JSON}';

    /**
     * The console command description.
     */
    protected string $description = 'Start processing jobs on the queue as a daemon';

    /**
     * Indicates if the worker's event listeners have been registered.
     */
    protected static bool $hasRegisteredListeners = false;

    /**
     * Create a new queue work command.
     */
    public function __construct(
        protected Container $container,
        protected Repository $config,
        protected Worker $worker,
        protected CacheFactory $cache
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command with blocked-loop recovery for the daemon.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Install the CPU-time alarm before Swoole starts its timers and restricts
        // process signal registration inside the coroutine runtime.
        if ($input->getOption('once') || Coroutine::inCoroutine()) {
            return parent::execute($input, $output);
        }

        return $this->worker->withBlockedLoopRecovery(fn (): int => parent::execute($input, $output));
    }

    /**
     * Execute the console command.
     */
    public function handle(): ?int
    {
        if ($this->downForMaintenance() && $this->option('once')) {
            return $this->worker->sleep((float) $this->option('sleep')); // @phpstan-ignore method.void (returns the void call's null)
        }

        // We'll listen to the processed and failed events so we can write information
        // to the console as jobs are processed, which will let the developer watch
        // which jobs are coming through a queue and be informed on its progress.
        $this->listenForEvents();

        $connection = $this->argument('connection');

        if ($connection === null || $connection === '') {
            $connection = $this->config->string('queue.default');
        }

        // We need to get the right queue for the connection which is set in the queue
        // configuration file for the application. We will pull it based on the set
        // connection being run for the queue operation currently being executed.
        $queue = $this->getQueue($connection);

        // Use the input TTY directly; Symfony's stty availability probe shells out inside this coroutine.
        if (! $this->outputUsingJson() && defined('STDIN') && stream_isatty(STDIN)) {
            $this->components->info(
                sprintf('Processing jobs from the [%s] %s.', $queue, (new Stringable('queue'))->plural(explode(',', $queue)))
            );
        }

        return $this->runWorker(
            $connection,
            $queue
        );
    }

    /**
     * Run the worker instance.
     */
    protected function runWorker(string $connection, string $queue): ?int
    {
        $options = $this->gatherWorkerOptions();
        $options->coroutineContext[self::CURRENT_COMMAND_CONTEXT_KEY] = $this;
        $options->coroutineContext[self::LATEST_STARTED_AT_CONTEXT_KEY] = null;

        return $this->worker
            // @phpstan-ignore argument.type (a name option without a value fails on the parameter type)
            ->setName($this->option('name'))
            ->setCache($this->cache->store())
            ->{$this->option('once') ? 'runNextJob' : 'daemon'}(
                $connection,
                $queue,
                $options
            );
    }

    /**
     * Gather all of the queue worker options as a single object.
     */
    protected function gatherWorkerOptions(): WorkerOptions
    {
        $concurrency = $this->option('concurrency') === null
            ? max(1, $this->config->integer('queue.concurrency'))
            : max(1, (int) $this->option('concurrency'));

        return new WorkerOptions(
            name: (string) $this->option('name'),
            backoff: (string) $this->option('backoff'),
            memory: (string) $this->option('memory'),
            timeout: (int) $this->option('timeout'),
            sleep: (float) $this->option('sleep'),
            maxTries: (int) $this->option('tries'),
            force: (bool) $this->option('force'),
            stopWhenEmpty: (bool) $this->option('stop-when-empty'),
            maxJobs: (int) $this->option('max-jobs'),
            maxTime: (int) $this->option('max-time'),
            rest: (float) $this->option('rest'),
            stopWhenEmptyFor: (int) $this->option('stop-when-empty-for'),
            concurrency: $concurrency,
            monitorInterval: (int) $this->option('monitor-interval'),
        );
    }

    /**
     * Listen for the queue events in order to update the console output.
     */
    protected function listenForEvents(): void
    {
        if (static::$hasRegisteredListeners) {
            return;
        }

        $events = $this->hypervel->make('events');

        $events->listen(JobProcessing::class, static function (JobProcessing $event): void {
            static::currentCommand()?->writeOutput($event->job, 'starting');
        });

        $events->listen(JobProcessed::class, static function (JobProcessed $event): void {
            if ($event->job->hasFailed()) {
                return;
            }

            static::currentCommand()?->writeOutput($event->job, 'success');
        });

        $events->listen(JobAttempted::class, static function (JobAttempted $event): void {
            if (! $event->canceled && $event->job->hasLostReservation()) {
                static::currentCommand()?->writeOutput($event->job, 'reservation_lost', $event->exception);
            }
        });

        $events->listen(JobReleasedAfterException::class, static function (JobReleasedAfterException $event): void {
            static::currentCommand()?->writeOutput($event->job, 'released_after_exception');
        });

        $events->listen(JobFailed::class, static function (JobFailed $event): void {
            $command = static::currentCommand();

            $command?->logFailedJob($event);

            $command?->writeOutput($event->job, 'failed', $event->exception);
        });

        $events->listen(WorkerQueuePaused::class, static function (WorkerQueuePaused $event): void {
            static::currentCommand()?->writeQueueStatus($event->connectionName, $event->queue, 'paused');
        });

        $events->listen(WorkerQueueResumed::class, static function (WorkerQueueResumed $event): void {
            static::currentCommand()?->writeQueueStatus($event->connectionName, $event->queue, 'resumed');
        });

        $events->listen(WorkerStopping::class, static function (WorkerStopping $event): void {
            // Graceful stopping runs outside the configured job coroutine context.
            $command = $event->workerOptions?->coroutineContext[self::CURRENT_COMMAND_CONTEXT_KEY] ?? null;

            if ($command instanceof self) {
                $command->writeStopReason($event);
            }
        });

        static::$hasRegisteredListeners = true;
    }

    /**
     * Write the status output for the queue worker for JSON or TTY.
     */
    protected function writeOutput(Job $job, string $status, ?Throwable $exception = null): void
    {
        if ($this->output->isQuiet() || $this->output->isSilent()) {
            return;
        }

        $this->outputUsingJson()
            ? $this->writeOutputAsJson($job, $status, $exception)
            : $this->writeOutputForCli($job, $status);
    }

    /**
     * Write the status output for a paused or resumed queue.
     */
    protected function writeQueueStatus(string $connection, string $queue, string $status): void
    {
        if ($this->output->isQuiet() || $this->output->isSilent()) {
            return;
        }

        if ($this->outputUsingJson()) {
            $this->output->writeln(json_encode([
                'level' => 'warning',
                'connection' => $connection,
                'queue' => $queue,
                'status' => $status,
                'timestamp' => $this->now()->format('Y-m-d\TH:i:s.uP'),
            ], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return;
        }

        $this->output->writeln(sprintf(
            '  <fg=gray>%s</> Queue <fg=blue>%s</> %s',
            $this->now()->format('Y-m-d H:i:s'),
            $queue,
            $status === 'paused'
                ? '<fg=yellow;options=bold>PAUSED</>'
                : '<fg=green;options=bold>RESUMED</>',
        ));
    }

    /**
     * Write the status output for a queue worker that is stopping.
     */
    protected function writeStopReason(WorkerStopping $event): void
    {
        if ($this->output->isQuiet() || $this->output->isSilent() || is_null($event->reason)) {
            return;
        }

        if ($this->outputUsingJson()) {
            $this->output->writeln(json_encode([
                'level' => $event->status === 0 ? 'info' : 'warning',
                'connection' => $event->connectionName,
                'queue' => $event->queue,
                'status' => 'stopped',
                'reason' => $event->reason->value,
                'exit_code' => $event->status,
                'jobs_processed' => $event->jobsProcessed,
                'memory' => is_null($event->memoryUsage) ? null : round($event->memoryUsage, 1),
                'timestamp' => $this->now()->format('Y-m-d\TH:i:s.uP'),
            ], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return;
        }

        $this->output->writeln(sprintf(
            '  <fg=gray>%s</> Worker <fg=yellow;options=bold>STOPPED</> <fg=gray>%s</>',
            $this->now()->format('Y-m-d H:i:s'),
            $event->reason->description(),
        ));
    }

    /**
     * Format the status output for the queue worker.
     */
    protected function writeOutputForCli(Job $job, string $status): void
    {
        $jobId = null;

        try {
            $jobId = $job->getJobId();
            $jobName = $job->resolveName();
        } catch (InvalidPayloadException $exception) {
            $jobName = sprintf(
                'Invalid queue job payload [%s:%s]: %s',
                $job->getConnectionName(),
                $job->getQueue(),
                $exception->getMessage(),
            );
        }

        $displayJobId = $jobId === null ? '' : (string) $jobId;
        $isVerbose = $this->output->isVerbose();

        $this->output->write(rtrim(sprintf(
            '  <fg=gray>%s</> %s %s',
            $this->now()->format('Y-m-d H:i:s'),
            $jobName,
            $isVerbose
                ? sprintf('<fg=gray>%s</> <fg=blue>%s</> <fg=blue>%s</>', $displayJobId, $job->getConnectionName(), $job->getQueue())
                : ''
        )));

        if ($status === 'starting') {
            $this->setLatestStartedAt(microtime(true));

            $dots = max(terminal()->width() - mb_strlen($jobName) - (
                $isVerbose ? mb_strlen($displayJobId) + mb_strlen($job->getConnectionName()) + mb_strlen($job->getQueue()) + 2 : 0
            ) - 33, 0);

            $this->output->write(' ' . str_repeat('<fg=gray>.</>', $dots));

            $this->output->writeln(' <fg=yellow;options=bold>RUNNING</>');

            return;
        }

        $runTime = $this->runTimeForHumans($this->getLatestStartedAt());
        $memory = $isVerbose ? round(memory_get_usage(true) / 1024 / 1024, 1) . 'MB' : '';

        [$result, $color] = match (true) {
            $status === 'reservation_lost' => ['RESERVATION LOST', 'yellow'],
            $status === 'success' && $job->isReleased() => ['RELEASED', 'yellow'],
            $status === 'success' => ['DONE', 'green'],
            $status === 'released_after_exception' => ['FAIL', 'yellow'],
            default => ['FAIL', 'red'],
        };

        $dots = max(terminal()->width() - mb_strlen($jobName) - (
            $isVerbose ? mb_strlen($displayJobId) + mb_strlen($job->getConnectionName()) + mb_strlen($job->getQueue()) + mb_strlen($memory) + 3 : 0
        ) - mb_strlen($runTime) - mb_strlen($result) - 27, 0);

        $this->output->write(' ' . str_repeat('<fg=gray>.</>', $dots));
        $this->output->write(" <fg=gray>{$runTime}" . ($memory ? " {$memory}" : '') . '</>');

        $this->output->writeln(" <fg={$color};options=bold>{$result}</>");
    }

    /**
     * Write the status output for the queue worker in JSON format.
     */
    protected function writeOutputAsJson(Job $job, string $status, ?Throwable $exception = null): void
    {
        $jobId = null;

        try {
            $jobId = $job->getJobId();
            $uuid = $job->uuid();
            $jobName = $job->resolveName();
            $attempts = $job->attempts();
        } catch (InvalidPayloadException $payloadException) {
            $uuid = null;
            $jobName = 'Invalid queue job payload';
            $attempts = null;
            $exception = $payloadException;
        }

        $log = array_filter([
            'level' => $status === 'starting' || $status === 'success' ? 'info' : 'warning',
            'id' => $jobId,
            'uuid' => $uuid,
            'connection' => $job->getConnectionName(),
            'queue' => $job->getQueue(),
            'job' => $jobName,
            'status' => $status,
            'result' => match (true) {
                $status === 'reservation_lost' => 'reservation_lost',
                $job->isDeleted() => 'deleted',
                $job->isReleased() => 'released',
                $job->hasFailed() => 'failed',
                default => '',
            },
            'attempts' => $attempts,
            'exception' => $exception ? $exception::class : '',
            'message' => $exception?->getMessage(),
            'timestamp' => $this->now()->format('Y-m-d\TH:i:s.uP'),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        if ($status === 'starting') {
            $this->setLatestStartedAt(microtime(true));
        } else {
            $log['duration'] = round(microtime(true) - $this->getLatestStartedAt(), 6);
        }

        // Exception messages may contain invalid UTF-8 or console style tags, which formatting would strip.
        $this->output->writeln(json_encode($log, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Get the current date / time.
     */
    protected function now(): CarbonImmutable
    {
        $queueTimezone = $this->config->nullableString('queue.output_timezone', null);

        if ($queueTimezone
            && $queueTimezone !== $this->config->string('app.timezone')
        ) {
            return CarbonImmutable::now()->setTimezone($queueTimezone);
        }

        return CarbonImmutable::now();
    }

    /**
     * Store a failed job event.
     */
    protected function logFailedJob(JobFailed $event): void
    {
        $this->container->make(FailedJobProviderInterface::class)
            ->log(
                $event->connectionName,
                $event->job->getQueue(),
                $event->job->getRawBody(),
                $event->exception
            );
    }

    /**
     * Get the queue name for the worker.
     */
    protected function getQueue(?string $connection): string
    {
        $queue = $this->option('queue');

        return $queue === null || $queue === ''
            ? $this->config->string("queue.connections.{$connection}.queue", 'default')
            : $queue;
    }

    /**
     * Determine if the worker should run in maintenance mode.
     */
    protected function downForMaintenance(): bool
    {
        return $this->option('force') ? false : $this->hypervel->isDownForMaintenance();
    }

    /**
     * Determine if the worker should output using JSON.
     */
    protected function outputUsingJson(): bool
    {
        if (! $this->hasOption('json')) {
            return false;
        }

        return (bool) $this->option('json');
    }

    /**
     * Get the queue work command for the current coroutine.
     */
    protected static function currentCommand(): ?self
    {
        $command = CoroutineContext::get(self::CURRENT_COMMAND_CONTEXT_KEY);

        return $command instanceof self ? $command : null;
    }

    /**
     * Get the start time for the current job output line.
     */
    protected function getLatestStartedAt(): float
    {
        $startedAt = CoroutineContext::get(self::LATEST_STARTED_AT_CONTEXT_KEY);

        return is_float($startedAt) ? $startedAt : microtime(true);
    }

    /**
     * Set the start time for the current job output line.
     */
    protected function setLatestStartedAt(float $latestStartedAt): void
    {
        CoroutineContext::set(self::LATEST_STARTED_AT_CONTEXT_KEY, $latestStartedAt);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$hasRegisteredListeners = false;
    }
}
