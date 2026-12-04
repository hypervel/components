<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use DateTimeInterface;
use Hypervel\Tenancy\Enums\TenantStatus;

interface Tenant
{
    /**
     * Return the tenant's stable internal identity.
     */
    public function getTenantKey(): string;

    /**
     * Return the canonical compact spelling of the stable key.
     */
    public function shortKey(): string;

    /**
     * Return the tenant's public mutable identifier.
     */
    public function getTenantIdentifier(): string;

    /**
     * Determine whether the tenant may resolve on a public surface.
     */
    public function isActive(): bool;

    /**
     * Return the tenant's lifecycle status.
     */
    public function getTenantStatus(): TenantStatus;

    /**
     * Return when the tenant most recently became active.
     */
    public function getTenantActivatedAt(): ?DateTimeInterface;

    /**
     * Determine whether this is the landlord tenant.
     */
    public function isLandlord(): bool;
}
