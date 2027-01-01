<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\DotenvManager;
use Hypervel\Watcher\RestartStrategy;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

use function basename;
use function dirname;
use function Hypervel\Support\artisan_binary;
use function Hypervel\Support\php_binary;
use function sprintf;
use function trim;
use function usleep;

class HorizonRestartStrategy implements RestartStrategy
{
    protected ?Process $horizonProcess = null;

    protected bool $stopping = false;

    public function __construct(
        protected ApplicationContract $application,
        protected OutputInterface $output,
        protected ?string $environment = null,
    ) {
    }

    /**
     * Perform the initial start of the Horizon process.
     */
    public function start(): void
    {
        $this->stopping = false;
        $environmentFile = $this->application->environmentFilePath();
        DotenvManager::reload([dirname($environmentFile)], basename($environmentFile));

        if ($this->isStopping()) {
            return;
        }

        $process = $this->horizonProcess = $this->createProcess();
        $process->start(function (string $type, string $line) {
            $this->output->write($line);
        });

        // @phpstan-ignore hypervel.rawSleep (gives the started Horizon process real time to fail)
        usleep(100_000);

        if (! $this->isStopping() && $process->isTerminated()) {
            $message = sprintf(
                'Horizon failed to start with exit code [%s].',
                $process->getExitCode() ?? 'unknown',
            );
            $errorOutput = trim($process->getErrorOutput());

            if ($errorOutput !== '') {
                $message .= ' ' . $errorOutput;
            }

            throw new RuntimeException($message);
        }
    }

    /**
     * Restart the Horizon process.
     */
    public function restart(): void
    {
        if ($this->isStopping()) {
            return;
        }

        $this->output->writeln('<info>File changed. Restarting Horizon...</info>');

        $this->stopProcess();

        if (! $this->isStopping()) {
            $this->start();
        }
    }

    /**
     * Stop the currently running Horizon process.
     */
    public function stop(): void
    {
        $this->stopping = true;
        $this->stopProcess();
    }

    /**
     * Determine whether the strategy has been stopped.
     *
     * A signal can stop the strategy while a process operation yields.
     *
     * @phpstan-impure
     */
    protected function isStopping(): bool
    {
        return $this->stopping;
    }

    /**
     * Stop the child without allowing two coroutines to wait on the same process.
     */
    protected function stopProcess(): void
    {
        $process = $this->horizonProcess;
        $this->horizonProcess = null;

        if ($process?->isRunning()) {
            $process->stop();
        }
    }

    /**
     * Create the Horizon child process.
     */
    protected function createProcess(): Process
    {
        $command = [php_binary(), artisan_binary(), 'horizon'];

        if ($this->environment !== null && $this->environment !== '') {
            $command[] = '--environment=' . $this->environment;
        }

        return (new Process($command, $this->application->projectPath()))->setTimeout(null);
    }
}
