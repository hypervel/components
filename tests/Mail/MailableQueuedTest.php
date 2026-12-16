<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mail;

use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Queue\Queue as QueueContract;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\View\Factory;
use Hypervel\Mail\Mailable;
use Hypervel\Mail\Mailer;
use Hypervel\Mail\SendQueuedMailable;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Attributes\DeleteWhenMissingModels;
use Hypervel\Queue\Attributes\FailOnTimeout;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Testing\Fakes\QueueFake;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Laravel\SerializableClosure\SerializableClosure;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

use function hash;

class MailableQueuedTest extends TestCase
{
    use VerifiesDoubles;

    public function testUninitializedCommitOptionLeavesTheQueueDefaultInEffect(): void
    {
        $mailable = new class extends Mailable implements ShouldQueue {
            public ?bool $afterCommit;
        };

        $this->assertNull((new SendQueuedMailable($mailable))->afterCommit);
    }

    public function testQueuedMailableSent(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStub;
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);
    }

    public function testQueuedMailableWithAttachmentSent(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStub;
        $attachmentOption = ['mime' => 'image/jpeg', 'as' => 'bar.jpg'];
        $mailable->attach('foo.jpg', $attachmentOption);
        $this->assertIsArray($mailable->attachments);
        $this->assertCount(1, $mailable->attachments);
        $this->assertEquals($mailable->attachments[0]['options'], $attachmentOption);
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);
    }

    public function testQueuedMailableReceivesMailableInstance(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStub;
        $mailer->send($mailable);

        $queueFake->assertPushed(SendQueuedMailable::class, function (SendQueuedMailable $job) use ($mailable): bool {
            return $job->mailable === $mailable;
        });
    }

    public function testManualFailureWithoutAnExceptionReachesTheMailable(): void
    {
        $mailable = new class extends Mailable {
            public array $failures = [];

            /**
             * Record the failed mailable.
             */
            public function failed(?Throwable $exception): void
            {
                $this->failures[] = $exception;
            }
        };

        (new SendQueuedMailable($mailable))->failed(null);

        $this->assertSame([null], $mailable->failures);
    }

    public function testQueuedMailableWithAttachmentFromDiskSent(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStub;
        $attachmentOption = ['mime' => 'image/jpeg', 'as' => 'bar.jpg'];

        $mailable->attachFromStorage('/', 'foo.jpg', $attachmentOption);

        $this->assertIsArray($mailable->diskAttachments);
        $this->assertCount(1, $mailable->diskAttachments);
        $this->assertEquals($mailable->diskAttachments[0]['options'], $attachmentOption);

        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);
    }

    public function testQueuedMailableForwardsMessageGroupFromMethodToQueueJob(): void
    {
        $mockedMessageGroupId = 'group-1';

        $mailable = $this->getMockBuilder(MailableQueueableStubWithMessageGroup::class)->onlyMethods(['messageGroup'])->getMock();
        $mailable->expects($this->once())->method('messageGroup')->willReturn($mockedMessageGroupId);

        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertEquals($mockedMessageGroupId, $pushedJob->messageGroup);
    }

    public function testQueuedMailableForwardsMessageGroupFromPropertyOverridingMethodToQueueJob(): void
    {
        $mockedMessageGroupId = 'group-1';

        // Ensure the messageGroup method is not called when a messageGroup property is provided.
        $mailable = $this->getMockBuilder(MailableQueueableStubWithMessageGroup::class)->onlyMethods(['messageGroup'])->getMock();
        $mailable->expects($this->never())->method('messageGroup')->willReturn('this-should-not-be-used');
        $mailable->onGroup($mockedMessageGroupId);

        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertEquals($mockedMessageGroupId, $pushedJob->messageGroup);
    }

    public function testQueuedMailableForwardsDeduplicatorToQueueJob(): void
    {
        $mockedDeduplicator = fn (string $payload, string $queue): string => 'deduplication-id-1';

        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = (new MailableQueueableStub)->withDeduplicator($mockedDeduplicator);
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertInstanceOf(SerializableClosure::class, $pushedJob->deduplicator);
        $this->assertEquals($mockedDeduplicator, $pushedJob->deduplicator->getClosure());
    }

    public function testQueuedMailableRespectsDelayAttribute(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStubWithDelayAttribute;
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertSame(30, $pushedJob->delay);
    }

    public function testQueuedMailableDelayPropertyOverridesAttribute(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStubWithDelayAttribute;
        $mailable->delay = 60;
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertSame(60, $pushedJob->delay);
    }

    public function testQueuedMailableRespectsQueueAndConnectionAttributes(): void
    {
        $queueFake = new MailableQueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStubWithQueueAndConnectionAttributes;
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn('mail-queue', SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertSame('redis', $queueFake->connectionName);
        $this->assertSame('mail-queue', $pushedJob->queue);
        $this->assertSame('redis', $pushedJob->connection);
    }

    public function testDelayedQueuedMailableRespectsQueueAndConnectionAttributes(): void
    {
        $queueFake = new MailableQueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStubWithDelayQueueAndConnectionAttributes;
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn('delayed-mail-queue', SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertSame('sqs', $queueFake->connectionName);
        $this->assertSame('delayed-mail-queue', $pushedJob->queue);
        $this->assertSame('sqs', $pushedJob->connection);
        $this->assertSame(30, $pushedJob->delay);
    }

    public function testQueuedMailablePreservesZeroQueueAndDefaultsEmptyQueue(): void
    {
        $zeroQueue = new QueueFake($this->app);
        (new MailableQueueableStub)->onQueue('0')->queue($zeroQueue);

        $zeroQueue->assertPushedOn('0', SendQueuedMailable::class);

        $defaultQueue = new QueueFake($this->app);
        (new MailableQueueableStub)->onQueue('')->queue($defaultQueue);

        $defaultQueue->assertPushedOn(null, SendQueuedMailable::class);
    }

    public function testDelayedMailablePreservesZeroQueueAndDefaultsEmptyQueue(): void
    {
        $zeroQueue = new QueueFake($this->app);
        (new MailableQueueableStub)->onQueue('0')->later(10, $zeroQueue);

        $zeroQueue->assertPushedOn('0', SendQueuedMailable::class);

        $defaultQueue = new QueueFake($this->app);
        (new MailableQueueableStub)->onQueue('')->later(10, $defaultQueue);

        $defaultQueue->assertPushedOn(null, SendQueuedMailable::class);
    }

    public function testQueuedMailableAcceptsImmutableRetryUntilProperty(): void
    {
        $retryUntil = CarbonImmutable::parse('2026-07-23 12:34:56');
        $mailable = new MailableQueueableStubWithRetryUntil;
        $mailable->retryUntil = $retryUntil;

        $this->assertSame(
            $retryUntil,
            (new SendQueuedMailable($mailable))->retryUntil()
        );
    }

    public function testQueuedMailableForwardsDeduplicationIdMethodToQueueJob(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);
        $mailable = new MailableQueueableStubWithDeduplication;
        $queueFake->assertNothingPushed();
        $mailer->send($mailable);
        $queueFake->assertPushedOn(null, SendQueuedMailable::class);

        $pushedJob = $queueFake->pushed(SendQueuedMailable::class)->first();
        $this->assertInstanceOf(SerializableClosure::class, $pushedJob->deduplicator);

        $deduplicator = $pushedJob->deduplicator->getClosure();
        $this->assertSame(
            $mailable->deduplicationId('payload', 'queue'),
            $deduplicator('payload', 'queue')
        );
    }

    public function testQueueSetsBackedEnumQueueOnMailable(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);

        $mailer->queue(new MailableQueueableStub, MailableQueue::Emails);

        $queueFake->assertPushedOn('emails', SendQueuedMailable::class);
    }

    public function testLaterSetsQueueOnMailable(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);

        $mailer->later(60, new MailableQueueableStub, 'emails');

        $queueFake->assertPushed(SendQueuedMailable::class, function (SendQueuedMailable $job): bool {
            return $job->queue === 'emails';
        });
    }

    public function testLaterWithoutQueueUsesDefault(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);

        $mailer->later(60, new MailableQueueableStub);

        $queueFake->assertPushed(SendQueuedMailable::class, function (SendQueuedMailable $job): bool {
            return $job->queue === null;
        });
    }

    public function testQueuedMailableRespectsDeleteWhenMissingModelsAndFailOnTimeoutAttributes(): void
    {
        $job = new SendQueuedMailable(new MailableQueueableStubWithFailureAttributes);

        $this->assertTrue($job->deleteWhenMissingModels);
        $this->assertTrue($job->failOnTimeout);
    }

    public function testQueuedMailableRespectsDeleteWhenMissingModelsAndFailOnTimeoutProperties(): void
    {
        $job = new SendQueuedMailable(new MailableQueueableStubWithFailureProperties);

        $this->assertTrue($job->deleteWhenMissingModels);
        $this->assertTrue($job->failOnTimeout);
    }

    public function testQueuedMailableRespectsCountCrashesAsExceptions(): void
    {
        $this->assertTrue((new SendQueuedMailable(new MailableQueueableStubWithCountCrashesAttribute))->countCrashesAsExceptions);
        $this->assertTrue((new SendQueuedMailable(new MailableQueueableStubWithCountCrashesProperty))->countCrashesAsExceptions);
        $this->assertFalse((new SendQueuedMailable(new MailableQueueableStub))->countCrashesAsExceptions);
    }

    public function testQueueMethodsPreserveStringAndEnumQueueNames(): void
    {
        $queueFake = new QueueFake($this->app);
        $mailer = $this->createMailer($queueFake);

        $mailer->queue(new MailableQueueableStub, 'queue-string');
        $mailer->onQueue('on-queue', new MailableQueueableStub);
        $mailer->onQueue(MailableQueue::Emails, new MailableQueueableStub);
        $mailer->queueOn('queue-on', new MailableQueueableStub);
        $mailer->queueOn(MailableQueue::Emails, new MailableQueueableStub);
        $mailer->later(60, new MailableQueueableStub, 'later-string');
        $mailer->later(60, new MailableQueueableStub, MailableQueue::Emails);
        $mailer->laterOn('later-on', 60, new MailableQueueableStub);
        $mailer->laterOn(MailableQueue::Emails, 60, new MailableQueueableStub);

        $this->assertSame(
            [
                'queue-string',
                'on-queue',
                'emails',
                'queue-on',
                'emails',
                'later-string',
                'emails',
                'later-on',
                'emails',
            ],
            $queueFake->pushed(SendQueuedMailable::class)
                ->map(fn (SendQueuedMailable $job): ?string => $job->queue)
                ->all()
        );
    }

    /**
     * Get the mailer constructor arguments.
     */
    protected function getMocks(): array
    {
        return ['smtp', Double::for(Factory::class)->strict(), Double::for(TransportInterface::class)->strict()];
    }

    /**
     * Create a mailer using the given queue.
     */
    protected function createMailer(QueueFake $queueFake): Mailer
    {
        return (new Mailer(...$this->getMocks()))->setQueue($queueFake);
    }
}

class MailableQueueableStub extends Mailable implements ShouldQueue
{
    use Queueable;

    /**
     * Build the message.
     */
    public function build(): static
    {
        $this->subject('lorem ipsum')
            ->html('foo bar baz')
            ->to('foo@example.tld');

        return $this;
    }
}

enum MailableQueue: string
{
    case Emails = 'emails';
}

class MailableQueueableStubWithMessageGroup extends Mailable implements ShouldQueue
{
    use Queueable;

    /**
     * Build the message.
     */
    public function build(): static
    {
        $this->subject('lorem ipsum')
            ->html('foo bar baz')
            ->to('foo@example.tld');

        return $this;
    }

    /**
     * Get the message group identifier.
     */
    public function messageGroup(): string
    {
        return 'group-1';
    }
}

#[Delay(30)]
class MailableQueueableStubWithDelayAttribute extends Mailable implements ShouldQueue
{
    use Queueable;

    /**
     * Build the message.
     */
    public function build(): static
    {
        $this->subject('lorem ipsum')
            ->html('foo bar baz')
            ->to('foo@example.tld');

        return $this;
    }
}

class MailableQueueableStubWithDeduplication extends Mailable implements ShouldQueue
{
    use Queueable;

    /**
     * Build the message.
     */
    public function build(): static
    {
        $this->subject('lorem ipsum')
            ->html('foo bar baz')
            ->to('foo@example.tld');

        return $this;
    }

    /**
     * Get the message deduplication identifier.
     */
    public function deduplicationId(string $payload, string $queue): string
    {
        return hash('sha256', $payload);
    }
}

class MailableQueueableStubWithRetryUntil extends MailableQueueableStub
{
    public CarbonImmutable $retryUntil;
}

#[Connection('redis')]
#[QueueAttribute('mail-queue')]
class MailableQueueableStubWithQueueAndConnectionAttributes extends MailableQueueableStub
{
}

#[DeleteWhenMissingModels]
#[FailOnTimeout]
class MailableQueueableStubWithFailureAttributes extends MailableQueueableStub
{
}

class MailableQueueableStubWithFailureProperties extends MailableQueueableStub
{
    public bool $deleteWhenMissingModels = true;

    public bool $failOnTimeout = true;
}

#[CountCrashesAsExceptions]
class MailableQueueableStubWithCountCrashesAttribute extends MailableQueueableStub
{
}

class MailableQueueableStubWithCountCrashesProperty extends MailableQueueableStub
{
    public bool $countCrashesAsExceptions = true;
}

#[Connection('sqs')]
#[Delay(30)]
#[QueueAttribute('delayed-mail-queue')]
class MailableQueueableStubWithDelayQueueAndConnectionAttributes extends MailableQueueableStub
{
}

class MailableQueueFake extends QueueFake
{
    public ?string $connectionName = null;

    /**
     * Record the selected queue connection.
     */
    public function connection(mixed $value = null): QueueContract
    {
        $this->connectionName = $value;

        return parent::connection($value);
    }
}
