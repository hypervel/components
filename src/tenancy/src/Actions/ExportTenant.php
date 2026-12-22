<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\ExportTenantData;
use Hypervel\Tenancy\Models\Tenant;
use Throwable;

class ExportTenant
{
    /**
     * Create the export-tenant action.
     */
    public function __construct(
        protected Repository $config,
        protected DatabaseTransactionsManager $transactions,
        protected DataOperationLocks $locks,
        protected DataOperationPreflight $preflight,
        protected TenantExporter $exporter,
        protected Dispatcher $dispatcher,
    ) {
    }

    /**
     * Start the queued tenant-export pipeline.
     */
    public function handle(Tenant $tenant, string $path): string
    {
        $tenantKey = $tenant->getTenantKey();

        if ($this->transactions->getPendingTransactions()->isNotEmpty()) {
            throw TenantDataOperationException::insideTransaction(
                $tenantKey,
            );
        }

        $archivePath = TenantArchivePath::from($path);
        $diskName = $this->preflight->exportDiskName();

        $operationUuid = (string) Str::uuid7();
        /** @var list<int> $backoff */
        $backoff = $this->config->array(
            'tenancy.data_operations.backoff',
        );
        $job = (new ExportTenantData(
            tenantKey: $tenantKey,
            operationUuid: $operationUuid,
            diskName: $diskName,
            path: $archivePath->prefix,
            asOf: CarbonImmutable::now(),
            candidate: null,
            initial: true,
            timeout: $this->config->integer(
                'tenancy.data_operations.timeout',
            ),
            tries: $this->config->integer(
                'tenancy.data_operations.tries',
            ),
            backoff: $backoff,
        ))
            ->onConnection($this->config->string(
                'tenancy.data_operations.connection',
            ))
            ->onQueue($this->config->string(
                'tenancy.data_operations.queue',
            ));

        $tenantLease = $this->locks->acquire(
            $tenantKey,
            $operationUuid,
        );
        $pathLease = null;

        try {
            $pathLease = $this->locks->acquireExportPath(
                $diskName,
                $archivePath,
                $operationUuid,
            );

            $job->commitId = $this->exporter->preflightExport(
                $tenantKey,
                $diskName,
                $archivePath,
            );
            $job->expectedParticipants = DataOperationPreflight::participantVersions($this->preflight->archiveParticipants());

            $this->dispatcher->dispatch($job);
        } catch (Throwable $throwable) {
            if ($pathLease !== null) {
                $pathLease->release();
            }

            $tenantLease->release();

            throw $throwable;
        }

        return $operationUuid;
    }
}
