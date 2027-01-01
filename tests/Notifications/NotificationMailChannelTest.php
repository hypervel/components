<?php

declare(strict_types=1);

namespace Hypervel\Tests\Notifications;

use Hypervel\Contracts\Mail\Factory as MailFactory;
use Hypervel\Mail\Markdown;
use Hypervel\Mail\Message;
use Hypervel\Notifications\Channels\MailChannel;
use Hypervel\Notifications\Messages\MailMessage;
use Hypervel\Notifications\Notification;
use Hypervel\Support\ClassInvoker;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Email;

class NotificationMailChannelTest extends TestCase
{
    use VerifiesDoubles;

    public function testBuildMessageAddsTagsAndStringifiesMetadata(): void
    {
        $channel = new MailChannel(
            Double::for(MailFactory::class)->strict(),
            Double::for(Markdown::class)->strict(),
        );
        $message = new Email;
        $notifiable = new class {
            public function routeNotificationFor(string $driver, Notification $notification): string
            {
                return 'taylor@hypervel.org';
            }
        };
        $notification = new Notification;
        $mailMessage = (new MailMessage)
            ->view('0')
            ->subject('0')
            ->tag('release')
            ->metadata('attempts', 2);

        $invoker = new ClassInvoker($channel);
        $this->assertSame('0', $invoker->buildView($mailMessage));
        $invoker->buildMessage(
            new Message($message),
            $notifiable,
            $notification,
            $mailMessage,
        );

        $this->assertSame('0', $message->getSubject());
        $tagHeader = $message->getHeaders()->get('X-Tag');
        $this->assertInstanceOf(TagHeader::class, $tagHeader);
        $this->assertSame('release', $tagHeader->getBody());

        $metadataHeader = $message->getHeaders()->get('X-Metadata-attempts');
        $this->assertInstanceOf(MetadataHeader::class, $metadataHeader);
        $this->assertSame('2', $metadataHeader->getBody());
    }
}
