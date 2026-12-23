<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Exception;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Translation\HasLocalePreference;
use Hypervel\Foundation\Auth\User;
use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\Notification;
use Hypervel\Support\Collection;
use Hypervel\Support\Testing\Fakes\NotificationFake;
use Hypervel\Tests\Database\Fixtures\Enums\IntegerStatus;
use Hypervel\Tests\Notifications\Fixtures\NotificationStub;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;

use function array_column;
use function get_class;
use function Hypervel\Coroutine\parallel;
use function usleep;

class SupportTestingNotificationFakeTest extends TestCase
{
    private NotificationFake $fake;

    private NotificationStub $notification;

    private UserStub $user;

    /**
     * Set up the notification fake.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new NotificationFake;
        $this->notification = new NotificationStub;
        $this->user = new UserStub;
    }

    public function testAssertSentTo(): void
    {
        try {
            $this->fake->assertSentTo($this->user, NotificationStub::class);
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('The expected [Hypervel\Tests\Notifications\Fixtures\NotificationStub] notification was not sent.', $e->getMessage());
        }

        $this->fake->send($this->user, new NotificationStub);

        $this->fake->assertSentTo($this->user, NotificationStub::class);
    }

    public function testNotificationsMatchTheSameUserWithAndWithoutAnEnumCast(): void
    {
        $this->user->setRawAttributes(['id' => 1]);
        $cast = (clone $this->user)->mergeCasts(['id' => IntegerStatus::class]);

        $this->fake->send($cast, $this->notification);
        $this->fake->assertSentTo($this->user, NotificationStub::class);
        $this->fake->assertSentTo($cast, NotificationStub::class);

        $this->expectException(ExpectationFailedException::class);
        $this->fake->assertNothingSentTo($cast);
    }

    public function testAssertSentToClosure(): void
    {
        $this->fake->send($this->user, new NotificationStub);

        $this->fake->assertSentTo($this->user, function (NotificationStub $notification): bool {
            return true;
        });
    }

    public function testAssertSentOnDemand(): void
    {
        $this->fake->send(new AnonymousNotifiable, new NotificationStub);

        $this->fake->assertSentOnDemand(NotificationStub::class);
    }

    public function testAssertSentOnDemandClosure(): void
    {
        $this->fake->send(new AnonymousNotifiable, new NotificationStub);

        $this->fake->assertSentOnDemand(NotificationStub::class, function (NotificationStub $notification): bool {
            return true;
        });
    }

    public function testAssertSentToWithArrayOfProperties(): void
    {
        $this->fake->send($this->user, new NotificationWithPropertiesStub('pending'));

        $this->fake->assertSentTo($this->user, NotificationWithPropertiesStub::class, ['status' => 'pending']);
        $this->fake->assertNotSentTo($this->user, NotificationWithPropertiesStub::class, ['status' => 'complete']);
    }

    public function testAssertSentOnDemandWithArrayOfProperties(): void
    {
        $this->fake->send(new AnonymousNotifiable, new NotificationWithPropertiesStub('pending'));

        $this->fake->assertSentOnDemand(NotificationWithPropertiesStub::class, ['status' => 'pending']);
    }

    public function testAssertNotSentTo(): void
    {
        $this->fake->assertNotSentTo($this->user, NotificationStub::class);

        $this->fake->send($this->user, new NotificationStub);

        try {
            $this->fake->assertNotSentTo($this->user, NotificationStub::class);
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('The unexpected [Hypervel\Tests\Notifications\Fixtures\NotificationStub] notification was sent.', $e->getMessage());
        }
    }

    public function testAssertNotSentToClosure(): void
    {
        $this->fake->send($this->user, new NotificationStub);

        try {
            $this->fake->assertNotSentTo($this->user, function (NotificationStub $notification): bool {
                return true;
            });
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('The unexpected [Hypervel\Tests\Notifications\Fixtures\NotificationStub] notification was sent.', $e->getMessage());
        }
    }

    public function testAssertNothingSent(): void
    {
        $this->fake->assertNothingSent();
        $this->fake->send($this->user, new NotificationStub);

        try {
            $this->fake->assertNothingSent();
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString("The following notifications were sent unexpectedly:\n\n- " . get_class(new NotificationStub), $e->getMessage());
        }
    }

    public function testAssertNothingSentTo(): void
    {
        $this->fake->assertNothingSentTo($this->user);
        $this->fake->send($this->user, new NotificationStub);

        try {
            $this->fake->assertNothingSentTo($this->user);
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('Notifications were sent unexpectedly.', $e->getMessage());
        }
    }

    public function testAssertSentToFailsForEmptyArray(): void
    {
        $this->expectException(Exception::class);

        $this->fake->assertSentTo([], NotificationStub::class);
    }

    public function testAssertSentToFailsForEmptyCollection(): void
    {
        $this->expectException(Exception::class);

        $this->fake->assertSentTo(new Collection, NotificationStub::class);
    }

    public function testResettingNotificationId(): void
    {
        $this->fake->send($this->user, $this->notification);

        $id = $this->notification->id;

        $this->fake->send($this->user, $this->notification);

        $this->assertSame($id, $this->notification->id);

        $this->notification->id = null;

        $this->fake->send($this->user, $this->notification);

        $this->assertNotNull($this->notification->id);
        $this->assertNotSame($id, $this->notification->id);
    }

    public function testAssertSentTimes(): void
    {
        $this->fake->assertSentTimes(NotificationStub::class, 0);

        $this->fake->send($this->user, new NotificationStub);

        $this->fake->send($this->user, new NotificationStub);

        $this->fake->send(new UserStub, new NotificationStub);

        $this->fake->assertSentTimes(NotificationStub::class, 3);
    }

    public function testAssertSentToTimes(): void
    {
        $this->fake->assertSentToTimes($this->user, NotificationStub::class, 0);

        $this->fake->send($this->user, new NotificationStub);

        $this->fake->send($this->user, new NotificationStub);

        $this->fake->send($this->user, new NotificationStub);

        $this->fake->assertSentToTimes($this->user, NotificationStub::class, 3);
    }

    public function testAssertSentOnDemandTimes(): void
    {
        $this->fake->assertSentOnDemandTimes(NotificationStub::class, 0);

        $this->fake->send(new AnonymousNotifiable, new NotificationStub);

        $this->fake->send(new AnonymousNotifiable, new NotificationStub);

        $this->fake->send(new AnonymousNotifiable, new NotificationStub);

        $this->fake->assertSentOnDemandTimes(NotificationStub::class, 3);
    }

    public function testAssertSentToOnce(): void
    {
        $this->fake->send($this->user, new NotificationStub);

        $this->fake->assertSentToOnce($this->user, NotificationStub::class);

        $this->fake->send($this->user, new NotificationStub);

        try {
            $this->fake->assertSentToOnce($this->user, NotificationStub::class);
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('Expected [' . NotificationStub::class . '] to be sent 1 times, but was sent 2 times.', $e->getMessage());
        }
    }

    public function testAssertSentOnDemandOnce(): void
    {
        $this->fake->send(new AnonymousNotifiable, new NotificationStub);

        $this->fake->assertSentOnDemandOnce(NotificationStub::class);

        $this->fake->send(new AnonymousNotifiable, new NotificationStub);

        try {
            $this->fake->assertSentOnDemandOnce(NotificationStub::class);
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('Expected [' . NotificationStub::class . '] to be sent 1 times, but was sent 2 times.', $e->getMessage());
        }
    }

    public function testAssertSentToWhenNotifiableHasPreferredLocale(): void
    {
        $user = new LocalizedUserStub;

        $this->fake->send($user, new NotificationStub);

        $this->fake->assertSentTo($user, NotificationStub::class, function (NotificationStub $notification, array $channels, LocalizedUserStub $notifiable, ?string $locale) use ($user): bool {
            return $notifiable === $user && $locale === 'au';
        });
    }

    public function testLocaleIsNotUsedForLaterNotifications(): void
    {
        $this->fake->locale('fr')->send($this->user, new NotificationStub);
        $this->fake->send($this->user, new NotificationStub);

        $notifications = $this->fake->sentNotifications()[UserStub::class][''][NotificationStub::class];

        $this->assertSame(['fr', null], array_column($notifications, 'locale'));
    }

    #[TestWith([false], 'fresh context')]
    #[TestWith([true], 'copied context')]
    public function testLocaleOverridesAreConsumedOnlyInTheSendingCoroutine(bool $copyContext): void
    {
        $this->fake->locale('fr');

        parallel([
            function (): void {
                $this->fake->locale('de');
                usleep(5000);
                $this->fake->send($this->user, new NotificationStub);
            },
            fn () => $this->fake->send($this->user, new NotificationStub),
        ], copyContext: $copyContext);

        $this->assertSame('fr', $this->fake->locale);
        $this->fake->send($this->user, new NotificationStub);
        $this->fake->send($this->user, new NotificationStub);

        $notifications = $this->fake->sentNotifications()[UserStub::class][''][NotificationStub::class];

        $this->assertSame([$copyContext ? 'fr' : null, 'de', 'fr', null], array_column($notifications, 'locale'));
    }

    public function testAssertSentToWhenNotifiableHasFalsyShouldSend(): void
    {
        $user = new LocalizedUserStub;

        $this->fake->send($user, new NotificationWithFalsyShouldSendStub);

        $this->fake->assertNotSentTo($user, NotificationWithFalsyShouldSendStub::class);
    }

    public function testAssertSentToWhenNotifiableHasShouldSendWhenViaIsString(): void
    {
        $user = new LocalizedUserStub;

        $this->fake->send($user, new NotificationWithShouldSendAndStringViaStub);

        $this->fake->assertSentTo($user, NotificationWithShouldSendAndStringViaStub::class);
    }

    public function testEmptyStringChannelDoesNotRecordANotification(): void
    {
        $notification = new class extends NotificationWithShouldSendAndStringViaStub {
            public function via(mixed $notifiable): string
            {
                return '';
            }
        };

        $this->fake->send($this->user, $notification);

        $this->fake->assertNotSentTo($this->user, $notification::class);
    }

    public function testAssertItCanSerializeAndRestoreNotifications(): void
    {
        $this->fake->serializeAndRestore();
        $this->fake->send($this->user, new NotificationWithSerialization('hello'));

        $this->fake->assertSentTo($this->user, NotificationWithSerialization::class, function (NotificationWithSerialization $notification): bool {
            return $notification->value === 'hello-serialized-unserialized';
        });
    }

    public function testConditionableTraitMethods(): void
    {
        $this->assertNull($this->fake->locale);

        $this->fake->when(true, fn (NotificationFake $fake) => $fake->locale('en_US'));

        $this->assertSame('en_US', $this->fake->locale);

        $this->fake->unless(false, fn (NotificationFake $fake) => $fake->locale('en_AU'));

        $this->assertSame('en_AU', $this->fake->locale);
    }
}

class NotificationWithFalsyShouldSendStub extends Notification
{
    /**
     * Get the notification channels.
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Determine whether to send the notification.
     */
    public function shouldSend(mixed $notifiable, string $channel): bool
    {
        return false;
    }
}

class NotificationWithShouldSendAndStringViaStub extends Notification
{
    /**
     * Get the notification channels.
     */
    public function via(mixed $notifiable): string
    {
        return 'mail';
    }

    /**
     * Determine whether to send the notification.
     */
    public function shouldSend(mixed $notifiable, string $channel): bool
    {
        return true;
    }
}

class NotificationWithPropertiesStub extends NotificationStub
{
    /**
     * Create a notification with the given status.
     */
    public function __construct(public string $status)
    {
    }
}

class UserStub extends User
{
}

class LocalizedUserStub extends User implements HasLocalePreference
{
    /**
     * Get the preferred locale.
     */
    public function preferredLocale(): string
    {
        return 'au';
    }
}

class NotificationWithSerialization extends NotificationStub implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification.
     */
    public function __construct(public string $value)
    {
    }

    /**
     * Prepare the notification for serialization.
     */
    public function __serialize(): array
    {
        return ['value' => $this->value . '-serialized'];
    }

    /**
     * Restore the notification after serialization.
     */
    public function __unserialize(array $data): void
    {
        $this->value = $data['value'] . '-unserialized';
    }
}
