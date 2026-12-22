<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;

use function in_array;
use function is_string;

class TenantObserver
{
    /**
     * Prepare and validate a new tenant root.
     */
    public function creating(Tenant $tenant): void
    {
        $key = $tenant->getTenantKey();

        if (! Tenant::isCanonicalKey($key)) {
            throw TenantLifecycleException::illegalInitialKey($key);
        }

        if ($key === Tenant::LANDLORD_KEY) {
            throw TenantLifecycleException::reservedLandlordKey();
        }

        $status = $tenant->getAttribute('status');

        if (! $status instanceof TenantStatus
            || ! in_array($status, [TenantStatus::Provisioning, TenantStatus::Active], true)) {
            throw TenantLifecycleException::illegalInitialStatus(
                $status instanceof TenantStatus || is_string($status) ? $status : null,
            );
        }

        if ($tenant->getAttribute('slug') === null || $tenant->getAttribute('slug') === '') {
            $tenant->setAttribute('slug', $tenant->shortKey());
        }

        if ($tenant->getAttribute('settings') === null) {
            $tenant->setAttribute('settings', []);
        }

        if ($tenant->getAttribute('activated_at') !== null) {
            throw TenantLifecycleException::directWrite('activated_at');
        }

        // A second-granular lifecycle marker must never predate the transition.
        $tenant->setAttribute(
            'activated_at',
            $status === TenantStatus::Active
                ? CarbonImmutable::now()->ceilSecond()
                : null,
        );

        if ($tenant->getAttribute('archived_at') !== null
            || $tenant->getAttribute('purge_eligible_at') !== null) {
            throw TenantLifecycleException::directWrite('archived_at/purge_eligible_at');
        }

        if ($tenant->getAttribute('purge_started_at') !== null) {
            throw TenantLifecycleException::directWrite('purge_started_at');
        }

        if (! $tenant->lifecycleMutationAllowed()) {
            foreach (['imported_manifest_hash', 'import_finalization'] as $column) {
                if ($tenant->getAttribute($column) !== null) {
                    throw TenantLifecycleException::directWrite($column);
                }
            }
        }
    }

    /**
     * Guard an existing tenant-root update.
     */
    public function updating(Tenant $tenant): void
    {
        if ($tenant->isDirty($tenant->getKeyName())) {
            throw TenantLifecycleException::directWrite($tenant->getKeyName());
        }

        if ($tenant->lifecycleMutationAllowed()) {
            return;
        }

        /** @var TenantStatus $status */
        $status = $tenant->getOriginal('status');
        /** @var ?string $manifestHash */
        $manifestHash = $tenant->getRawOriginal('imported_manifest_hash');

        if (Tenant::isWriteFrozenState($status, $manifestHash)) {
            if ($status === TenantStatus::Archived) {
                throw TenantArchivedException::forWrite($tenant::class);
            }

            throw TenantLifecycleException::importShellWrite($tenant::class);
        }

        foreach (['status', 'activated_at', 'archived_at', 'purge_eligible_at', 'purge_started_at', 'imported_manifest_hash', 'import_finalization'] as $column) {
            if ($tenant->isDirty($column)) {
                throw TenantLifecycleException::directWrite($column);
            }
        }
    }

    /**
     * Reject ordinary tenant-root deletion.
     */
    public function deleting(Tenant $tenant): never
    {
        throw TenantLifecycleException::rootDeletion();
    }
}
