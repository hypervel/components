<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Hypervel\Tenancy\Enums\TenantStatus;

use function array_map;
use function implode;

class TenantLifecycleException extends TenancyException
{
    /**
     * Create an exception for an invalid initial status.
     */
    public static function illegalInitialStatus(TenantStatus|string|null $status): self
    {
        $value = $status instanceof TenantStatus ? $status->value : ($status ?? 'null');

        return new self("A tenant cannot be created with status [{$value}]. Create it as [active] or [provisioning], then use the lifecycle action that owns the requested transition.");
    }

    /**
     * Create an exception for an invalid initial key.
     */
    public static function illegalInitialKey(string $key): self
    {
        return new self("A tenant cannot be created with key [{$key}]. Omit the key to use package UUIDv7 generation, or supply a canonical lowercase UUIDv7.");
    }

    /**
     * Create an exception for the reserved landlord key.
     */
    public static function reservedLandlordKey(): self
    {
        return new self('The nil UUID is reserved for the landlord tenant created by the package migration or recovered by LandlordSeeder. Create ordinary tenants without that key.');
    }

    /**
     * Create an exception for an invalid lifecycle transition.
     *
     * @param list<TenantStatus> $allowed
     */
    public static function illegalTransition(
        TenantStatus $current,
        TenantStatus $requested,
        string $action,
        array $allowed,
    ): self {
        $allowedStatuses = implode(', ', array_map(
            static fn (TenantStatus $status): string => $status->value,
            $allowed,
        ));

        return new self("Cannot move a tenant from [{$current->value}] to [{$requested->value}] through [{$action}]. This action accepts: {$allowedStatuses}.");
    }

    /**
     * Create an exception for cancelling a provisioning tenant through a lifecycle action.
     */
    public static function provisioningCancellation(): self
    {
        return new self('A Provisioning tenant has never served and cannot be suspended or archived. Review a fresh purge plan, then use the immediate purge workflow to cancel it.');
    }

    /**
     * Create an exception for a direct lifecycle-column write.
     */
    public static function directWrite(string $column): self
    {
        return new self("Tenant column [{$column}] is owned by lifecycle and import actions. Use the matching action instead of writing it directly.");
    }

    /**
     * Create an exception for an ordinary write to an incomplete import shell.
     */
    public static function importShellWrite(string $model): self
    {
        return new self("Cannot write [{$model}] while its tenant is an incomplete import shell. Resume or retry the import, or explicitly purge the failed shell.");
    }

    /**
     * Create an exception for a bulk mutation of tenant roots.
     */
    public static function rootBulkWrite(string $method): self
    {
        return new self("Tenant root bulk operation [{$method}] is not allowed. Use CreateTenant, the owning lifecycle action, TenantSettings, an ordinary instance save, or deliberate raw DB::table() work.");
    }

    /**
     * Create an exception for ordinary tenant-root deletion.
     */
    public static function rootDeletion(): self
    {
        return new self('Tenant roots cannot be deleted through Eloquent. Archive the tenant, then use the purge pipeline; use raw DB::table() only for a deliberate privileged bypass.');
    }

    /**
     * Create an exception for a closed recovery window.
     */
    public static function recoveryWindowClosed(): self
    {
        return new self('The tenant recovery window has closed. Restore before purge eligibility, or continue with the purge workflow.');
    }

    /**
     * Create an exception for a forbidden landlord transition.
     */
    public static function landlordTransition(string $action): self
    {
        return new self("The landlord tenant cannot be changed through [{$action}]. Use EnterMaintenance or ExitMaintenance; those are the landlord's only lifecycle transitions.");
    }

    /**
     * Create an exception for activating an incomplete import shell.
     */
    public static function importShellActivation(): self
    {
        return new self('A Provisioning tenant with an import manifest is an incomplete import shell. Resume or retry that import, or explicitly purge the failed shell; only successful import finalization may activate it.');
    }
}
