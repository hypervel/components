<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Foundation\Events\SecurityEvent;
use Monolog\Level;

class UntrustedTenantHeaderAttempt extends SecurityEvent
{
    /**
     * Create an untrusted tenant-header event.
     */
    public function __construct(
        public readonly string $tenantKey,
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
        return "Untrusted request attempted to select tenant [{$this->tenantKey}].";
    }

    /**
     * Get additional context for the log entry.
     *
     * @return array{tenant_key: string}
     */
    protected function eventContext(): array
    {
        return [
            'tenant_key' => $this->tenantKey,
        ];
    }
}
