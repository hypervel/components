<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcher;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Filesystem\FilesystemPoolProxy;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Actions\ImportTenant;
use Hypervel\Tenancy\Contracts\ConstrainsTenantExport;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\Contracts\TenantDiskConfigResolver;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Contracts\UsesTenantExportOperation;
use Hypervel\Tenancy\Database\Archive\TenantArchiveDatasetChunk;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Archive\TenantArchiveStatementLimits;
use Hypervel\Tenancy\Database\Archive\TenantDomainTransformer;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Database\Purge\PurgeDeliveryResult;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantImported;
use Hypervel\Tenancy\Events\TenantImporting;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantArchiveFileReadException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Jobs\ImportTenantData;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tenancy\TenantAccessGrantRepository;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Tenancy\Fixtures\RunsTenantDataOperations;
use Hypervel\Tests\Tenancy\Fixtures\UploadTransformer;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_find;
use function array_keys;
use function array_shift;
use function array_unique;
use function array_values;
use function count;
use function is_resource;
use function json_decode;
use function json_encode;
use function sort;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_get_contents;
use function strtolower;

#[WithConfig('database.default', 'testing')]
class TenantImporterTest extends TestCase
{
    use RefreshDatabase;
    use RunsTenantDataOperations;
    use VerifiesDoubles;

    private string $tempDir;

    /**
     * Configure bounded local data-operation deliveries.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $this->tempDir = ParallelTesting::tempDir(
            'TenantImporter',
        );
        $app->make(Repository::class)->set([
            'filesystems.disks.tenancy-export' => [
                'driver' => 'local',
                'root' => $this->tempDir,
            ],
            'queue.connections.tenancy-test' => [
                'driver' => 'redis',
                'retry_after' => 3900,
            ],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'tenancy.data_operations.chunk_size' => 1,
            'tenancy.data_operations.chunks_per_delivery' => 1,
            'tenancy.export.disk' => 'tenancy-export',
            'tenancy.domains.platform_domains' => [],
        ]);
    }

    /**
     * Remove importer fixture files.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * Import a complete archive through every bounded stage.
     */
    public function testImportsArchiveAndRestoresDeferredReferences(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');
        $this->createOwnedTable(
            'import_nodes',
            function (Blueprint $table): void {
                $table->string('label');
                // Archives leave generated columns out, and the destination recomputes them.
                $table->string('label_key')->storedAs('lower(label)');
                $table->uuid('parent_id')->nullable();
                $table->foreign(['tenant_id', 'parent_id'])
                    ->references(['tenant_id', 'id'])
                    ->on('import_nodes');
            },
        );
        $tenant = $this->createArchivedTenant();
        $createdAt = $tenant->created_at?->format('Y-m-d H:i:s');
        $updatedAt = $tenant->updated_at?->format('Y-m-d H:i:s');
        $this->assertIsString($createdAt);
        $this->assertIsString($updatedAt);
        $parent = (string) Str::uuid7();
        $child = (string) Str::uuid7();
        DB::table('import_nodes')->insert([
            [
                'id' => $parent,
                'tenant_id' => $tenant->getTenantKey(),
                'label' => 'Parent',
                'parent_id' => null,
            ],
            [
                'id' => $child,
                'tenant_id' => $tenant->getTenantKey(),
                'label' => 'Child',
                'parent_id' => $parent,
            ],
        ]);
        $path = TenantArchivePath::from('imports/complete');
        $manifest = $this->export($tenant, $path);

        DB::table('import_nodes')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();
        $repository = $this->app->make(TenantRepository::class);
        $this->assertNull($repository->findBySlug($tenant->slug));
        CarbonImmutable::setTestNow('2026-07-29 12:00:00.500000');

        $cursor = new TenantImportCursor;
        $operationUuid = (string) Str::uuid7();
        $deliveries = 0;
        $shellObserved = false;
        $restarted = false;
        $stages = [];
        $importer = $this->app->make(TenantImporter::class);
        $cancelled = new CanceledException('Listener cancelled');
        $notifications = 0;
        Tenant::updating(function (Tenant $tenant): void {
            $this->assertFalse($tenant->isDirty('import_finalization'), 'No setup marker is needed without finalizers.');
        });
        $this->app->make(Dispatcher::class)->listen(TenantImported::class, static function () use (&$notifications, $cancelled): void {
            ++$notifications;
            throw $cancelled;
        });

        do {
            $stages[] = $cursor->stage;
            $input = $cursor;
            if ($cursor->stage === TenantImportStage::Finalize) {
                break;
            }
            if ($cursor->stage === TenantImportStage::Restore && $cursor->nextObject === 2) {
                $restore = $cursor;
            }
            $result = $importer->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: $input,
            );

            if ($input->stage === TenantImportStage::Insert) {
                $insert = $input;
                $replayed = $importer->import(
                    tenantKey: $manifest->tenantKey,
                    operationUuid: $operationUuid,
                    manifestHash: $manifest->hash(),
                    diskName: 'tenancy-export',
                    path: $path,
                    cursor: $input,
                );
                $this->assertEquals($result->cursor, $replayed->cursor);
            }

            if (
                $input->stage === TenantImportStage::Prepare
                && $result->cursor->stage === TenantImportStage::Insert
            ) {
                $shell = $repository->findBySlug($tenant->slug);
                $this->assertInstanceOf(Tenant::class, $shell);
                $this->assertSame(
                    $tenant->getTenantKey(),
                    $shell->getTenantKey(),
                );
                $this->assertSame(
                    $createdAt,
                    $shell->created_at?->format('Y-m-d H:i:s'),
                );
                $this->assertSame(
                    $updatedAt,
                    $shell->updated_at?->format('Y-m-d H:i:s'),
                );
                $this->assertNull($shell->activated_at);
                $shellObserved = true;
            }

            $cursor = $result->cursor;
            if (! $restarted && $cursor->stage === TenantImportStage::Finalize) {
                $this->assertSame($parent, DB::table('import_nodes')->where('id', $child)->value('parent_id'));
                $cursor = new TenantImportCursor;
                $operationUuid = (string) Str::uuid7();
                $restarted = true;
            }
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        config()->set('tenancy.data_operations.lock_store', 'array');
        $locks = new DataOperationLocks($this->app->make(Repository::class), $this->app->make(CacheFactory::class));
        $locks->acquire($manifest->tenantKey, $operationUuid);
        $deliver = function (TenantImportCursor $input) use ($manifest, $operationUuid, $path, $locks): void {
            $job = new ImportTenantData(
                $manifest->tenantKey,
                $operationUuid,
                $manifest->hash(),
                'tenancy-export',
                $path->prefix,
                $input,
                1800,
                7,
                [30, 480],
            );
            $this->app->call([$job, 'handle'], ['locks' => $locks]);
        };
        $this->assertThrows(fn () => $deliver($cursor), static fn (CanceledException $exception): bool => $exception === $cancelled);
        $this->assertNotNull($locks->restore($manifest->tenantKey, $operationUuid));
        $this->assertTrue($restarted);
        $this->assertSame([
            TenantImportStage::Preflight,
            TenantImportStage::Prepare,
            TenantImportStage::Insert,
            TenantImportStage::Restore,
            TenantImportStage::Finalize,
        ], array_values(array_unique($stages, SORT_REGULAR)));
        $imported = Tenant::query()->findOrFail(
            $tenant->getTenantKey(),
        );
        $this->assertSame(TenantStatus::Active, $imported->status);
        $this->assertSame(
            '2026-07-29 12:00:01',
            $imported->activated_at?->format('Y-m-d H:i:s'),
        );
        $this->assertTrue($shellObserved);
        $this->assertSame(
            $createdAt,
            $imported->created_at?->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $updatedAt,
            $imported->updated_at?->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $manifest->hash(),
            $imported->imported_manifest_hash,
        );
        $this->assertSame([
            [
                'id' => $child,
                'label' => 'Child',
                'label_key' => 'child',
                'parent_id' => $parent,
            ],
            [
                'id' => $parent,
                'label' => 'Parent',
                'label_key' => 'parent',
                'parent_id' => null,
            ],
        ], DB::table('import_nodes')
            ->where('tenant_id', $tenant->getTenantKey())
            ->orderBy('label')
            ->get(['id', 'label', 'label_key', 'parent_id'])
            ->map(static fn (object $row): array => (array) $row)
            ->all());

        // Cancellation left the lease live, but a late Restore must not undo a live edit.
        $live = DB::table('import_nodes')->where('id', $child);
        $live->update(['parent_id' => null]);
        $deliver($restore);
        $this->assertNull($live->value('parent_id'));
        $this->assertNull($locks->restore($manifest->tenantKey, $operationUuid));
        foreach ([$insert, new TenantImportCursor] as $late) {
            $this->assertTrue($importer->import(
                $manifest->tenantKey,
                $operationUuid,
                $manifest->hash(),
                'tenancy-export',
                $path,
                $late,
            )->completed);
        }
        $this->assertSame(1, $notifications);
    }

    public function testDatasetAdmissionProtectsAnEarlierImportAndDestinationOnlyData(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/empty-dataset');
        $source = Double::for(TenantArchiveParticipant::class)->strict();
        $source->allows('key')->returns('12');
        $source->allows('version')->returns(1);
        $source->allows('export')->returns(TenantArchiveResult::complete(['through' => 42]));
        $this->app->instance('dataset', $source);
        $this->app->tag('dataset', TenantArchiveParticipant::TAG);
        $manifest = $this->export($tenant, $path);
        $this->assertSame(['through' => 42], $manifest->participantOrFail('12')['metadata']);
        $this->assertFalse($manifest->hasDatasetChunks());

        $oldHash = str_repeat('a', 32);
        DB::table('tenants')->where('id', $tenant->id)->update([
            'status' => TenantStatus::Provisioning->value,
            'activated_at' => null,
            'imported_manifest_hash' => $oldHash,
        ]);
        $importer = $this->app->make(TenantImporter::class);
        $extra = Double::for(TenantArchiveParticipant::class)->strict();
        $extra->allows('key')->returns('other');
        $extra->allows('version')->returns(1);
        $extra->expects('ensureDestinationIsEmpty')->throws(new RuntimeException('Destination occupied'));
        $this->app->instance('dataset', $extra);
        $this->assertThrows(fn () => $importer->preflightImport('tenancy-export', $path), TenantImportException::class, 'dataset [12] is not registered');

        $destination = Double::for(TenantArchiveParticipant::class)->strict();
        $destination->allows('key')->returns('12');
        $destination->allows('version')->returns(2);
        $supported = false;
        $destination->expects('validateImport')->times(2)->resolves(static function () use (&$supported): void {
            if (! $supported) {
                throw TenantImportException::incompatibleDestination('unsupported version');
            }
        });
        $destination->expects('ensureDestinationIsEmpty');
        $this->app->instance('audit', $destination);
        $this->app->tag('audit', TenantArchiveParticipant::TAG);
        $this->assertThrows(fn () => $this->importTenant($manifest, $path), TenantImportException::class, 'unsupported version');
        $this->assertNull($tenant->refresh()->purge_started_at);
        $this->assertSame($oldHash, $tenant->imported_manifest_hash);

        $supported = true;
        DB::table('tenant_domains')->where('tenant_id', $tenant->id)->delete();
        DB::table('tenants')->where('id', $tenant->id)->delete();
        $this->assertThrows(fn () => $this->importTenant($manifest, $path), RuntimeException::class, 'Destination occupied');
        $this->assertNull($tenant->fresh());
    }

    #[WithConfig('database.connections.sessions', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'pool' => ['testing_enabled' => true, 'max_connections' => 1],
    ])]
    public function testDatasetRetriesTheSameVerifiedChunkAfterReferencesAndBeforeActivation(): void
    {
        $this->createOwnedTable('links', static function (Blueprint $table): void {
            $table->uuid('parent_id')->nullable();
            $table->foreign(['tenant_id', 'parent_id'])->references(['tenant_id', 'id'])->on('links');
        });
        $tenant = $this->createArchivedTenant();
        $id = (string) Str::uuid7();
        DB::table('links')->insert(['tenant_id' => $tenant->id, 'id' => $id, 'parent_id' => $id]);
        $path = TenantArchivePath::from('imports/datasets');
        $source = Double::for(TenantArchiveParticipant::class)->strict();
        $source->allows('key')->returns('audit');
        $source->allows('version')->returns(1);
        $source->allows('export')->resolves(static function (Tenant $tenant, string $uuid, ?array $cursor, Closure $write): TenantArchiveResult {
            for ($id = ($cursor['id'] ?? 0) + 1; $id <= 2; ++$id) {
                if (! $write(TenantArchiveDatasetChunk::stream(['id' => $id], ['id' => $id], ["chunk{$id}"]))) {
                    return TenantArchiveResult::incomplete();
                }
            }

            return TenantArchiveResult::complete(['end' => 2]);
        });
        $this->app->instance('dataset', $source);
        $this->app->tag('dataset', TenantArchiveParticipant::TAG);
        $manifest = $this->export($tenant, $path);
        DB::table('links')->delete();
        DB::table('tenant_domains')->where('tenant_id', $tenant->id)->delete();
        DB::table('tenants')->where('id', $tenant->id)->delete();

        $destination = Double::for(TenantArchiveParticipant::class)->strict();
        $destination->allows('key')->returns('audit');
        $destination->allows('version')->returns(2);
        $destination->allows('validateImport')->resolves(function (Tenant $shell, TenantArchiveManifest $archive): void {
            $this->assertSame(TenantStatus::Provisioning, $shell->status);
            $this->assertSame(1, $archive->participantOrFail('audit')['version']);
        });
        $destination->expects('ensureDestinationIsEmpty');
        $seen = [];
        $stream = null;
        $level = DB::transactionLevel();
        $destination->allows('import')->resolves(function (Tenant $shell, TenantArchiveManifest $archive, array $metadata, mixed $contents) use (
            $manifest,
            $id,
            $level,
            &$seen,
            &$stream,
        ): TenantArchiveResult {
            $this->assertSame($level, DB::transactionLevel());
            $this->assertSame($manifest->hash(), $archive->hash());
            $this->assertSame($manifest->tenantKey, $this->app->make(TenancyManager::class)->tenantKey());
            $this->assertSame($id, DB::table('links')->value('parent_id'));
            $this->assertSame(TenantStatus::Provisioning, $shell->status);
            $this->assertSame(['audit'], $shell->import_finalization['participants']);
            $this->assertSame(['tenant'], $shell->import_finalization['roots']);
            $this->assertSame("chunk{$metadata['id']}", stream_get_contents($contents));
            $stream = $contents;
            $seen[] = $metadata['id'];

            return match (count($seen)) {
                2 => TenantArchiveResult::blocked(),
                4 => throw new RuntimeException('Interrupted restore'),
                default => TenantArchiveResult::complete(),
            };
        });
        $this->app->instance('dataset', $destination);
        $importer = $this->app->make(TenantImporter::class);
        $operation = (string) Str::uuid7();
        $deliver = static fn (TenantImportCursor $cursor) => $importer->import($manifest->tenantKey, $operation, $manifest->hash(), 'tenancy-export', $path, $cursor);
        $cursor = new TenantImportCursor;
        for ($count = 0; $cursor->stage !== TenantImportStage::Datasets; ++$count) {
            $this->assertLessThan(50, $count);
            $cursor = $deliver($cursor)->cursor;
        }

        $first = $path->finalObject(TenantArchivePath::dataset($manifest->operationUuid, 'audit', 1));
        $this->disk()->put($first, 'broken');
        $this->assertThrows(fn () => $deliver($cursor), TenantImportException::class, 'checksum');
        $this->assertSame([], $seen);
        $this->disk()->put($first, 'chunk1');
        $second = $deliver($cursor)->cursor;
        $this->assertSame(2, $second->nextObject);
        $blocked = $deliver($second);
        $this->assertSame('participant:audit', $blocked->blockedBy);
        $this->assertTrue($blocked->waiting);
        $this->assertSame(2, $blocked->cursor->nextObject);
        $this->assertFalse(is_resource($stream));

        config()->set('tenancy.data_operations.chunks_per_delivery', 10);
        $this->assertThrows(fn () => $this->importTenant($manifest, $path), RuntimeException::class, 'Interrupted restore');
        $this->assertFalse(is_resource($stream));
        $this->assertSame(TenantStatus::Provisioning, $tenant->refresh()->status);
        config()->set('tenancy.data_operations.chunks_per_delivery', 1);
        $result = $deliver($second);
        $this->assertSame(1, $result->cursor->index);
        $this->assertSame(1, $result->cursor->nextObject);
        $finalize = $deliver($result->cursor)->cursor;
        $this->assertSame(TenantImportStage::Finalize, $finalize->stage);
        $firstSetup = Double::for(TenantImportFinalizer::class)->strict();
        $firstSetup->expects('finalize')->times(2)->resolves(static function (): void {
            DB::connection('sessions')->selectOne('select 1');
        });
        $setup = Double::for(TenantImportFinalizer::class)->strict();
        $attempts = 0;
        $setup->expects('finalize')->times(2)->resolves(function () use (&$attempts): void {
            $this->assertSame(0, $this->app->make(PoolManager::class)->pool('sessions')->getBorrowedCount());
            if (++$attempts === 1) {
                throw new RuntimeException('Interrupted setup');
            }
        });
        $this->app->instance('first-setup', $firstSetup);
        $this->app->instance('setup', $setup);
        $this->app->tag(['first-setup', 'setup'], TenantImportFinalizer::TAG);
        $this->assertThrows(fn () => $deliver($finalize), RuntimeException::class, 'Interrupted setup');
        $this->assertTrue($deliver($second)->completed);
        $this->assertSame(TenantStatus::Active, $tenant->refresh()->status);
        $this->assertSame([1, 2, 1, 2, 2], $seen);
    }

    public function testRestoresOnlyMissingFilesInDeclarationOrderAndRollsBackFailedAttachments(): void
    {
        $uploads = $this->configureUploads(TenantTableTransformer::class);
        $this->app->instance(TenantTableTransformer::class, $uploads);
        config()->set(['tenancy.data_operations.chunk_size' => 10, 'tenancy.data_operations.file_concurrency' => 2]);
        $tenant = $this->createArchivedTenant();
        $key = $tenant->getTenantKey();
        $path = TenantArchivePath::from('imports/uploads');
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        sort($ids);
        [$first, $second, $third, $expired] = $ids;
        $this->disk()->put('source', "\0\xffbody");
        DB::table('uploads')->insert([
            ['tenant_id' => $key, 'id' => $first, 'row' => 'keep', 'files' => 'source'],
            ['tenant_id' => $key, 'id' => $second, 'row' => 'keep', 'files' => 'source'],
            ['tenant_id' => $key, 'id' => $third, 'row' => 'keep', 'files' => 'source'],
            ['tenant_id' => $key, 'id' => $expired, 'row' => 'expired', 'files' => 'source'],
        ]);
        DB::table('uploads')->where('id', $second)->update(['parent_id' => $first]);
        $manifest = $this->export($tenant, $path);
        $this->assertSame(8, $manifest->tableOrFail('uploads')['file_count']);
        $this->assertSame(24, $manifest->tableOrFail('uploads')['file_bytes']);
        $this->disk()->delete(['source', 'empty']);
        DB::table('uploads')->delete();
        DB::table('tenant_domains')->where('tenant_id', $key)->delete();
        DB::table('tenants')->where('id', $key)->delete();

        $body = $path->file($manifest->operationUuid, TenantArchiveGroup::table('uploads'), ['id' => $first], 'body');
        $this->disk()->put($body, 'broken');
        $this->assertThrows(
            fn () => $this->importTenant($manifest, $path),
            static fn (TenantImportException $exception): bool => str_contains(
                $exception->getMessage(),
                "archived attachment [body] at [{$body}], originally on disk [tenancy-export] at [source]",
            ),
            'checksum',
        );
        $this->assertSame(TenantStatus::Provisioning, Tenant::findOrFail($key)->status);
        $this->disk()->put($body, "\0\xffbody");

        $writes = [];
        $ready = new Channel(1);
        $uploads->onWrite = function (TenantArchiveFile $file) use (&$writes, $ready): void {
            if ($file->name === 'body') {
                $this->assertTrue($ready->pop(2));
            }
            $writes[] = $file->name;
            if ($file->name === 'preview') {
                $this->assertTrue($ready->push(true, 2));
            }
        };
        $attachments = [];
        $uploads->onAttach = function (array $row, TenantArchiveFile $file, ?string $target, ConnectionInterface $connection) use (&$attachments, &$writes, $first, $second): void {
            $this->assertCount(6, $writes);
            $this->assertSame(DB::connection(), $connection);
            $attachments[] = [$file->name, $target];
            if (count($attachments) === 1) {
                $connection->table('tenants')->where('id', $row['tenant_id'])->update(['name' => 'Reserved']);
            }
            if ($file->name === 'preview') {
                $this->assertSame($row['id'], $row['files']);
            }
            if ($row['id'] === $second) {
                $this->assertSame($first, $row['parent_id']);
            }
            if (count($attachments) === 6) {
                $this->assertTrue($connection->table('uploads')->where('id', $first)->exists());
                throw new RuntimeException('Interrupted attachment');
            }
        };
        config()->set('tenancy.data_operations.chunk_bytes', 1);
        $this->assertThrows(fn () => $this->importTenant($manifest, $path), RuntimeException::class, 'Interrupted attachment');
        $this->assertSame('Acme', Tenant::findOrFail($key)->name);
        $this->assertSame(0, DB::table('uploads')->count());
        $this->assertSame([['body', null], ['preview', ''], ['body', null], ['preview', ''], ['body', null], ['preview', '']], $attachments);
        $this->assertSame('preview', $writes[0]);
        $uploads->onAttach = null;
        $this->importTenant($manifest, $path);
        $this->assertCount(12, $writes);
        $this->assertSame(3, DB::table('uploads')->count());
        $this->assertSame($first, DB::table('uploads')->where('id', $second)->value('parent_id'));
        foreach ([$first, $second, $third] as $id) {
            $this->assertSame("\0\xffbody", $this->disk()->get("{$key}/{$id}"));
        }
        $this->assertNull(Tenant::findOrFail($key)->import_finalization);
    }

    public function testCreationListenersCannotMoveAnImportToAnUncheckedDiskRoot(): void
    {
        $this->configureUploads();
        $tenant = $this->createArchivedTenant();
        $key = $tenant->getTenantKey();
        $path = TenantArchivePath::from('imports/moved-root');
        $this->disk()->put('source', 'body');
        DB::table('uploads')->insert(['tenant_id' => $key, 'id' => (string) Str::uuid7(), 'row' => 'keep', 'files' => 'source']);
        $manifest = $this->export($tenant, $path);
        DB::table('uploads')->delete();
        DB::table('tenant_domains')->where('tenant_id', $key)->delete();
        DB::table('tenants')->where('id', $key)->delete();

        $resolver = Double::for(TenantDiskConfigResolver::class)->strict();
        $resolver->allows('resolve')->resolves(static function (Tenant $tenant, array $config): array {
            $config['root'] = $tenant->settings['disk_root'] ?? $config['root'];

            return $config;
        });
        $this->app->instance(TenantDiskConfigResolver::class, $resolver);
        config()->set('filesystems.disks.uploads.config', TenantDiskConfigResolver::class);
        Tenant::creating(function (Tenant $tenant): void {
            $tenant->settings = ['disk_root' => $this->tempDir . '/other'];
        });

        $this->assertThrows(fn () => $this->importTenant($manifest, $path), TenantImportException::class, 'archive-owned projection');
        $this->assertNull($tenant->fresh());
    }

    #[TestWith([true], 'omitted by import')]
    #[TestWith([false], 'changed by attachFile')]
    public function testFileTransformersMustSupplyAndPreserveDeferredReferences(bool $omit): void
    {
        $uploads = $this->configureUploads();
        $tenant = $this->createArchivedTenant();
        $key = $tenant->getTenantKey();
        $id = (string) Str::uuid7();
        $path = TenantArchivePath::from('imports/protected');
        $this->disk()->put('source', 'x');
        DB::table('uploads')->insert(['tenant_id' => $key, 'id' => $id, 'row' => 'keep', 'files' => 'source']);
        $manifest = $this->export($tenant, $path);
        DB::table('uploads')->delete();
        DB::table('tenant_domains')->where('tenant_id', $key)->delete();
        DB::table('tenants')->where('id', $key)->delete();

        $transformer = Double::for($uploads)->passthru();
        $transformer->allows('destinationOwnedFields')->returns(['files', 'preview', 'parent_id']);
        if ($omit) {
            $transformer->expects('import')->resolves(static function (array $row): array {
                unset($row['parent_id']);

                return $row;
            });
            $transformer->expects('restoreFile')->never();
        } else {
            $transformer->expects('attachFile')->times(2)->resolves(static function (array $row, TenantArchiveFile $file, mixed $target, ConnectionInterface $connection) use ($uploads): array {
                $row = $uploads->attachFile($row, $file, $target, $connection);
                $row['parent_id'] = $row['id'];

                return $row;
            });
        }
        $this->app->instance(UploadTransformer::class, $transformer->instance());
        $this->assertThrows(fn () => $this->importTenant($manifest, $path), MisconfigurationException::class, '[parent_id]');
        $this->assertSame(0, DB::table('uploads')->count());
    }

    public function testReplansOnlyTheUnfinishedObjectWhenRetentionRemovesAFile(): void
    {
        $uploads = $this->configureUploads();
        config()->set(['tenancy.data_operations.chunk_size' => 5, 'tenancy.data_operations.chunk_bytes' => 512, 'tenancy.data_operations.chunks_per_delivery' => 10]);
        $tenant = $this->createArchivedTenant();
        $sizes = ['first' => 550, 'removed' => 300, 'last' => 300];
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        sort($ids);
        foreach ($sizes as $name => $size) {
            $this->disk()->put($name, str_repeat('a', $size));
            DB::table('uploads')->insert(['tenant_id' => $tenant->getTenantKey(), 'id' => array_shift($ids), 'row' => $name, 'files' => $name]);
        }
        // The replica has reached the export position, but still includes the removed row.
        $replica = new class(DB::connection()->getPdo(), tablePrefix: 'replica_') extends SQLiteConnection {
            public function hasCommitId(string $value, int $wait = 0): bool
            {
                return true;
            }
        };
        foreach ($this->app->make(TenantTableGraph::class)->archiveTables() as $node) {
            if (! $node->exportExcluded) {
                $source = DB::connection()->getQueryGrammar()->wrapTable($node->table);
                $copy = $replica->getQueryGrammar()->wrapTable($node->table);
                DB::statement("create temp table {$copy} as select * from {$source}");
            }
        }
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with(DB::connection()->getName() . '::read')->returns($replica);
        $declarations = [];
        $operation = (string) Str::uuid7();
        $uploads->onDeclaration = function (array $row, string $uuid) use (&$declarations, &$sizes, $operation): int {
            $this->assertSame($operation, $uuid);
            $declarations[] = $row['row'];
            if ($row['row'] === 'removed') {
                DB::table('uploads')->where('id', $row['id'])->delete();
                $this->disk()->delete('removed');
                $this->disk()->put('last', 'new');
                $sizes['last'] = 3;
            }

            return $sizes[$row['row']];
        };
        $result = $this->app->make(TenantExporter::class, ['database' => $database])->export(
            $tenant->getTenantKey(),
            $operation,
            'tenancy-export',
            TenantArchivePath::from('imports/retention'),
            CarbonImmutable::now(),
            initial: true,
            commitId: 'committed',
        );
        $entry = $result->manifest->tableOrFail('uploads');
        $this->assertSame(2, $entry['row_count']);
        $this->assertSame(2, $entry['object_count']);
        $this->assertSame(553, $entry['file_bytes']);
        $this->assertSame(['first', 'removed', 'last', 'last'], $declarations);
    }

    public function testMissingFileStillRequiredOnTheWriterStopsBeforePublication(): void
    {
        $uploads = $this->configureUploads();
        $tenant = $this->createArchivedTenant();
        DB::table('uploads')->insert(['tenant_id' => $tenant->getTenantKey(), 'id' => (string) Str::uuid7(), 'row' => 'keep', 'files' => 'missing']);
        $attempts = 0;
        $uploads->onDeclaration = static function () use (&$attempts): void {
            ++$attempts;
        };
        $path = TenantArchivePath::from('imports/missing');
        $this->assertThrows(fn () => $this->export($tenant, $path), TenantArchiveFileReadException::class, '[body] on disk [tenancy-export] at [missing]');
        $this->assertSame(2, $attempts);
        $this->assertFalse($this->disk()->exists($path->manifest()));
    }

    /**
     * Register an upload projection with row and files columns on a tenant disk.
     *
     * @param class-string<TenantTableTransformer> $transformer
     */
    private function configureUploads(string $transformer = UploadTransformer::class): UploadTransformer
    {
        config()->set('filesystems.disks.uploads', ['driver' => 'tenant', 'disk' => 'tenancy-export']);
        $this->createOwnedTable('uploads', static function (Blueprint $table): void {
            $table->string('row');
            $table->string('files');
            $table->binary('preview')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->foreign(['tenant_id', 'parent_id'])->references(['tenant_id', 'id'])->on('uploads');
        });
        $this->app->make(TenantTablePolicyRegistrar::class)->register('tests', new TenantTablePolicy(table: 'uploads', transformer: $transformer));
        $this->app->make(FilesystemManager::class)->disk('tenancy-export')->put('empty', '');

        return $this->app->make(UploadTransformer::class);
    }

    /**
     * Export and import through a pooled disk, whose one slot stalls any operation after a borrow that outlived its own.
     */
    public function testExportsAndImportsThroughAPooledDisk(): void
    {
        $this->app->make(FilesystemManager::class)->extend(
            'pooled-local',
            static fn (Application $app, array $config): FilesystemContract => $app->make(FilesystemManager::class)->build(['driver' => 'local', 'root' => $config['root']]),
            poolable: true,
        );
        config()->set('filesystems.disks.tenancy-export', [
            'driver' => 'pooled-local',
            'root' => $this->tempDir,
            'pool' => ['max_objects' => 1, 'wait_timeout' => 1],
        ]);
        // The source, archive and destination all borrow the same single client.
        config()->set('tenancy.data_operations.file_concurrency', 1);
        $this->configureUploads();
        $this->createOwnedTable('pooled_items', static function (Blueprint $table): void {
            $table->string('label');
        });
        $tenant = $this->createArchivedTenant();
        $upload = (string) Str::uuid7();
        $storage = $this->app->make(FilesystemManager::class)->disk('tenancy-export');
        $storage->put('body', 'leased');
        DB::table('uploads')->insert(['tenant_id' => $tenant->getTenantKey(), 'id' => $upload, 'row' => 'keep', 'files' => 'body']);
        DB::table('pooled_items')->insert([
            ['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->getTenantKey(), 'label' => 'First'],
            ['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->getTenantKey(), 'label' => 'Second'],
        ]);
        $path = TenantArchivePath::from('imports/pooled');

        $manifest = $this->export($tenant, $path);

        $this->assertInstanceOf(FilesystemPoolProxy::class, $this->app->make(FilesystemManager::class)->disk('tenancy-export'));
        DB::table('pooled_items')->delete();
        DB::table('uploads')->delete();
        DB::table('tenant_domains')->where('tenant_id', $tenant->getTenantKey())->delete();
        DB::table('tenants')->where('id', $tenant->getTenantKey())->delete();
        $cursor = new TenantImportCursor;
        $operationUuid = (string) Str::uuid7();
        $deliveries = 0;

        do {
            $result = $this->app->make(TenantImporter::class)->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: $cursor,
            );
            $cursor = $result->cursor;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertSame(TenantStatus::Active, Tenant::query()->findOrFail($tenant->getTenantKey())->status);
        $this->assertSame(['First', 'Second'], DB::table('pooled_items')->where('tenant_id', $tenant->getTenantKey())->orderBy('label')->pluck('label')->all());
        $this->assertSame('leased', $storage->get($tenant->getTenantKey() . '/' . $upload));
    }

    /**
     * Export only the rows the source keeps, and count the rows the destination skips once.
     */
    public function testExportsOnlyKeptRowsAndCountsRowsTheImportSkips(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');
        Schema::create('catalog_entries', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->timestamp('expires_at');
        });
        $this->addGlobalTable('catalog_entries');
        config()->set('tenancy.schema.global_references', [[
            'table' => 'retained_items', 'columns' => ['catalog_id'],
            'foreign_table' => 'catalog_entries', 'foreign_columns' => ['id'],
        ]]);
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'retained_items', 'morph' => 'actor', 'alias' => 'catalog',
            'target_table' => 'catalog_entries', 'target_key' => 'id',
        ]]);
        $keptTarget = (string) Str::uuid7();
        $expiredTarget = (string) Str::uuid7();
        DB::table('catalog_entries')->insert([
            ['id' => $keptTarget, 'expires_at' => '2026-07-01 00:00:00'],
            ['id' => $expiredTarget, 'expires_at' => '2026-07-01 00:00:00'],
        ]);
        $this->createOwnedTable(
            'retained_items',
            static function (Blueprint $table): void {
                $table->string('state');
                $table->uuid('export_id')->nullable();
                $table->timestamp('expires_at');
                $table->uuid('target_id');
                $table->uuid('catalog_id')->storedAs('target_id');
                $table->foreign('catalog_id')->references('id')->on('catalog_entries');
                $table->string('actor_type')->nullable();
                $table->uuid('actor_id')->nullable()->storedAs('target_id');
            },
        );
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'tests',
            new TenantTablePolicy(
                table: 'retained_items',
                transformer: RetainingImportTransformer::class,
            ),
        );
        $tenant = $this->createArchivedTenant();

        $exportId = (string) Str::uuid7();
        $other = $this->createArchivedTenant();
        DB::table('retained_items')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $other->getTenantKey(),
            'export_id' => $exportId,
            'state' => 'kept',
            'expires_at' => '2026-07-28 11:59:00',
            'target_id' => $keptTarget,
            'actor_type' => 'unregistered',
        ]);

        // One row per archive object, so constrained rows fall between objects and deliveries.
        foreach (['kept', 'expired', 'stale', 'expired', 'kept', 'stale', 'kept'] as $state) {
            DB::table('retained_items')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->getTenantKey(),
                'state' => $state,
                'export_id' => $state === 'kept' ? $exportId : null,
                'expires_at' => $state === 'stale' ? '2026-07-28 12:01:00' : '2026-07-28 11:59:00',
                'target_id' => $state === 'expired' ? $expiredTarget : $keptTarget,
                'actor_type' => $state === 'expired' ? 'unregistered' : 'catalog',
            ]);
        }

        $path = TenantArchivePath::from('imports/retained');
        $tenancy = $this->app->make(TenancyManager::class);
        $manifest = $tenancy->forTenant($other, function () use ($tenancy, $other, $tenant, $path, $exportId): TenantArchiveManifest {
            $manifest = $this->export($tenant, $path, static function (): void {
                CarbonImmutable::setTestNow('2026-07-28 12:02:00');
            }, $exportId);
            $this->assertSame($other->getTenantKey(), $tenancy->tenantKey());
            $this->assertFalse($tenancy->isBypassed());

            return $manifest;
        });

        $this->assertSame(5, $manifest->tableOrFail('retained_items')['row_count']);
        $this->assertSame(1, $manifest->globalReferences[0]['fact_count']);
        $this->assertSame(1, $manifest->globalMorphs[0]['fact_count']);
        $this->assertSame('2026-07-28T12:00:00.000000Z', $manifest->exportedAt);

        // Each retained or skipped row exceeds the budget just in its two UUIDs and state.
        config()->set(['tenancy.data_operations.chunk_bytes' => 18, 'tenancy.data_operations.chunks_per_delivery' => 4]);
        $reader = new CountingTenantArchiveObjectReader;
        $this->app->instance(TenantArchiveObjectReader::class, $reader);
        DB::table('retained_items')->where('tenant_id', $tenant->getTenantKey())->delete();
        DB::table('catalog_entries')->where('id', $expiredTarget)->delete();
        DB::table('tenant_domains')->where('tenant_id', $tenant->getTenantKey())->delete();
        DB::table('tenants')->where('id', $tenant->getTenantKey())->delete();
        $reported = [];
        $this->app->make(Dispatcher::class)->listen(
            TenantImported::class,
            static function (TenantImported $event) use (&$reported): void {
                $reported[] = $event->skippedRows;
            },
        );
        $setup = Double::for(TenantImportFinalizer::class)->strict();
        $cancelled = new CanceledException('Setup interrupted');
        $attempts = 0;
        $setup->expects('finalize')->times(2)->resolves(function (TenantArchiveManifest $archive, array $skipped) use ($tenancy, $cancelled, &$attempts): void {
            $this->assertSame($archive->tenantKey, $tenancy->tenantKey());
            $this->assertFalse($tenancy->isBypassed());
            $this->assertSame(['retained_items' => 2], $skipped);
            if (++$attempts === 1) {
                $this->app->make(TenantSettings::class)->set($archive->tenantKey, 'destination', 'ready');
                throw $cancelled;
            }
            $this->assertSame('ready', $tenancy->tenantOrFail()->settings['destination']);
        });
        $this->app->instance('test.retention-finalizer', $setup);
        $this->app->tag('test.retention-finalizer', TenantImportFinalizer::TAG);
        $importer = $this->app->make(TenantImporter::class);
        $operationUuid = (string) Str::uuid7();
        $cursor = new TenantImportCursor;
        $deliveries = 0;

        do {
            $reader->objectReads = 0;
            if ($cursor->stage === TenantImportStage::Finalize) {
                $this->assertThrows(
                    fn () => $importer->import($manifest->tenantKey, $operationUuid, $manifest->hash(), 'tenancy-export', $path, $cursor),
                    static fn (CanceledException $exception): bool => $exception === $cancelled,
                );
                $this->assertFalse($tenancy->hasTenant());
                $this->assertSame([], $reported);
                $pending = Tenant::findOrFail($manifest->tenantKey);
                $this->assertSame(TenantStatus::Provisioning, $pending->status);
                $this->assertSame(['retained_items' => 2], $pending->import_finalization['skipped_rows']);
                $operationUuid = (string) Str::uuid7();
                $cursor = new TenantImportCursor;
            }
            $result = $importer->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: $cursor,
            );

            if ($cursor->stage === TenantImportStage::Insert) {
                $this->assertLessThanOrEqual(1, $reader->objectReads);
                // A redelivery starts from its incoming cursor, so it counts each skip once.
                $this->assertEquals($result->cursor, $importer->import(
                    tenantKey: $manifest->tenantKey,
                    operationUuid: $operationUuid,
                    manifestHash: $manifest->hash(),
                    diskName: 'tenancy-export',
                    path: $path,
                    cursor: $cursor,
                )->cursor);
            }

            $cursor = $result->cursor;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertSame(0, $reader->objectReads);
        $this->assertSame([['retained_items' => 2]], $reported);
        $this->assertSame(['retained_items' => 2], $result->cursor->skippedRows);
        $this->assertSame(
            ['kept', 'kept', 'kept'],
            DB::table('retained_items')->where('tenant_id', $tenant->getTenantKey())->pluck('state')->all(),
        );
    }

    public function testImportIdentifiesTheTableWithADifferentProjection(): void
    {
        $this->createOwnedTable('retained_items', static fn (Blueprint $table) => $table->string('state'));
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/projection-mismatch');
        $manifest = $this->export($tenant, $path);
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'tests',
            new TenantTablePolicy(table: 'retained_items', transformer: RetainingImportTransformer::class),
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('table [retained_items] has a different archive projection');
        $this->app->make(TenantImporter::class)->import(
            $manifest->tenantKey,
            (string) Str::uuid7(),
            $manifest->hash(),
            'tenancy-export',
            $path,
            new TenantImportCursor,
        );
    }

    /**
     * Refuse a delayed import continuation after a later purge fence.
     */
    public function testPurgeFenceCannotSatisfyImportCompletionProbe(): void
    {
        $manifestHash = str_repeat('a', 32);
        $tenant = $this->createArchivedTenant();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update([
                'status' => TenantStatus::Provisioning->value,
                'archived_at' => null,
                'purge_eligible_at' => null,
                'imported_manifest_hash' => $manifestHash,
            ]);
        $shell = Tenant::query()->findOrFail($tenant->getTenantKey());
        $this->app->make(TenantPurger::class)->fenceForDestruction(
            $shell,
            'purge-operation',
            true,
        );

        $delivery = Double::for(Lock::class)->strict();
        $delivery->expects('release')->returns(true);
        $locks = Double::for(DataOperationLocks::class)->strict();
        $locks->expects('acquireDelivery')
            ->returns($delivery);
        $locks->expects('restore')->returns(null);
        $dispatcher = Double::for(BusDispatcher::class)->strict();
        $dispatcher->expects('dispatch')->never();
        $job = new ImportTenantData(
            tenantKey: $tenant->getTenantKey(),
            operationUuid: 'import-operation',
            manifestHash: $manifestHash,
            diskName: 'tenancy-export',
            path: 'imports/purge-fence',
            cursor: new TenantImportCursor,
            timeout: 1800,
            tries: 7,
            backoff: [30, 480],
        );

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            "lost its lease for tenant [{$tenant->getTenantKey()}]",
        );

        $job->handle(
            $locks,
            $this->app->make(TenantImporter::class),
            $dispatcher,
            new NullLogger,
        );
    }

    /**
     * Assert sequential objects reuse the predecessor header within one delivery.
     */
    public function testReusesThePredecessorHeaderWithinAGroupDelivery(): void
    {
        config()->set(
            'tenancy.data_operations.chunks_per_delivery',
            4,
        );
        $this->createOwnedTable('import_items');
        $tenant = $this->createArchivedTenant();

        for ($index = 0; $index < 10; ++$index) {
            DB::table('import_items')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->getTenantKey(),
            ]);
        }

        $path = TenantArchivePath::from('imports/header-reuse');
        $manifest = $this->export($tenant, $path);

        DB::table('import_items')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();

        $reader = new CountingTenantArchiveObjectReader;
        $this->app->instance(
            TenantArchiveObjectReader::class,
            $reader,
        );
        $cursor = new TenantImportCursor;
        $operationUuid = (string) Str::uuid7();
        $deliveries = 0;
        $budgetedPredecessorRead = false;

        do {
            $objectReads = $reader->objectReads;
            $headerReads = $reader->headerReads;
            $result = $this->app->make(TenantImporter::class)->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: $cursor,
            );
            $deliveryObjectReads = $reader->objectReads - $objectReads;
            $this->assertLessThanOrEqual(4, $deliveryObjectReads);

            if (
                $reader->headerReads > $headerReads
                && $deliveryObjectReads === 4
            ) {
                $budgetedPredecessorRead = true;
            }

            $cursor = $result->cursor;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertGreaterThan(0, $reader->headerReads);
        $this->assertTrue($budgetedPredecessorRead);
    }

    public function testDomainPreflightUsesTheDestinationLandlordBoundary(): void
    {
        $tenant = Tenant::factory()->create();
        $this->app->make(TenantDomainManager::class)->add($tenant, 'customer.example.net', 'app');
        $path = TenantArchivePath::from('imports/domain-boundary');
        $tenant->getConnection()->table('tenants')->where('id', $tenant->id)->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => CarbonImmutable::now(),
        ]);
        $manifest = $this->export($tenant->refresh(), $path);
        DB::table('tenant_domains')->where('tenant_id', $tenant->id)->delete();
        DB::table('tenants')->where('id', $tenant->id)->delete();

        // The destination uses a different landlord domain from the source.
        config()->set('tenancy.surfaces.landlord', ['admin.example.net']);
        $this->app->forgetInstance(SurfaceMatcher::class);
        $this->app->forgetInstance(TenantDomainTransformer::class);
        $cursor = new TenantImportCursor;
        $operation = (string) Str::uuid7();
        $importer = $this->app->make(TenantImporter::class);
        try {
            do {
                $this->assertSame(TenantImportStage::Preflight, $cursor->stage);
                $cursor = $importer->import($tenant->id, $operation, $manifest->hash(), 'tenancy-export', $path, $cursor)->cursor;
            } while ($cursor->stage === TenantImportStage::Preflight);
            $this->fail('Preflight accepted a domain on the destination landlord boundary.');
        } catch (TenantImportException $exception) {
            $this->assertStringContainsString('overlaps the destination landlord domain', $exception->getMessage());
        }
        $this->assertNull(Tenant::query()->find($tenant->id));
    }

    /**
     * Assert matched domain rows still request exact cache invalidation.
     */
    public function testMatchedDomainRowsStillRequestCacheInvalidation(): void
    {
        /** @var Tenant $tenant */
        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => strtolower((string) Str::uuid7()),
        ]);
        $domain = $this->app->make(TenantDomainManager::class)->add(
            $tenant,
            'acme.example.com',
            'app',
        );
        $node = collect(
            $this->app->make(TenantTableGraph::class)->archiveTables(),
        )->first(
            static fn (TenantTableNode $node): bool => $node->table
                === 'tenant_domains',
        );
        $this->assertInstanceOf(TenantTableNode::class, $node);

        $databaseRow = DB::table('tenant_domains')
            ->where('id', $domain->id)
            ->first();
        $this->assertNotNull($databaseRow);

        $codec = $this->app->make(TenantArchiveRowCodec::class);
        $transformer = $this->app->make(
            TenantDomainTransformer::class,
        );
        $archiveRow = $transformer->export(
            $codec->export($node, (array) $databaseRow),
        );
        $keys = $this->app
            ->make(InspectableTenantImporter::class)
            ->insertRows(
                $node,
                $tenant->getTenantKey(),
                [$archiveRow],
            );
        $repository = $this->app->make(TenantRepository::class);

        $this->assertSame([
            $repository->domainCacheKey($domain->domain),
            $repository->primaryHostnameCacheKey(
                $tenant->getTenantKey(),
                $domain->type,
            ),
        ], $keys);
    }

    /**
     * Assert restoring and replaying access-grant rows evicts warm denial cache entries.
     */
    public function testRestoredAndReplayedAccessGrantsEvictCachedDenials(): void
    {
        Schema::create('import_grant_subjects', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        $this->addGlobalTable('import_grant_subjects');

        $subject = ImportGrantSubject::create(['name' => 'Taylor']);
        /** @var Tenant $tenant */
        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => strtolower((string) Str::uuid7()),
        ]);
        $grantManager = $this->app->make(TenantAccessGrantManager::class);
        $grantRepository = $this->app->make(TenantAccessGrantRepository::class);
        $grantManager->grant($subject, $tenant, 'member');

        $this->assertNotNull($grantRepository->find($subject, $tenant));

        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update([
                'status' => TenantStatus::Archived->value,
                'archived_at' => now(),
                'purge_eligible_at' => now()->addDays(30),
            ]);
        $tenant->refresh();
        $path = TenantArchivePath::from('imports/access-grants-restore');
        $manifest = $this->export($tenant, $path);

        // Remove the tenant and its grant, then prime a warm cached denial.
        $grantRow = DB::table('tenant_access_grants')
            ->where('tenant_id', $tenant->getTenantKey())
            ->first();
        $this->assertNotNull($grantRow);
        DB::table('tenant_access_grants')->where('tenant_id', $tenant->getTenantKey())->delete();
        DB::table('tenants')->where('id', $tenant->getTenantKey())->delete();
        $expectedKey = $grantRepository->subjectCacheKey($tenant->getTenantKey(), $subject->getMorphClass(), $subject->id);
        $grantRepository->forgetMany([$expectedKey]);

        $this->assertNull($grantRepository->find($subject, $tenant->getTenantKey()));

        // Import the archive: bulk insert must evict the warm denial cache entry.
        $importer = $this->app->make(TenantImporter::class);
        $cursor = new TenantImportCursor;
        $operationUuid = (string) Str::uuid7();
        $deliveries = 0;

        do {
            $result = $importer->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: $cursor,
            );
            $cursor = $result->cursor;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $restored = $grantRepository->find($subject, $tenant->getTenantKey());
        $this->assertNotNull($restored);
        $this->assertTrue($restored->isActive);
        $this->assertSame('member', $restored->grantType);

        // Replaying an already-present grant row also requests access-cache invalidation.
        $node = array_find(
            $this->app->make(TenantTableGraph::class)->archiveTables(),
            static fn (TenantTableNode $node): bool => $node->table === 'tenant_access_grants',
        );
        $this->assertInstanceOf(TenantTableNode::class, $node);
        $codec = $this->app->make(TenantArchiveRowCodec::class);
        $accessKeys = $this->app->make(InspectableTenantImporter::class)->insertAccessKeys(
            $node,
            $tenant->getTenantKey(),
            [$codec->export($node, (array) $grantRow)],
        );

        $this->assertSame([$expectedKey], $accessKeys);
    }

    /**
     * Refuse every existing target that is not a resumable import shell.
     */
    #[DataProvider('nonResumableTargetStatuses')]
    public function testPreflightRefusesNonResumableTargets(
        TenantStatus $status,
    ): void {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from(
            "imports/target-{$status->value}",
        );
        $manifest = $this->export($tenant, $path);
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update([
                'status' => $status->value,
                'imported_manifest_hash' => $status
                    === TenantStatus::Provisioning
                        ? null
                        : $manifest->hash(),
            ]);

        $importer = $this->app->make(TenantImporter::class);
        if ($status !== TenantStatus::Provisioning) {
            // A new command for a completed archive must fail, even though a duplicate job can exit.
            $dispatcher = Double::for(BusDispatcher::class)->strict();
            $dispatcher->expects('dispatch')->never();
            config()->set('tenancy.data_operations.lock_store', 'array');
            $config = $this->app->make(Repository::class);
            $locks = new DataOperationLocks($config, $this->app->make(CacheFactory::class));
            // The test's wrapping transaction is not an application transaction.
            $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
            $transactions->expects('getPendingTransactions')->returns(new Collection);
            $action = new ImportTenant(
                $config,
                $transactions,
                $locks,
                $this->app->make(DataOperationPreflight::class),
                $importer,
                $dispatcher,
            );
            $this->assertThrows(
                fn () => $action->handle($path->prefix),
                TenantImportException::class,
                'is already in use by a non-resumable tenant',
            );
            $locks->acquire($manifest->tenantKey, (string) Str::uuid7())->release();
            DB::table('tenants')->where('id', $manifest->tenantKey)->update(['imported_manifest_hash' => str_repeat('a', 32)]);
        }

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('is already in use by a non-resumable tenant');
        $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: (string) Str::uuid7(),
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: new TenantImportCursor,
        );
    }

    /**
     * Provide every non-resumable target status.
     *
     * @return iterable<string, array{TenantStatus}>
     */
    public static function nonResumableTargetStatuses(): iterable
    {
        foreach (TenantStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    /**
     * Refuse non-canonical and destination-reserved archive root slugs.
     */
    #[DataProvider('invalidArchiveRootSlugs')]
    public function testPreflightRefusesInvalidArchiveRootSlugs(
        string $case,
        string $slug,
        string $reason,
    ): void {
        $tenant = $this->createArchivedTenant();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update(['slug' => $slug]);
        $path = TenantArchivePath::from(
            "imports/invalid-slug-{$case}",
        );
        $manifest = $this->export($tenant, $path);
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();

        $failure = null;

        try {
            $this->app->make(TenantImporter::class)->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: (string) Str::uuid7(),
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: new TenantImportCursor,
            );
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        $this->assertInstanceOf(TenantImportException::class, $failure);
        $this->assertStringContainsString("[{$slug}]", $failure->getMessage());
        $this->assertStringContainsString($reason, $failure->getMessage());
        $this->assertNull(Tenant::query()->find($manifest->tenantKey));
    }

    /**
     * Provide invalid archive root slugs.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidArchiveRootSlugs(): iterable
    {
        yield 'empty' => [
            'empty',
            '',
            'it is empty or malformed',
        ];
        yield 'non-canonical' => [
            'non-canonical',
            ' Acme ',
            "it is not in the destination model's canonical form",
        ];
        yield 'destination-reserved' => [
            'destination-reserved',
            'admin',
            'it is reserved in this environment',
        ];
    }

    /**
     * Resume the same shell and carry different-hash discard state.
     */
    public function testPrepareAndDiscardFollowAuthoritativeShellState(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/shell-state');
        $manifest = $this->export($tenant, $path);
        $operationUuid = (string) Str::uuid7();
        $staleHash = str_repeat('a', 32);
        $purger = Double::for(TenantPurger::class)->strict();
        $purger->expects('discardImportShell')
            ->ordered()
            ->with($manifest->tenantKey, $operationUuid, $staleHash, true)
            ->times(2)
            ->returns(
                new PurgeDeliveryResult(false, false, TenantExternalStateCleaner::class),
                new PurgeDeliveryResult(false, true),
            );
        $purger->expects('discardImportShell')
            ->ordered()
            ->with(
                $manifest->tenantKey,
                $operationUuid,
                $staleHash,
                false,
            )
            ->returns(new PurgeDeliveryResult(
                completed: true,
                initialStageCompleted: true,
            ));
        $this->app->instance(TenantPurger::class, $purger);
        $importer = $this->app->make(TenantImporter::class);

        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update([
                'status' => TenantStatus::Provisioning->value,
                'imported_manifest_hash' => $manifest->hash(),
            ]);
        $same = $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: new TenantImportCursor(
                stage: TenantImportStage::Prepare,
            ),
        );

        $this->assertSame(TenantImportStage::Insert, $same->cursor->stage);

        $added = Double::for(TenantArchiveParticipant::class)->strict();
        $added->allows('key')->returns('audit');
        $added->allows('version')->returns(1);
        $this->app->instance('added', $added);
        $this->app->tag('added', TenantArchiveParticipant::TAG);
        $this->assertThrows(
            fn () => $importer->import($manifest->tenantKey, $operationUuid, $manifest->hash(), 'tenancy-export', $path, $same->cursor),
            TenantImportException::class,
            'changed from [] to ["audit"]. Restore the original registrations',
        );

        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update(['imported_manifest_hash' => $staleHash]);
        $different = $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: new TenantImportCursor(
                stage: TenantImportStage::Prepare,
            ),
        );

        $this->assertSame(
            TenantImportStage::Discard,
            $different->cursor->stage,
        );
        $this->assertSame(
            $staleHash,
            $different->cursor->expectedStaleManifestHash,
        );
        $this->assertTrue($different->cursor->discardInitial);

        $this->assertTrue($different->waiting);
        $this->assertSame(TenantExternalStateCleaner::class, $different->blockedBy);

        DB::table('tenants')->where('id', $manifest->tenantKey)->update(['imported_manifest_hash' => $manifest->hash()]);
        $duplicate = $importer->import($manifest->tenantKey, $operationUuid, $manifest->hash(), 'tenancy-export', $path, $different->cursor);
        $this->assertSame(TenantImportStage::Prepare, $duplicate->cursor->stage);
        DB::table('tenants')->where('id', $manifest->tenantKey)->update(['imported_manifest_hash' => $staleHash]);

        $discarded = $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: $different->cursor,
        );

        $this->assertSame(
            TenantImportStage::Discard,
            $discarded->cursor->stage,
        );
        $this->assertFalse($discarded->cursor->discardInitial);
        $this->assertFalse($discarded->waiting);

        $completed = $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: $discarded->cursor,
        );

        $this->assertSame(
            TenantImportStage::Prepare,
            $completed->cursor->stage,
        );
    }

    public function testRetriesTheWholeObjectAfterALaterInsertOrRestoreFails(): void
    {
        config()->set('tenancy.data_operations.chunk_size', 10);
        $this->createOwnedTable('import_tree', static function (Blueprint $table): void {
            $table->uuid('parent_id')->nullable();
            $table->foreign(['tenant_id', 'parent_id'])->references(['tenant_id', 'id'])->on('import_tree');
        });
        $tenant = $this->createArchivedTenant();
        $parent = (string) Str::uuid7();
        DB::table('import_tree')->insert([
            ['tenant_id' => $tenant->getTenantKey(), 'id' => $parent, 'parent_id' => null],
            ['tenant_id' => $tenant->getTenantKey(), 'id' => (string) Str::uuid7(), 'parent_id' => $parent],
            ['tenant_id' => $tenant->getTenantKey(), 'id' => (string) Str::uuid7(), 'parent_id' => $parent],
        ]);
        $path = TenantArchivePath::from('imports/rollback');
        $manifest = $this->export($tenant, $path);
        $this->assertSame(1, $manifest->tableOrFail('import_tree')['object_count']);
        DB::table('import_tree')->delete();
        DB::table('tenant_domains')->where('tenant_id', $tenant->getTenantKey())->delete();
        DB::table('tenants')->where('id', $tenant->getTenantKey())->delete();

        // Each statement fits one row at the destination. Fail after the second write in each stage.
        config()->set(['tenancy.data_operations.chunk_bytes' => 100, 'tenancy.data_operations.chunks_per_delivery' => 2]);
        $failure = new RuntimeException('interrupt object');
        $inserts = $updates = 0;
        DB::listen(static function (QueryExecuted $query) use (&$inserts, &$updates, $failure): void {
            if ((str_starts_with($query->sql, 'insert into "import_tree"') && ++$inserts === 2)
                || (str_starts_with($query->sql, 'update "import_tree"') && ++$updates === 2)) {
                throw $failure;
            }
        });

        $operation = (string) Str::uuid7();
        $importer = $this->app->make(TenantImporter::class);
        $cursor = new TenantImportCursor;
        $failed = [];
        for ($delivery = 0; $delivery < 30; ++$delivery) {
            try {
                $result = $importer->import($manifest->tenantKey, $operation, $manifest->hash(), 'tenancy-export', $path, $cursor);
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
                $failed[] = $cursor->stage;
                $this->assertSame(TenantStatus::Provisioning->value, DB::table('tenants')->where('id', $tenant->getTenantKey())->value('status'));
                $this->assertSame($cursor->stage === TenantImportStage::Insert ? 0 : 3, DB::table('import_tree')->count());
                $this->assertSame(0, DB::table('import_tree')->whereNotNull('parent_id')->count());
                continue;
            }
            if ($result->completed) {
                break;
            }
            $cursor = $result->cursor;
        }

        $this->assertLessThan(30, $delivery);
        $this->assertSame([TenantImportStage::Insert, TenantImportStage::Restore], $failed);
        $this->assertSame(2, DB::table('import_tree')->where('parent_id', $parent)->count());
    }

    public function testBatchesWideInsertsWithoutSplittingCompactCompositeLookups(): void
    {
        $this->createOwnedTable('import_wide', static function (Blueprint $table): void {
            for ($index = 0; $index < 40; ++$index) {
                $table->string("field_{$index}");
            }
        });
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'test',
            new TenantTablePolicy(table: 'import_wide', portableKey: ['tenant_id', 'id']),
        );
        $tenantKey = $this->createArchivedTenant()->getTenantKey();
        $node = array_find($this->app->make(TenantTableGraph::class)->archiveTables(), static fn (TenantTableNode $node): bool => $node->table === 'import_wide');
        $this->assertInstanceOf(TenantTableNode::class, $node);

        $fields = [];
        for ($index = 0; $index < 40; ++$index) {
            $fields["field_{$index}"] = "value_{$index}";
        }
        $rows = [];
        for ($index = 0; $index < 1000; ++$index) {
            $rows[] = ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantKey] + $fields;
        }

        $counts = [];
        DB::listen(static function (QueryExecuted $query) use (&$counts): void {
            if (str_contains($query->sql, '"import_wide"')) {
                $counts[] = count($query->bindings);
            }
        });
        $importer = $this->app->make(InspectableTenantImporter::class);
        $importer->insertRows($node, $tenantKey, $rows);
        $importer->insertRows($node, $tenantKey, $rows);
        $this->assertSame([2001, 32760, 9240, 2001], $counts);
        $this->assertSame(1000, DB::table('import_wide')->count());

        DB::table('import_wide')->where('id', $rows[999]['id'])->update(['field_39' => 'changed']);
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('conflicts with the archive-owned projection');
        $importer->insertRows($node, $tenantKey, $rows);
    }

    public function testReplaysNativeSqliteJsonNumbersWithoutAcceptingAChangedRow(): void
    {
        $this->createOwnedTable('import_amounts', static function (Blueprint $table): void {
            $table->rawColumn('amount', 'json');
        });
        $tenantKey = $this->createArchivedTenant()->getTenantKey();
        $node = array_find($this->app->make(TenantTableGraph::class)->archiveTables(), static fn (TenantTableNode $node): bool => $node->table === 'import_amounts');
        $this->assertInstanceOf(TenantTableNode::class, $node);

        $rows = [
            ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantKey, 'amount' => '0.1000000000000000001'],
            ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantKey, 'amount' => '1.0000000000000002'],
        ];
        $importer = $this->app->make(InspectableTenantImporter::class);
        $importer->insertRows($node, $tenantKey, $rows);
        $importer->insertRows($node, $tenantKey, $rows);
        $this->assertSame(2, DB::table('import_amounts')->count());

        DB::table('import_amounts')->where('id', $rows[1]['id'])->update(['amount' => '1.0000000000000004']);
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('conflicts with the archive-owned projection');
        $importer->insertRows($node, $tenantKey, $rows);
    }

    public function testRoundTripsAndReplaysSqliteBinaryColumnsAsNativeBlobs(): void
    {
        $this->createOwnedTable('import_binary_payloads', static function (Blueprint $table): void {
            $table->binary('payload');
            $table->binary('optional_payload')->nullable();
        });

        $tenant = $this->createArchivedTenant();
        $tenantKey = $tenant->getTenantKey();
        $rawBytes = "\x00\x01\x7f\x80\xff";
        $binaryRowId = (string) Str::uuid7();
        $emptyRowId = (string) Str::uuid7();

        DB::table('import_binary_payloads')->insert([
            [
                'id' => $binaryRowId,
                'tenant_id' => $tenantKey,
                'payload' => new BinaryParameter($rawBytes),
                'optional_payload' => new BinaryParameter("\xff\x00"),
            ],
            [
                'id' => $emptyRowId,
                'tenant_id' => $tenantKey,
                'payload' => new BinaryParameter(''),
                'optional_payload' => null,
            ],
        ]);

        $path = TenantArchivePath::from('imports/sqlite-binary-blobs');
        $manifest = $this->exportTenant($tenant, $path);
        DB::table('import_binary_payloads')->where('tenant_id', $tenantKey)->delete();
        DB::table('tenant_domains')->where('tenant_id', $tenantKey)->delete();
        DB::table('tenants')->where('id', $tenantKey)->delete();

        // importTenant() replays every Insert stage delivery against the newly inserted binary rows.
        $this->assertTrue($this->importTenant($manifest, $path)->completed);

        $binaryRow = DB::table('import_binary_payloads')
            ->selectRaw('id, payload, typeof(payload) as payload_type, optional_payload, typeof(optional_payload) as optional_type')
            ->where('id', $binaryRowId)
            ->first();
        $this->assertNotNull($binaryRow);
        $this->assertSame('blob', $binaryRow->payload_type);
        $this->assertSame($rawBytes, $binaryRow->payload);
        $this->assertSame('blob', $binaryRow->optional_type);
        $this->assertSame("\xff\x00", $binaryRow->optional_payload);

        $emptyRow = DB::table('import_binary_payloads')
            ->selectRaw('id, payload, typeof(payload) as payload_type, optional_payload, typeof(optional_payload) as optional_type')
            ->where('id', $emptyRowId)
            ->first();
        $this->assertNotNull($emptyRow);
        $this->assertSame('blob', $emptyRow->payload_type);
        $this->assertSame('', $emptyRow->payload);
        $this->assertSame('null', $emptyRow->optional_type);
        $this->assertNull($emptyRow->optional_payload);

        $this->assertSame(
            $binaryRowId,
            DB::table('import_binary_payloads')
                ->where('tenant_id', $tenantKey)
                ->where('payload', new BinaryParameter($rawBytes))
                ->value('id'),
        );

        // Mutating one byte before the redelivered insert triggers the binary projection conflict check.
        DB::table('import_binary_payloads')->where('tenant_id', $tenantKey)->delete();
        DB::table('tenant_domains')->where('tenant_id', $tenantKey)->delete();
        DB::table('tenants')->where('id', $tenantKey)->delete();

        $corrupted = false;
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('conflicts with the archive-owned projection');

        $this->importTenant($manifest, $path, static function (TenantImportCursor $cursor) use ($binaryRowId, &$corrupted): void {
            if ($corrupted || $cursor->stage !== TenantImportStage::Insert) {
                return;
            }

            if (DB::table('import_binary_payloads')->where('id', $binaryRowId)->exists()) {
                DB::table('import_binary_payloads')
                    ->where('id', $binaryRowId)
                    ->update(['payload' => new BinaryParameter("\x00\x01\x7f\x80\xfe")]);
                $corrupted = true;
            }
        });
    }

    public function testRetriesCacheInvalidationBeforeActivatingImportedTenant(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/cache-invalidator-retry');
        $manifest = $this->export($tenant, $path);
        DB::table('tenant_domains')->where('tenant_id', $tenant->getTenantKey())->delete();
        DB::table('tenants')->where('id', $tenant->getTenantKey())->delete();

        $attempts = 0;
        $observed = [];
        $failure = new RuntimeException('Cache invalidation failed before activation.');
        $invalidator = new class($attempts, $observed, $failure) implements TenantCacheInvalidator {
            /**
             * @param list<array{tenant: string, status: TenantStatus, txLevel: int}> $observed
             */
            public function __construct(
                public int &$attempts,
                public array &$observed,
                private readonly RuntimeException $failure,
            ) {
            }

            public function invalidateTenantCache(string $tenantKey): void
            {
                ++$this->attempts;
                $tenant = Tenant::query()->findOrFail($tenantKey);
                $this->observed[] = [
                    'tenant' => $tenantKey,
                    'status' => $tenant->status,
                    'txLevel' => DB::transactionLevel(),
                ];

                if ($this->attempts === 1) {
                    throw $this->failure;
                }
            }
        };

        $this->app->instance('test.import_cache_invalidator', $invalidator);
        $this->app->tag(['test.import_cache_invalidator'], TenantCacheInvalidator::TAG);

        $setup = Double::for(TenantImportFinalizer::class)->strict();
        $setup->expects('finalize')->with(Argument::satisfies(static fn (TenantArchiveManifest $archive): bool => $archive->hash() === $manifest->hash()), [])
            ->resolves(function () use (&$attempts): void {
                $this->assertSame(3, $attempts);
            });
        $this->app->instance('test.import-finalizer', $setup);
        $this->app->tag('test.import-finalizer', TenantImportFinalizer::TAG);

        $importer = $this->app->make(TenantImporter::class);
        $operationUuid = (string) Str::uuid7();
        $cursor = new TenantImportCursor;
        $caught = null;

        for ($delivery = 0; $delivery < 100; ++$delivery) {
            try {
                $result = $importer->import(
                    tenantKey: $manifest->tenantKey,
                    operationUuid: $operationUuid,
                    manifestHash: $manifest->hash(),
                    diskName: 'tenancy-export',
                    path: $path,
                    cursor: $cursor,
                );
            } catch (Throwable $throwable) {
                $caught = $throwable;

                break;
            }

            $cursor = $result->cursor;
        }

        $this->assertSame($failure, $caught);
        $this->assertSame(1, $attempts);
        $this->assertSame(TenantImportStage::Finalize, $cursor->stage);
        $this->assertSame(TenantStatus::Provisioning, Tenant::query()->findOrFail($manifest->tenantKey)->status);
        $this->assertSame(TenantStatus::Provisioning, $observed[0]['status']);
        // RefreshDatabase wraps the test in an outer transaction (level 1); finalization did not open a nested one.
        $this->assertSame(DB::transactionLevel(), $observed[0]['txLevel']);

        $veto = true;
        Tenant::updating(static function (Tenant $tenant) use (&$veto): void {
            if ($veto && $tenant->isDirty('import_finalization')) {
                throw new TenancyException('Finalization rejected.');
            }
        });
        $this->assertThrows(
            fn () => $importer->import($manifest->tenantKey, $operationUuid, $manifest->hash(), 'tenancy-export', $path, $cursor),
            TenancyException::class,
            'Finalization rejected.',
        );
        $this->assertNull(Tenant::findOrFail($manifest->tenantKey)->import_finalization);
        $veto = false;

        $result = $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: $cursor,
        );

        $this->assertTrue($result->completed);
        $this->assertSame(3, $attempts);
        $this->assertSame(TenantStatus::Active, Tenant::query()->findOrFail($manifest->tenantKey)->status);

        // Duplicate finalized delivery skips re-invalidating an already-active tenant.
        $duplicate = $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: $cursor,
        );

        $this->assertTrue($duplicate->completed);
        $this->assertSame(3, $attempts);
    }

    public function testRestartedImportFinishesDiscardBeforeRebuildingTheShell(): void
    {
        config([
            'tenancy.redis.purge_connections' => [],
            'cache.stores.tenant' => ['driver' => 'tenant', 'store' => 'array'],
        ]);
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/restarted-discard');
        $manifest = $this->export($tenant, $path);
        config()->set('filesystems.disks.tenant', ['driver' => 'tenant', 'disk' => 'tenancy-export']);
        $sentinel = $tenant->getTenantKey() . '/existing.txt';
        $this->disk()->put($sentinel, 'destination data');
        $oldHash = $manifest->hash();
        DB::table('tenants')->where('id', $tenant->getTenantKey())->update([
            'status' => TenantStatus::Provisioning->value,
            'activated_at' => null,
            'archived_at' => null,
            'purge_eligible_at' => null,
            'imported_manifest_hash' => $oldHash,
        ]);
        $this->app->make(TenantPurger::class)->fenceForDestruction($tenant, (string) Str::uuid7(), false, $oldHash);
        $importer = $this->app->make(TenantImporter::class);
        $this->assertFalse($importer->completedImport($manifest->tenantKey, $oldHash));

        $operation = (string) Str::uuid7();
        $cursor = new TenantImportCursor;
        $stages = [];
        do {
            $stages[] = $cursor->stage;
            $result = $importer->import($manifest->tenantKey, $operation, $manifest->hash(), 'tenancy-export', $path, $cursor);
            $cursor = $result->cursor;
            $this->assertLessThan(100, count($stages));
        } while (! $result->completed);

        $this->assertCount(2, array_keys($stages, TenantImportStage::Prepare, true));
        $this->assertSame('destination data', $this->disk()->get($sentinel));
        $tenant->refresh();
        $this->assertSame(TenantStatus::Active, $tenant->status);
        $this->assertNull($tenant->purge_started_at);
        $this->assertSame($manifest->hash(), $tenant->imported_manifest_hash);
    }

    /**
     * Refuse a manifest replaced after dispatch.
     */
    public function testRefusesManifestReplacementBetweenDeliveries(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/replaced-manifest');
        $manifest = $this->export($tenant, $path);
        $payload = json_decode(
            $manifest->toJson(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $payload['exported_at'] = '2026-07-29T00:00:00.000000Z';
        $this->assertTrue($this->disk()->put(
            $path->manifest(),
            json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ),
        ));

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'manifest.json changed after this import was dispatched',
        );

        $this->app->make(TenantImporter::class)->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: (string) Str::uuid7(),
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: new TenantImportCursor,
        );
    }

    #[TestWith([0, 0, 0], 'undeclared files in the first object')]
    #[TestWith([4, 3, 1], 'excess bytes declared at the tail')]
    public function testImportRejectsInconsistentFileTotalsBeforeApplyingTheObject(int $files, int $bytes, int $committed): void
    {
        $this->configureUploads();
        $tenant = $this->createArchivedTenant();
        $key = $tenant->getTenantKey();
        $path = TenantArchivePath::from('imports/file-totals');
        $this->disk()->put('source', 'x');
        for ($index = 0; $index < 2; ++$index) {
            DB::table('uploads')->insert(['tenant_id' => $key, 'id' => (string) Str::uuid7(), 'row' => 'keep', 'files' => 'source']);
        }
        $payload = json_decode($this->export($tenant, $path)->toJson(), true, flags: JSON_THROW_ON_ERROR);
        foreach ($payload['tables'] as $index => $table) {
            if ($table['name'] === 'uploads') {
                $payload['tables'][$index]['file_count'] = $files;
                $payload['tables'][$index]['file_bytes'] = $bytes;
            }
        }
        $manifest = TenantArchiveManifest::fromJson(json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertTrue($this->disk()->put($path->manifest(), $manifest->toJson()));
        DB::table('uploads')->delete();
        DB::table('tenant_domains')->where('tenant_id', $key)->delete();
        DB::table('tenants')->where('id', $key)->delete();

        $this->assertThrows(fn () => $this->importTenant($manifest, $path), TenantImportException::class, 'does not match its declared file totals');
        $this->assertSame($committed, DB::table('uploads')->count());
        $this->assertCount($committed, $this->disk()->files($key));
    }

    public function testChecksTheDeclaredMaximumAgainstTheFinalHeaderBeforePreparingTheTenant(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/size');
        $payload = json_decode($this->export($tenant, $path)->toJson(), true, flags: JSON_THROW_ON_ERROR);
        foreach ($payload['tables'] as $index => $table) {
            if ($table['name'] === 'tenants') {
                ++$payload['tables'][$index]['largest_row_bytes'];
            }
        }
        $manifest = TenantArchiveManifest::fromJson(json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertTrue($this->disk()->put($path->manifest(), $manifest->toJson()));

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('does not match its declared largest row size');
        $this->app->make(TenantImporter::class)->import(
            $tenant->getTenantKey(),
            (string) Str::uuid7(),
            $manifest->hash(),
            'tenancy-export',
            $path,
            new TenantImportCursor,
        );
    }

    /**
     * Import matching dependencies and report exact destination drift.
     */
    #[DataProvider('dependencyDestinationCases')]
    public function testDependencyPreflightHandlesDestinationState(
        ?string $destinationLabel,
        ?string $expectedException,
        ?string $expectedMessage,
    ): void {
        Schema::create(
            'import_currencies',
            static function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('label');
            },
        );
        $this->createOwnedTable(
            'import_orders',
            static function (Blueprint $table): void {
                $table->uuid('currency_id');
                $table->foreign('currency_id')
                    ->references('id')
                    ->on('import_currencies');
            },
        );
        $this->addGlobalTable('import_currencies');
        config()->set('tenancy.schema.global_references', [[
            'table' => 'import_orders',
            'columns' => ['currency_id'],
            'foreign_table' => 'import_currencies',
            'foreign_columns' => ['id'],
            'compatibility_columns' => ['label'],
        ]]);
        $tenant = $this->createArchivedTenant();
        $currency = (string) Str::uuid7();
        DB::table('import_currencies')->insert([
            'id' => $currency,
            'label' => 'US Dollar',
        ]);
        DB::table('import_orders')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->getTenantKey(),
            'currency_id' => $currency,
        ]);
        $path = TenantArchivePath::from(
            'imports/dependency-'
                . ($destinationLabel ?? 'missing'),
        );
        $manifest = $this->export($tenant, $path);

        DB::table('import_orders')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();

        if ($destinationLabel === null) {
            DB::table('import_currencies')
                ->where('id', $currency)
                ->delete();
        } else {
            DB::table('import_currencies')
                ->where('id', $currency)
                ->update(['label' => $destinationLabel]);
        }

        // The replica has the table but has not received the global dependency yet.
        $connection = DB::connection();
        $replica = new PDO('sqlite::memory:');
        $replica->exec('create table ' . $connection->getQueryGrammar()->wrapTable('import_currencies') . ' (id text, label text)');
        $split = (new SQLiteConnection($connection->getPdo(), tablePrefix: $connection->getTablePrefix()))->setReadPdo($replica);
        $preflight = $this->app->make(InspectableTenantImporter::class)->useConnection($split);
        $importer = $this->app->make(TenantImporter::class);
        $cursor = new TenantImportCursor;
        $operationUuid = (string) Str::uuid7();
        $failure = null;
        $completed = false;

        for ($delivery = 0; $delivery < 100; ++$delivery) {
            try {
                $worker = $cursor->stage === TenantImportStage::Preflight ? $preflight : $importer;
                $result = $worker->import(
                    tenantKey: $manifest->tenantKey,
                    operationUuid: $operationUuid,
                    manifestHash: $manifest->hash(),
                    diskName: 'tenancy-export',
                    path: $path,
                    cursor: $cursor,
                );
            } catch (Throwable $throwable) {
                $failure = $throwable;

                break;
            }

            $cursor = $result->cursor;

            if ($result->completed) {
                $completed = true;

                break;
            }
        }

        if ($expectedException === null) {
            $this->assertNull($failure);
            $this->assertTrue($completed);
            $this->assertSame(
                TenantStatus::Active,
                Tenant::query()
                    ->findOrFail($manifest->tenantKey)
                    ->getTenantStatus(),
            );
            $this->assertSame(
                1,
                DB::table('import_orders')
                    ->where('tenant_id', $manifest->tenantKey)
                    ->count(),
            );

            return;
        }

        $this->assertFalse($completed);
        $this->assertInstanceOf($expectedException, $failure);
        $this->assertStringContainsString(
            $expectedMessage,
            $failure->getMessage(),
        );
        $this->assertNull(
            Tenant::query()->find($manifest->tenantKey),
        );
    }

    /**
     * Provide global-dependency destination states.
     *
     * @return iterable<string, array{
     *     null|string,
     *     null|class-string<Throwable>,
     *     null|string
     * }>
     */
    public static function dependencyDestinationCases(): iterable
    {
        yield 'matching target' => [
            'US Dollar',
            null,
            null,
        ];
        yield 'missing target' => [
            null,
            TenantDataOperationException::class,
            'references missing target',
        ];
        yield 'incompatible target' => [
            'Euro',
            TenantImportException::class,
            'has incompatible values',
        ];
    }

    /**
     * Translate only a conflicting root slug during shell creation.
     */
    public function testShellCreationDiagnosesOnlySlugConflicts(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/slug-conflict');
        $manifest = $this->export($tenant, $path);
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();

        $this->app->make(CreateTenant::class)->handle([
            'name' => 'Other',
            'slug' => $tenant->slug,
        ]);
        $failure = null;

        try {
            $this->app->make(TenantImporter::class)->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: (string) Str::uuid7(),
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: new TenantImportCursor(
                    stage: TenantImportStage::Prepare,
                ),
            );
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        $this->assertInstanceOf(TenantImportException::class, $failure);
        $this->assertStringContainsString(
            "Tenant slug [{$tenant->slug}] is already in use",
            $failure->getMessage(),
        );
    }

    /**
     * Recognize both column- and index-based slug diagnostics.
     *
     * @param list<string> $columns
     */
    #[DataProvider('slugConstraintMetadata')]
    public function testRecognizesSlugConstraintMetadata(
        array $columns,
        ?string $index,
        bool $expected,
    ): void {
        $exception = new UniqueConstraintViolationException(
            'mysql',
            'insert into tenants',
            [],
            new RuntimeException('Duplicate entry.'),
        );
        $exception->setColumns($columns)->setIndex($index);

        $this->assertSame(
            $expected,
            $this->app
                ->make(InspectableTenantImporter::class)
                ->isSlugConflict($exception),
        );
    }

    /**
     * Provide driver-shaped unique-constraint metadata.
     *
     * @return iterable<string, array{list<string>, null|string, bool}>
     */
    public static function slugConstraintMetadata(): iterable
    {
        yield 'column metadata' => [['slug'], null, true];
        yield 'default index metadata' => [
            [],
            'tenants_slug_unique',
            true,
        ];
        yield 'foreign index metadata' => [
            [],
            'tenants_name_unique',
            false,
        ];
    }

    /**
     * Initialize the lazy schema grammar before deriving the slug index.
     */
    public function testInitializesSchemaGrammarForSlugIndexMetadata(): void
    {
        $connection = new SQLiteConnection(
            new PDO('sqlite::memory:'),
            ':memory:',
        );
        $this->assertNull($connection->getSchemaGrammar());
        $exception = new UniqueConstraintViolationException(
            'sqlite',
            'insert into tenants',
            [],
            new RuntimeException('Duplicate entry.'),
        );
        $exception->setIndex('tenants_slug_unique');
        $importer = $this->app
            ->make(InspectableTenantImporter::class)
            ->useConnection($connection);

        $this->assertTrue($importer->isSlugConflict($exception));
        $this->assertNotNull($connection->getSchemaGrammar());
    }

    /**
     * Refuse writes if the prepared root disappears, even on an empty restore.
     */
    public function testInsertAndRestoreRefuseADisappearedImportShell(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/disappeared-shell');
        $manifest = $this->export($tenant, $path);
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();
        $importer = $this->app->make(TenantImporter::class);
        $operationUuid = (string) Str::uuid7();
        $prepared = $importer->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: $operationUuid,
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: new TenantImportCursor(
                stage: TenantImportStage::Prepare,
            ),
        );
        $this->assertSame(
            TenantImportStage::Insert,
            $prepared->cursor->stage,
        );
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();

        foreach ([$prepared->cursor, new TenantImportCursor(stage: TenantImportStage::Restore)] as $cursor) {
            $this->assertThrows(
                fn () => $importer->import($manifest->tenantKey, $operationUuid, $manifest->hash(), 'tenancy-export', $path, $cursor),
                TenantImportException::class,
                'no longer matches the lifecycle state or manifest provenance',
            );
        }
    }

    /**
     * Finalize only the authoritative shell or its completed redelivery.
     */
    #[DataProvider('finalizationShellStates')]
    public function testFinalizeHandlesAuthoritativeShellState(
        ?TenantStatus $status,
        bool $sameHash,
        bool $completed,
    ): void {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from(
            'imports/finalize-'
                . ($status?->value ?? 'absent'),
        );
        $manifest = $this->export($tenant, $path);

        if ($status === null) {
            DB::table('tenant_domains')
                ->where('tenant_id', $tenant->getTenantKey())
                ->delete();
            DB::table('tenants')
                ->where('id', $tenant->getTenantKey())
                ->delete();
        } else {
            DB::table('tenants')
                ->where('id', $tenant->getTenantKey())
                ->update([
                    'status' => $status->value,
                    'archived_at' => null,
                    'purge_eligible_at' => null,
                    'imported_manifest_hash' => $sameHash
                        ? $manifest->hash()
                        : str_repeat('a', 32),
                ]);
        }

        if ($completed) {
            $imported = 0;
            $this->app->make(Dispatcher::class)->listen(
                TenantImported::class,
                static function () use (&$imported): void {
                    ++$imported;
                },
            );
            $result = $this->app->make(TenantImporter::class)->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: (string) Str::uuid7(),
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: new TenantImportCursor(
                    stage: TenantImportStage::Finalize,
                ),
            );

            $this->assertTrue($result->completed);
            $this->assertSame(0, $imported);

            return;
        }

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'no longer matches the lifecycle state or manifest provenance',
        );

        $this->app->make(TenantImporter::class)->import(
            tenantKey: $manifest->tenantKey,
            operationUuid: (string) Str::uuid7(),
            manifestHash: $manifest->hash(),
            diskName: 'tenancy-export',
            path: $path,
            cursor: new TenantImportCursor(
                stage: TenantImportStage::Finalize,
            ),
        );
    }

    /**
     * Provide import-shell finalization states.
     *
     * @return iterable<string, array{null|TenantStatus, bool, bool}>
     */
    public static function finalizationShellStates(): iterable
    {
        yield 'absent root' => [null, false, false];
        yield 'completed redelivery' => [
            TenantStatus::Active,
            true,
            true,
        ];
        yield 'non-provisioning root with different hash' => [
            TenantStatus::Active,
            false,
            false,
        ];
        yield 'different manifest hash' => [
            TenantStatus::Provisioning,
            false,
            false,
        ];
    }

    #[WithConfig('database.connections.testing.foreign_key_constraints', true)]
    public function testRestoreReliesOnEnforcedForeignKeys(): void
    {
        $this->checkDeferredTargets(true);
    }

    #[WithConfig('database.connections.testing.foreign_key_constraints', false)]
    public function testDeferredTargetsMustResolveInsideTheImportTenant(): void
    {
        $this->checkDeferredTargets(false);
    }

    /**
     * Restore a self-reference shared with both a global FK and a wider owned FK.
     */
    private function checkDeferredTargets(bool $enforced): void
    {
        config()->set('tenancy.data_operations.chunk_size', 10);
        Schema::create('node_catalog', static fn (Blueprint $table) => $table->uuid('id')->primary());
        $this->addGlobalTable('node_catalog');
        config()->set('tenancy.schema.global_references', [[
            'table' => 'import_nodes', 'columns' => ['parent_id'],
            'foreign_table' => 'node_catalog', 'foreign_columns' => ['id'],
        ]]);
        $this->createOwnedTable('import_groups', static function (Blueprint $table): void {
            $table->uuid('group_id');
            $table->unique(['tenant_id', 'id', 'group_id']);
        });
        $this->createOwnedTable(
            'import_nodes',
            static function (Blueprint $table): void {
                $table->uuid('parent_id')->nullable();
                $table->uuid('group_id')->nullable();
                $table->foreign('parent_id')->references('id')->on('node_catalog');
                $table->foreign(['tenant_id', 'parent_id', 'group_id'])
                    ->references(['tenant_id', 'id', 'group_id'])->on('import_groups');
                $table->foreign(['tenant_id', 'parent_id'])
                    ->references(['tenant_id', 'id'])
                    ->on('import_nodes');
            },
        );
        $tenant = $this->createArchivedTenant();
        $otherTenant = $this->createArchivedTenant();
        $tenantKey = $tenant->getTenantKey();
        $parent = (string) Str::uuid7();
        $group = (string) Str::uuid7();
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();
        DB::table('node_catalog')->insert(['id' => $parent]);
        DB::table('import_groups')->insert(['tenant_id' => $tenantKey, 'id' => $parent, 'group_id' => $group]);
        DB::table('import_nodes')->insert([
            ['tenant_id' => $tenantKey, 'id' => $parent, 'parent_id' => null, 'group_id' => null],
            ['tenant_id' => $tenantKey, 'id' => $first, 'parent_id' => $parent, 'group_id' => null],
            ['tenant_id' => $tenantKey, 'id' => $second, 'parent_id' => $parent, 'group_id' => $group],
        ]);
        $path = TenantArchivePath::from('imports/deferred');
        $manifest = $this->export($tenant, $path);
        DB::table('import_nodes')->where('tenant_id', $tenantKey)->update(['parent_id' => null]);
        DB::table('tenants')->where('id', $tenantKey)->update([
            'status' => TenantStatus::Provisioning->value,
            'imported_manifest_hash' => $manifest->hash(),
        ]);

        $importer = $this->app->make(TenantImporter::class);
        $operation = (string) Str::uuid7();
        $restore = static fn () => $importer->import(
            $tenantKey,
            $operation,
            $manifest->hash(),
            'tenancy-export',
            $path,
            new TenantImportCursor(stage: TenantImportStage::Restore),
        );

        foreach (['import_groups', 'import_nodes'] as $target) {
            DB::table($target)->where('id', $parent)->update(['tenant_id' => $otherTenant->getTenantKey()]);
            $this->assertThrows(
                $restore,
                $enforced ? QueryException::class : TenantImportException::class,
                $enforced ? 'FOREIGN KEY constraint failed' : 'does not resolve inside the imported tenant',
            );
            $this->assertSame(0, DB::table('import_nodes')->whereNotNull('parent_id')->count());
            DB::table($target)->where('id', $parent)->update(['tenant_id' => $tenantKey]);
        }

        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "import_nodes"')) {
                ++$reads;
            }
        });

        $restore();
        $this->assertSame($enforced ? 0 : 2, $reads);
        $this->assertSame(2, DB::table('import_nodes')->where('parent_id', $parent)->count());
    }

    public function testTransformersCannotMoveRowsBetweenTenantsEvenWhenOnlyTheIdIsPortable(): void
    {
        $this->createOwnedTable('import_records');
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'tests',
            new TenantTablePolicy(table: 'import_records', transformer: TenantTableTransformer::class),
        );
        $tenant = $this->createArchivedTenant();
        $row = ['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->getTenantKey()];
        $changed = ['tenant_id' => $this->createArchivedTenant()->getTenantKey()] + $row;
        $transformer = Double::for(TenantTableTransformer::class)->strict();
        $transformer->allows('version')->returns('1');
        $transformer->expects('export')->returns($changed);
        $transformer->expects('import')->returns($changed);
        $this->app->instance(TenantTableTransformer::class, $transformer);
        DB::table('import_records')->insert($row);
        $this->assertThrows(
            fn () => $this->export($tenant, TenantArchivePath::from('exports/invalid-owner')),
            MisconfigurationException::class,
            'must preserve tenant_id during export',
        );
        DB::table('import_records')->delete();
        $node = array_find($this->app->make(TenantTableGraph::class)->archiveTables(), static fn (TenantTableNode $node): bool => $node->table === 'import_records');
        $this->assertInstanceOf(TenantTableNode::class, $node);
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must preserve tenant_id during import');
        $this->app->make(InspectableTenantImporter::class)->insertRows($node, $tenant->getTenantKey(), [$row]);
    }

    /**
     * Refuse archive rows owned by another tenant before inserting any rows.
     */
    public function testRefusesArchiveRowsOwnedByAnotherTenant(): void
    {
        $this->createOwnedTable('import_records', static function (Blueprint $table): void {
            $table->string('label');
        });

        $tenant = $this->createArchivedTenant();
        $otherTenant = $this->createArchivedTenant();
        $recordsNode = collect($this->app->make(TenantTableGraph::class)->archiveTables())
            ->first(static fn (TenantTableNode $node): bool => $node->table === 'import_records');
        $this->assertInstanceOf(TenantTableNode::class, $recordsNode);

        $importer = $this->app->make(InspectableTenantImporter::class);

        $this->assertThrows(
            static fn (): array => $importer->insertRows($recordsNode, $tenant->getTenantKey(), [
                [
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $tenant->getTenantKey(),
                    'label' => 'Own row',
                ],
                [
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $otherTenant->getTenantKey(),
                    'label' => 'Foreign row',
                ],
            ]),
            TenantImportException::class,
            'table [import_records] contains a row owned by another tenant',
        );
        $this->assertSame(0, DB::table('import_records')->count());
    }

    /**
     * Apply the pre- and post-boundary event failure contracts.
     */
    public function testAppliesImportBoundaryEventFailureContracts(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('imports/events');
        $manifest = $this->export($tenant, $path);
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();

        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $this->app->instance(ExceptionHandler::class, $exceptions);
        $events = $this->app->make(Dispatcher::class);
        $preBoundaryFailure = new RuntimeException(
            'Import pre-boundary listener failed.',
        );
        $events->listen(
            TenantImporting::class,
            static fn () => throw $preBoundaryFailure,
        );
        $importer = $this->app->make(TenantImporter::class);
        $operationUuid = (string) Str::uuid7();
        $cursor = new TenantImportCursor;
        $failure = null;

        for ($delivery = 0; $delivery < 100; ++$delivery) {
            try {
                $result = $importer->import(
                    tenantKey: $manifest->tenantKey,
                    operationUuid: $operationUuid,
                    manifestHash: $manifest->hash(),
                    diskName: 'tenancy-export',
                    path: $path,
                    cursor: $cursor,
                );
            } catch (Throwable $throwable) {
                $failure = $throwable;

                break;
            }

            $cursor = $result->cursor;
        }

        $this->assertSame($preBoundaryFailure, $failure);
        $this->assertNull(
            Tenant::query()->find($manifest->tenantKey),
        );

        $events->forget(TenantImporting::class);
        $importing = 0;
        $imported = 0;
        $postBoundaryFailure = new RuntimeException(
            'Import post-boundary listener failed.',
        );
        $exceptions->expects('report')->with(Argument::same($postBoundaryFailure));
        $events->listen(
            TenantImporting::class,
            static function () use (&$importing): void {
                ++$importing;
            },
        );
        $events->listen(
            TenantImported::class,
            static function () use (
                &$imported,
                $postBoundaryFailure,
            ): void {
                ++$imported;

                throw $postBoundaryFailure;
            },
        );

        do {
            $result = $importer->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: $cursor,
            );
            $cursor = $result->cursor;
            $this->assertLessThan(100, ++$delivery);
        } while (! $result->completed);

        $this->assertSame(1, $importing);
        $this->assertSame(1, $imported);
        $this->assertSame(
            TenantStatus::Active,
            Tenant::query()
                ->findOrFail($manifest->tenantKey)
                ->getTenantStatus(),
        );
    }

    /**
     * Publish one complete archive.
     *
     * @param null|Closure(): void $betweenDeliveries
     */
    private function export(
        Tenant $tenant,
        TenantArchivePath $path,
        ?Closure $betweenDeliveries = null,
        ?string $operationUuid = null,
    ): TenantArchiveManifest {
        $operationUuid ??= (string) Str::uuid7();
        $asOf = CarbonImmutable::now();
        $candidate = null;
        $deliveries = 0;

        do {
            $result = $this->app->make(TenantExporter::class)->export(
                tenantKey: $tenant->getTenantKey(),
                operationUuid: $operationUuid,
                diskName: 'tenancy-export',
                path: $path,
                asOf: $asOf,
                candidate: $candidate,
                initial: $deliveries === 0,
            );
            $candidate = $result->manifest;
            if (! $result->completed) {
                $betweenDeliveries?->__invoke();
            }
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertNotNull($result->manifest);

        return $result->manifest;
    }

    /**
     * Create one archived tenant fixture.
     */
    private function createArchivedTenant(): Tenant
    {
        /** @var Tenant $tenant */
        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => strtolower((string) Str::uuid7()),
        ]);
        $now = CarbonImmutable::now('UTC');
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update([
                'status' => TenantStatus::Archived->value,
                'archived_at' => $now,
                'purge_eligible_at' => $now->addDay(),
            ]);

        return Tenant::query()->findOrFail($tenant->getTenantKey());
    }

    /**
     * Create one tenant-owned importer fixture table.
     */
    private function createOwnedTable(
        string $name,
        ?Closure $callback = null,
    ): void {
        Schema::create(
            $name,
            function (Blueprint $table) use ($callback): void {
                $table->uuid('id')->primary();
                $table->tenantUuid();
                $table->unique(['tenant_id', 'id']);
                $callback?->__invoke($table);
            },
        );
    }

    /**
     * Add one fixture table to the global schema classification.
     */
    private function addGlobalTable(string $table): void
    {
        $tables = config()->array(
            'tenancy.schema.global_tables',
        );
        $tables[] = $table;
        config()->set(
            'tenancy.schema.global_tables',
            array_values(array_unique($tables)),
        );
    }

    /**
     * Return the configured export disk.
     */
    private function disk(): FilesystemAdapter
    {
        return $this->app->make(FilesystemManager::class)
            ->disk('tenancy-export');
    }
}

class RetainingImportTransformer implements ConstrainsTenantExport, UsesTenantExportOperation
{
    private string $operationUuid;

    /**
     * Tie the retention filter to this export.
     */
    public function forExport(string $operationUuid): static
    {
        $copy = clone $this;
        $copy->operationUuid = $operationUuid;

        return $copy;
    }

    /**
     * Return the archive projection version.
     */
    public function version(): string
    {
        return '1';
    }

    /**
     * Leave out the rows the source no longer keeps.
     */
    public function exportable(Builder $query, CarbonImmutable $asOf): Builder
    {
        return $query->where('expires_at', '>', $asOf)->orWhere('export_id', $this->operationUuid);
    }

    /**
     * Export a row unchanged.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function export(array $row): array
    {
        return $row;
    }

    /**
     * Skip the rows the destination does not keep.
     *
     * @param array<string, mixed> $row
     * @return null|array<string, mixed>
     */
    public function import(array $row): ?array
    {
        return $row['state'] === 'stale' ? null : $row;
    }

    /**
     * Return no destination-owned fields.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public function destinationOwnedFields(array $row): array
    {
        return [];
    }

    /**
     * Accept every destination row.
     *
     * @param array<string, mixed> $archiveRow
     * @param array<string, mixed> $destinationRow
     */
    public function ensureDestinationStateIsValid(array $archiveRow, array $destinationRow): void
    {
    }
}

class CountingTenantArchiveObjectReader extends TenantArchiveObjectReader
{
    public int $headerReads = 0;

    public int $objectReads = 0;

    /**
     * Read and count one complete archive object.
     */
    public function read(
        FilesystemContract $disk,
        string $path,
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
        Closure $callback,
        ?TenantArchiveObjectHeader $previous = null,
    ): mixed {
        ++$this->objectReads;

        return parent::read(
            $disk,
            $path,
            $object,
            $operationUuid,
            $groupIdentity,
            $callback,
            $previous,
        );
    }

    /**
     * Read and count one archive-object header.
     */
    public function readHeader(
        FilesystemContract $disk,
        string $path,
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
    ): TenantArchiveObjectHeader {
        ++$this->headerReads;

        return parent::readHeader(
            $disk,
            $path,
            $object,
            $operationUuid,
            $groupIdentity,
        );
    }
}

class InspectableTenantImporter extends TenantImporter
{
    private ?Connection $connectionOverride = null;

    /**
     * Use one explicit connection for test inspection.
     */
    public function useConnection(
        Connection $connection,
    ): static {
        $this->connectionOverride = $connection;

        return $this;
    }

    /**
     * Determine whether constraint metadata identifies the root slug.
     */
    public function isSlugConflict(
        UniqueConstraintViolationException $exception,
    ): bool {
        return parent::isSlugConflict($exception);
    }

    /**
     * Insert or verify archive rows through the production importer.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string> the cache keys to forget
     */
    public function insertRows(
        TenantTableNode $node,
        string $tenantKey,
        array $rows,
    ): array {
        return $this->insertObject($node, $tenantKey, $rows, new TenantArchiveStatementLimits)[0];
    }

    /**
     * Insert or verify archive rows and return the access-cache keys to forget.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    public function insertAccessKeys(
        TenantTableNode $node,
        string $tenantKey,
        array $rows,
    ): array {
        return $this->insertObject($node, $tenantKey, $rows, new TenantArchiveStatementLimits)[1];
    }

    /**
     * Return the explicit test connection when one is configured.
     */
    protected function connection(): Connection
    {
        return $this->connectionOverride ?? parent::connection();
    }
}

class ImportGrantSubject extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'import_grant_subjects';

    /** @var list<string> */
    protected array $fillable = ['name'];
}
