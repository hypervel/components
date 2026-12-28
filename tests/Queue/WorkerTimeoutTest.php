<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Queue\TimeoutExceededException;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

use function json_decode;
use function mkdir;
use function touch;

#[RequiresPhpExtension('pdo_sqlite')]
class WorkerTimeoutTest extends TestCase
{
    protected string $directory;

    /**
     * Create isolated durable storage shared with the worker subprocesses.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = ParallelTesting::tempDir('WorkerTimeoutTest');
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

    #[DataProvider('timeoutModes')]
    public function testTimeoutRunsFailureHandlingBeforeTerminating(string $mode, string $cleanupOutput): void
    {
        $process = $this->runWorker($mode);

        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\n" . $cleanupOutput . "failed-start\nfailed-finished\nfailure-recorded\ntimed-out\nstopping\nkill-callback\n", $process->getOutput());

        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
        $failures = $database->query('SELECT * FROM failed_jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $failures);
        $this->assertSame('timeout-worker-job', $failures[0]['uuid']);
        $this->assertStringContainsString(TimeoutExceededException::class, $failures[0]['exception']);
    }

    /**
     * Cover blocked PHP, yielding jobs and their failure cleanup.
     */
    public static function timeoutModes(): array
    {
        return [
            'CPU-bound job' => ['blocked', ''],
            'CPU-bound job cleanup finishes before failure handling' => ['blocked-unwind', "unwind-start\nunwind-finished\n"],
            'CPU-bound job catches cancellation' => ['blocked-return', ''],
            'cleanup blocks after ordinary timeout notification' => ['cleanup-blocks', ''],
            'slow failure cleanup' => ['yielding', ''],
            'manually suspended job' => ['suspended', ''],
            'job cleanup finishes before failure handling' => ['unwind', "unwind-start\nunwind-finished\n"],
        ];
    }

    public function testTimedOutJobCanBeRetriedAfterItsReservationExpires(): void
    {
        $process = $this->runWorker('retry');
        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\ntimed-out\nstopping\nkill-callback\n", $process->getOutput());

        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $job = $database->query('SELECT attempts, reserved_at FROM jobs')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1, (int) $job['attempts']);
        $this->assertNotNull($job['reserved_at']);

        // Advance only the reservation expiry; the next process uses the real queue pop path.
        $database->exec('UPDATE jobs SET reserved_at = 0');
        $retry = $this->runWorker('finish');
        $this->assertTrue($retry->isSuccessful());
        $this->assertSame("attempt:2\nretried\nstopping\nfinished\n", $retry->getOutput());
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
    }

    #[TestWith(['allow-exec'])]
    #[TestWith(['deny-exec'])]
    public function testContainerWorkerExitsWithItsTimeoutStatus(string $mode): void
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/Fixtures/container-worker.php',
            $this->directory . '/queue.sqlite',
            'unwind-stall',
            $mode,
        ], timeout: 20);
        $process->run();

        $this->assertSame(17, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('unwind-start', $process->getOutput());
        $this->assertStringNotContainsString('unwind-finished', $process->getOutput());
        if ($mode === 'allow-exec') {
            $this->assertStringNotContainsString('shutdown callback', $process->getOutput());
        }

        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL AND attempts = 1')->fetchColumn());
    }

    public function testUnfinishedAttemptIsLeftReservedInsteadOfFailedConcurrently(): void
    {
        $process = $this->runWorker('unwind-stall');

        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\nunwind-start\ntimed-out\nstopping\nkill-callback\n", $process->getOutput());
        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $jobs = $database->query('SELECT attempts, reserved_at FROM jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $jobs);
        $this->assertSame(1, (int) $jobs[0]['attempts']);
        $this->assertNotNull($jobs[0]['reserved_at']);
    }

    public function testAttemptBlockingTheLoopForATimedOutNeighborIsLeftReserved(): void
    {
        $process = $this->runWorker('blocked-neighbor');

        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\nattempt:1\nfailed-start\nfailed-finished\nfailure-recorded\ntimed-out\nstopping\nkill-callback\n", $process->getOutput());
        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(['timeout-worker-job'], $database->query('SELECT uuid FROM failed_jobs')->fetchAll(PDO::FETCH_COLUMN));
        $jobs = $database->query('SELECT payload, attempts, reserved_at FROM jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $jobs);
        $this->assertSame('neighbor-job', json_decode($jobs[0]['payload'], true)['uuid']);
        $this->assertSame(1, (int) $jobs[0]['attempts']);
        $this->assertNotNull($jobs[0]['reserved_at']);
    }

    public function testWorkerTerminatesWhenAnotherAttemptBlocksTheLoopDuringRecovery(): void
    {
        $process = $this->runWorker('blocked-pair');

        // The timed-out attempt blocks the loop as soon as recovery interrupts its neighbor.
        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\nattempt:1\n", $process->getOutput());
        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL AND attempts = 1')->fetchColumn());
    }

    public function testWorkerTerminatesWhenACoroutineStartedByAJobBlocksTheLoop(): void
    {
        $process = $this->runWorker('blocked-child');

        // Only the job's own coroutine can be canceled, so the worker ends the process instead.
        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\n", $process->getOutput());
        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $jobs = $database->query('SELECT attempts, reserved_at FROM jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $jobs);
        $this->assertSame(1, (int) $jobs[0]['attempts']);
        $this->assertNotNull($jobs[0]['reserved_at']);
    }

    #[TestWith(['processed-blocks', 'processed'])]
    #[TestWith(['failed-blocks', 'failed-start'])]
    public function testBlockingAfterTheJobBodyStopsTheWorkerBeforeItReservesAnotherJob(string $mode, string $lastJobEvent): void
    {
        $process = $this->runWorker($mode);

        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\n{$lastJobEvent}\ntimed-out\nstopping\nkill-callback\n", $process->getOutput());

        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $jobs = $database->query('SELECT payload, attempts, reserved_at FROM jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $jobs);
        $this->assertSame('neighbor-job', json_decode($jobs[0]['payload'], true)['uuid']);
        $this->assertSame(0, (int) $jobs[0]['attempts']);
        $this->assertNull($jobs[0]['reserved_at']);
    }

    public function testYieldingFailureHandlingCannotOutliveBlockedLoopRecovery(): void
    {
        $process = $this->runWorker('blocked-slow-failure');

        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\nfailed-start\n", $process->getOutput());
    }

    public function testWorkerTerminatesWhenTimeoutHandlingBlocksTheLoop(): void
    {
        $process = $this->runWorker('blocked-cleanup');

        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\nfailed-start\nfailed-finished\nfailure-recorded\ntimed-out\n", $process->getOutput());
    }

    #[TestWith(['command-yields'])]
    #[TestWith(['command-blocks'])]
    public function testReturningAfterTimeoutInterruptionFailsTheCommandWithoutAdvancingItsChain(string $mode): void
    {
        $process = $this->runWorker($mode);
        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("caught\nfailure-recorded\ntimed-out\nstopping\nkill-callback\n", $process->getOutput());

        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
        $failures = $database->query('SELECT uuid, exception FROM failed_jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $failures);
        $this->assertSame('timeout-worker-job', $failures[0]['uuid']);
        $this->assertStringContainsString(TimeoutExceededException::class, $failures[0]['exception']);
    }

    public function testReturningAfterNonKillingTimeoutRetriesTheCommandWithoutAdvancingItsChain(): void
    {
        $process = $this->runWorker('command-retries');
        $this->assertTrue($process->isSuccessful());
        $this->assertSame("caught\ntimed-out\nreported-timeout\nstopping\nfinished\n", $process->getOutput());

        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $jobs = $database->query('SELECT payload, attempts, reserved_at FROM jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $jobs);
        $this->assertSame('timeout-worker-job', json_decode($jobs[0]['payload'], true)['uuid']);
        $this->assertSame(1, (int) $jobs[0]['attempts']);
        $this->assertNull($jobs[0]['reserved_at']);
    }

    #[TestWith(['command-deletes', "caught\n"], 'explicit deletion during cancellation')]
    #[TestWith(['command-finishes', ''], 'completion during notification before cancellation')]
    public function testCompletedCommandStillAdvancesItsChain(string $mode, string $cleanupOutput): void
    {
        $process = $this->runWorker($mode);
        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame($cleanupOutput . "timed-out\nstopping\nkill-callback\n", $process->getOutput());

        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $payloads = $database->query('SELECT payload FROM jobs')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $payloads);
        $this->assertSame('TimeoutWorkerCommand', json_decode($payloads[0], true)['data']['commandName']);
    }

    #[TestWith(['released-timeout'])]
    #[TestWith(['catch-release'])]
    #[TestWith(['blocked-command'])]
    public function testReleasedAttemptIsNotFailedByTimeoutHandling(string $mode): void
    {
        $process = $this->runWorker($mode);

        $this->assertSame(SIGKILL, $process->getTermSignal());
        $this->assertSame("attempt:1\nreleased\ntimed-out\nstopping\nkill-callback\n", $process->getOutput());
        $database = new PDO('sqlite:' . $this->directory . '/queue.sqlite');
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn());
        $jobs = $database->query('SELECT attempts, reserved_at FROM jobs')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $jobs);
        $this->assertSame(1, (int) $jobs[0]['attempts']);
        $this->assertNull($jobs[0]['reserved_at']);
    }

    /**
     * Run real worker signals in a child with an independent outer time limit.
     */
    protected function runWorker(string $mode): Process
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/Fixtures/timeout-worker.php',
            $this->directory . '/queue.sqlite',
            $mode,
        ], timeout: 20);

        try {
            $process->run();
        } catch (ProcessSignaledException) {
            // Expected worker termination is asserted by the caller.
        } finally {
            $process->stop(0, SIGKILL);
        }

        $this->assertSame('', $process->getErrorOutput());

        return $process;
    }
}
