<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures;

use Closure;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Database\Import\ImportDeliveryResult;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Database\Purge\PurgeDeliveryResult;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;

/**
 * Run tenant export, import and purge through their bounded public deliveries, as their jobs do.
 *
 * The using test configures the `tenancy-export` disk and the data
 * operation queue in its environment.
 */
trait RunsTenantDataOperations
{
    /**
     * Archive a tenant and make it eligible for purge, as an export and a purge require.
     */
    protected function archiveTenant(Tenant $tenant): void
    {
        DB::table($tenant->getTable())->where($tenant->getKeyName(), $tenant->getTenantKey())->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => CarbonImmutable::now(),
            'purge_eligible_at' => CarbonImmutable::now(),
        ]);
        $tenant->refresh();
    }

    /**
     * Publish a complete archive of an archived tenant.
     */
    protected function exportTenant(Tenant $tenant, TenantArchivePath $path): TenantArchiveManifest
    {
        $exporter = $this->app->make(TenantExporter::class);
        $operationUuid = (string) Str::uuid7();
        $asOf = CarbonImmutable::now();
        $candidate = null;
        $deliveries = 0;

        do {
            $result = $exporter->export(
                tenantKey: $tenant->getTenantKey(),
                operationUuid: $operationUuid,
                diskName: 'tenancy-export',
                path: $path,
                asOf: $asOf,
                candidate: $candidate,
                initial: $deliveries === 0,
            );
            $candidate = $result->manifest;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertNotNull($result->manifest);

        return $result->manifest;
    }

    /**
     * Purge an archived tenant completely.
     */
    protected function purgeTenant(Tenant $tenant): PurgeDeliveryResult
    {
        $purger = $this->app->make(TenantPurger::class);
        $operationUuid = (string) Str::uuid7();
        $result = $purger->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $deliveries = 1;

        while (! $result->completed) {
            $result = $purger->purge($tenant->getTenantKey(), $operationUuid, $result->tableStats, ! $result->initialStageCompleted);
            $this->assertLessThan(100, ++$deliveries);
        }

        return $result;
    }

    /**
     * Import an archive, delivering every insert stage again, as a redelivered job would, and return the final result.
     *
     * The import continues from the redelivery, which verifies what the
     * first delivery inserted.
     *
     * @param null|Closure(TenantImportCursor): void $between called before each delivery, such as to advance the clock
     */
    protected function importTenant(TenantArchiveManifest $manifest, TenantArchivePath $path, ?Closure $between = null): ImportDeliveryResult
    {
        $importer = $this->app->make(TenantImporter::class);
        $operationUuid = (string) Str::uuid7();
        $cursor = new TenantImportCursor;
        $deliveries = 0;
        $import = static fn (TenantImportCursor $cursor): ImportDeliveryResult => $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: $cursor,
        );

        do {
            $between?->__invoke($cursor);
            $result = $import($cursor);

            if ($cursor->stage === TenantImportStage::Insert) {
                $between?->__invoke($cursor);
                $result = $import($cursor);
            }

            $cursor = $result->cursor;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        return $result;
    }
}
