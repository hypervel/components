<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Events;

use Hypervel\Context\RequestContext;
use Hypervel\Foundation\Events\SecurityEvent;
use Hypervel\Http\Request;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\TestCase;
use Monolog\Level;

class SecurityEventTest extends TestCase
{
    public function testEventRetainsItsOccurrenceTimeAndRequestAfterTheRequestChanges(): void
    {
        RequestContext::set(Request::create('/original', server: [
            'REMOTE_ADDR' => '192.0.2.1',
            'HTTP_USER_AGENT' => 'Example client',
            'HTTP_X_REQUEST_ID' => 'request-42',
        ]));

        $time = CarbonImmutable::parse('2026-12-01 10:00:00');
        $event = CarbonImmutable::withTestNow($time, static fn () => new SecurityEventWithDetails);
        RequestContext::set(Request::create('/next'));

        $this->assertEquals($time, $event->occurredAt);
        $this->assertSame([
            'occurred_at' => $time->toIso8601String(),
            'ip_address' => '192.0.2.1',
            'user_agent' => 'Example client',
            'request_id' => 'request-42',
            'account_id' => null,
        ], $event->logContext());
    }

    public function testMissingRequestFieldsCannotBeSuppliedByEventDetails(): void
    {
        $event = new SecurityEventWithDetails;

        $this->assertSame([
            'occurred_at' => $event->occurredAt->toIso8601String(),
            'account_id' => null,
        ], $event->logContext());
    }
}

class SecurityEventWithDetails extends SecurityEvent
{
    /**
     * Get the severity of the failed attempt.
     */
    public function severity(): Level
    {
        return Level::Warning;
    }

    /**
     * Describe the failed attempt.
     */
    public function message(): string
    {
        return 'Access denied.';
    }

    /**
     * Get details that overlap the reserved request fields.
     */
    protected function eventContext(): array
    {
        return [
            'occurred_at' => 'overridden',
            'ip_address' => 'overridden',
            'user_agent' => 'overridden',
            'request_id' => 'overridden',
            'account_id' => null,
        ];
    }
}
