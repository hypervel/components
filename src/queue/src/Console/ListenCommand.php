<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Queue\Listener;
use Hypervel\Queue\ListenerOptions;
use Hypervel\Support\Stringable;

use function explode;
use function sprintf;

class ListenCommand extends Command
{
    /**
     * The console command name.
     */
    protected ?string $signature = 'queue:listen
                            {connection? : The name of connection}
                            {--name=default : The name of the worker}
                            {--backoff=0 : The number of seconds to wait before retrying a job that encountered an uncaught exception}
                            {--force : Force the worker to run even in maintenance mode}
                            {--memory=128 : The memory limit in megabytes, or as a percentage of the PHP memory limit}
                            {--queue= : The queue to listen on}
                            {--sleep=3 : The number of seconds to sleep when no job is available}
                            {--rest=0 : The number of seconds to rest between jobs}
                            {--timeout=60 : The number of seconds a child process can run}
                            {--tries=1 : The number of times to attempt a job before logging it failed}';

    /**
     * The console command description.
     */
    protected string $description = 'Listen to a given queue';

    /**
     * Create a new queue listen command.
     */
    public function __construct(
        protected Repository $config,
        protected Listener $listener
    ) {
        parent::__construct();

        $this->setOutputHandler($this->listener = $listener);
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        // We need to get the right queue for the connection which is set in the queue
        // configuration file for the application. We will pull it based on the set
        // connection being run for the queue operation currently being executed.
        $queue = $this->getQueue(
            $connection = $this->input->getArgument('connection')
        );

        $this->components->info(sprintf('Processing jobs from the [%s] %s.', $queue, (new Stringable('queue'))->plural(explode(',', $queue))));

        $this->listener->listen(
            $connection,
            $queue,
            $this->gatherOptions()
        );
    }

    /**
     * Get the name of the queue connection to listen on.
     */
    protected function getQueue(?string $connection): string
    {
        $connection = $connection === null || $connection === ''
            ? $this->config->string('queue.default')
            : $connection;

        $queue = $this->input->getOption('queue');

        return $queue === null || $queue === ''
            ? $this->config->string("queue.connections.{$connection}.queue", 'default')
            : $queue;
    }

    /**
     * Get the listener options for the command.
     */
    protected function gatherOptions(): ListenerOptions
    {
        return new ListenerOptions(
            // @phpstan-ignore argument.type (a name option without a value fails on the parameter type)
            name: $this->option('name'),
            environment: $this->option('env'),
            backoff: (string) $this->option('backoff'),
            memory: (string) $this->option('memory'),
            timeout: (int) $this->option('timeout'),
            sleep: (float) $this->option('sleep'),
            maxTries: (int) $this->option('tries'),
            force: (bool) $this->option('force'),
            rest: (float) $this->option('rest')
        );
    }

    /**
     * Set the options on the queue listener.
     */
    protected function setOutputHandler(Listener $listener): void
    {
        $listener->setOutputHandler(function ($type, $line) {
            $this->output->write($line);
        });
    }
}
