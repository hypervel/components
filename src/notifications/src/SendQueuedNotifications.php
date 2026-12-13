<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use DateTimeInterface;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Queue\ShouldBeEncrypted;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Queue\ShouldQueueAfterCommit;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Queue\Attributes\Backoff;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\DeleteWhenMissingModels;
use Hypervel\Queue\Attributes\FailOnTimeout;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\Attributes\RetryFor;
use Hypervel\Queue\Attributes\Timeout;
use Hypervel\Queue\Attributes\Tries;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\SerializesModels;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Throwable;

use function get_class;
use function is_null;
use function method_exists;
use function property_exists;

class SendQueuedNotifications implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use ReadsQueueAttributes;
    use SerializesModels;

    /**
     * The notifiable entities that should receive the notification.
     *
     * @var Collection<array-key, mixed>
     */
    public Collection $notifiables;

    /**
     * The notification to be sent.
     */
    public mixed $notification;

    /**
     * All of the channels to send the notification to.
     *
     * @var null|array<array-key, string>
     */
    public ?array $channels = null;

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
     * @param null|array<array-key, string> $channels
     */
    public function __construct(mixed $notifiables, mixed $notification, ?array $channels = null)
    {
        $this->channels = $channels;
        $this->notification = $notification;
        $this->notifiables = $this->wrapNotifiables($notifiables);
        $this->tries = $this->getAttributeValue($notification, Tries::class, 'tries');
        $this->timeout = $this->getAttributeValue($notification, Timeout::class, 'timeout');
        $this->maxExceptions = $this->getAttributeValue($notification, MaxExceptions::class, 'maxExceptions');
        $this->deleteWhenMissingModels = $this->getAttributeValue($notification, DeleteWhenMissingModels::class, 'deleteWhenMissingModels') ?? false;
        $this->failOnTimeout = $this->getAttributeValue($notification, FailOnTimeout::class, 'failOnTimeout') ?? false;
        $this->countCrashesAsExceptions = $this->getAttributeValue($notification, CountCrashesAsExceptions::class, 'countCrashesAsExceptions') ?? false;

        if ($notification instanceof ShouldQueueAfterCommit) {
            $this->afterCommit = true;
        } else {
            $this->afterCommit = property_exists($notification, 'afterCommit') ? $notification->afterCommit : null;
        }

        if (isset($notification->viaOutbox)) {
            $this->viaOutbox = $notification->viaOutbox;
        } elseif ($notification instanceof ShouldQueueViaOutbox) {
            $this->viaOutbox = true;
        }

        if (isset($notification->outboxDatabase)) {
            $this->outboxDatabase = $notification->outboxDatabase;
        }

        $this->shouldBeEncrypted = $notification instanceof ShouldBeEncrypted;
    }

    /**
     * Wrap the notifiable(s) in a collection.
     *
     * @return Collection<array-key, mixed>
     */
    protected function wrapNotifiables(mixed $notifiables): Collection
    {
        if ($notifiables instanceof Collection) {
            return $notifiables;
        }
        if ($notifiables instanceof Model) {
            return EloquentCollection::wrap($notifiables);
        }

        return Collection::wrap($notifiables);
    }

    /**
     * Send the notifications.
     */
    public function handle(ChannelManager $manager): void
    {
        $manager->sendNow($this->notifiables, $this->notification, $this->channels);
    }

    /**
     * Get the display name for the queued job.
     */
    public function displayName(): string
    {
        return get_class($this->notification);
    }

    /**
     * Call the failed method on the notification instance.
     */
    public function failed(?Throwable $e): void
    {
        if (method_exists($this->notification, 'failed')) {
            $this->notification->failed($e);
        }
    }

    /**
     * Get the number of seconds before a released notification will be available.
     */
    public function backoff(): mixed
    {
        $backoff = $this->getAttributeValue($this->notification, Backoff::class, 'backoff');

        if (method_exists($this->notification, 'backoff')) {
            $backoff = $this->notification->backoff();
        }

        return $backoff;
    }

    /**
     * Determine the time at which the job should timeout.
     */
    public function retryUntil(): ?DateTimeInterface
    {
        if (! method_exists($this->notification, 'retryUntil') && ! isset($this->notification->retryUntil)) {
            $retryFor = $this->getAttributeValue($this->notification, RetryFor::class);

            return is_null($retryFor) ? null : CarbonImmutable::now()->addSeconds($retryFor);
        }

        return $this->notification->retryUntil ?? $this->notification->retryUntil();
    }

    /**
     * Prepare the instance for cloning.
     */
    public function __clone(): void
    {
        $this->notifiables = clone $this->notifiables;
        $this->notification = clone $this->notification;
    }
}
