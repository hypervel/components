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
     * Retain the frame's scope and resolution with a refreshed tenant model.
     */
    public function withTenant(Tenant&Model $tenant): self
    {
        return new self(
            tenantKey: $tenant->getTenantKey(),
            bypassed: $this->bypassed,
            role: $this->role,
            resolution: $this->resolution,
            externalStateCleanup: $this->externalStateCleanup,
            tenant: $tenant,
        );
    }

    /**
     * Create a safe frame for a child coroutine.
     */
    public function replicate(): static
    {
        // A persisted tenant passes its saved lifecycle state to the child.
        $source = $this->tenant;
        $tenant = $source?->newInstance([], $source->exists)
            ->setRawAttributes($source->exists ? $source->getRawOriginal() : $source->getAttributes(), $source->exists);

        return new self(
            tenantKey: $this->tenantKey,
            tenant: $tenant,
        );
    }
}
