<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Actions;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Jobs\ImportTenantData;
use Throwable;

class ImportTenant
{
    /**
     * Create the import-tenant action.
     */
    public function __construct(
        protected Repository $config,
        protected DatabaseTransactionsManager $transactions,
        protected DataOperationLocks $locks,
        protected DataOperationPreflight $preflight,
        protected TenantImporter $importer,
        protected Dispatcher $dispatcher,
    ) {
    }

    /**
     * Start the queued tenant-import pipeline.
     */
    public function handle(string $path): string
    {
        $archivePath = TenantArchivePath::from($path);
        $diskName = $this->preflight->exportDiskName();
        $manifest = $this->importer->preflightImport(
            $diskName,
            $archivePath,
        );
        $tenantKey = $manifest->tenantKey;

        if ($this->transactions->getPendingTransactions()->isNotEmpty()) {
            throw TenantDataOperationException::insideTransaction(
                $tenantKey,
            );
        }

        $operationUuid = (string) Str::uuid7();
        $manifestHash = $manifest->hash();
        /** @var list<int> $backoff */
        $backoff = $this->config->array(
            'tenancy.data_operations.backoff',
        );
        $job = (new ImportTenantData(
            tenantKey: $tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifestHash,
            diskName: $diskName,
            path: $archivePath->prefix,
            cursor: new TenantImportCursor,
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
        $lease = $this->locks->acquire(
            $tenantKey,
            $operationUuid,
        );

        try {
            $this->importer->requireManifest(
                $tenantKey,
                $manifestHash,
                $diskName,
                $archivePath,
            );
            // Only a new command can distinguish a fresh request from a redelivered first job.
            if ($this->importer->completedImport($tenantKey, $manifestHash)) {
                throw TenantImportException::targetExists($tenantKey);
            }

            $this->dispatcher->dispatch($job);
        } catch (Throwable $throwable) {
            $lease->release();

            throw $throwable;
        }

        return $operationUuid;
    }
}
