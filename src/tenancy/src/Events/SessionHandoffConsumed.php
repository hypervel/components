<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

class SessionHandoffConsumed
{
    /**
     * Create a session-handoff-consumed event.
     */
    public function __construct(
        public readonly string $tokenId,
        public readonly string $tenantKey,
        public readonly string $userId,
    ) {
    }
}
