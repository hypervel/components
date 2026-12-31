<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use Hypervel\Container\Container;
use Hypervel\Contracts\Notifications\Dispatcher;
use Hypervel\Support\Attributes\Sensitive;
use InvalidArgumentException;

class AnonymousNotifiable
{
    /**
     * All of the notification routing information.
     *
     * @var array<string, mixed>
     */
    #[Sensitive]
    public array $routes = [];

    /**
     * Add routing information to the target.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function route(string $channel, mixed $route): static
    {
        if ($channel === 'database') {
            throw new InvalidArgumentException('The database channel does not support on-demand notifications.');
        }

        $this->routes[$channel] = $route;

        return $this;
    }

    /**
     * Send the given notification.
     *
     * @param Notification $notification
     */
    public function notify(mixed $notification): void
    {
        Container::getInstance()
            ->make(Dispatcher::class)
            ->send($this, $notification);
    }

    /**
     * Send the given notification immediately.
     *
     * @param Notification $notification
     */
    public function notifyNow(mixed $notification): void
    {
        Container::getInstance()
            ->make(Dispatcher::class)
            ->sendNow($this, $notification);
    }

    /**
     * Get the notification routing information for the given driver.
     */
    public function routeNotificationFor(string $driver): mixed
    {
        return $this->routes[$driver] ?? null;
    }

    /**
     * Get the value of the notifiable's primary key.
     */
    public function getKey(): mixed
    {
        return null;
    }
}
