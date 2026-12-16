<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Events;

use Carbon\CarbonInterface;

class PassportKeyRotationDue
{
    /**
     * Describe an overdue customer-managed signing key.
     */
    public function __construct(
        public readonly string $tenantKey,
        public readonly string $signingKeyId,
        public readonly CarbonInterface $activatesAt,
    ) {
    }
}
