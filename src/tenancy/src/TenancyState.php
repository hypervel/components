<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Context\ReplicableContext;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant as TenantModel;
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
        public readonly ?string $finalizingManifestHash = null,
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
            finalizingManifestHash: $this->finalizingManifestHash,
        );
    }

    /**
     * Determine whether this frame may finish setup on the exact restored shell.
     *
     * @internal
     */
    public function isFinalizingImport(TenantModel $target): bool
    {
        $current = $this->tenant;

        return $this->finalizingManifestHash !== null
            && $current instanceof TenantModel
            && $this->matchesImportShell($current)
            && ($current === $target || $this->matchesImportShell($target));
    }

    /**
     * Match both the current tenant and any freshly locked copy against this restore.
     */
    private function matchesImportShell(TenantModel $tenant): bool
    {
        return $tenant->getTenantKey() === $this->tenantKey
            && $tenant->status === TenantStatus::Provisioning
            && $tenant->imported_manifest_hash === $this->finalizingManifestHash
            && isset($tenant->import_finalization['skipped_rows']);
    }

    /**
     * Clone a tenant model into a detached snapshot preserving its saved or unsaved attributes.
     *
     * @internal
     */
    public static function cloneTenant(Tenant&Model $tenant): Tenant&Model
    {
        $copy = $tenant->newInstance([], $tenant->exists);
        $copy->wasRecentlyCreated = $tenant->wasRecentlyCreated;

        return $copy->setRawAttributes(
            $tenant->exists ? $tenant->getRawOriginal() : $tenant->getAttributes(),
            $tenant->exists,
        );
    }

    /**
     * Create a safe frame for a child coroutine.
     */
    public function replicate(): static
    {
        return new self(
            tenantKey: $this->tenantKey,
            tenant: $this->tenant !== null ? self::cloneTenant($this->tenant) : null,
        );
    }
}
