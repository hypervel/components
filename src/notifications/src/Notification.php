<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use Hypervel\Broadcasting\Channel;
use Hypervel\Queue\SerializesModels;

class Notification
{
    use SerializesModels;

    /**
     * The unique identifier for the notification.
     */
    public ?string $id = null;

    /**
     * The locale to be used when sending the notification.
     */
    public ?string $locale = null;

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<array-key, array<array-key, Channel|string>>|array<array-key, Channel|string>
     */
    public function broadcastOn(): array
    {
        return [];
    }

    /**
     * Set the locale to send this notification in.
     *
     * @return $this
     */
    public function locale(string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }
}
