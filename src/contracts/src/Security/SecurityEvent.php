<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Security;

use Monolog\Level;

interface SecurityEvent
{
    /**
     * Get the severity level for this security event.
     */
    public function severity(): Level;

    /**
     * Get the log message for this security event.
     */
    public function message(): string;

    /**
     * Get the context to record with the event.
     *
     * @return array<string, mixed>
     */
    public function logContext(): array;
}
