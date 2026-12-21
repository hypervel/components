<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Jobs;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\Concerns\ContinuesTenantCleanup;
use Psr\Log\LoggerInterface;

use function count;
use function min;

#[MaxExceptions(5)]
class ImportTenantData implements NotTenantAware, ShouldQueue
{
    use Queueable;
    use ContinuesTenantCleanup;

    /**
     * Create a tenant-import delivery.
     *
     * @param list<int> $backoff
     */
    public function __construct(
        public string $tenantKey,
        public string $operationUuid,
        public string $manifestHash,
        public string $diskName,
        public string $path,
        public TenantImportCursor $cursor,
        public int $timeout,
        public int $tries,
        public array $backoff,
    ) {
    }

    /**
     * Run one bounded tenant-import delivery.
     */
    public function handle(
        DataOperationLocks $locks,
        TenantImporter $importer,
        Dispatcher $dispatcher,
        LoggerInterface $logger,
    ): void {
        $delivery = $locks->acquireDelivery(
            $this->tenantKey,
            $this->operationUuid,
        );

        if ($delivery === null) {
            $this->release($this->releaseDelay());

            return;
        }

        try {
            $lease = $locks->restore(
                $this->tenantKey,
                $this->operationUuid,
            );

            if ($lease === null) {
                if ($importer->completedImport(
                    $this->tenantKey,
                    $this->manifestHash,
                )) {
                    return;
                }

                throw TenantDataOperationException::leaseLost(
                    $this->tenantKey,
                    $this->operationUuid,
                );
            }

            $path = TenantArchivePath::from($this->path);
            $result = $importer->import(
                tenantKey: $this->tenantKey,
                operationUuid: $this->operationUuid,
                manifestHash: $this->manifestHash,
                diskName: $this->diskName,
                path: $path,
                cursor: $this->cursor,
            );

            if ($result->completed) {
                $lease->release();

                return;
            }

            $next = (new self(
                tenantKey: $this->tenantKey,
                operationUuid: $this->operationUuid,
                manifestHash: $this->manifestHash,
                diskName: $this->diskName,
                path: $path->prefix,
                cursor: $result->cursor,
                timeout: $this->timeout,
                tries: $this->tries,
                backoff: $this->backoff,
            ))
                ->onConnection($this->connection)
                ->onQueue($this->queue);

            if ($this->cursor->stage === TenantImportStage::Discard
                && $result->cursor->stage === TenantImportStage::Discard
                && $result->cursor->discardInitial) {
                $this->continueCleanup($next, $result->blockedBy, $dispatcher, $logger);
            } else {
                $dispatcher->dispatch($next);
            }
        } finally {
            $delivery->release();
        }
    }

    /**
     * Return the configured delay for this delivery attempt.
     */
    protected function releaseDelay(): int
    {
        $index = min(
            $this->attempts() - 1,
            count($this->backoff) - 1,
        );

        return $this->backoff[$index];
    }
}
