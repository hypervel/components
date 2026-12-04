<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Context\ReplicableContext;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;

final class TenancyState implements ReplicableContext
{
    public const string CONTEXT_KEY = '__tenancy.state';

    /**
     * Create an immutable tenancy frame.
     */
    public function __construct(
        public readonly ?string $tenantKey = null,
        public readonly bool $bypassed = false,
        public readonly ?DomainRole $role = null,
        public readonly ?ResolutionOutcome $resolution = null,
        public readonly bool $externalStateCleanup = false,
        private readonly (Tenant&Model)|null $tenant = null,
    ) {
    }

    /**
     * Return the established tenant model.
     */
    public function tenant(): (Tenant&Model)|null
    {
        return $this->tenant;
    }

    /**
     * Create a safe frame for a child coroutine.
     */
    public function replicate(): static
    {
        $tenant = $this->tenant?->newInstance([], true)
            ->setRawAttributes($this->tenant->getRawOriginal(), true);

        return new self(
            tenantKey: $this->tenantKey,
            tenant: $tenant,
        );
    }
}
