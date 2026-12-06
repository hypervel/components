<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use DateTimeInterface;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Mail\Factory as MailFactory;
use Hypervel\Contracts\Mail\Mailable as MailableContract;
use Hypervel\Contracts\Queue\ShouldBeEncrypted;
use Hypervel\Contracts\Queue\ShouldQueueAfterCommit;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Queue\Attributes\Backoff;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\DeleteWhenMissingModels;
use Hypervel\Queue\Attributes\FailOnTimeout;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\Attributes\RetryFor;
use Hypervel\Queue\Attributes\Timeout;
use Hypervel\Queue\Attributes\Tries;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Support\CarbonImmutable;
use Throwable;

use function get_class;
use function is_null;
use function method_exists;
use function property_exists;

class SendQueuedMailable
{
    use InteractsWithQueue;
    use Queueable;
    use ReadsQueueAttributes;

    /**
     * The number of times the job may be attempted.
     */
    public ?int $tries = null;

    /**
     * The number of seconds the job can run before timing out.
     */
    public ?int $timeout = null;

    /**
     * The maximum number of unhandled exceptions to allow before failing.
     */
    public ?int $maxExceptions = null;

    /**
     * Indicates if the job should be encrypted.
     */
    public bool $shouldBeEncrypted = false;

    /**
     * Indicates if the job should be deleted when models are missing.
     */
    public bool $deleteWhenMissingModels = false;

    /**
     * Indicates if the job should be marked as failed on timeout.
     */
    public bool $failOnTimeout = false;

    /**
     * Indicates if worker crashes should count towards the maximum exceptions.
     */
    public bool $countCrashesAsExceptions = false;

    /**
     * Create a new job instance.
     *
     * @param Mailable $mailable the mailable message instance
     */
    public function __construct(
        public MailableContract $mailable
    ) {
        if ($mailable instanceof ShouldQueueAfterCommit) {
            $this->afterCommit = true;
        } else {
            $this->afterCommit = property_exists($mailable, 'afterCommit') ? $mailable->afterCommit : null;
        }

        if (isset($mailable->viaOutbox)) {
            $this->viaOutbox = $mailable->viaOutbox;
        } elseif ($mailable instanceof ShouldQueueViaOutbox) {
            $this->viaOutbox = true;
        }

        if (isset($mailable->outboxDatabase)) {
            $this->outboxDatabase = $mailable->outboxDatabase;
        }

        $this->connection = $this->getAttributeValue($mailable, Connection::class, 'connection');
        $this->maxExceptions = $this->getAttributeValue($mailable, MaxExceptions::class, 'maxExceptions');
        $this->queue = $this->getAttributeValue($mailable, QueueAttribute::class, 'queue');
        $this->shouldBeEncrypted = $mailable instanceof ShouldBeEncrypted;
        $this->timeout = $this->getAttributeValue($mailable, Timeout::class, 'timeout');
        $this->tries = $this->getAttributeValue($mailable, Tries::class, 'tries');
        $this->deleteWhenMissingModels = $this->getAttributeValue($mailable, DeleteWhenMissingModels::class, 'deleteWhenMissingModels') ?? false;
        $this->failOnTimeout = $this->getAttributeValue($mailable, FailOnTimeout::class, 'failOnTimeout') ?? false;
        $this->countCrashesAsExceptions = $this->getAttributeValue($mailable, CountCrashesAsExceptions::class, 'countCrashesAsExceptions') ?? false;
    }

    /**
     * Handle the queued job.
     */
    public function handle(MailFactory $factory): void
    {
        $this->mailable->send($factory);
    }

    /**
     * Get the number of seconds before a released mailable will be available.
     */
    public function backoff(): mixed
    {
        $backoff = $this->getAttributeValue($this->mailable, Backoff::class, 'backoff');

        if (method_exists($this->mailable, 'backoff')) {
            $backoff = $this->mailable->backoff();
        }

        return $backoff;
    }

    /**
     * Determine the time at which the job should timeout.
     */
    public function retryUntil(): ?DateTimeInterface
    {
        if (! method_exists($this->mailable, 'retryUntil') && ! isset($this->mailable->retryUntil)) {
            $retryFor = $this->getAttributeValue($this->mailable, RetryFor::class);

            return is_null($retryFor) ? null : CarbonImmutable::now()->addSeconds($retryFor);
        }

        return $this->mailable->retryUntil ?? $this->mailable->retryUntil();
    }

    /**
     * Call the failed method on the mailable instance.
     */
    public function failed(?Throwable $e): void
    {
        if (method_exists($this->mailable, 'failed')) {
            $this->mailable->failed($e);
        }
    }

    /**
     * Get the display name for the queued job.
     */
    public function displayName(): string
    {
        return get_class($this->mailable);
    }

    /**
     * Prepare the instance for cloning.
     */
    public function __clone(): void
    {
        $this->mailable = clone $this->mailable;
    }
}
