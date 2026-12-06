<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Foundation\Events\SecurityEvent;
use Monolog\Level;

class CrossTenantSessionAttempt extends SecurityEvent
{
    /**
     * Create a cross-tenant session event.
     */
    public function __construct(
        public readonly string $guard,
        public readonly string $boundTenantKey,
        public readonly string $currentTenantKey,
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
        return "Authenticated [{$this->guard}] session crossed tenant boundaries.";
    }

    /**
     * Get additional context for the log entry.
     *
     * @return array{guard: string, bound_tenant_key: string, current_tenant_key: string}
     */
    protected function eventContext(): array
    {
        return [
            'guard' => $this->guard,
            'bound_tenant_key' => $this->boundTenantKey,
            'current_tenant_key' => $this->currentTenantKey,
        ];
    }
}
