<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Closure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Sleep;
use Hypervel\Support\Traits\GuardsProcessOutput;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_merge;
use function call_user_func;
use function Hypervel\Support\artisan_binary;
use function Hypervel\Support\php_binary;
use function implode;
use function is_array;
use function is_null;
use function memory_get_usage;

class Listener
{
    use GuardsProcessOutput;

    /**
     * The environment the workers should run under.
     */
    protected string $environment;

    /**
     * The amount of seconds to wait before polling the queue.
     */
    protected int $sleep = 3;

    /**
     * The number of times to try a job before logging it failed.
     */
    protected int $maxTries = 0;

    /**
     * The output handler callback.
     */
    protected ?Closure $outputHandler = null;

    /**
     * Create a new queue listener.
     */
    public function __construct(
        protected string $commandPath
    ) {
    }

    /**
     * Get the PHP binary.
     */
    protected function phpBinary(): string
    {
        return php_binary();
    }

    /**
     * Get the Artisan binary.
     */
    protected function artisanBinary(): string
    {
        return artisan_binary();
    }

    /**
     * Listen to the given queue connection.
     */
    public function listen(?string $connection, string $queue, ListenerOptions $options): void
    {
        $process = $this->makeProcess($connection, $queue, $options);

        while (true) { // @phpstan-ignore while.alwaysTrue (intentional infinite loop)
            $this->runProcess($process, $options->memory);

            if ($options->rest > 0) {
                Sleep::usleep((int) ($options->rest * 1_000_000));
            }
        }
    }

    /**
     * Create a new Symfony process for the worker.
     */
    public function makeProcess(?string $connection, string $queue, ListenerOptions $options): Process
    {
        $command = $this->createCommand(
            $connection,
            $queue,
            $options
        );

        // If the environment is set, we will append it to the command array so the
        // workers will run under the specified environment. Otherwise, they will
        // just run under the production environment which is not always right.
        if (isset($options->environment)) {
            $command = $this->addEnvironment($command, $options);
        }

        return new Process(
            $command,
            $this->commandPath,
            null,
            null,
            $options->timeout
        );
    }

    /**
     * Add the environment option to the given command.
     *
     * @param array<int, string> $command
     * @return list<string>
     */
    protected function addEnvironment(array $command, ListenerOptions $options): array
    {
        return array_merge($command, ["--env={$options->environment}"]);
    }

    /**
     * Create the command with the listener options.
     *
     * @return array<int, string>
     */
    protected function createCommand(?string $connection, string $queue, ListenerOptions $options): array
    {
        return array_filter([
            $this->phpBinary(),
            $this->artisanBinary(),
            'queue:work',
            $connection,
            '--once',
            "--name={$options->name}",
            "--queue={$queue}",
            '--backoff=' . (is_array($options->backoff) ? implode(',', $options->backoff) : $options->backoff),
            "--memory={$options->memory}",
            "--sleep={$options->sleep}",
            "--tries={$options->maxTries}",
            $options->force ? '--force' : null,
        ], function ($value) {
            return ! is_null($value);
        });
    }

    /**
     * Run the given process.
     */
    public function runProcess(Process $process, float|string $memory): void
    {
        $process->run($this->guardProcessOutput($process, function ($type, $line) {
            $this->handleWorkerOutput($type, $line);
        }));

        // Once we have run the job we'll go check if the memory limit has been exceeded
        // for the script. If it has, we will kill this script so the process manager
        // will restart this with a clean slate of memory automatically on exiting.
        if ($this->memoryExceeded($memory)) {
            $this->stop();
        }
    }

    /**
     * Handle output from the worker process.
     */
    protected function handleWorkerOutput(string $type, string $line): void
    {
        if (isset($this->outputHandler)) {
            call_user_func($this->outputHandler, $type, $line);
        }
    }

    /**
     * Determine if the memory limit has been exceeded.
     */
    public function memoryExceeded(float|string $memoryLimit): bool
    {
        return (memory_get_usage(true) / 1024 / 1024) >= MemoryLimit::toMegabytes($memoryLimit);
    }

    /**
     * Stop listening and bail out of the script.
     *
     * @return never
     */
    public function stop()
    {
        exit;
    }

    /**
     * Set the output handler callback.
     *
     * The callback persists on the singleton listener for the command
     * lifetime and handles every subsequent worker output line.
     */
    #[BootOnly(whenShared: true)]
    public function setOutputHandler(Closure $outputHandler): void
    {
        $this->outputHandler = $outputHandler;
    }
}
