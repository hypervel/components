<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\SkipIfBatchCancelledTest;

use Hypervel\Bus\Batchable;
use Hypervel\Bus\Dispatcher;
use Hypervel\Bus\Queueable;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Queue\Middleware\SkipIfBatchCancelled;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testbench\TestCase;

use function serialize;

class SkipIfBatchCancelledTest extends TestCase
{
    public function testJobsAreSkippedOnceBatchIsCancelled(): void
    {
        [$beforeCancelled] = (new SkipCancelledBatchableTestJob)->withFakeBatch();
        [$afterCancelled] = (new SkipCancelledBatchableTestJob)->withFakeBatch(
            cancelledAt: CarbonImmutable::now()
        );

        $this->assertJobRanSuccessfully($beforeCancelled);
        $this->assertJobWasSkipped($afterCancelled);
    }

    /**
     * Assert the job runs.
     */
    protected function assertJobRanSuccessfully(SkipCancelledBatchableTestJob $class): void
    {
        $this->assertJobHandled($class, true);
    }

    /**
     * Assert the job is skipped.
     */
    protected function assertJobWasSkipped(SkipCancelledBatchableTestJob $class): void
    {
        $this->assertJobHandled($class, false);
    }

    /**
     * Assert whether the job is handled.
     */
    protected function assertJobHandled(SkipCancelledBatchableTestJob $class, bool $expectedHandledValue): void
    {
        $class::$handled = false;
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = new FakeJob(['uuid' => 'simple-test-uuid']);
        $instance->call($job, ['command' => serialize($class)]);

        $this->assertTrue($job->isDeleted());
        $this->assertFalse($job->isReleased());
        $this->assertSame($expectedHandledValue, $class::$handled);
    }
}

class SkipCancelledBatchableTestJob
{
    use Batchable;
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
        static::$handled = true;
    }

    /**
     * Get the job middleware.
     */
    public function middleware(): array
    {
        return [new SkipIfBatchCancelled];
    }
}
