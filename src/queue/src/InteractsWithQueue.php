<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Queue\Job as JobContract;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Support\InteractsWithTime;
use PHPUnit\Framework\Assert as PHPUnit;
use RuntimeException;
use Throwable;

use function class_exists;
use function end;
use function explode;
use function get_debug_type;
use function is_a;
use function is_array;
use function is_null;
use function is_string;

trait InteractsWithQueue
{
    use InteractsWithTime;

    /**
     * The underlying queue job instance.
     */
    public ?JobContract $job = null;

    /**
     * Get the number of times the job has been attempted.
     */
    public function attempts(): int
    {
        return $this->job ? $this->job->attempts() : 1;
    }

    /**
     * Delete the job from the queue.
     */
    public function delete(): void
    {
        if ($this->job) {
            $this->job->delete();
        }
    }

    /**
     * Fail the job from the queue.
     */
    public function fail(string|Throwable|null $exception = null): void
    {
        if (is_string($exception)) {
            $exception = new ManuallyFailedException($exception);
        }

        if ($this->job) {
            $this->job->fail($exception);
        }
    }

    /**
     * Release the job back into the queue after (n) seconds.
     */
    public function release(DateInterval|DateTimeInterface|int $delay = 0): void
    {
        $delay = $this->secondsUntil($delay);

        if ($this->job) {
            $this->job->release($delay);
        }
    }

    /**
     * Release the job back into the queue using its backoff for the current attempt.
     */
    public function releaseUsingBackoff(): void
    {
        if (! $this->job) {
            return;
        }

        $backoff = $this->job->backoff();

        if (is_null($backoff)) {
            $this->release();

            return;
        }

        $backoff = is_array($backoff) ? $backoff : explode(',', (string) $backoff);

        $this->release((int) ($backoff[$this->attempts() - 1] ?? end($backoff)));
    }

    /**
     * Indicate that queue interactions like fail, delete, and release should be faked.
     *
     * @return $this
     */
    public function withFakeQueueInteractions(): static
    {
        $this->job = new FakeJob;

        return $this;
    }

    /**
     * Assert that the job was deleted from the queue.
     *
     * @return $this
     */
    public function assertDeleted(): static
    {
        $job = $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertTrue(
            $job->isDeleted(),
            'Job was expected to be deleted, but was not.'
        );

        return $this;
    }

    /**
     * Assert that the job was not deleted from the queue.
     *
     * @return $this
     */
    public function assertNotDeleted(): static
    {
        $job = $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertFalse(
            $job->isDeleted(),
            'Job was unexpectedly deleted.'
        );

        return $this;
    }

    /**
     * Assert that the job was manually failed.
     *
     * @return $this
     */
    public function assertFailed(): static
    {
        $job = $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertTrue(
            $job->hasFailed(),
            'Job was expected to be manually failed, but was not.'
        );

        return $this;
    }

    /**
     * Assert that the job was manually failed with a specific exception.
     *
     * @return $this
     */
    public function assertFailedWith(string|Throwable $exception): static
    {
        $this->assertFailed();
        $job = $this->ensureQueueInteractionsHaveBeenFaked();

        if (is_string($exception) && class_exists($exception) && is_a($exception, Throwable::class, true)) {
            PHPUnit::assertInstanceOf(
                $exception,
                $job->failedWith,
                'Expected job to be manually failed with [' . $exception . '] but job failed with [' . get_debug_type($job->failedWith) . '].'
            );

            return $this;
        }

        if (is_string($exception)) {
            $exception = new ManuallyFailedException($exception);
        }

        PHPUnit::assertInstanceOf(
            $exception::class,
            $job->failedWith,
            'Expected job to be manually failed with [' . $exception::class . '] but job failed with [' . get_debug_type($job->failedWith) . '].'
        );

        PHPUnit::assertEquals(
            $exception->getCode(),
            $job->failedWith->getCode(),
            'Expected exception code [' . $exception->getCode() . '] but job failed with exception code [' . $job->failedWith->getCode() . '].'
        );

        PHPUnit::assertEquals(
            $exception->getMessage(),
            $job->failedWith->getMessage(),
            'Expected exception message [' . $exception->getMessage() . '] but job failed with exception message [' . $job->failedWith->getMessage() . '].'
        );

        return $this;
    }

    /**
     * Assert that the job was not manually failed.
     *
     * @return $this
     */
    public function assertNotFailed(): static
    {
        $job = $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertFalse(
            $job->hasFailed(),
            'Job was unexpectedly failed manually.'
        );

        return $this;
    }

    /**
     * Assert that the job was released back onto the queue.
     *
     * @return $this
     */
    public function assertReleased(DateInterval|DateTimeInterface|int|null $delay = null): static
    {
        $job = $this->ensureQueueInteractionsHaveBeenFaked();

        $delay = $delay === null ? null : $this->secondsUntil($delay);

        PHPUnit::assertTrue(
            $job->isReleased(),
            'Job was expected to be released, but was not.'
        );

        if (! is_null($delay)) {
            // A fake job released directly can hold a date or interval instead of seconds.
            $actual = $this->secondsUntil($job->releaseDelay);

            PHPUnit::assertSame(
                $delay,
                $actual,
                "Expected job to be released with delay of [{$delay}] seconds, but was released with delay of [{$actual}] seconds."
            );
        }

        return $this;
    }

    /**
     * Assert that the job was not released back onto the queue.
     *
     * @return $this
     */
    public function assertNotReleased(): static
    {
        $job = $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertFalse(
            $job->isReleased(),
            'Job was unexpectedly released.'
        );

        return $this;
    }

    /**
     * Get the fake job, ensuring that queue interactions have been faked.
     *
     * @throws RuntimeException
     */
    private function ensureQueueInteractionsHaveBeenFaked(): FakeJob
    {
        if (! $this->job instanceof FakeJob) {
            throw new RuntimeException('Queue interactions have not been faked.');
        }

        return $this->job;
    }

    /**
     * Set the base queue job instance.
     *
     * @return $this
     */
    public function setJob(JobContract $job): static
    {
        $this->job = $job;

        return $this;
    }
}
