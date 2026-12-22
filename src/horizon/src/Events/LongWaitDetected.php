<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Events;

use Hypervel\Container\Container;
use Hypervel\Horizon\Contracts\LongWaitDetectedNotification;
use Hypervel\Notifications\Notification;

class LongWaitDetected
{
    /**
     * Create a new event instance.
     *
     * @param string $connection the queue connection name
     * @param string $queue the queue name
     * @param int $seconds the wait time in seconds
     */
    public function __construct(
        public string $connection,
        public string $queue,
        public int $seconds
    ) {
    }

    /**
     * Get a notification representation of the event.
     *
     * @return LongWaitDetectedNotification&Notification
     */
    public function toNotification(): LongWaitDetectedNotification
    {
        // @phpstan-ignore return.type (LongWaitDetectedNotification requires implementations to extend Notification.)
        return Container::getInstance()->make(LongWaitDetectedNotification::class, [
            'longWaitConnection' => $this->connection,
            'longWaitQueue' => $this->queue,
            'seconds' => $this->seconds,
        ]);
    }
}
