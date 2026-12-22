<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Export\ExportDeliveryResult;
use Hypervel\Tenancy\Database\Export\TenantArchivePublisher;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\ExportTenantData;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

use function str_repeat;

class ExportTenantDataTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert a completed delivery releases both leases before cleanup.
     */
    public function testCompletesReleasesAndCleansTemporaryObjects(): void
    {
        $steps = [];
        $manifest = $this->manifest();
        $job = $this->job(
            tenantKey: $manifest->tenantKey,
            operationUuid: $manifest->operationUuid,
        );
        $locks = Double::for(DataOperationLocks::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $publisher = Double::for(TenantArchivePublisher::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $tenantLease = Double::for(RefreshableLock::class)->strict();
        $pathLease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery)
            ->ordered();
        $locks->expects('restore')
            ->returns($tenantLease)
            ->ordered();
        $locks->expects('restoreExportPath')
            ->returns($pathLease)
            ->ordered();
        $exporter->expects('export')
            ->returns(new ExportDeliveryResult(true, $manifest));
        $pathLease->expects('release')
            ->resolves(function () use (&$steps): bool {
                $steps[] = 'path';

                return true;
            });
        $tenantLease->expects('release')
            ->resolves(function () use (&$steps): bool {
                $steps[] = 'tenant';

                return true;
            });
        $publisher->expects('cleanup')
            ->resolves(function () use (&$steps): void {
                $steps[] = 'cleanup';
            });
        $delivery->expects('release')->returns(true);
        $dispatcher->expects('dispatch')->never();

        $job->handle($locks, $exporter, $publisher, $dispatcher, new NullLogger);

        $this->assertSame(['path', 'tenant', 'cleanup'], $steps);
    }

    #[TestWith([true, null], 'hand off to candidate')]
    #[TestWith([false, null], 'producing')]
    #[TestWith([false, 'participant:audit'], 'waiting for source')]
    public function testDispatchesOneContinuationWithThePinnedDeclarationsOrCandidate(bool $publishing, ?string $blockedBy): void
    {
        $manifest = $this->manifest();
        $job = $this->job(
            tenantKey: $manifest->tenantKey,
            operationUuid: $manifest->operationUuid,
        )
            ->onConnection('data')
            ->onQueue('tenancy-data');
        $job->commitId = 'export-position';
        $job->expectedParticipants = [['key' => 'audit', 'version' => 1]];
        $locks = Double::for(DataOperationLocks::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $publisher = Double::for(TenantArchivePublisher::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $tenantLease = Double::for(RefreshableLock::class)->strict();
        $pathLease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')
            ->returns($tenantLease);
        $locks->expects('restoreExportPath')
            ->returns($pathLease);
        $candidate = $publishing ? $manifest : null;
        $exporter->expects('export')
            ->returns(new ExportDeliveryResult(false, $candidate, $blockedBy));
        $tenantLease->expects('release')->never();
        $pathLease->expects('release')->never();
        $publisher->expects('cleanup')->never();
        $dispatcher->expects('dispatch')
            ->with(Argument::satisfies(function (ExportTenantData $continuation) use (
                $candidate,
                $blockedBy,
                $job,
            ): bool {
                return $continuation->tenantKey === $job->tenantKey
                    && $continuation->operationUuid
                        === $job->operationUuid
                    && $continuation->diskName === 'archives'
                    && $continuation->path === 'exports/tenant-a'
                    && $continuation->asOf->equalTo($job->asOf)
                    && $continuation->candidate === $candidate
                    && $continuation->expectedParticipants === ($candidate === null ? $job->expectedParticipants : null)
                    && $continuation->blockedBy === $blockedBy
                    && $continuation->delay === ($blockedBy === null ? null : $job->backoff[0])
                    && $continuation->commitId === 'export-position'
                    && ! $continuation->initial
                    && $continuation->timeout === 1800
                    && $continuation->tries === 7
                    && $continuation->backoff === [30, 480]
                    && $continuation->connection === 'data'
                    && $continuation->queue === 'tenancy-data';
            }))
            ->returns('job-id');
        $delivery->expects('release')->returns(true);

        $job->handle($locks, $exporter, $publisher, $dispatcher, new NullLogger);
    }

    /**
     * Assert tenant-lease loss wins and releases a surviving path lease.
     */
    public function testTenantLeaseLossReleasesThePathLeaseAndFails(): void
    {
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $publisher = Double::for(TenantArchivePublisher::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $pathLease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')->returns(null);
        $locks->expects('restoreExportPath')
            ->returns($pathLease);
        $pathLease->expects('release')->returns(true);
        $publisher->expects('completedManifest')
            ->returns(null);
        $exporter->expects('export')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'lost its lease for tenant [tenant-a]',
        );

        $job->handle($locks, $exporter, $publisher, $dispatcher, new NullLogger);
    }

    /**
     * Assert prefix-lease loss releases the surviving tenant lease.
     */
    public function testPrefixLeaseLossReleasesTheTenantLeaseAndFails(): void
    {
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $publisher = Double::for(TenantArchivePublisher::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $tenantLease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')
            ->returns($tenantLease);
        $locks->expects('restoreExportPath')
            ->returns(null);
        $tenantLease->expects('release')->returns(true);
        $publisher->expects('completedManifest')
            ->returns(null);
        $exporter->expects('export')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'lost its lease for archive path [exports/tenant-a]',
        );

        $job->handle($locks, $exporter, $publisher, $dispatcher, new NullLogger);
    }

    /**
     * Assert a committed manifest makes lease-loss redelivery succeed.
     */
    public function testLeaseLossReturnsQuietlyAfterDurableCompletion(): void
    {
        $manifest = $this->manifest();
        $job = $this->job(
            tenantKey: $manifest->tenantKey,
            operationUuid: $manifest->operationUuid,
        );
        $locks = Double::for(DataOperationLocks::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $publisher = Double::for(TenantArchivePublisher::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')->returns(null);
        $locks->expects('restoreExportPath')
            ->returns(null);
        $publisher->expects('completedManifest')
            ->returns($manifest);
        $exporter->expects('export')->never();
        $publisher->expects('cleanup')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        $job->handle($locks, $exporter, $publisher, $dispatcher, new NullLogger);
    }

    /**
     * Assert a duplicate delivery is released with bounded backoff.
     */
    public function testDuplicateDeliveryReleasesWithoutRestoringLeases(): void
    {
        $job = $this->job()->withFakeQueueInteractions();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $publisher = Double::for(TenantArchivePublisher::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $locks->expects('acquireDelivery')->returns(null);
        $locks->expects('restore')->never();
        $locks->expects('restoreExportPath')->never();
        $exporter->expects('export')->never();
        $dispatcher->expects('dispatch')->never();

        $job->handle($locks, $exporter, $publisher, $dispatcher, new NullLogger);

        $job->assertReleased(30);
    }

    /**
     * Assert an exceptional second restore preserves the operation lease for a retry.
     */
    public function testPathRestoreFailurePreservesTheTenantLease(): void
    {
        $failure = new RuntimeException('cache unavailable');
        $job = $this->job();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $publisher = Double::for(TenantArchivePublisher::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $delivery = Double::for(Lock::class)->strict();
        $tenantLease = Double::for(RefreshableLock::class)->strict();

        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')
            ->returns($tenantLease);
        $locks->expects('restoreExportPath')
            ->throws($failure);
        $tenantLease->expects('release')->never();
        $exporter->expects('export')->never();
        $dispatcher->expects('dispatch')->never();
        $delivery->expects('release')->returns(true);

        try {
            $job->handle($locks, $exporter, $publisher, $dispatcher, new NullLogger);

            $this->fail('Expected path-lease restore failure.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }
    }

    /**
     * Create an export-delivery job.
     */
    protected function job(
        string $tenantKey = 'tenant-a',
        string $operationUuid = 'operation-a',
    ): ExportTenantData {
        return new ExportTenantData(
            tenantKey: $tenantKey,
            operationUuid: $operationUuid,
            diskName: 'archives',
            path: 'exports/tenant-a',
            asOf: CarbonImmutable::now(),
            candidate: null,
            initial: true,
            timeout: 1800,
            tries: 7,
            backoff: [30, 480],
        );
    }

    /**
     * Create a valid archive manifest.
     */
    protected function manifest(): TenantArchiveManifest
    {
        return new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-28T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'pgsql',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 1,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
        );
    }
}
