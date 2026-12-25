<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Events;

use Hypervel\Broadcasting\PrivateChannel;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Broadcasting\HasBroadcastChannel;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\Notification;
use Hypervel\Queue\SerializesModels;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use LogicException;

use function array_merge;
use function is_string;
use function method_exists;
use function str_replace;

class BroadcastNotificationCreated implements ShouldBroadcast
{
    use Queueable;
    use SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param mixed $notifiable the notifiable entity who received the notification
     * @param Notification $notification the notification instance
     * @param array<array-key, mixed> $data the notification data
     */
    public function __construct(
        public mixed $notifiable,
        public Notification $notification,
        public array $data = []
    ) {
    }

    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): array
    {
        if ($this->notifiable instanceof AnonymousNotifiable
            && $this->notifiable->routeNotificationFor('broadcast')
        ) {
            $channels = Arr::wrap($this->notifiable->routeNotificationFor('broadcast'));
        } else {
            $channels = $this->notification->broadcastOn();
        }

        if (! empty($channels)) {
            return $channels;
        }

        if (is_string($channels = $this->channelName())) {
            return [new PrivateChannel($channels)];
        }

        return (new Collection($channels))
            ->map(fn ($channel) => new PrivateChannel($channel))
            ->all();
    }

    /**
     * Get the broadcast channel name for the event.
     *
     * @return array<array-key, HasBroadcastChannel|string>|string
     *
     * @throws LogicException
     */
    protected function channelName(): array|string
    {
        if (method_exists($this->notifiable, 'receivesBroadcastNotificationsOn')) {
            // @phpstan-ignore method.nonObject (the notifiable is an object)
            return $this->notifiable->receivesBroadcastNotificationsOn($this->notification);
        }

        if ($this->notifiable instanceof AnonymousNotifiable) {
            throw new LogicException(
                'Anonymous notifiables must define an explicit broadcast route or the notification must define a broadcast channel.'
            );
        }

        $class = str_replace('\\', '.', $this->notifiable::class);

        return $class . '.' . $this->notifiable->getKey();
    }

    /**
     * Get the data that should be sent with the broadcasted event.
     *
     * @return array<array-key, mixed>
     */
    public function broadcastWith(): array
    {
        if (method_exists($this->notification, 'broadcastWith')) {
            return $this->notification->broadcastWith();
        }

        return array_merge($this->data, [
            'id' => $this->notification->id,
            'type' => $this->broadcastType(),
        ]);
    }

    /**
     * Get the type of the notification being broadcast.
     */
    public function broadcastType(): string
    {
        return method_exists($this->notification, 'broadcastType')
            ? $this->notification->broadcastType()
            : $this->notification::class;
    }

    /**
     * Get the event name of the notification being broadcast.
     */
    public function broadcastAs(): string
    {
        return method_exists($this->notification, 'broadcastAs')
            ? $this->notification->broadcastAs()
            : __CLASS__;
    }
}
