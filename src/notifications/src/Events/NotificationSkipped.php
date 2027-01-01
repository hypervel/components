<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Events;

use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Events\ShouldNotBeDeferred;
use Hypervel\Notifications\Notification;
use Hypervel\Queue\SerializesModels;

class NotificationSkipped implements ShouldNotBeDeferred
{
    use Queueable;
    use SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public mixed $notifiable,
        public Notification $notification,
        public string $channel
    ) {
    }
}
