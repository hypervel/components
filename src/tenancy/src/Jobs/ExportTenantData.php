<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Jobs;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Export\TenantArchivePublisher;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\Concerns\ContinuesTenantDataOperation;
use Psr\Log\LoggerInterface;

use function count;
use function min;

#[MaxExceptions(5)]
class ExportTenantData implements NotTenantAware, ShouldQueue
{
    use Queueable;
    use ContinuesTenantDataOperation;

    /**
     * Create a tenant-export delivery.
     *
     * @param list<int> $backoff
     * @param null|list<array{key: string, version: int}> $expectedParticipants
     */
    public function __construct(
        public string $tenantKey,
        public string $operationUuid,
        public string $diskName,
        public string $path,
        public CarbonImmutable $asOf,
        public ?TenantArchiveManifest $candidate,
        public bool $initial,
        public int $timeout,
        public int $tries,
        public array $backoff,
        public ?string $commitId = null,
        public ?array $expectedParticipants = null,
    ) {
    }

    /**
     * Run one bounded tenant-export delivery.
     */
    public function handle(
        DataOperationLocks $locks,
        TenantExporter $exporter,
        TenantArchivePublisher $publisher,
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
            $path = TenantArchivePath::from($this->path);
            $tenantLease = $locks->restore(
                $this->tenantKey,
                $this->operationUuid,
            );
            $pathLease = $locks->restoreExportPath(
                $this->diskName,
                $path,
                $this->operationUuid,
            );

            if ($tenantLease === null || $pathLease === null) {
                $pathLease?->release();
                $tenantLease?->release();

                if (
                    $publisher->completedManifest(
                        $this->tenantKey,
                        $this->operationUuid,
                        $this->diskName,
                        $path,
                    ) !== null
                ) {
                    return;
                }

                if ($tenantLease === null) {
                    throw TenantDataOperationException::leaseLost(
                        $this->tenantKey,
                        $this->operationUuid,
                    );
                }

                throw TenantDataOperationException::exportPathLeaseLost(
                    $this->operationUuid,
                    $this->diskName,
                    $path->prefix,
                );
            }

            $result = $exporter->export(
                tenantKey: $this->tenantKey,
                operationUuid: $this->operationUuid,
                diskName: $this->diskName,
                path: $path,
                asOf: $this->asOf,
                candidate: $this->candidate,
                initial: $this->initial,
                commitId: $this->commitId,
                expectedParticipants: $this->expectedParticipants,
            );

            if ($result->completed) {
                $pathLease->release();
                $tenantLease->release();
                $publisher->cleanup(
                    $this->operationUuid,
                    $this->diskName,
                    $path,
                );

                return;
            }

            $next = (new self(
                tenantKey: $this->tenantKey,
                operationUuid: $this->operationUuid,
                diskName: $this->diskName,
                path: $path->prefix,
                asOf: $this->asOf,
                candidate: $result->manifest,
                initial: false,
                timeout: $this->timeout,
                tries: $this->tries,
                backoff: $this->backoff,
                commitId: $this->commitId,
                expectedParticipants: $result->manifest === null ? $this->expectedParticipants : null,
            ))
                ->onConnection($this->connection)
                ->onQueue($this->queue);

            if ($result->blockedBy !== null) {
                $this->continueAfterBackoff($next, $result->blockedBy, $dispatcher, $logger);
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
