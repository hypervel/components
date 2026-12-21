<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ImportTenant;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Jobs\ImportTenantData;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use stdClass;
use Throwable;

use function str_repeat;

class ImportTenantTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert import preflights, locks, rechecks the manifest, and dispatches.
     */
    public function testDispatchesAfterTheLockedManifestRecheck(): void
    {
        $steps = [];
        $manifest = $this->manifest();
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();
        $operationUuid = null;

        $preflight->expects('exportDiskName')
            ->resolves(function () use (&$steps): string {
                $steps[] = 'disk';

                return 'archives';
            });
        $importer->expects('preflightImport')
            ->with(
                'archives',
                Argument::satisfies(
                    static fn (TenantArchivePath $path): bool => $path->prefix
                        === 'exports/tenant-a',
                ),
            )
            ->resolves(function () use (
                &$steps,
                $manifest,
            ): TenantArchiveManifest {
                $steps[] = 'preflight';

                return $manifest;
            });
        $transactions->expects('getPendingTransactions')
            ->resolves(function () use (&$steps): Collection {
                $steps[] = 'transaction';

                return new Collection;
            });
        $locks->expects('acquire')
            ->with(
                $manifest->tenantKey,
                Argument::capture($operationUuid),
            )
            ->resolves(function () use (
                &$steps,
                $lease,
            ): RefreshableLock {
                $steps[] = 'lease';

                return $lease;
            });
        $importer->expects('requireManifest')
            ->with(
                $manifest->tenantKey,
                $manifest->hash(),
                'archives',
                Argument::satisfies(
                    static fn (TenantArchivePath $path): bool => $path->prefix
                        === 'exports/tenant-a',
                ),
            )
            ->resolves(function () use (
                &$steps,
                $manifest,
            ): TenantArchiveManifest {
                $steps[] = 'manifest';

                return $manifest;
            });
        $importer->expects('completedImport')->with($manifest->tenantKey, $manifest->hash())->returns(false);
        $dispatcher->expects('dispatch')
            ->with(Argument::satisfies(function (ImportTenantData $job) use (
                &$operationUuid,
                $manifest,
            ): bool {
                return $job->tenantKey === $manifest->tenantKey
                    && $job->operationUuid === $operationUuid
                    && $job->manifestHash === $manifest->hash()
                    && $job->diskName === 'archives'
                    && $job->path === 'exports/tenant-a'
                    && $job->cursor->stage === TenantImportStage::Preflight
                    && $job->cursor->index === 0
                    && $job->cursor->nextObject === 1
                    && $job->cursor->seenPlatformDomainKeys === []
                    && $job->cursor->projectedPrimaryRoleSlots === []
                    && $job->cursor->expectedStaleManifestHash === null
                    && $job->cursor->discardInitial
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
        $lease->expects('release')->never();

        $result = $this->action(
            $transactions,
            $locks,
            $preflight,
            $importer,
            $dispatcher,
        )->handle('exports//tenant-a');

        $this->assertTrue(Str::isUuid($result, 7));
        $this->assertSame($operationUuid, $result);
        $this->assertSame([
            'disk',
            'preflight',
            'transaction',
            'lease',
            'manifest',
            'dispatch',
        ], $steps);
    }

    /**
     * Assert a transaction refuses import before lease acquisition.
     */
    public function testRejectsDispatchInsideAnyPendingTransaction(): void
    {
        $manifest = $this->manifest();
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $preflight->expects('exportDiskName')
            ->returns('archives');
        $importer->expects('preflightImport')
            ->returns($manifest);
        $transactions->expects('getPendingTransactions')
            ->returns(new Collection([new stdClass]));
        $locks->expects('acquire')->never();
        $importer->expects('requireManifest')->never();
        $dispatcher->expects('dispatch')->never();

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'Commit or roll back the current database work',
        );

        $this->action(
            $transactions,
            $locks,
            $preflight,
            $importer,
            $dispatcher,
        )->handle('exports/tenant-a');
    }

    /**
     * Assert an invalid path fails before disk or manifest work.
     */
    public function testRejectsInvalidPathBeforePreflightOrLeases(): void
    {
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();

        $transactions->expects('getPendingTransactions')->never();
        $locks->expects('acquire')->never();
        $preflight->expects('exportDiskName')->never();
        $importer->expects('preflightImport')->never();
        $dispatcher->expects('dispatch')->never();

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage('not a valid relative prefix');

        $this->action(
            $transactions,
            $locks,
            $preflight,
            $importer,
            $dispatcher,
        )->handle('../archive');
    }

    /**
     * Assert a locked manifest failure releases the tenant lease.
     */
    public function testReleasesTheLeaseWhenManifestRecheckFails(): void
    {
        $failure = new RuntimeException('manifest changed');
        $manifest = $this->manifest();
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();

        $preflight->expects('exportDiskName')
            ->returns('archives');
        $importer->expects('preflightImport')
            ->returns($manifest);
        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $locks->expects('acquire')->returns($lease);
        $importer->expects('requireManifest')
            ->throws($failure);
        $lease->expects('release')->returns(true);
        $dispatcher->expects('dispatch')->never();

        try {
            $this->action(
                $transactions,
                $locks,
                $preflight,
                $importer,
                $dispatcher,
            )->handle('exports/tenant-a');

            $this->fail('Expected the manifest recheck to fail.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }
    }

    /**
     * Assert dispatch failure releases the tenant lease.
     */
    public function testReleasesTheLeaseWhenDispatchFails(): void
    {
        $failure = new RuntimeException('dispatch failed');
        $manifest = $this->manifest();
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $locks = Double::for(DataOperationLocks::class)->strict();
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $importer = Double::for(TenantImporter::class)->strict();
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $lease = Double::for(RefreshableLock::class)->strict();

        $preflight->expects('exportDiskName')
            ->returns('archives');
        $importer->expects('preflightImport')
            ->returns($manifest);
        $transactions->expects('getPendingTransactions')
            ->returns(new Collection);
        $locks->expects('acquire')->returns($lease);
        $importer->expects('requireManifest')
            ->returns($manifest);
        $importer->expects('completedImport')->returns(false);
        $dispatcher->expects('dispatch')
            ->throws($failure);
        $lease->expects('release')->returns(true);

        try {
            $this->action(
                $transactions,
                $locks,
                $preflight,
                $importer,
                $dispatcher,
            )->handle('exports/tenant-a');

            $this->fail('Expected dispatch to fail.');
        } catch (Throwable $throwable) {
            $this->assertSame($failure, $throwable);
        }
    }

    /**
     * Create the import-tenant action.
     */
    protected function action(
        DatabaseTransactionsManager $transactions,
        DataOperationLocks $locks,
        DataOperationPreflight $preflight,
        TenantImporter $importer,
        Dispatcher $dispatcher,
    ): ImportTenant {
        return new ImportTenant(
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
            $importer,
            $dispatcher,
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
