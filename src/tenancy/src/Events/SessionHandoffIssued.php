<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

class SessionHandoffIssued
{
    /**
     * Create a session-handoff-issued event.
     */
    public function __construct(
        public readonly string $tokenId,
        public readonly string $tenantKey,
        public readonly string $userId,
        public readonly string $sourceHost,
        public readonly string $targetHost,
    ) {
    }
}
