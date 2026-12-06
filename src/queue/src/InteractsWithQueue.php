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
use function get_class;
use function is_array;
use function is_null;
use function is_string;
use function method_exists;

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

        $backoff = method_exists($this->job, 'backoff') ? $this->job->backoff() : null;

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
        $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertTrue(
            $this->job->isDeleted(),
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
        $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertFalse(
            $this->job->isDeleted(),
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
        $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertTrue(
            $this->job->hasFailed(),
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

        if (is_string($exception) && class_exists($exception)) {
            PHPUnit::assertInstanceOf(
                $exception,
                $this->job->failedWith, // @phpstan-ignore property.notFound (FakeJob test-double property)
                'Expected job to be manually failed with [' . $exception . '] but job failed with [' . get_class($this->job->failedWith) . '].' // @phpstan-ignore property.notFound (FakeJob test-double property)
            );

            return $this;
        }

        if (is_string($exception)) {
            $exception = new ManuallyFailedException($exception);
        }

        PHPUnit::assertInstanceOf(
            get_class($exception),
            $this->job->failedWith, // @phpstan-ignore property.notFound (FakeJob test-double property)
            'Expected job to be manually failed with [' . get_class($exception) . '] but job failed with [' . get_class($this->job->failedWith) . '].' // @phpstan-ignore property.notFound (FakeJob test-double property)
        );

        PHPUnit::assertEquals(
            $exception->getCode(),
            $this->job->failedWith->getCode(),
            'Expected exception code [' . $exception->getCode() . '] but job failed with exception code [' . $this->job->failedWith->getCode() . '].'
        );

        PHPUnit::assertEquals(
            $exception->getMessage(),
            $this->job->failedWith->getMessage(),
            'Expected exception message [' . $exception->getMessage() . '] but job failed with exception message [' . $this->job->failedWith->getMessage() . '].'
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
        $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertFalse(
            $this->job->hasFailed(),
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
        $this->ensureQueueInteractionsHaveBeenFaked();

        $delay = $delay === null ? null : $this->secondsUntil($delay);

        PHPUnit::assertTrue(
            $this->job->isReleased(),
            'Job was expected to be released, but was not.'
        );

        if (! is_null($delay)) {
            // A fake job released directly can hold a date or interval instead of seconds.
            $actual = $this->secondsUntil($this->job->releaseDelay); // @phpstan-ignore property.notFound (FakeJob test-double property)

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
        $this->ensureQueueInteractionsHaveBeenFaked();

        PHPUnit::assertFalse(
            $this->job->isReleased(),
            'Job was unexpectedly released.'
        );

        return $this;
    }

    /**
     * Ensure that queue interactions have been faked.
     *
     * @throws RuntimeException
     */
    private function ensureQueueInteractionsHaveBeenFaked(): void
    {
        if (! $this->job instanceof FakeJob) {
            throw new RuntimeException('Queue interactions have not been faked.');
        }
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
