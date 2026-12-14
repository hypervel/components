<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Console\OutputStyle;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Queue\Console\WorkCommand;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Queue\WorkerStopReason;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Queue;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function explode;
use function implode;
use function json_decode;
use function trim;

class WorkCommandTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Configure the command's application environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $config = $app->make('config');
        $config->set('queue.default', 'sync');
        $config->set('cache.default', 'array');
    }

    #[DataProvider('jobOutputProvider')]
    public function testJobOutputIncludesVerboseDetailsOnlyWhenRequested(bool $verbose, int|string|null $jobId): void
    {
        $job = Double::for(Job::class)->strict();
        $job->allows('getJobId')->returns($jobId);
        $job->allows('resolveName')->returns('App\Jobs\SendInvoice');
        $job->allows('getConnectionName')->returns('redis');
        $job->allows('getQueue')->returns('invoices');
        $job->allows('isReleased')->returns(false);

        $command = new WorkCommandOutputStub(
            $this->app,
            $this->app->make('config'),
            Double::for(Worker::class)->strict(),
            $this->app->make('cache'),
        );
        $output = new BufferedOutput($verbose ? OutputInterface::VERBOSITY_VERBOSE : OutputInterface::VERBOSITY_NORMAL);
        $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
        $command->writeJobOutput($job, 'starting');
        $command->writeJobOutput($job, 'success');
        $lines = explode("\n", trim($output->fetch()));

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('App\Jobs\SendInvoice', $lines[0]);
        $this->assertStringEndsWith('RUNNING', $lines[0]);
        $this->assertStringEndsWith('DONE', $lines[1]);

        if ($verbose) {
            $this->assertStringContainsString("{$jobId} redis invoices", $lines[0]);
            $this->assertStringContainsString("{$jobId} redis invoices", $lines[1]);
            $this->assertStringNotContainsString('MB', $lines[0]);
            $this->assertMatchesRegularExpression('/ [0-9]+(?:\.[0-9]+)?MB DONE$/', $lines[1]);
        } else {
            $this->assertStringNotContainsString('redis invoices', implode("\n", $lines));
            $this->assertStringNotContainsString('MB', $lines[1]);
        }
    }

    /**
     * Provide supported job identifiers and output verbosity.
     */
    public static function jobOutputProvider(): array
    {
        return [
            'normal' => [false, 'job-123'],
            'verbose string ID' => [true, 'job-123'],
            'verbose integer ID' => [true, 123],
            'verbose missing ID' => [true, null],
        ];
    }

    public function testFractionalSleepAndRestSecondsAreKept(): void
    {
        $command = new WorkCommandOutputStub(
            $this->app,
            $this->app->make('config'),
            Double::for(Worker::class)->strict(),
            $this->app->make('cache'),
        );
        $command->setInput(new ArrayInput(['--sleep' => '0.5', '--rest' => '0.25'], $command->getDefinition()));

        $options = $command->workerOptions();

        $this->assertSame(0.5, $options->sleep);
        $this->assertSame(0.25, $options->rest);
    }

    public function testPercentageMemoryLimitIsKept(): void
    {
        $command = new WorkCommandOutputStub(
            $this->app,
            $this->app->make('config'),
            Double::for(Worker::class)->strict(),
            $this->app->make('cache'),
        );
        $command->setInput(new ArrayInput(['--memory' => '50%'], $command->getDefinition()));

        $this->assertSame('50%', $command->workerOptions()->memory);
    }

    #[TestWith(['3', 3])]
    #[TestWith(['1,5,10', [1, 5, 10]])]
    #[TestWith(['3', 5, '5'])]
    #[TestWith(['1,5,10', [1, 5, 10], '2'])]
    public function testBackoffOptionIsConvertedToDelays(string $option, array|int $backoff, string $delay = '0'): void
    {
        $command = new WorkCommandOutputStub(
            $this->app,
            $this->app->make('config'),
            Double::for(Worker::class)->strict(),
            $this->app->make('cache'),
        );
        $command->setInput(new ArrayInput(['--backoff' => $option, '--delay' => $delay], $command->getDefinition()));

        $this->assertSame($backoff, $command->workerOptions()->backoff);
    }

    #[DataProvider('queueStatusOutputProvider')]
    public function testQueueStatusOutputUsesTheCurrentCommand(bool $json, bool $decorated, string $queue): void
    {
        $this->travelTo(CarbonImmutable::create(2023, 1, 18, 10, 10, 11));
        $arguments = ['--once' => true, '--sleep' => 0, '--json' => $json, '--queue' => $queue];

        Queue::pause($queue, 'sync');
        $firstOutput = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
        $this->assertSame(0, Artisan::call('queue:work', $arguments, $firstOutput));

        if ($json) {
            $this->assertSame([
                'level' => 'warning',
                'connection' => 'sync',
                'queue' => $queue,
                'status' => 'paused',
                'timestamp' => '2023-01-18T10:10:11.000000+00:00',
            ], json_decode($firstOutput->fetch(), true, 512, JSON_THROW_ON_ERROR));
        } else {
            $this->assertSame("  2023-01-18 10:10:11 Queue {$queue} PAUSED\n", $firstOutput->fetch());
        }

        Queue::resume($queue, 'sync');
        $secondOutput = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
        $this->assertSame(0, Artisan::call('queue:work', $arguments, $secondOutput));

        $this->assertSame('', $firstOutput->fetch());

        if ($json) {
            $this->assertSame([
                'level' => 'warning',
                'connection' => 'sync',
                'queue' => $queue,
                'status' => 'resumed',
                'timestamp' => '2023-01-18T10:10:11.000000+00:00',
            ], json_decode($secondOutput->fetch(), true, 512, JSON_THROW_ON_ERROR));
        } else {
            $this->assertSame("  2023-01-18 10:10:11 Queue {$queue} RESUMED\n", $secondOutput->fetch());
        }
    }

    /**
     * Provide the queue status output formats.
     */
    public static function queueStatusOutputProvider(): array
    {
        return [
            'CLI' => [false, false, 'default'],
            'JSON' => [true, false, 'default'],
            'JSON literal text' => [true, false, '<info>Queue\name</info> \<error>literal</error>'],
            'JSON decorated literal text' => [true, true, '<info>Queue\name</info> \<error>literal</error>'],
        ];
    }

    #[DataProvider('suppressedQueueStatusOutputProvider')]
    public function testQueueStatusOutputIsSuppressed(string $option): void
    {
        $output = new BufferedOutput;
        $arguments = ['--once' => true, '--sleep' => 0, '--json' => true, $option => true];

        Queue::pause('default', 'sync');
        $this->assertSame(0, Artisan::call('queue:work', $arguments, $output));

        Queue::resume('default', 'sync');
        $this->assertSame(0, Artisan::call('queue:work', $arguments, $output));

        $this->assertSame('', $output->fetch());
    }

    /**
     * Provide verbosity options that suppress queue status output.
     */
    public static function suppressedQueueStatusOutputProvider(): array
    {
        return [
            'quiet' => ['--quiet'],
            'silent' => ['--silent'],
        ];
    }

    public function testStopOutputUsesTheCurrentCommand(): void
    {
        $this->travelTo(CarbonImmutable::create(2023, 1, 18, 10, 10, 11));

        $firstOutput = new BufferedOutput;
        $this->runWorkerCommand(new WorkerStopping(reason: WorkerStopReason::QueueEmpty), $firstOutput);

        $this->assertSame("  2023-01-18 10:10:11 Worker STOPPED Queue empty\n", $firstOutput->fetch());

        $secondOutput = new BufferedOutput;
        $this->runWorkerCommand(new WorkerStopping(
            status: Worker::EXIT_MEMORY_LIMIT,
            reason: WorkerStopReason::MaxMemoryExceeded,
            jobsProcessed: 0,
            memoryUsage: 64.25,
        ), $secondOutput, ['--json' => true]);

        $this->assertSame('', $firstOutput->fetch());
        $this->assertSame([
            'level' => 'warning',
            'connection' => null,
            'queue' => null,
            'status' => 'stopped',
            'reason' => 'memory',
            'exit_code' => 12,
            'jobs_processed' => 0,
            'memory' => 64.3,
            'timestamp' => '2023-01-18T10:10:11.000000+00:00',
        ], json_decode($secondOutput->fetch(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testStopOutputPreservesMissingMetrics(): void
    {
        $this->travelTo(CarbonImmutable::create(2023, 1, 18, 10, 10, 11));

        $output = new BufferedOutput;
        $this->runWorkerCommand(new WorkerStopping(reason: WorkerStopReason::QueueEmpty), $output, ['--json' => true]);

        $this->assertSame([
            'level' => 'info',
            'connection' => null,
            'queue' => null,
            'status' => 'stopped',
            'reason' => 'empty',
            'exit_code' => 0,
            'jobs_processed' => null,
            'memory' => null,
            'timestamp' => '2023-01-18T10:10:11.000000+00:00',
        ], json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('suppressedStopOutputProvider')]
    public function testStopOutputIsSuppressed(int $verbosity, ?WorkerStopReason $reason): void
    {
        $output = new BufferedOutput($verbosity);
        $this->runWorkerCommand(new WorkerStopping(reason: $reason), $output, ['--json' => true]);

        $this->assertSame('', $output->fetch());
    }

    /**
     * Provide stop events that should not produce output.
     */
    public static function suppressedStopOutputProvider(): array
    {
        return [
            'quiet' => [OutputInterface::VERBOSITY_QUIET, WorkerStopReason::QueueEmpty],
            'silent' => [OutputInterface::VERBOSITY_SILENT, WorkerStopReason::QueueEmpty],
            'no reason' => [OutputInterface::VERBOSITY_NORMAL, null],
        ];
    }

    public function testStopEventsWithoutCommandOptionsDoNotWriteOutput(): void
    {
        $output = new BufferedOutput;
        $this->runWorkerCommand(new WorkerStopping(reason: WorkerStopReason::QueueEmpty), $output, ['--json' => true]);
        $output->fetch();

        $this->app->make('events')->dispatch(new WorkerStopping(reason: WorkerStopReason::QueueEmpty));

        $this->assertSame('', $output->fetch());
    }

    /**
     * Run a distinct command instance that dispatches the given stop event.
     *
     * @param array<string, bool> $arguments
     */
    private function runWorkerCommand(WorkerStopping $event, BufferedOutput $output, array $arguments = []): void
    {
        $worker = Double::for(Worker::class)->strict();
        $worker->expects('setName')->with('default');
        $worker->expects('setCache')->with(Argument::type(Repository::class));
        $worker->expects('daemon')
            ->with('sync', 'default', Argument::type(WorkerOptions::class))
            ->resolves(function (string $connection, string $queue, WorkerOptions $options) use ($event): int {
                $event->workerOptions = $options;
                $this->app->make('events')->dispatch($event);

                return $event->status;
            });

        $command = new WorkCommand(
            $this->app,
            $this->app->make('config'),
            $worker,
            $this->app->make('cache'),
        );
        $command->setHypervel($this->app);
        $command->run(new ArrayInput($arguments), $output);
    }
}

class WorkCommandOutputStub extends WorkCommand
{
    /**
     * Expose job output without starting a queue worker.
     */
    public function writeJobOutput(Job $job, string $status): void
    {
        $this->writeOutputForCli($job, $status);
    }

    /**
     * Expose the worker options the command gathers from its input.
     */
    public function workerOptions(): WorkerOptions
    {
        return $this->gatherWorkerOptions();
    }
}
