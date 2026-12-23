<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use Closure;
use Exception;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Notifications\Factory as NotificationFactory;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Translation\HasLocalePreference;
use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\Notification;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\ReflectsClosures;
use PHPUnit\Framework\Assert as PHPUnit;
use UnitEnum;
use WeakMap;

use function array_filter;
use function array_values;
use function count;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_numeric;
use function method_exists;
use function serialize;
use function sprintf;
use function unserialize;

class NotificationFake implements Fake, NotificationFactory
{
    use Conditionable;
    use Macroable;
    use MatchesProperties;
    use ReflectsClosures;

    /**
     * Context key for one-send locale overrides owned by individual fakes.
     */
    protected const string LOCALES_CONTEXT_KEY = '__notifications.fake_locales';

    /**
     * All of the notifications that have been sent.
     *
     * @var array<string, array<array-key, array<string, list<array{notification: mixed, channels: array<array-key, mixed>, notifiable: mixed, locale: mixed}>>>>
     */
    protected array $notifications = [];

    /**
     * Locale used when sending notifications.
     */
    public ?string $locale {
        get {
            /** @var null|WeakMap<self, string> $locales */
            $locales = CoroutineContext::get(self::LOCALES_CONTEXT_KEY);

            return $locales[$this] ?? null;
        }
        set {
            /** @var null|WeakMap<self, string> $current */
            $current = CoroutineContext::get(self::LOCALES_CONTEXT_KEY);
            // Copied coroutine contexts share objects until a writer replaces them.
            $locales = $current === null ? new WeakMap : clone $current;

            if ($value === null) {
                unset($locales[$this]);
            } else {
                $locales[$this] = $value;
            }

            CoroutineContext::set(self::LOCALES_CONTEXT_KEY, $locales);
        }
    }

    /**
     * Indicates if notifications should be serialized and restored when pushed to the queue.
     */
    protected bool $serializeAndRestore = false;

    /**
     * Assert if a notification was sent on-demand based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     *
     * @throws Exception
     */
    public function assertSentOnDemand(Closure|string $notification, callable|array|null $callback = null): void
    {
        $this->assertSentTo(new AnonymousNotifiable, $notification, $callback);
    }

    /**
     * Assert if a notification was sent based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable|int $callback
     *
     * @throws Exception
     */
    public function assertSentTo(mixed $notifiable, Closure|string $notification, callable|array|int|null $callback = null): void
    {
        if (is_array($notifiable) || $notifiable instanceof Collection) {
            if (count($notifiable) === 0) {
                throw new Exception('No notifiable given.');
            }

            foreach ($notifiable as $singleNotifiable) {
                $this->assertSentTo($singleNotifiable, $notification, $callback);
            }

            return;
        }

        if ($notification instanceof Closure) {
            [$notification, $callback] = [$this->firstClosureParameterType($notification), $notification];
        }

        if (is_numeric($callback)) {
            $this->assertSentToTimes($notifiable, $notification, $callback);
            return;
        }

        PHPUnit::assertTrue(
            $this->sent($notifiable, $notification, $callback)->isNotEmpty(),
            "The expected [{$notification}] notification was not sent."
        );
    }

    /**
     * Assert if a notification was sent on-demand a number of times.
     */
    public function assertSentOnDemandTimes(string $notification, int $times = 1): void
    {
        $this->assertSentToTimes(new AnonymousNotifiable, $notification, $times);
    }

    /**
     * Assert if a notification was sent on-demand exactly once.
     */
    public function assertSentOnDemandOnce(string $notification): void
    {
        $this->assertSentOnDemandTimes($notification, 1);
    }

    /**
     * Assert if a notification was sent a number of times.
     */
    public function assertSentToTimes(mixed $notifiable, string $notification, int $times = 1): void
    {
        $count = $this->sent($notifiable, $notification)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            "Expected [{$notification}] to be sent {$times} times, but was sent {$count} times."
        );
    }

    /**
     * Assert if a notification was sent exactly once.
     */
    public function assertSentToOnce(mixed $notifiable, string $notification): void
    {
        $this->assertSentToTimes($notifiable, $notification, 1);
    }

    /**
     * Determine if a notification was sent based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     *
     * @throws Exception
     */
    public function assertNotSentTo(mixed $notifiable, Closure|string $notification, callable|array|null $callback = null): void
    {
        if (is_array($notifiable) || $notifiable instanceof Collection) {
            if (count($notifiable) === 0) {
                throw new Exception('No notifiable given.');
            }

            foreach ($notifiable as $singleNotifiable) {
                $this->assertNotSentTo($singleNotifiable, $notification, $callback);
            }

            return;
        }

        if ($notification instanceof Closure) {
            [$notification, $callback] = [$this->firstClosureParameterType($notification), $notification];
        }

        PHPUnit::assertCount(
            0,
            $this->sent($notifiable, $notification, $callback),
            "The unexpected [{$notification}] notification was sent."
        );
    }

    /**
     * Assert that no notifications were sent.
     */
    public function assertNothingSent(): void
    {
        $notificationNames = (new Collection($this->notifications))
            ->map(
                fn ($notifiableModels) => (new Collection($notifiableModels))
                    ->map(fn ($notifiables) => (new Collection($notifiables))->keys())
            )
            ->flatten()->join("\n- ");

        PHPUnit::assertEmpty($this->notifications, "The following notifications were sent unexpectedly:\n\n- {$notificationNames}\n");
    }

    /**
     * Assert that no notifications were sent to the given notifiable.
     *
     * @throws Exception
     */
    public function assertNothingSentTo(mixed $notifiable): void
    {
        if (is_array($notifiable) || $notifiable instanceof Collection) {
            if (count($notifiable) === 0) {
                throw new Exception('No notifiable given.');
            }

            foreach ($notifiable as $singleNotifiable) {
                $this->assertNothingSentTo($singleNotifiable);
            }

            return;
        }

        PHPUnit::assertEmpty(
            $this->notifications[$notifiable::class][(string) enum_value($notifiable->getKey())] ?? [],
            'Notifications were sent unexpectedly.',
        );
    }

    /**
     * Assert the total amount of times a notification was sent.
     */
    public function assertSentTimes(string $notification, int $expectedCount): void
    {
        $actualCount = (new Collection($this->notifications))
            ->flatten(1)
            ->reduce(fn ($count, $sent) => $count + count($sent[$notification] ?? []), 0);

        PHPUnit::assertSame(
            $expectedCount,
            $actualCount,
            sprintf(
                "Expected [{$notification}] to be sent {$expectedCount} %s, but was sent {$actualCount} %s.",
                Str::plural('time', $expectedCount),
                Str::plural('time', $actualCount)
            )
        );
    }

    /**
     * Assert the total count of notification that were sent.
     */
    public function assertCount(int $expectedCount): void
    {
        $actualCount = (new Collection($this->notifications))->flatten(3)->count();

        PHPUnit::assertSame(
            $expectedCount,
            $actualCount,
            "Expected {$expectedCount} notifications to be sent, but {$actualCount} were sent."
        );
    }

    /**
     * Get all of the notifications matching a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     * @return Collection<int, mixed>
     */
    public function sent(mixed $notifiable, string $notification, callable|array|null $callback = null): Collection
    {
        if (! $this->hasSent($notifiable, $notification)) {
            return new Collection;
        }

        $callback = $this->resolveTruthTest($callback) ?: fn () => true;

        $notifications = new Collection($this->notificationsFor($notifiable, $notification));

        return $notifications->filter(
            fn ($arguments) => $callback(...array_values($arguments))
        )->pluck('notification');
    }

    /**
     * Determine if there are more notifications left to inspect.
     */
    public function hasSent(mixed $notifiable, string $notification): bool
    {
        return ! empty($this->notificationsFor($notifiable, $notification));
    }

    /**
     * Get all of the notifications for a notifiable entity by type.
     *
     * @return list<array{notification: mixed, channels: array<array-key, mixed>, notifiable: mixed, locale: mixed}>
     */
    protected function notificationsFor(mixed $notifiable, string $notification): array
    {
        return $this->notifications[$notifiable::class][(string) enum_value($notifiable->getKey())][$notification] ?? [];
    }

    /**
     * Send the given notification to the given notifiable entities.
     *
     * @param Notification $notification
     */
    public function send(mixed $notifiables, mixed $notification): void
    {
        $this->sendNow($notifiables, $notification);
    }

    /**
     * Send the given notification immediately.
     *
     * @param Notification $notification
     */
    public function sendNow(mixed $notifiables, mixed $notification, ?array $channels = null): void
    {
        $locale = $this->locale;
        $this->locale = null;

        if (! $notifiables instanceof Collection && ! is_array($notifiables)) {
            $notifiables = [$notifiables];
        }

        foreach ($notifiables as $notifiable) {
            if (! $notification->id) {
                $notification->id = Str::uuid()->toString();
            }

            // @phpstan-ignore method.notFound (Notifications without explicit channels define via().)
            $notifiableChannels = $channels ?: (array) ($notification->via($notifiable) ?: []);

            if (method_exists($notification, 'shouldSend')) {
                $notifiableChannels = array_filter(
                    $notifiableChannels,
                    fn ($channel) => $notification->shouldSend($notifiable, $channel) !== false
                );
            }

            if (empty($notifiableChannels)) {
                continue;
            }

            $this->notifications[$notifiable::class][(string) enum_value($notifiable->getKey())][$notification::class][] = [
                'notification' => $this->serializeAndRestore && $notification instanceof ShouldQueue
                    ? $this->serializeAndRestoreNotification($notification)
                    : $notification,
                'channels' => $notifiableChannels,
                'notifiable' => $notifiable,
                'locale' => $notification->locale ?? $locale ?? value(function () use ($notifiable) {
                    if ($notifiable instanceof HasLocalePreference) {
                        return $notifiable->preferredLocale();
                    }
                }),
            ];
        }
    }

    /**
     * Get a channel instance by name.
     */
    public function channel(UnitEnum|string|null $name = null): mixed
    {
        return null;
    }

    /**
     * Set the locale of notifications.
     *
     * @return $this
     */
    public function locale(string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    /**
     * Specify if notification should be serialized and restored when being "pushed" to the queue.
     *
     * @return $this
     */
    public function serializeAndRestore(bool $serializeAndRestore = true): static
    {
        $this->serializeAndRestore = $serializeAndRestore;

        return $this;
    }

    /**
     * Serialize and unserialize the notification to simulate the queueing process.
     */
    protected function serializeAndRestoreNotification(mixed $notification): mixed
    {
        return unserialize(serialize($notification));
    }

    /**
     * Get the notifications that have been sent.
     *
     * @return array<string, array<array-key, array<string, list<array{notification: mixed, channels: array<array-key, mixed>, notifiable: mixed, locale: mixed}>>>>
     */
    public function sentNotifications(): array
    {
        return $this->notifications;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
