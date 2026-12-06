<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Events;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Security\SecurityEvent as SecurityEventContract;
use Hypervel\Support\CarbonImmutable;

use function array_diff_key;
use function array_filter;

/**
 * The event captures occurred_at, ip_address, user_agent and request_id at
 * creation. Event details cannot override these keys, even when a request
 * field was absent.
 */
abstract class SecurityEvent implements SecurityEventContract
{
    use Dispatchable;

    public readonly CarbonImmutable $occurredAt;

    public readonly ?string $ipAddress;

    public readonly ?string $userAgent;

    public readonly ?string $requestId;

    /**
     * Create a new security event.
     */
    public function __construct()
    {
        $request = RequestContext::getOrNull();

        $this->occurredAt = CarbonImmutable::now();
        $this->ipAddress = $request?->ip();
        $this->userAgent = $request?->userAgent();
        $this->requestId = $request?->headers->get('X-Request-ID');
    }

    /**
     * Get the event details and the original request context.
     *
     * @return array<string, mixed>
     */
    public function logContext(): array
    {
        $snapshot = [
            'occurred_at' => $this->occurredAt->toIso8601String(),
            'ip_address' => $this->ipAddress,
            'user_agent' => $this->userAgent,
            'request_id' => $this->requestId,
        ];

        return array_filter($snapshot, static fn (?string $value): bool => $value !== null)
            + array_diff_key($this->eventContext(), $snapshot);
    }

    /**
     * Get the details specific to this event.
     *
     * @return array<string, mixed>
     */
    protected function eventContext(): array
    {
        return [];
    }
}
