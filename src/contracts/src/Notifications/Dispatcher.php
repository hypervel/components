<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Notifications;

use Hypervel\Notifications\Notification;

interface Dispatcher
{
    /**
     * Send the given notification to the given notifiable entities.
     *
     * @param Notification $notification
     */
    public function send(mixed $notifiables, mixed $notification): void;

    /**
     * Send the given notification immediately.
     *
     * @param Notification $notification
     * @param null|array<array-key, string> $channels
     */
    public function sendNow(mixed $notifiables, mixed $notification, ?array $channels = null): void;

    /**
     * Set the locale of notifications.
     *
     * @return $this
     */
    public function locale(string $locale): static;
}
