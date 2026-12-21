<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ExportTenant;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\ExportTenantData;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use stdClass;
use Throwable;

class ExportTenantTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert export acquires tenant then path leases and transfers both.
     */
    public function testDispatchesAfterTheLockedRevalidation(): void
    {
        $steps = [];
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $tenantLease = Double::for(RefreshableLock::class)->strict();
        $pathLease = Double::for(RefreshableLock::class)->strict();
        $operationUuid = null;

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $preflight->expects('exportDiskName')
            ->returns('archives');
        $locks->expects('acquire')
            ->with('tenant-a', Argument::capture($operationUuid))
            ->resolves(function () use (
                &$steps,
                $tenantLease,
            ): RefreshableLock {
                $steps[] = 'tenant-lease';

                return $tenantLease;
            });
        $locks->expects('acquireExportPath')
            ->with(
                'archives',
                Argument::satisfies(
                    static fn (TenantArchivePath $path): bool => $path->prefix
                        === 'exports/tenant-a',
                ),
                Argument::satisfies(
                    static fn (string $candidate): bool => Str::isUuid(
                        $candidate,
                        7,
                    ),
                ),
            )
            ->resolves(function () use (
                &$steps,
                $pathLease,
            ): RefreshableLock {
                $steps[] = 'path-lease';

                return $pathLease;
            });
        $exporter->expects('preflightExport')
            ->with('tenant-a', 'archives', Argument::type(
                TenantArchivePath::class,
            ))
            ->resolves(function () use (&$steps): string {
                $steps[] = 'locked-preflight';

                return 'export-position';
            });
        $preflight->expects('archiveParticipants')->returns([]);
        $dispatcher->expects('dispatch')
            ->with(Argument::satisfies(function (ExportTenantData $job) use (
                &$operationUuid,
            ): bool {
                return $job->tenantKey === 'tenant-a'
                    && $job->operationUuid === $operationUuid
                    && $job->diskName === 'archives'
                    && $job->path === 'exports/tenant-a'
                    && $job->candidate === null
                    && $job->commitId === 'export-position'
                    && $job->expectedParticipants === []
                    && $job->initial
                    && $job->timeout === 1800
                    && $job->tries === 7
                    && $job->backoff === [30, 480]
                    && $job->connection === 'data'
                    && $job->queue === 'tenancy-data';
            }))
            ->resolves(function () use (&$steps): string {
                $steps[] = 'dispatch';

                return 'job-id';
            });
        $tenantLease->expects('release')->never();
        $pathLease->expects('release')->never();

        $result = $this->action(
            $transactions,
            $locks,
            $preflight,
            $exporter,
            $dispatcher,
        )->handle($this->tenant(), 'exports//tenant-a');

        $this->assertTrue(Str::isUuid($result, 7));
        $this->assertSame($operationUuid, $result);
        $this->assertSame([
            'tenant-lease',
            'path-lease',
            'locked-preflight',
            'dispatch',
        ], $steps);
    }

    /**
     * Assert a transaction refuses export before path or disk work.
     */
    public function testRejectsDispatchInsideAnyPendingTransaction(): void
    {
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection([new stdClass]));
        $locks->expects('acquire')->never();
        $preflight->expects('exportDiskName')->never();
        $exporter->expects('preflightExport')->never();
        $dispatcher->expects('dispatch')->never();

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'Commit or roll back the current database work',
        );

        $this->action(
            $transactions,
            $locks,
            $preflight,
            $exporter,
            $dispatcher,
        )->handle($this->tenant(), '../archive');
    }

    /**
     * Assert an invalid path fails before resolving the export disk.
     */
    public function testRejectsInvalidPathBeforePreflightOrLeases(): void
    {
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $locks->expects('acquire')->never();
        $preflight->expects('exportDiskName')->never();
        $exporter->expects('preflightExport')->never();
        $dispatcher->expects('dispatch')->never();

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage('not a valid relative prefix');

        $this->action(
            $transactions,
            $locks,
            $preflight,
            $exporter,
            $dispatcher,
        )->handle($this->tenant(), '../archive');
    }

    /**
     * Assert tenant contention is reported before archive-state preflight.
     */
    public function testReportsTenantContentionBeforeArchiveStateFailure(): void
    {
        $failure = TenantDataOperationException::alreadyRunning(
            'tenant-a',
            900,
        );
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $preflight->expects('exportDiskName')
            ->returns('archives');
        $locks->expects('acquire')
            ->throws($failure);
        $locks->expects('acquireExportPath')->never();
        $exporter->expects('preflightExport')->never();
        $dispatcher->expects('dispatch')->never();

        try {
            $this->action(
                $transactions,
                $locks,
                $preflight,
                $exporter,
                $dispatcher,
            )->handle($this->tenant(), 'exports/tenant-a');

            $this->fail('Expected tenant lease contention.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }
    }

    /**
     * Assert prefix contention releases the already-acquired tenant lease.
     */
    public function testReleasesTenantLeaseWhenPrefixAcquisitionFails(): void
    {
        $failure = new RuntimeException('prefix is busy');
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $tenantLease = Double::for(RefreshableLock::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $preflight->expects('exportDiskName')
            ->returns('archives');
        $exporter->expects('preflightExport')->never();
        $locks->expects('acquire')
            ->returns($tenantLease);
        $locks->expects('acquireExportPath')
            ->throws($failure);
        $tenantLease->expects('release')->returns(true);
        $dispatcher->expects('dispatch')->never();

        try {
            $this->action(
                $transactions,
                $locks,
                $preflight,
                $exporter,
                $dispatcher,
            )->handle($this->tenant(), 'exports/tenant-a');

            $this->fail('Expected archive-prefix contention.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }
    }

    /**
     * Assert post-lock failure releases path then tenant leases.
     */
    public function testReleasesBothLeasesInReverseOrderOnFailure(): void
    {
        $steps = [];
        $failure = new RuntimeException('dispatch failed');
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $exporter = Double::for(TenantExporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $tenantLease = Double::for(RefreshableLock::class)->strict();
        $pathLease = Double::for(RefreshableLock::class)->strict();

        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $preflight->expects('exportDiskName')
            ->returns('archives');
        $exporter->expects('preflightExport');
        $preflight->expects('archiveParticipants')->returns([]);
        $locks->expects('acquire')
            ->returns($tenantLease);
        $locks->expects('acquireExportPath')
            ->returns($pathLease);
        $dispatcher->expects('dispatch')
            ->throws($failure);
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

        try {
            $this->action(
                $transactions,
                $locks,
                $preflight,
                $exporter,
                $dispatcher,
            )->handle($this->tenant(), 'exports/tenant-a');

            $this->fail('Expected dispatch failure.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }

        $this->assertSame(['path', 'tenant'], $steps);
    }

    /**
     * Create the export-tenant action.
     */
    protected function action(
        DatabaseTransactionsManager $transactions,
        DataOperationLocks $locks,
        DataOperationPreflight $preflight,
        TenantExporter $exporter,
        Dispatcher $dispatcher,
    ): ExportTenant {
        return new ExportTenant(
            new Repository([
                'tenancy' => [
                    'data_operations' => [
                        'connection' => 'data',
                        'queue' => 'tenancy-data',
                        'timeout' => 1800,
                        'tries' => 7,
                        'backoff' => [30, 480],
                    ],
                ],
            ]),
            $transactions,
            $locks,
            $preflight,
            $exporter,
            $dispatcher,
        );
    }

    /**
     * Create an archived tenant fixture.
     */
    protected function tenant(): Tenant
    {
        return new Tenant([
            'id' => 'tenant-a',
        ]);
    }
}
