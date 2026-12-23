<?php

declare(strict_types=1);

namespace Hypervel\Tests\Notifications;

use Hypervel\Broadcasting\PrivateChannel;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Foundation\Auth\User;
use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\Channels\BroadcastChannel;
use Hypervel\Notifications\Events\BroadcastNotificationCreated;
use Hypervel\Notifications\Messages\BroadcastMessage;
use Hypervel\Notifications\Notification;
use Hypervel\Tests\Database\Fixtures\Enums\IntegerStatus;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use stdClass;

class NotificationBroadcastChannelTest extends TestCase
{
    use VerifiesDoubles;

    public function testDatabaseChannelCreatesDatabaseRecordWithProperData(): void
    {
        $notification = new NotificationBroadcastChannelTestNotification;
        $notification->id = '1';
        $notifiable = new stdClass;

        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->with(Argument::type(BroadcastNotificationCreated::class));
        $channel = new BroadcastChannel($events);
        $channel->send($notifiable, $notification);
    }

    public function testNotificationIsBroadcastedOnCustomChannels(): void
    {
        $notification = new CustomChannelsTestNotification;
        $notification->id = '1';
        $notifiable = new AnonymousNotifiable;

        $event = new BroadcastNotificationCreated(
            $notifiable,
            $notification,
            $notification->toArray($notifiable)
        );

        $channels = $event->broadcastOn();

        $this->assertEquals(new PrivateChannel('custom-channel'), $channels[0]);
    }

    public function testAnonymousNotificationWithoutBroadcastRouteThrows(): void
    {
        $event = new BroadcastNotificationCreated(
            new AnonymousNotifiable,
            new Notification,
        );

        $this->expectExceptionObject(new LogicException(
            'Anonymous notifiables must define an explicit broadcast route or the notification must define a broadcast channel.'
        ));

        $event->broadcastOn();
    }

    public function testAnonymousNotificationUsesExplicitBroadcastRoute(): void
    {
        $notifiable = (new AnonymousNotifiable)->route('broadcast', 'custom-route');
        $event = new BroadcastNotificationCreated($notifiable, new Notification);

        $this->assertSame(['custom-route'], $event->broadcastOn());
    }

    public function testNotificationUsesNotifiableBroadcastChannel(): void
    {
        $notification = new Notification;
        $notification->id = '1';

        $event = new BroadcastNotificationCreated(
            new NotificationBroadcastChannelTestNotifiableWithChannel,
            $notification,
        );

        $this->assertEquals([new PrivateChannel('notifiable-channel.1')], $event->broadcastOn());
    }

    public function testNotificationUsesNotifiableClassAndKeyByDefault(): void
    {
        $event = new BroadcastNotificationCreated(
            new NotificationBroadcastChannelTestNotifiable,
            new Notification,
        );

        $this->assertEquals([
            new PrivateChannel('Hypervel.Tests.Notifications.NotificationBroadcastChannelTestNotifiable.1'),
        ], $event->broadcastOn());
    }

    public function testDefaultChannelUsesTheStoredEnumKey(): void
    {
        $user = (new User)->mergeCasts(['id' => IntegerStatus::class])->setRawAttributes(['id' => 1]);
        $event = new BroadcastNotificationCreated($user, new Notification);

        $this->assertEquals([new PrivateChannel('Hypervel.Foundation.Auth.User.1')], $event->broadcastOn());
    }

    public function testNotificationIsBroadcastedWithCustomEventName(): void
    {
        $notification = new CustomEventNameTestNotification;
        $notification->id = '1';
        $notifiable = new stdClass;

        $event = new BroadcastNotificationCreated(
            $notifiable,
            $notification,
            $notification->toArray($notifiable)
        );

        $eventName = $event->broadcastType();

        $this->assertSame('custom.type', $eventName);
    }

    public function testNotificationIsBroadcastedWithCustomDataType(): void
    {
        $notification = new CustomEventNameTestNotification;
        $notification->id = '1';
        $notifiable = new stdClass;

        $event = new BroadcastNotificationCreated(
            $notifiable,
            $notification,
            $notification->toArray($notifiable)
        );

        $data = $event->broadcastWith();

        $this->assertSame('custom.type', $data['type']);
    }

    public function testNotificationIsBroadcastedNow(): void
    {
        $notification = new TestNotificationBroadCastedNow;
        $notification->id = '1';
        $notifiable = new stdClass;

        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->with(Argument::satisfies(function (BroadcastNotificationCreated $event): bool {
            return $event->connection === 'sync';
        }));
        $channel = new BroadcastChannel($events);
        $channel->send($notifiable, $notification);
    }

    public function testNotificationIsBroadcastedWithCustomAdditionalPayload(): void
    {
        $notification = new CustomBroadcastWithTestNotification;
        $notification->id = '1';
        $notifiable = new stdClass;

        $event = new BroadcastNotificationCreated(
            $notifiable,
            $notification,
            $notification->toArray($notifiable)
        );

        $data = $event->broadcastWith();

        $this->assertArrayHasKey('additional', $data);
    }
}

class NotificationBroadcastChannelTestNotification extends Notification
{
    /**
     * Get the array representation of the notification.
     */
    public function toArray(mixed $notifiable): array
    {
        return ['invoice_id' => 1];
    }
}

class CustomChannelsTestNotification extends Notification
{
    /**
     * Get the array representation of the notification.
     */
    public function toArray(mixed $notifiable): array
    {
        return ['invoice_id' => 1];
    }

    /**
     * Get the channels the notification should broadcast on.
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('custom-channel')];
    }
}

class CustomEventNameTestNotification extends Notification
{
    /**
     * Get the array representation of the notification.
     */
    public function toArray(mixed $notifiable): array
    {
        return ['invoice_id' => 1];
    }

    /**
     * Get the notification broadcast type.
     */
    public function broadcastType(): string
    {
        return 'custom.type';
    }
}

class TestNotificationBroadCastedNow extends Notification
{
    /**
     * Get the array representation of the notification.
     */
    public function toArray(mixed $notifiable): array
    {
        return ['invoice_id' => 1];
    }

    /**
     * Get the notification broadcast message.
     */
    public function toBroadcast(): BroadcastMessage
    {
        return (new BroadcastMessage([]))->onConnection('sync');
    }
}

class CustomBroadcastWithTestNotification extends Notification
{
    /**
     * Get the array representation of the notification.
     */
    public function toArray(mixed $notifiable): array
    {
        return ['invoice_id' => 1];
    }

    /**
     * Get the notification broadcast data.
     */
    public function broadcastWith(): array
    {
        return ['id' => 1, 'type' => 'custom', 'additional' => 'custom'];
    }
}

class NotificationBroadcastChannelTestNotifiable
{
    /**
     * Get the notifiable key.
     */
    public function getKey(): int
    {
        return 1;
    }
}

class NotificationBroadcastChannelTestNotifiableWithChannel
{
    /**
     * Get the notification broadcast channel.
     */
    public function receivesBroadcastNotificationsOn(Notification $notification): string
    {
        return 'notifiable-channel.' . $notification->id;
    }
}
