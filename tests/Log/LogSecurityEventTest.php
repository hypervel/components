<?php

declare(strict_types=1);

namespace Hypervel\Tests\Log;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Security\SecurityEvent;
use Hypervel\Log\Listeners\LogSecurityEvent;
use Hypervel\Testbench\TestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\Attributes\TestWith;

class LogSecurityEventTest extends TestCase
{
    /**
     * Configure the default and dedicated log channels.
     */
    protected function defineEnvironment(Application $app): void
    {
        $channel = ['driver' => 'monolog', 'handler' => TestHandler::class];

        $app->make('config')->set([
            'logging.default' => 'application',
            'logging.channels.application' => $channel,
            'logging.channels.audit' => $channel,
        ]);
    }

    #[TestWith([[], 'application'])]
    #[TestWith([['security_channel' => null], 'application'])]
    #[TestWith([['security_channel' => 'audit'], 'audit'])]
    public function testLogsTheConcreteEventToTheSelectedChannel(array $settings, string $expectedChannel): void
    {
        $logging = config('logging');
        unset($logging['security_channel']);
        config(['logging' => $settings + $logging]);

        $events = $this->app->make('events');
        $events->listen(RejectedAccessAttempt::class, LogSecurityEvent::class);
        $observed = null;
        $events->listen(SecurityEvent::class, static function (SecurityEvent $event) use (&$observed): void {
            $observed = $event;
        });

        $event = new RejectedAccessAttempt;
        $events->dispatch($event);

        $handler = $this->app->make('log')->channel($expectedChannel)->getLogger()->getHandlers()[0];
        $records = $handler->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame(Level::Notice, $records[0]->level);
        $this->assertSame('Access denied.', $records[0]->message);
        $this->assertSame(['security_event' => RejectedAccessAttempt::class, 'account_id' => 42], $records[0]->context);
        $this->assertSame($event, $observed);
    }
}

class RejectedAccessAttempt implements SecurityEvent
{
    /**
     * Get the severity of the rejected attempt.
     */
    public function severity(): Level
    {
        return Level::Notice;
    }

    /**
     * Describe the rejected attempt.
     */
    public function message(): string
    {
        return 'Access denied.';
    }

    /**
     * Get the details supplied by the event.
     */
    public function logContext(): array
    {
        return ['security_event' => 'overridden', 'account_id' => 42];
    }
}
