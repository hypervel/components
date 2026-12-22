<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\ChannelManager;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Testing\Fakes\NotificationFake;

/**
 * @method static mixed channel(\UnitEnum|string|null $name = null)
 * @method static string deliversVia()
 * @method static void deliverVia(string $channel)
 * @method static mixed driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Notifications\ChannelManager extend(string $driver, \Closure $callback)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static \Hypervel\Notifications\ChannelManager forgetDrivers()
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static string getDefaultDriver()
 * @method static array<array-key, mixed> getDrivers()
 * @method static string|null getLocale()
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\Notifications\ChannelManager locale(string $locale)
 * @method static void macro(string $name, callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static string|null resolveConnectionFromQueueRoute(object $queueable, null|string|\UnitEnum $queue = null)
 * @method static string|null resolveQueueFromQueueRoute(object $queueable)
 * @method static void send(mixed $notifiables, \Hypervel\Notifications\Notification $notification)
 * @method static void sendNow(mixed $notifiables, \Hypervel\Notifications\Notification $notification, null|array<array-key, string> $channels = null)
 * @method static \Hypervel\Notifications\ChannelManager setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Notifications\ChannelManager|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Notifications\ChannelManager, bool>|TUnlessReturnType : \Hypervel\Notifications\ChannelManager|TUnlessReturnType) : \Hypervel\Notifications\ChannelManager|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|\Closure(\Hypervel\Notifications\ChannelManager): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Notifications\ChannelManager, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Notifications\ChannelManager, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Notifications\ChannelManager|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Notifications\ChannelManager, bool>|TWhenReturnType : \Hypervel\Notifications\ChannelManager|TWhenReturnType) : \Hypervel\Notifications\ChannelManager|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|\Closure(\Hypervel\Notifications\ChannelManager): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Notifications\ChannelManager, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Notifications\ChannelManager, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 * @method static void assertCount(int $expectedCount)
 * @method static void assertNothingSent()
 * @method static void assertNothingSentTo(mixed $notifiable)
 * @method static void assertNotSentTo(mixed $notifiable, \Closure|string $notification, null|array<string, mixed>|callable $callback = null)
 * @method static void assertSentOnDemand(\Closure|string $notification, null|array<string, mixed>|callable $callback = null)
 * @method static void assertSentOnDemandOnce(string $notification)
 * @method static void assertSentOnDemandTimes(string $notification, int $times = 1)
 * @method static void assertSentTimes(string $notification, int $expectedCount)
 * @method static void assertSentTo(mixed $notifiable, \Closure|string $notification, null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertSentToOnce(mixed $notifiable, string $notification)
 * @method static void assertSentToTimes(mixed $notifiable, string $notification, int $times = 1)
 * @method static bool hasSent(mixed $notifiable, string $notification)
 * @method static \Hypervel\Support\Collection<int, mixed> sent(mixed $notifiable, string $notification, null|array<string, mixed>|callable $callback = null)
 * @method static array<string, array<array-key, array<string, array<int, array{notification: mixed, channels: array<array-key, mixed>, notifiable: mixed, locale: mixed}>>>> sentNotifications()
 * @method static \Hypervel\Support\Testing\Fakes\NotificationFake serializeAndRestore(bool $serializeAndRestore = true)
 *
 * @see \Hypervel\Notifications\ChannelManager
 * @see \Hypervel\Support\Testing\Fakes\NotificationFake
 */
class Notification extends Facade
{
    /**
     * Replace the bound instance with a fake.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     */
    #[TestsOnly]
    public static function fake(): NotificationFake
    {
        return tap(new NotificationFake, function ($fake) {
            static::swap($fake);
        });
    }

    /**
     * Begin sending a notification to an anonymous notifiable on the given channels.
     *
     * @param array<string, mixed> $channels
     */
    public static function routes(array $channels): AnonymousNotifiable
    {
        $notifiable = new AnonymousNotifiable;

        foreach ($channels as $channel => $route) {
            $notifiable->route($channel, $route);
        }

        return $notifiable;
    }

    /**
     * Begin sending a notification to an anonymous notifiable.
     */
    public static function route(string $channel, mixed $route): AnonymousNotifiable
    {
        return (new AnonymousNotifiable)->route($channel, $route);
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ChannelManager::class;
    }
}
