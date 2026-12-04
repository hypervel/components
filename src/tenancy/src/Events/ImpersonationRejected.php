<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Foundation\Events\SecurityEvent;
use Monolog\Level;

class ImpersonationRejected extends SecurityEvent
{
    /**
     * Create a rejected impersonation event.
     */
    public function __construct(
        public readonly ?string $tokenId,
        public readonly ?string $currentTenantKey,
        public readonly ?string $currentHost,
        public readonly string $reason,
    ) {
        parent::__construct();
    }

    /**
     * Get the severity level for this security event.
     */
    public function severity(): Level
    {
        return Level::Warning;
    }

    /**
     * Get the log message for this security event.
     */
    public function message(): string
    {
        return 'An impersonation attempt was rejected.';
    }

    /**
     * Get additional context for the log entry.
     *
     * @return array{token_id: null|string, current_tenant_key: null|string, current_host: null|string, reason: string}
     */
    protected function eventContext(): array
    {
        return [
            'token_id' => $this->tokenId,
            'current_tenant_key' => $this->currentTenantKey,
            'current_host' => $this->currentHost,
            'reason' => $this->reason,
        ];
    }
}
