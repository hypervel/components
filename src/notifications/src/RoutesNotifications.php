<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use Hypervel\Container\Container;
use Hypervel\Contracts\Notifications\Dispatcher;
use Hypervel\Support\Str;

use function method_exists;

trait RoutesNotifications
{
    /**
     * Send the given notification.
     *
     * @param Notification $instance
     */
    public function notify(mixed $instance): void
    {
        Container::getInstance()
            ->make(Dispatcher::class)
            ->send($this, $instance);
    }

    /**
     * Send the given notification immediately.
     *
     * @param Notification $instance
     * @param null|array<array-key, string> $channels
     */
    public function notifyNow(mixed $instance, ?array $channels = null): void
    {
        Container::getInstance()
            ->make(Dispatcher::class)
            ->sendNow($this, $instance, $channels);
    }

    /**
     * Get the notification routing information for the given driver.
     */
    public function routeNotificationFor(string $driver, ?Notification $notification = null): mixed
    {
        $studly = Str::studly($driver);

        if ($studly !== '' && method_exists($this, $method = 'routeNotificationFor' . $studly)) {
            return $this->{$method}($notification);
        }

        return match ($driver) {
            'database' => $this->notifications(),
            'mail' => $this->email,
            default => null,
        };
    }
}
