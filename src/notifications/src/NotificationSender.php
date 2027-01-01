<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcherContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Translation\HasLocalePreference;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Notifications\Events\NotificationDelivered;
use Hypervel\Notifications\Events\NotificationFailed;
use Hypervel\Notifications\Events\NotificationSending;
use Hypervel\Notifications\Events\NotificationSent;
use Hypervel\Notifications\Events\NotificationSkipped;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Support\Collection;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Localizable;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

use function array_merge;
use function is_array;
use function is_callable;
use function is_null;
use function method_exists;
use function value;

class NotificationSender
{
    use Localizable;
    use ReadsQueueAttributes;

    /**
     * The context key for tracking whether a NotificationFailed event was already dispatched.
     *
     * Holds a boolean while a notification-channel attempt is active and is absent
     * otherwise. Stored in coroutine-local Context rather than an instance property
     * because the event dispatcher is process-global in Swoole — a per-instance
     * listener would leak into the persistent $listeners array. The boot-time listener
     * marks an active attempt when its channel dispatches NotificationFailed before throwing.
     */
    public const string FAILED_EVENT_DISPATCHED_CONTEXT_KEY = '__notifications.failed_dispatched';

    /**
     * Create a new notification sender instance.
     */
    public function __construct(
        protected ChannelManager $manager,
        protected BusDispatcherContract $bus,
        protected Dispatcher $events,
        protected ?string $locale = null
    ) {
    }

    /**
     * Send the given notification to the given notifiable entities.
     *
     * @param Notification $notification
     */
    public function send(mixed $notifiables, mixed $notification): void
    {
        if ($notification instanceof ShouldQueue) {
            $this->queueNotification($notifiables, $notification);
            return;
        }

        $this->sendNow($notifiables, $notification);
    }

    /**
     * Send the given notification immediately.
     *
     * @param Notification $notification
     * @param null|array<array-key, string> $channels
     */
    public function sendNow(mixed $notifiables, mixed $notification, ?array $channels = null): void
    {
        $notifiables = $this->formatNotifiables($notifiables);

        $original = clone $notification;

        foreach ($notifiables as $notifiable) {
            // @phpstan-ignore method.notFound (Notifications without explicit channels define via().)
            if (empty($viaChannels = $channels ?: $original->via($notifiable))) {
                continue;
            }

            $this->withLocale($this->preferredLocale($notifiable, $original), function () use ($viaChannels, $notifiable, $original) {
                $notificationId = Str::uuid()->toString();

                foreach ((array) $viaChannels as $channel) {
                    if (! ($notifiable instanceof AnonymousNotifiable && $channel === 'database')) {
                        $this->sendToNotifiable($notifiable, $notificationId, clone $original, $channel);
                    }
                }
            });
        }
    }

    /**
     * Get the notifiable's preferred locale for the notification.
     *
     * @param Notification $notification
     */
    protected function preferredLocale(mixed $notifiable, mixed $notification): ?string
    {
        return $notification->locale ?? $this->locale ?? value(function () use ($notifiable) {
            if ($notifiable instanceof HasLocalePreference) {
                return $notifiable->preferredLocale();
            }
        });
    }

    /**
     * Send the given notification to the given notifiable via a channel.
     *
     * @param Notification $notification
     *
     * @throws Throwable
     */
    protected function sendToNotifiable(mixed $notifiable, string $id, mixed $notification, string $channel): void
    {
        if (! $notification->id) {
            $notification->id = $id;
        }

        $previousFailureState = CoroutineContext::get(self::FAILED_EVENT_DISPATCHED_CONTEXT_KEY);
        CoroutineContext::set(self::FAILED_EVENT_DISPATCHED_CONTEXT_KEY, false);
        $response = null;

        try {
            $shouldSend = $this->shouldSendNotification($notifiable, $notification, $channel);

            if ($shouldSend) {
                $response = $this->manager->driver($channel)->send($notifiable, $notification);
            }
        } catch (Throwable $exception) {
            // Failure observers must not hide cancellation and make a retry repeat delivery.
            try {
                throw $exception;
            } finally {
                if (CoroutineContext::get(self::FAILED_EVENT_DISPATCHED_CONTEXT_KEY) !== true
                    && $this->events->hasListeners(NotificationFailed::class)
                ) {
                    $this->events->dispatch(new NotificationFailed($notifiable, $notification, $channel, [
                        // Queued listeners must serialize the event without the HTTP response.
                        'exception' => $exception instanceof HttpTransportException
                            ? new TransportException($exception->getMessage(), $exception->getCode())
                            : $exception,
                    ]));
                }
            }
        } finally {
            if ($previousFailureState === null) {
                CoroutineContext::forget(self::FAILED_EVENT_DISPATCHED_CONTEXT_KEY);
            } else {
                CoroutineContext::set(
                    self::FAILED_EVENT_DISPATCHED_CONTEXT_KEY,
                    $previousFailureState,
                );
            }
        }

        if (! $shouldSend) {
            if ($this->events->hasListeners(NotificationSkipped::class)) {
                $this->events->dispatch(
                    new NotificationSkipped($notifiable, $notification, $channel)
                );
            }

            return;
        }

        try {
            if ($this->events->hasListeners(NotificationDelivered::class)) {
                $this->events->dispatch(
                    new NotificationDelivered($notifiable, $notification, $channel, $response)
                );
            }
        } catch (Throwable $exception) {
            FailureReporter::reportUnlessCanceled($exception);
        }

        try {
            if (method_exists($notification, 'afterSending')) {
                $notification->afterSending($notifiable, $channel, $response);
            }
        } catch (Throwable $exception) {
            FailureReporter::reportUnlessCanceled($exception);
        }

        try {
            if ($this->events->hasListeners(NotificationSent::class)) {
                $this->events->dispatch(
                    new NotificationSent($notifiable, $notification, $channel, $response)
                );
            }
        } catch (Throwable $exception) {
            FailureReporter::reportUnlessCanceled($exception);
        }
    }

    /**
     * Determine if the notification can be sent.
     *
     * @param Notification $notification
     */
    protected function shouldSendNotification(mixed $notifiable, mixed $notification, string $channel): bool
    {
        if (method_exists($notification, 'shouldSend')
            && $notification->shouldSend($notifiable, $channel) === false
        ) {
            return false;
        }

        if (! $this->events->hasListeners(NotificationSending::class)) {
            return true;
        }

        $event = new NotificationSending($notifiable, $notification, $channel);
        $this->events->dispatchBefore($event);

        return ! $event->canceled;
    }

    /**
     * Queue the given notification instances.
     *
     * @param Notification $notification
     */
    protected function queueNotification(mixed $notifiables, mixed $notification): void
    {
        $notifiables = $this->formatNotifiables($notifiables);

        $original = clone $notification;

        foreach ($notifiables as $notifiable) {
            // @phpstan-ignore method.notFound (Queued notifications define via().)
            if (empty($viaChannels = $original->via($notifiable))) {
                continue;
            }

            $notificationId = Str::uuid()->toString();

            foreach ((array) $viaChannels as $channel) {
                $notification = clone $original;

                if (! $notification->id) {
                    $notification->id = $notificationId;
                }

                if (! is_null($this->locale)) {
                    $notification->locale = $this->locale;
                }

                $connection = $this->getAttributeValue($notification, Connection::class, 'connection');

                if (method_exists($notification, 'viaConnections')) {
                    $connection = $notification->viaConnections()[$channel] ?? $connection;
                }

                $queue = $this->getAttributeValue($notification, QueueAttribute::class, 'queue')
                    ?? $this->manager->resolveQueueFromQueueRoute($notification)
                    ?? null;

                if (method_exists($notification, 'viaQueues')) {
                    $queue = $notification->viaQueues()[$channel] ?? $queue;
                }

                $connection ??= $this->manager->resolveConnectionFromQueueRoute($notification, $queue);

                $delay = method_exists($notification, 'withDelay')
                    ? ($notification->withDelay($notifiable, $channel) ?? null)
                    : $this->getAttributeValue($notification, Delay::class, 'delay');

                $messageGroup = $notification->messageGroup ?? (method_exists($notification, 'messageGroup') ? $notification->messageGroup() : null);

                if (method_exists($notification, 'withMessageGroups')) {
                    $messageGroup = $notification->withMessageGroups($notifiable, $channel) ?? null;
                }

                $deduplicator = $notification->deduplicator ?? (method_exists($notification, 'deduplicationId') ? $notification->deduplicationId(...) : null);

                if (method_exists($notification, 'withDeduplicators')) {
                    $deduplicator = $notification->withDeduplicators($notifiable, $channel) ?? null;
                }

                $middleware = $notification->middleware ?? [];

                if (method_exists($notification, 'middleware')) {
                    $middleware = array_merge(
                        $notification->middleware($notifiable, $channel),
                        $middleware
                    );
                }

                $this->bus->dispatch(
                    $this->manager->getContainer()->make(SendQueuedNotifications::class, [
                        'notifiables' => $notifiable,
                        'notification' => $notification,
                        'channels' => [$channel],
                    ])
                        ->onConnection($connection)
                        ->onQueue($queue)
                        ->delay(is_array($delay) ? ($delay[$channel] ?? null) : $delay)
                        ->onGroup(is_array($messageGroup) ? ($messageGroup[$channel] ?? null) : $messageGroup)
                        ->withDeduplicator(is_array($deduplicator) && ! is_callable($deduplicator) ? ($deduplicator[$channel] ?? null) : $deduplicator)
                        ->through($middleware)
                );
            }
        }
    }

    /**
     * Format the notifiables into a Collection / array if necessary.
     *
     * @return array<array-key, mixed>|Collection<array-key, mixed>
     */
    protected function formatNotifiables(mixed $notifiables): array|Collection
    {
        if (! $notifiables instanceof Collection && ! is_array($notifiables)) {
            return $notifiables instanceof Model
                ? new EloquentCollection([$notifiables])
                : [$notifiables];
        }

        return $notifiables;
    }

    /**
     * Set the locale to be used when sending notifications.
     */
    public function locale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }
}
