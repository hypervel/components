<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Import\ImportDeliveryResult;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\ImportTenantData;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

use function str_repeat;

class ImportTenantDataTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert a completed delivery releases the tenant lease.
     */
    public function testCompletesAndReleasesTheTenantLease(): void
    {
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery)
            ->ordered();
        $locks->expects('restore')
            ->returns($lease)
            ->ordered();
        $importer->expects('import')
            ->with(
                'tenant-a',
                'operation-a',
                str_repeat('a', 32),
                'archives',
                Argument::satisfies(
                    static fn (TenantArchivePath $path): bool => $path->prefix
                        === 'exports/tenant-a',
                ),
                Argument::same($job->cursor),
            )
            ->returns(new ImportDeliveryResult(
                completed: true,
                cursor: $job->cursor,
            ));
        $lease->expects('release')->returns(true);
        $delivery->expects('release')->returns(true);
        $dispatcher->expects('dispatch')->never();

        $job->handle($locks, $importer, $dispatcher, new NullLogger);
    }

    /**
     * Assert an incomplete delivery dispatches one exact continuation.
     */
    public function testDispatchesOneContinuationWithTheReturnedCursor(): void
    {
        $next = new TenantImportCursor(
            stage: TenantImportStage::Insert,
            index: 2,
            nextObject: 3,
            seenPlatformDomainKeys: ['app'],
            projectedPrimaryRoleSlots: ['app'],
            expectedStaleManifestHash: str_repeat('b', 32),
            discardInitial: false,
        );
        $job = $this->job()
            ->onConnection('data')
            ->onQueue('tenancy-data');
        $locks = Double::for(DataOperationLocks::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')->returns($lease);
        $importer->expects('import')
            ->returns(new ImportDeliveryResult(
                completed: false,
                cursor: $next,
            ));
        $lease->expects('release')->never();
        $dispatcher->expects('dispatch')
            ->with(Argument::satisfies(
                static fn (ImportTenantData $continuation): bool => $continuation->tenantKey
                    === 'tenant-a'
                    && $continuation->operationUuid === 'operation-a'
                    && $continuation->manifestHash === str_repeat('a', 32)
                    && $continuation->diskName === 'archives'
                    && $continuation->path === 'exports/tenant-a'
                    && $continuation->cursor === $next
                    && $continuation->timeout === 1800
                    && $continuation->tries === 7
                    && $continuation->backoff === [30, 480]
                    && $continuation->connection === 'data'
                    && $continuation->queue === 'tenancy-data',
            ))
            ->returns('job-id');
        $delivery->expects('release')->returns(true);

        $job->handle($locks, $importer, $dispatcher, new NullLogger);
    }

    #[TestWith([TenantImportStage::Prepare, true, 30], 'first cleanup pass made progress')]
    #[TestWith([TenantImportStage::Discard, true, 30, TenantExternalStateCleaner::class], 'still blocked')]
    #[TestWith([TenantImportStage::Discard, false, null], 'deleting rows')]
    #[TestWith([TenantImportStage::Datasets, true, 30, 'participant:audit'], 'dataset blocked after a different blocker')]
    public function testWaitsForUnfinishedCleanupAndDatasetChunks(TenantImportStage $stage, bool $waiting, ?int $delay, ?string $blockedBy = null): void
    {
        $job = $this->job();
        $job->cursor = new TenantImportCursor(stage: $stage);
        $job->blockedBy = TenantExternalStateCleaner::class;
        $job->blockedPasses = 3;
        $next = $stage === TenantImportStage::Datasets ? $job->cursor : new TenantImportCursor(stage: TenantImportStage::Discard, expectedStaleManifestHash: str_repeat('b', 32), discardInitial: $waiting);
        $delivery = Double::for(Lock::class)->strict();
        $delivery->expects('release')->returns(true);
        $locks = Double::for(DataOperationLocks::class)->strict();
        $locks->expects('acquireDelivery')->returns($delivery);
        $locks->expects('restore')->returns(Double::for(RefreshableLock::class)->strict());
        $importer = Double::for(TenantImporter::class)->strict();
        $importer->expects('import')->returns(new ImportDeliveryResult(false, $next, $blockedBy, $waiting));
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('dispatch')->with(Argument::capture($continuation));
        $job->handle($locks, $importer, $dispatcher, new NullLogger);

        $this->assertSame($delay, $continuation->delay);
        $this->assertSame($blockedBy === null ? 0 : ($stage === TenantImportStage::Datasets ? 1 : 4), $continuation->blockedPasses);
    }

    /**
     * Assert durable completion makes lease-loss redelivery succeed.
     */
    public function testLeaseLossReturnsQuietlyAfterDurableCompletion(): void
    {
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')->returns(null);
        $importer->expects('completedImport')
            ->with('tenant-a', str_repeat('a', 32))
            ->returns(true);
        $importer->expects('import')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        $job->handle($locks, $importer, $dispatcher, new NullLogger);
    }

    /**
     * Assert incomplete lease loss fails before import mutation.
     */
    public function testLeaseLossFailsWhenTheImportIsIncomplete(): void
    {
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')->returns(null);
        $importer->expects('completedImport')
            ->with('tenant-a', str_repeat('a', 32))
            ->returns(false);
        $importer->expects('import')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'lost its lease for tenant [tenant-a]',
        );

        $job->handle($locks, $importer, $dispatcher, new NullLogger);
    }

    /**
     * Assert a duplicate delivery is released without restoring its lease.
     */
    public function testDuplicateDeliveryReleasesWithBoundedBackoff(): void
    {
        $job = $this->job()->withFakeQueueInteractions();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $locks->expects('acquireDelivery')->returns(null);
        $locks->expects('restore')->never();
        $importer->expects('completedImport')->never();
        $importer->expects('import')->never();
        $dispatcher->expects('dispatch')->never();

        $job->handle($locks, $importer, $dispatcher, new NullLogger);

        $job->assertReleased(30);
    }

    /**
     * Assert an importer failure releases only the delivery mutex.
     */
    public function testImporterFailureKeepsTheLongLeaseForRetry(): void
    {
        $failure = new RuntimeException('archive unavailable');
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')->returns($lease);
        $importer->expects('import')->throws($failure);
        $lease->expects('release')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        try {
            $job->handle($locks, $importer, $dispatcher, new NullLogger);

            $this->fail('Expected the import delivery to fail.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }
    }

    /**
     * Create an import-delivery job.
     */
    protected function job(): ImportTenantData
    {
        return new ImportTenantData(
            tenantKey: 'tenant-a',
            operationUuid: 'operation-a',
            manifestHash: str_repeat('a', 32),
            diskName: 'archives',
            path: 'exports/tenant-a',
            cursor: new TenantImportCursor,
            timeout: 1800,
            tries: 7,
            backoff: [30, 480],
        );
    }
}
