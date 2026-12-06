<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;

final readonly class DomainRecord
{
    /**
     * Create an immutable domain cache record.
     */
    public function __construct(
        public string $hostname,
        public string $tenantKey,
        public string $role,
        public bool $isPrimary,
        public DomainCanonicalBehavior $canonicalBehavior,
    ) {
    }

    /**
     * Determine whether this hostname redirects to its role's primary domain.
     */
    public function redirectsToPrimary(): bool
    {
        return ! $this->isPrimary && $this->canonicalBehavior === DomainCanonicalBehavior::Redirect;
    }
}
