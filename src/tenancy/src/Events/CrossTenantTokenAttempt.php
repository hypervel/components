<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Foundation\Events\SecurityEvent;
use Monolog\Level;

class CrossTenantTokenAttempt extends SecurityEvent
{
    /**
     * Create a cross-tenant token event.
     */
    public function __construct(
        public readonly string $tokenTenantKey,
        public readonly ?string $currentTenantKey,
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
        return 'An API token crossed tenant boundaries.';
    }

    /**
     * Get additional context for the log entry.
     *
     * @return array{token_tenant_key: string, current_tenant_key: null|string}
     */
    protected function eventContext(): array
    {
        return [
            'token_tenant_key' => $this->tokenTenantKey,
            'current_tenant_key' => $this->currentTenantKey,
        ];
    }
}
