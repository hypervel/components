<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Mail\Mailpit;

use Hypervel\Foundation\Testing\Concerns\InteractsWithMailpit;
use Hypervel\Mail\Message;
use Hypervel\Support\Facades\Mail;
use Hypervel\Testbench\TestCase;

use function Hypervel\Coroutine\parallel;

class SmtpDeliveryTest extends TestCase
{
    use InteractsWithMailpit;

    public function testConcurrentSendsDeliverEachMessageToItsRecipient(): void
    {
        $expected = [
            'alice@' . $this->mailpitDomain => ['Order shipped', 'Your order is on its way.'],
            'bob@' . $this->mailpitDomain => ['Invoice ready', 'Your invoice is available.'],
        ];
        $sends = [];

        foreach ($expected as $address => [$subject, $body]) {
            $sends[] = static fn () => Mail::raw($body, static fn (Message $message) => $message->to($address)->subject($subject));
        }

        parallel($sends);

        $messages = $this->mailpitMessages();
        $this->assertCount(2, $messages);

        $received = [];
        foreach ($messages as $message) {
            $this->assertCount(1, $message['To']);
            $received[$message['To'][0]['Address']] = [$message['Subject'], $message['Text']];
        }

        foreach ($expected as $address => [$subject, $body]) {
            $this->assertSame([$subject, $body . "\r\n"], $received[$address] ?? null);
        }
    }
}
