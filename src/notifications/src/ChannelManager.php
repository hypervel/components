<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcherContract;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Notifications\Factory as FactoryContract;
use Hypervel\Notifications\Channels\BroadcastChannel;
use Hypervel\Notifications\Channels\DatabaseChannel;
use Hypervel\Notifications\Channels\MailChannel;
use Hypervel\Support\Manager;
use Hypervel\Support\Queue\Concerns\ResolvesQueueRoutes;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use UnitEnum;

use function class_exists;

class ChannelManager extends Manager implements FactoryContract
{
    use Conditionable;
    use Macroable;
    use ResolvesQueueRoutes;

    // Laravel's cached $notificationSender is intentionally omitted: overlapping
    // sends must not change one another's locale.

    /**
     * Context key for the per-request default channel override.
     */
    protected const string DEFAULT_CHANNEL_CONTEXT_KEY = '__notifications.default_channel';

    /**
     * Context key for the next send's locale override.
     */
    protected const string DEFAULT_LOCALE_CONTEXT_KEY = '__notifications.default_locale';

    /**
     * The default channel used to deliver messages.
     */
    protected string $defaultChannel = 'mail';

    /**
     * The default notification locale configured during boot.
     */
    protected ?string $locale = null;

    /**
     * Send the given notification to the given notifiable entities.
     *
     * @param Notification $notification
     */
    public function send(mixed $notifiables, mixed $notification): void
    {
        $this->resolveNotificationSender()->send($notifiables, $notification);
    }

    /**
     * Send the given notification immediately.
     *
     * @param Notification $notification
     */
    public function sendNow(mixed $notifiables, mixed $notification, ?array $channels = null): void
    {
        $this->resolveNotificationSender()->sendNow($notifiables, $notification, $channels);
    }

    /**
     * Get the container that owns the queue routes.
     */
    protected function queueRoutesContainer(): Container
    {
        return $this->container;
    }

    /**
     * Get a channel instance.
     */
    public function channel(UnitEnum|string|null $name = null): mixed
    {
        return $this->driver($name);
    }

    /**
     * Create an instance of the database driver.
     */
    protected function createDatabaseDriver(): DatabaseChannel
    {
        return $this->container->make(DatabaseChannel::class);
    }

    /**
     * Create an instance of the broadcast driver.
     */
    protected function createBroadcastDriver(): BroadcastChannel
    {
        return $this->container->make(BroadcastChannel::class);
    }

    /**
     * Create an instance of the mail driver.
     */
    protected function createMailDriver(): MailChannel
    {
        return $this->container->make(MailChannel::class);
    }

    /**
     * Create a new driver instance.
     *
     * @throws InvalidArgumentException
     */
    protected function createDriver(string $driver): mixed
    {
        try {
            return parent::createDriver($driver);
        } catch (InvalidArgumentException $e) {
            if (class_exists($driver)) {
                return $this->container->make($driver);
            }

            throw $e;
        }
    }

    /**
     * Resolve the notification sender instance.
     */
    protected function resolveNotificationSender(): NotificationSender
    {
        $sender = (new NotificationSender(
            $this,
            $this->container->make(BusDispatcherContract::class),
            $this->container->make(EventDispatcher::class),
        ))->locale($this->getLocale());

        // Consume the execution override without changing the worker's boot default.
        CoroutineContext::forget(self::DEFAULT_LOCALE_CONTEXT_KEY);

        return $sender;
    }

    /**
     * Get the default channel driver name.
     */
    public function getDefaultDriver(): string
    {
        return CoroutineContext::get(self::DEFAULT_CHANNEL_CONTEXT_KEY, $this->defaultChannel);
    }

    /**
     * Get the default channel driver name.
     */
    public function deliversVia(): string
    {
        return $this->getDefaultDriver();
    }

    /**
     * Set the default channel driver name.
     */
    public function deliverVia(string $channel): void
    {
        if ($this->applicationIsBooted()) {
            CoroutineContext::set(self::DEFAULT_CHANNEL_CONTEXT_KEY, $channel);

            return;
        }

        $this->defaultChannel = $channel;
    }

    /**
     * Set the locale of notifications.
     *
     * @return $this
     */
    public function locale(string $locale): static
    {
        if ($this->applicationIsBooted()) {
            CoroutineContext::set(self::DEFAULT_LOCALE_CONTEXT_KEY, $locale);
        } else {
            $this->locale = $locale;
        }

        return $this;
    }

    /**
     * Get the locale of notifications.
     */
    public function getLocale(): ?string
    {
        return CoroutineContext::get(self::DEFAULT_LOCALE_CONTEXT_KEY, $this->locale);
    }

    /**
     * Determine if the application has finished booting.
     */
    private function applicationIsBooted(): bool
    {
        return $this->container instanceof Application && $this->container->isBooted();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
