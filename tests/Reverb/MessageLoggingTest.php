<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb;

use Hypervel\Console\OutputStyle;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Reverb\Loggers\CliLogger;
use Hypervel\Reverb\Loggers\StandardLogger;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Redactor;
use Hypervel\Testbench\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function json_encode;

class MessageLoggingTest extends TestCase
{
    public function testLoggersProtectSubscriptionCredentialsAndNestedFields(): void
    {
        $message = json_encode(['event' => 'pusher:subscribe', 'data' => [
            'auth' => 'private',
            'channel_data' => json_encode(['password' => 'private', 'id' => 42]),
        ]]);
        $records = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $record) use (&$records) {
            $records[] = $record->context;
        });

        $logger = new StandardLogger;
        $logger->message($message);
        $logger->message('{"event":"pusher:ping","data":""}');
        $logger->message('{"data":{"auth":"private"');

        $this->assertSame(['auth' => 'REDACTED', 'channel_data' => ['password' => 'REDACTED', 'id' => 42]], $records[0]['data']);
        $this->assertSame('', $records[1]['data']);
        $this->assertSame('OMITTED', $records[2]['message']);

        $output = new BufferedOutput;
        (new CliLogger(new OutputStyle(new ArrayInput([]), $output), new Redactor))->message($message);
        $text = $output->fetch();
        $this->assertStringContainsString('REDACTED', $text);
        $this->assertStringNotContainsString('private', $text);
    }
}
