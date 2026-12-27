<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Process\Process;

use function hrtime;
use function mkdir;
use function sprintf;
use function str_contains;
use function touch;
use function trim;
use function usleep;

#[RequiresPhpExtension('pdo_sqlite')]
class WorkerSignalTest extends TestCase
{
    protected string $directory;

    /**
     * Create isolated durable storage shared with the worker subprocesses.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = ParallelTesting::tempDir('WorkerSignalTest');
        (new Filesystem)->deleteDirectory($this->directory);
        mkdir($this->directory, 0777, true);
        touch($this->directory . '/queue.sqlite');
    }

    /**
     * Remove the worker's durable storage.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function testTerminationSignalLetsTheRunningJobFinishBeforeStopping(): void
    {
        $process = $this->startWorker('first');

        try {
            $this->waitForOutput($process, "started:first\n");
            $process->signal(SIGTERM);
            $process->wait();
        } finally {
            $process->stop(0, SIGKILL);
        }

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(0, $process->getExitCode());
        $this->assertSame(
            "starting\nstarted:first\ninterrupted:" . SIGTERM . "\nfinished:first\nstopping\nstopped:0\n",
            $process->getOutput(),
        );
        $this->assertSame(0, $this->remainingJobs());
    }

    public function testPauseSignalHoldsTheNextJobUntilTheContinueSignal(): void
    {
        $process = $this->startWorker('first,second');

        try {
            $this->waitForOutput($process, "started:first\n");
            $process->signal(SIGUSR2);
            $this->waitForOutput($process, "finished:first\n");

            // The worker polls every 10 ms, so an unpaused worker would have reserved the next job by now.
            usleep(100_000);
            $this->assertSame("starting\nstarted:first\npausing\nfinished:first\n", $process->getOutput());

            $process->signal(SIGCONT);
            $this->waitForOutput($process, "finished:second\n");
            $process->signal(SIGTERM);
            $process->wait();
        } finally {
            $process->stop(0, SIGKILL);
        }

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(0, $process->getExitCode());
        $this->assertSame(
            "starting\nstarted:first\npausing\nfinished:first\nresuming\nstarted:second\nfinished:second\ninterrupted:" . SIGTERM . "\nstopping\nstopped:0\n",
            $process->getOutput(),
        );
        $this->assertSame(0, $this->remainingJobs());
    }

    /**
     * Start a real worker in a child so signals reach it through the operating system.
     */
    protected function startWorker(string $jobs): Process
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/Fixtures/signal-worker.php',
            $this->directory . '/queue.sqlite',
            $jobs,
        ], timeout: 20);

        $process->start();

        return $process;
    }

    /**
     * Wait until the worker has written the given output.
     */
    protected function waitForOutput(Process $process, string $expected): void
    {
        $deadline = hrtime(true) + 10_000_000_000;

        while (! str_contains($process->getOutput(), $expected)) {
            if (! $process->isRunning() || hrtime(true) > $deadline) {
                $this->fail(sprintf(
                    "The worker did not write [%s].\nOutput: %s\nErrors: %s",
                    trim($expected),
                    $process->getOutput(),
                    $process->getErrorOutput(),
                ));
            }

            usleep(1000);
        }
    }

    /**
     * Count the jobs the worker left in the queue.
     */
    protected function remainingJobs(): int
    {
        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');

        return (int) $database->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    }
}
