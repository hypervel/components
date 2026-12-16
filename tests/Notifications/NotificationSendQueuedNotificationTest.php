<?php

declare(strict_types=1);

namespace Hypervel\Tests\Notifications;

use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\ChannelManager;
use Hypervel\Notifications\Notification;
use Hypervel\Notifications\SendQueuedNotifications;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\FailOnTimeout;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Tests\Notifications\Fixtures\Models\NotifiableUser;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Throwable;

use function serialize;

class NotificationSendQueuedNotificationTest extends TestCase
{
    use VerifiesDoubles;

    public function testUninitializedCommitOptionLeavesTheQueueDefaultInEffect(): void
    {
        $notification = new class extends Notification {
            public ?bool $afterCommit;
        };

        $this->assertNull((new SendQueuedNotifications([], $notification))->afterCommit);
    }

    public function testManualFailureWithoutAnExceptionReachesTheNotification(): void
    {
        $notification = new class extends Notification {
            public array $failures = [];

            /**
             * Record the failed notification.
             */
            public function failed(?Throwable $exception): void
            {
                $this->failures[] = $exception;
            }
        };

        (new SendQueuedNotifications('notifiable', $notification))->failed(null);

        $this->assertSame([null], $notification->failures);
    }

    public function testNotificationsCanBeSent(): void
    {
        $notification = new TestNotification;
        $job = new SendQueuedNotifications('notifiables', $notification);
        $manager = Double::for(ChannelManager::class)->strict();
        $manager->expects('sendNow')->with(Argument::all(function (mixed $notifiables, mixed $notification, ?array $channels): bool {
            return $notifiables instanceof Collection && $notifiables->toArray() === ['notifiables']
                && $notification instanceof TestNotification
                && $channels === null;
        }));
        $job->handle($manager);
    }

    public function testSerializationOfNotifiableModel(): void
    {
        $notifiable = (new NotifiableUser)->forceFill(['id' => 1]);
        $identifier = new ModelIdentifier(NotifiableUser::class, [1], [], null);
        $serializedIdentifier = serialize($identifier);

        $job = new SendQueuedNotifications($notifiable, new TestNotification);
        $serialized = serialize($job);

        $this->assertStringContainsString($serializedIdentifier, $serialized);
    }

    public function testSerializationOfNormalNotifiable(): void
    {
        $notifiable = new AnonymousNotifiable;
        $serializedNotifiable = serialize($notifiable);

        $job = new SendQueuedNotifications($notifiable, new TestNotification);
        $serialized = serialize($job);

        $this->assertStringContainsString($serializedNotifiable, $serialized);
    }

    public function testNotificationCanSetMaxExceptions(): void
    {
        $notifiable = new NotifiableUser;
        $notification = new class {
            public int $maxExceptions = 23;
        };

        $job = new SendQueuedNotifications($notifiable, $notification);

        $this->assertEquals(23, $job->maxExceptions);
    }

    public function testNotificationRespectsFailOnTimeoutAttribute(): void
    {
        $job = new SendQueuedNotifications(new NotifiableUser, new FailOnTimeoutNotification);

        $this->assertTrue($job->failOnTimeout);
    }

    public function testNotificationRespectsCountCrashesAsExceptions(): void
    {
        $this->assertTrue((new SendQueuedNotifications(new NotifiableUser, new CountCrashesAttributeNotification))->countCrashesAsExceptions);
        $this->assertTrue((new SendQueuedNotifications(new NotifiableUser, new CountCrashesPropertyNotification))->countCrashesAsExceptions);
        $this->assertFalse((new SendQueuedNotifications(new NotifiableUser, new TestNotification))->countCrashesAsExceptions);
    }

    public function testNotificationAcceptsImmutableRetryUntilMethod(): void
    {
        $retryUntil = CarbonImmutable::parse('2026-07-23 12:34:56');
        $notification = new TestNotificationWithRetryUntil($retryUntil);

        $this->assertSame(
            $retryUntil,
            (new SendQueuedNotifications('notifiable', $notification))->retryUntil()
        );
    }
}

class TestNotification extends Notification
{
}

#[FailOnTimeout]
class FailOnTimeoutNotification extends Notification
{
}

#[CountCrashesAsExceptions]
class CountCrashesAttributeNotification extends Notification
{
}

class CountCrashesPropertyNotification extends Notification
{
    public bool $countCrashesAsExceptions = true;
}

class TestNotificationWithRetryUntil extends Notification
{
    /**
     * Create a notification with a retry deadline.
     */
    public function __construct(
        private CarbonImmutable $retryUntil
    ) {
    }

    /**
     * Get the retry deadline.
     */
    public function retryUntil(): CarbonImmutable
    {
        return $this->retryUntil;
    }
}
