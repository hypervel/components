<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Contracts\ArchivesTenantFiles;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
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
use Hypervel\Tenancy\Database\Export\ExportDeliveryResult;
use Hypervel\Tenancy\Database\Export\TenantArchivePublisher;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantExported;
use Hypervel\Tenancy\Events\TenantExporting;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantPurgeRecord;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\Flysystem\DirectoryListing;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_column;
use function array_push;
use function array_unique;
use function array_values;
use function iterator_to_array;
use function rtrim;
use function sort;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

#[WithConfig('database.default', 'testing')]
class TenantExporterTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    private string $tempDir;

    private CarbonImmutable $asOf;

    public function testExportChecksTheCurrentRootForAnInterruptedPurge(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('exports/interrupted');
        TenantPurgeRecord::create([
            'target_tenant_id' => $tenant->getTenantKey(),
            'table_stats' => [],
            'cleaner_progress' => [],
        ]);
        $this->exporter()->preflightExport($tenant->getTenantKey(), 'tenancy-export', $path);

        DB::table('tenants')->where('id', $tenant->getTenantKey())->update(['purge_eligible_at' => now()]);
        $this->app->make(TenantPurger::class)->fenceForDestruction($tenant, (string) Str::uuid7(), true);

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage('cannot be exported after its purge has started');
        $this->exporter()->preflightExport($tenant->getTenantKey(), 'tenancy-export', $path);
    }

    /**
     * Configure bounded local export deliveries.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $this->asOf = CarbonImmutable::parse('2026-07-27 12:34:56.123456', 'America/New_York');

        $this->tempDir = ParallelTesting::tempDir(
            'TenantExporter',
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
        ]);
    }

    /**
     * Remove exporter fixture files.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testResumesAtTheLastWrittenKeyWhenAProjectionExhaustsTheByteBudget(): void
    {
        config()->set([
            'tenancy.data_operations.chunk_size' => 10,
            'tenancy.data_operations.chunk_bytes' => 256,
            'tenancy.data_operations.chunks_per_delivery' => 4,
        ]);
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'tests',
            new TenantTablePolicy(table: 'export_nodes', transformer: TenantTableTransformer::class),
        );
        $transformer = Double::for(TenantTableTransformer::class)->strict();
        $transformer->allows('version')->returns('1');
        $transformer->allows('export')->resolves(static fn (array $row): array => $row + ['body' => str_repeat('€', 400)]);
        $this->app->instance(TenantTableTransformer::class, $transformer);
        $tenant = $this->tenantWithExportRows(3);
        $operation = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/projection');
        $group = TenantArchiveGroup::table('export_nodes');
        $first = TenantArchiveObject::create($group, 1);
        $second = TenantArchiveObject::create($group, 2);
        $this->exporter()->export($tenant->getTenantKey(), $operation, 'tenancy-export', $path, $this->asOf, initial: true);
        $this->assertFalse($this->disk()->exists($path->temporaryObject($operation, $second->path)));
        $this->corruptBody($this->disk(), $path->temporaryObject($operation, $first->path));

        $candidate = $this->produceCandidate($tenant, $operation, $path);
        $rows = $this->temporaryObjectRows($candidate, $path, $group, 3);
        $this->assertSame(DB::table('export_nodes')->orderBy('id')->pluck('id')->all(), array_column($rows, 'id'));
        $this->assertSame(1272, $candidate->tableOrFail('export_nodes')['largest_row_bytes']);

        // Two decoded rows fit in this delivery, but the first encoded copy crosses the limit.
        config()->set('tenancy.data_operations.chunk_bytes', 640);
        $this->exporter()->export($tenant->getTenantKey(), $operation, 'tenancy-export', $path, $this->asOf, $candidate);
        $this->assertTrue($this->disk()->exists($path->finalObject($first->path)));
        $this->assertFalse($this->disk()->exists($path->finalObject($second->path)));
        $this->assertSame($candidate->hash(), $this->completeExport($tenant, $operation, $path, $candidate)->hash());
    }

    public function testRepairsOnlyTheLastFileObjectAndPublishesWithoutListingAttachments(): void
    {
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'tests',
            new TenantTablePolicy(table: 'export_nodes', transformer: ArchivesTenantFiles::class),
        );
        $transformer = Double::for(ArchivesTenantFiles::class)->strict();
        $transformer->allows('version')->returns('1');
        $transformer->allows('export')->resolves(static fn (array $row): array => $row);
        $transformer->allows('files')->resolves(static fn (array $row): array => [
            new TenantArchiveFile('body', 'tenancy-export', $row['id']),
        ]);
        $this->app->instance(ArchivesTenantFiles::class, $transformer);
        $tenant = $this->tenantWithExportRows(2);
        [$first, $last] = DB::table('export_nodes')->orderBy('id')->pluck('id')->all();
        $operation = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/files');
        $group = TenantArchiveGroup::table('export_nodes');
        $disk = $this->disk();
        $disk->put($first, 'first');
        $disk->put($last, 'last');
        $this->produceCandidate($tenant, $operation, $path);

        $this->assertTrue($disk->delete($first));
        $disk->put($last, 'replacement');
        $this->corruptBody($disk, $path->temporaryObject($operation, TenantArchiveObject::create($group, 2)->path));
        $candidate = $this->produceCandidate($tenant, $operation, $path);

        $driver = Double::for($disk->getDriver())->passthru();
        $disk->put($path->finalObject(TenantArchivePath::dataset($operation, 'unused', 1)), 'abandoned');
        $driver->expects('listContents')->times(minimum: 1)->resolves(function (string $location, bool $deep) use ($disk, $path): DirectoryListing {
            $this->assertNotSame($path->prefix, rtrim($location, '/'));
            $this->assertFalse(str_starts_with($location, "{$path->prefix}/files"));
            $this->assertFalse(str_starts_with($location, "{$path->prefix}/datasets"));

            return $disk->getDriver()->listContents($location, $deep);
        });
        $this->app->make(FilesystemManager::class)->set('tenancy-export', new FilesystemAdapter($driver->instance(), $disk->getAdapter()));
        $table = $this->completeExport($tenant, $operation, $path, $candidate)->tableOrFail('export_nodes');
        $this->assertSame(2, $table['file_count']);
        $this->assertSame(strlen('first') + strlen('replacement'), $table['file_bytes']);
        $this->assertSame('first', $disk->get($path->file($operation, $group, ['id' => $first], 'body')));
        $this->assertSame('replacement', $disk->get($path->file($operation, $group, ['id' => $last], 'body')));
    }

    public function testRejectsLossyDatasetMetadataAtCompletion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TenantArchiveResult::complete(['through' => 1.0]);
    }

    public function testDatasetResumesAfterTheLastVerifiedPayloadAndRepairsItsTail(): void
    {
        config()->set(['tenancy.data_operations.chunks_per_delivery' => 2, 'tenancy.data_operations.chunk_bytes' => 50]);
        $tenant = $this->createArchivedTenant();
        $operation = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/history');
        $group = TenantArchiveGroup::participant('a/b');
        $this->assertSame('participants/p-a%2Fb', $group);
        $disk = $this->disk();
        $disk->put('bundle', 'retained');
        $attempts = 0;
        $cancelled = new CanceledException('Interrupted range');
        $participant = Double::for(TenantArchiveParticipant::class)->strict();
        $participant->allows('key')->returns('a/b');
        $participant->allows('version')->returns(2);
        $participant->allows('export')->resolves(function (Tenant $source, string $uuid, ?array $cursor, Closure $write) use ($tenant, $operation, $cancelled, &$attempts): TenantArchiveResult {
            $this->assertSame($operation, $uuid);
            $this->assertSame($tenant->id, $source->id);
            $this->assertSame($tenant->id, $this->app->make(TenancyManager::class)->tenantKey());
            if ($cursor === null) {
                $chunk = TenantArchiveDatasetChunk::file(['id' => 1], ['id' => 1], new TenantArchiveFile('audit', 'tenancy-export', 'bundle'));
            } elseif ($cursor === ['id' => 1]) {
                $bytes = static function () use (&$attempts, $cancelled): iterable {
                    yield 'new';
                    if (++$attempts === 1) {
                        throw $cancelled;
                    }
                    yield '!';
                };
                $chunk = TenantArchiveDatasetChunk::stream(['id' => 2], ['id' => 2], $bytes());
            } else {
                $this->assertSame(['id' => 2], $cursor);

                return TenantArchiveResult::complete(['through' => 2]);
            }
            $this->assertFalse($write($chunk));
            $this->assertThrows(fn () => $write($chunk), LogicException::class, 'no longer available');

            return TenantArchiveResult::incomplete();
        });
        $this->app->instance('audit', $participant);
        $this->app->tag('audit', TenantArchiveParticipant::TAG);
        $this->assertThrows(fn () => $this->produceCandidate($tenant, $operation, $path), static fn (CanceledException $failure): bool => $failure === $cancelled);
        $second = $path->finalObject(TenantArchivePath::dataset($operation, 'a/b', 2));
        $this->assertSame("exports/history/datasets/{$operation}/p-a%2Fb/0000000000000000002", $second);
        $this->assertFalse($disk->exists($second));
        $this->assertTrue($disk->delete('bundle'));
        $candidate = $this->produceCandidate($tenant, $operation, $path);
        $this->assertSame('new!', $disk->get($second));
        $this->assertTrue($disk->delete($second));
        $this->corruptBody($disk, $path->temporaryObject($operation, TenantArchiveObject::create($group, 2)->path));
        $repaired = $this->produceCandidate($tenant, $operation, $path);
        $this->assertSame($candidate->hash(), $repaired->hash());
        $published = $this->completeExport($tenant, $operation, $path, $repaired);
        $this->assertSame('new!', $disk->get($second));
        $this->assertSame([
            'key' => 'a/b', 'version' => 2, 'metadata' => ['through' => 2],
            'object_count' => 2, 'file_bytes' => 12, 'largest_file_bytes' => 8,
        ], $published->participantOrFail('a/b'));
    }

    public function testPinsDatasetDeclarationsUntilPublicationAndProtectsForeignFinalObjects(): void
    {
        $tenant = $this->createArchivedTenant();
        $path = TenantArchivePath::from('a:pinned');
        $operation = (string) Str::uuid7();
        $version = 1;
        $participant = Double::for(TenantArchiveParticipant::class)->strict();
        $participant->allows('key')->returns('audit');
        $participant->allows('version')->resolves(static function () use (&$version): int {
            return $version;
        });
        $participant->allows('export')->resolves(function (Tenant $tenant, string $uuid, ?array $cursor, Closure $write): TenantArchiveResult {
            if ($cursor === null) {
                $write(TenantArchiveDatasetChunk::stream(['id' => 1], [], []));

                return TenantArchiveResult::incomplete();
            }

            $this->assertThrows(fn () => $write(TenantArchiveDatasetChunk::stream($cursor, [], [])), MisconfigurationException::class, 'advance its cursor');

            return TenantArchiveResult::complete();
        });
        $this->app->instance('audit', $participant);
        $this->app->tag('audit', TenantArchiveParticipant::TAG);
        $exporter = $this->exporter();
        $deliver = fn (?TenantArchiveManifest $candidate = null) => $exporter->export(
            $tenant->id,
            $operation,
            'tenancy-export',
            $path,
            $this->asOf,
            $candidate,
            expectedParticipants: $candidate ? null : [['key' => 'audit', 'version' => 1]],
        );
        $deliver();
        $deliver();
        $object = TenantArchiveObject::create(TenantArchiveGroup::participant('audit'), 1);
        $temporary = $path->temporaryObject($operation, $object->path);
        $disk = $this->disk();
        $this->assertTrue($disk->exists($temporary));
        $other = Double::for(TenantArchiveParticipant::class)->strict();
        $other->allows('key')->returns('other');
        $other->allows('version')->returns(1);
        $this->app->instance('audit', $other);
        $this->assertThrows($deliver, TenantDataOperationException::class, 'changed during export');
        $this->app->instance('audit', $participant);
        $candidate = $deliver()->manifest;
        $this->assertTrue($candidate->hasDatasetChunks());
        $this->assertSame(0, $candidate->participantOrFail('audit')['file_bytes']);
        $version = 2;
        $this->assertThrows(fn () => $deliver($candidate), TenantDataOperationException::class, 'changed during export');

        $otherPath = TenantArchivePath::from('exports/other-version');
        $foreign = $this->produceCandidate($tenant, $operation, $otherPath);
        $group = TenantArchiveGroup::participant('audit');
        $this->assertNotSame($candidate->expectedGroups()[$group]['identity'], $foreign->expectedGroups()[$group]['identity']);
        $version = 1;
        $disk->copy($otherPath->temporaryObject($operation, $object->path), $path->finalObject($object->path));
        $this->assertThrows(fn () => $this->completeExport($tenant, $operation, $path, $candidate), TenantDataOperationException::class, 'foreign');
        $this->assertFalse($disk->exists($path->manifest()));
    }

    public function testBindsTheProjectionAndDatasetToOneOperationAcrossRepairAndBackoff(): void
    {
        $operation = (string) Str::uuid7();
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'tests',
            new TenantTablePolicy(table: 'export_nodes', transformer: UsesTenantExportOperation::class),
        );
        $transformer = Double::for(UsesTenantExportOperation::class)->strict();
        $transformer->allows('version')->returns('1');
        $bound = Double::for(UsesTenantExportOperation::class)->strict();
        $bound->allows('export')->resolves(static fn (array $row): array => $row + ['source' => $operation]);
        $transformer->expects('forExport')->with($operation)->times(minimum: 2)->returns($bound->instance());
        $this->app->instance(UsesTenantExportOperation::class, $transformer);
        $tenant = $this->tenantWithExportRows(1);
        $path = TenantArchivePath::from('exports/projection');
        $group = TenantArchiveGroup::table('export_nodes');
        $writer = null;
        $participant = Double::for(TenantArchiveParticipant::class)->strict();
        $participant->allows('key')->returns('audit');
        $participant->allows('version')->returns(1);
        $participant->expects('export')->times(2)->resolves(function (Tenant $tenant, string $uuid, ?array $cursor, Closure $write) use ($operation, &$writer): TenantArchiveResult {
            $this->assertSame($operation, $uuid);
            if ($writer === null) {
                $writer = $write;

                return TenantArchiveResult::blocked();
            }

            return TenantArchiveResult::complete();
        });
        $this->app->instance('audit', $participant);
        $this->app->tag('audit', TenantArchiveParticipant::TAG);
        config()->set('tenancy.data_operations.chunks_per_delivery', 4);
        $result = $this->exporter()->export($tenant->id, $operation, 'tenancy-export', $path, $this->asOf);
        $this->assertSame('participant:audit', $result->blockedBy);
        $this->assertNull($result->manifest);
        $this->assertThrows(fn () => $writer(TenantArchiveDatasetChunk::stream(['id' => 1], [], [])), LogicException::class, 'no longer available');
        $this->corruptBody($this->disk(), $path->temporaryObject($operation, TenantArchiveObject::create($group, 1)->path));
        $candidate = $this->produceCandidate($tenant, $operation, $path);
        $this->assertSame($operation, $this->temporaryObjectRows($candidate, $path, $group)[0]['source']);
    }

    public function testUsesTheWholeSizingWindowWhenOneRangeVanishesAndAnotherGrows(): void
    {
        config()->set([
            'tenancy.data_operations.chunk_size' => 10,
            'tenancy.data_operations.chunk_bytes' => 160,
            'tenancy.data_operations.chunks_per_delivery' => 20,
        ]);
        $this->createOwnedTable('export_messages', static function (Blueprint $table): void {
            $table->text('body');
        });
        $tenant = $this->createArchivedTenant();
        $ids = [];
        foreach (['a', 'b', str_repeat('c', 200), 'd', 'e'] as $body) {
            $ids[] = $id = (string) Str::uuid7();
            DB::table('export_messages')->insert(['id' => $id, 'tenant_id' => $tenant->getTenantKey(), 'body' => $body]);
        }

        $reads = [];
        DB::listen(static function (QueryExecuted $query) use ($ids, &$reads): void {
            if (! str_contains($query->sql, 'from "export_messages"') || ! str_starts_with($query->sql, 'select')) {
                return;
            }
            $sizing = str_contains($query->sql, 'archive_bytes');
            $reads[] = $sizing;
            if ($sizing) {
                DB::table('export_messages')->where('id', $ids[1])->update(['body' => str_repeat('b', 200)]);
                DB::table('export_messages')->where('id', $ids[2])->delete();
            }
        });

        $path = TenantArchivePath::from('exports/messages');
        $candidate = $this->produceCandidate($tenant, (string) Str::uuid7(), $path);
        $this->assertSame([true, false, false, false], $reads);
        $this->assertSame(272, $candidate->tableOrFail('export_messages')['largest_row_bytes']);
        $rows = $this->temporaryObjectRows($candidate, $path, TenantArchiveGroup::table('export_messages'), 3);
        $this->assertSame(['a', str_repeat('b', 200), 'd', 'e'], array_column($rows, 'body'));
    }

    /**
     * Assert dependency descriptors and value maps come from the public delivery.
     */
    public function testBuildsDependencyCandidateWithUtcTimestamp(): void
    {
        $this->createTable('export_currencies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('label');
        });
        $this->createTable('export_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
        });
        $this->createOwnedTable('export_orders', function (Blueprint $table): void {
            $table->uuid('currency_id');
            $table->foreign('currency_id')
                ->references('id')
                ->on('export_currencies');
            $table->nullableUuidMorphs('actor');
        });
        $this->addGlobalTable('export_currencies');
        $this->addGlobalTable('export_users');
        config()->set('tenancy.schema.global_references', [[
            'table' => 'export_orders',
            'columns' => ['currency_id'],
            'foreign_table' => 'export_currencies',
            'foreign_columns' => ['id'],
            'compatibility_columns' => [],
        ]]);
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'export_orders',
            'morph' => 'actor',
            'alias' => 'user',
            'target_table' => 'export_users',
            'target_key' => 'id',
            'compatibility_columns' => ['email'],
        ]]);

        $tenant = $this->createArchivedTenant();
        $otherTenant = $this->createArchivedTenant();
        $currency = (string) Str::uuid7();
        $otherCurrency = (string) Str::uuid7();
        $user = (string) Str::uuid7();
        $otherUser = (string) Str::uuid7();
        DB::table('export_currencies')->insert([
            [
                'id' => $currency,
                'label' => 'US Dollar',
            ],
            [
                'id' => $otherCurrency,
                'label' => 'Euro',
            ],
        ]);
        DB::table('export_users')->insert([
            [
                'id' => $user,
                'email' => 'owner@example.com',
            ],
            [
                'id' => $otherUser,
                'email' => 'other@example.com',
            ],
        ]);
        // Two single-row objects give a resumed export a predecessor to validate.
        $ownOrderIds = [(string) Str::uuid7(), (string) Str::uuid7()];
        sort($ownOrderIds);
        foreach ($ownOrderIds as $orderId) {
            DB::table('export_orders')->insert([
                'id' => $orderId,
                'tenant_id' => $tenant->getTenantKey(),
                'currency_id' => $currency,
                'actor_type' => 'user',
                'actor_id' => $user,
            ]);
        }
        DB::table('export_orders')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $otherTenant->getTenantKey(),
            'currency_id' => $otherCurrency,
            'actor_type' => 'user',
            'actor_id' => $otherUser,
        ]);

        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/descriptors');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );

        $this->assertSame(
            '2026-07-27T16:34:56.123456Z',
            $candidate->exportedAt,
        );
        $this->assertSame([
            [
                'name' => 'id',
                'kind' => 'string',
                'nullable' => false,
            ],
        ], $candidate->globalReferences[0]['foreign_column_descriptors']);
        $this->assertSame(
            [],
            $candidate->globalReferences[0]['compatibility_column_descriptors'],
        );
        $this->assertSame([
            'name' => 'id',
            'kind' => 'string',
            'nullable' => false,
        ], $candidate->globalMorphs[0]['target_key_descriptor']);
        $this->assertSame([
            [
                'name' => 'email',
                'kind' => 'string',
                'nullable' => false,
            ],
        ], $candidate->globalMorphs[0]['compatibility_column_descriptors']);

        $referenceGroup = TenantArchiveGroup::globalReference(
            'export_orders',
            ['currency_id'],
            'export_currencies',
            ['id'],
        );
        $morphGroup = TenantArchiveGroup::globalMorph(
            'export_orders',
            'actor',
            'user',
        );

        $this->assertSame(
            $ownOrderIds,
            array_column(
                $this->temporaryObjectRows(
                    $candidate,
                    $path,
                    TenantArchiveGroup::table('export_orders'),
                    expectedObjects: 2,
                ),
                'id',
            ),
        );
        $this->assertSame([[
            'compatibility' => null,
            'identity' => ['id' => $currency],
        ]], $this->temporaryObjectRows(
            $candidate,
            $path,
            $referenceGroup,
        ));
        $this->assertSame([[
            'compatibility' => ['email' => 'owner@example.com'],
            'identity' => ['id' => $user],
        ]], $this->temporaryObjectRows(
            $candidate,
            $path,
            $morphGroup,
        ));

        // Resume from the written objects without a carried manifest.
        config()->set('tenancy.schema.global_references.0.compatibility_columns', ['label']);
        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage('archive object header for [tables/t-export_orders] failed verification');
        $this->produceCandidate($tenant, $operationUuid, $path);
    }

    /**
     * Assert foreign carried candidates fail before source or preflight work.
     */
    public function testRejectsForeignCandidateBeforePreflightAndSourceValidation(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/candidate-owner');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $otherTenant = $this->createArchivedTenant();

        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update(['status' => TenantStatus::Active->value]);
        config()->set(
            'queue.connections.tenancy-test.driver',
            'sync',
        );

        $operationMismatch = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                'tenancy-export',
                $path,
                $this->asOf,
                $candidate,
            ),
        );
        $tenantMismatch = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $otherTenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
                $candidate,
            ),
        );

        foreach ([$operationMismatch, $tenantMismatch] as $exception) {
            $this->assertInstanceOf(
                TenantDataOperationException::class,
                $exception,
            );
            $this->assertStringContainsString(
                'carried candidate belongs to another tenant or export operation',
                $exception->getMessage(),
            );
            $this->assertNull($exception->getPrevious());
        }
    }

    /**
     * Assert the committed manifest is the terminal fact for redelivery.
     */
    public function testCommittedManifestShortCircuitsLaterSourceAndSchemaDrift(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/terminal');
        $exported = 0;
        $this->app->make(Dispatcher::class)->listen(
            TenantExported::class,
            static function () use (&$exported): void {
                ++$exported;
            },
        );
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $manifest = $this->completeExport(
            $tenant,
            $operationUuid,
            $path,
            $candidate,
        );

        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update(['status' => TenantStatus::Active->value]);
        $this->createTable('export_unclassified', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        config()->set(
            'queue.connections.tenancy-test.driver',
            'sync',
        );

        $redelivery = $this->exporter()->export(
            $tenant->getTenantKey(),
            $operationUuid,
            'tenancy-export',
            $path,
            $this->asOf,
            $candidate,
            initial: true,
        );

        $this->assertTrue($redelivery->completed);
        $this->assertSame(
            $manifest->toJson(),
            $redelivery->manifest?->toJson(),
        );
        $this->assertSame(1, $exported);
    }

    /**
     * Assert morph validation reports only invalid values belonging to the export tenant.
     */
    #[TestWith(['user', null, 'contains a half-null type/key pair'])]
    #[TestWith(['unknown', '019bf92f-b6dc-789d-a287-124a68b10538', 'contains undeclared alias [unknown]'])]
    public function testScopesMorphValidationToTheExportTenant(string $alias, ?string $actorId, string $expectedMessage): void
    {
        $this->createTable('export_actors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->createOwnedTable('export_notes', function (Blueprint $table): void {
            $table->nullableUuidMorphs('actor');
        });
        $this->addGlobalTable('export_actors');
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'export_notes',
            'morph' => 'actor',
            'alias' => 'user',
            'target_table' => 'export_actors',
            'target_key' => 'id',
        ]]);
        $tenant = $this->createArchivedTenant();
        $otherTenant = $this->createArchivedTenant();
        DB::table('export_notes')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $otherTenant->getTenantKey(),
            'actor_type' => 'user',
            'actor_id' => null,
        ]);

        $candidate = $this->produceCandidate(
            $tenant,
            (string) Str::uuid7(),
            TenantArchivePath::from('exports/other-half-null'),
        );

        $this->assertNotNull($candidate);

        DB::table('export_notes')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->getTenantKey(),
            'actor_type' => $alias,
            'actor_id' => $actorId,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->produceCandidate(
            $tenant,
            (string) Str::uuid7(),
            TenantArchivePath::from('exports/current-half-null'),
        );
    }

    /**
     * Assert missing global-reference targets report their canonical identity.
     */
    public function testReportsCanonicalMissingGlobalReferenceTarget(): void
    {
        $this->createTable('export_currencies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->createOwnedTable('export_orders', function (Blueprint $table): void {
            $table->uuid('currency_id');
            $table->foreign('currency_id')
                ->references('id')
                ->on('export_currencies');
        });
        $this->addGlobalTable('export_currencies');
        config()->set('tenancy.schema.global_references', [[
            'table' => 'export_orders',
            'columns' => ['currency_id'],
            'foreign_table' => 'export_currencies',
            'foreign_columns' => ['id'],
        ]]);

        $tenant = $this->createArchivedTenant();
        $missing = (string) Str::uuid7();

        // Preserve the declared FK for graph validation while constructing the
        // dangling source state this export guard is responsible for diagnosing.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('export_orders')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->getTenantKey(),
            'currency_id' => $missing,
        ]);

        $exception = $this->capture(
            fn (): TenantArchiveManifest => $this->produceCandidate(
                $tenant,
                (string) Str::uuid7(),
                TenantArchivePath::from('exports/missing-reference'),
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'global reference [export_orders(currency_id)->export_currencies(id)]',
            $exception->getMessage(),
        );
        $this->assertStringContainsString(
            "{\"id\":\"{$missing}\"}",
            $exception->getMessage(),
        );
    }

    /**
     * Assert missing global-morph targets report their canonical identity.
     */
    public function testReportsCanonicalMissingGlobalMorphTarget(): void
    {
        $this->createTable('export_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->createOwnedTable('export_orders', function (Blueprint $table): void {
            $table->nullableUuidMorphs('actor');
        });
        $this->addGlobalTable('export_users');
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'export_orders',
            'morph' => 'actor',
            'alias' => 'user',
            'target_table' => 'export_users',
            'target_key' => 'id',
        ]]);

        $tenant = $this->createArchivedTenant();
        $missing = (string) Str::uuid7();
        DB::table('export_orders')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->getTenantKey(),
            'actor_type' => 'user',
            'actor_id' => $missing,
        ]);

        $exception = $this->capture(
            fn (): TenantArchiveManifest => $this->produceCandidate(
                $tenant,
                (string) Str::uuid7(),
                TenantArchivePath::from('exports/missing-morph'),
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'global morph [export_orders.actor:user]',
            $exception->getMessage(),
        );
        $this->assertStringContainsString(
            "{\"id\":\"{$missing}\"}",
            $exception->getMessage(),
        );
    }

    /**
     * Assert a body-only tail failure is repaired without reading its predecessor.
     */
    public function testRepairsOwnedTailWithoutReadingEarlierObjects(): void
    {
        $tenant = $this->tenantWithExportRows(3);
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/tail-repair');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        [$group, $sequence] = $this->tableTail(
            $candidate,
            'export_nodes',
        );
        $this->publishUntilObjectExists(
            $tenant,
            $operationUuid,
            $path,
            $candidate,
            $group,
            $sequence,
        );
        $disk = $this->disk();
        $predecessor = TenantArchiveObject::create(
            $group,
            $sequence - 1,
        );
        $tail = TenantArchiveObject::create($group, $sequence);
        $this->corruptBody(
            $disk,
            $path->finalObject($predecessor->path),
        );
        $this->corruptBody(
            $disk,
            $path->finalObject($tail->path),
        );

        $repair = $this->exporter()->export(
            $tenant->getTenantKey(),
            $operationUuid,
            'tenancy-export',
            $path,
            $this->asOf,
            $candidate,
        );

        $this->assertFalse($repair->completed);
        $this->assertSame(
            $disk->get($path->temporaryObject(
                $operationUuid,
                $tail->path,
            )),
            $disk->get($path->finalObject($tail->path)),
        );

        $completed = $this->completeExport(
            $tenant,
            $operationUuid,
            $path,
            $candidate,
        );

        $this->assertSame(
            $candidate->toJson(),
            $completed->toJson(),
        );
    }

    /**
     * Assert a foreign final tail refuses without reading its predecessor.
     */
    public function testRefusesForeignTailWithoutReadingEarlierObjects(): void
    {
        $tenant = $this->tenantWithExportRows(3);
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/foreign-tail');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        [$group, $sequence] = $this->tableTail(
            $candidate,
            'export_nodes',
        );
        $this->publishUntilObjectExists(
            $tenant,
            $operationUuid,
            $path,
            $candidate,
            $group,
            $sequence,
        );

        $foreignOperation = (string) Str::uuid7();
        $foreignPath = TenantArchivePath::from(
            'exports/foreign-tail-source',
        );
        $this->produceCandidate(
            $tenant,
            $foreignOperation,
            $foreignPath,
        );
        $disk = $this->disk();
        $predecessor = TenantArchiveObject::create(
            $group,
            $sequence - 1,
        );
        $tail = TenantArchiveObject::create($group, $sequence);
        $this->corruptBody(
            $disk,
            $path->finalObject($predecessor->path),
        );
        $disk->copy(
            $foreignPath->temporaryObject(
                $foreignOperation,
                $tail->path,
            ),
            $path->finalObject($tail->path),
        );

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
                $candidate,
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            "object [{$sequence}] has a foreign, malformed, or incomplete header",
            $exception->getMessage(),
        );
        $this->assertInstanceOf(
            TenantImportException::class,
            $exception->getPrevious(),
        );
    }

    /**
     * Assert internal archive validation never leaks from public export.
     */
    public function testTranslatesInternalArchiveValidationAtPublicBoundary(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/translation');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $tables = $candidate->tables;
        $tables[0]['portable_key'] = ['different_key'];
        $invalid = new TenantArchiveManifest(
            operationUuid: $candidate->operationUuid,
            tenantKey: $candidate->tenantKey,
            exportedAt: $candidate->exportedAt,
            schemaFingerprint: $candidate->schemaFingerprint,
            sourceDriver: $candidate->sourceDriver,
            rootTable: $candidate->rootTable,
            tables: $tables,
            globalReferences: $candidate->globalReferences,
            globalMorphs: $candidate->globalMorphs,
        );

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
                $invalid,
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'has a different portable key',
            $exception->getMessage(),
        );
        $this->assertInstanceOf(
            TenantImportException::class,
            $exception->getPrevious(),
        );
    }

    /**
     * Refuse a committed archive owned by another export operation.
     */
    public function testRefusesForeignCommittedManifest(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/occupied');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $this->completeExport(
            $tenant,
            $operationUuid,
            $path,
            $candidate,
        );
        $otherTenant = $this->createArchivedTenant();

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $otherTenant->getTenantKey(),
                (string) Str::uuid7(),
                'tenancy-export',
                $path,
                $this->asOf,
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            "already contains the committed export [{$operationUuid}]",
            $exception->getMessage(),
        );
    }

    /**
     * Preserve the cause when a committed manifest is malformed.
     */
    public function testReportsMalformedCommittedManifestWithCause(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/malformed-manifest');
        $this->assertTrue($this->disk()->put(
            $path->manifest(),
            '{"format_version":',
        ));

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'contains an unreadable or invalid manifest',
            $exception->getMessage(),
        );
        $this->assertInstanceOf(
            TenantImportException::class,
            $exception->getPrevious(),
        );
    }

    public function testCancelledManifestReadPropagates(): void
    {
        $disk = Double::for(FilesystemContract::class)->strict();
        $path = TenantArchivePath::from('exports/cancelled');
        $cancelled = new CanceledException('Storage read cancelled');
        $disk->expects('exists')->with($path->manifest())->returns(true);
        $disk->expects('get')->with($path->manifest())->throws($cancelled);

        $this->assertSame($cancelled, $this->capture(
            fn () => $this->app->make(TenantArchivePublisher::class)->readCommittedManifest($disk, 'tenancy-export', $path),
        ));
    }

    public function testCancelledExportListenerLeavesACompletedArchive(): void
    {
        $tenant = $this->createArchivedTenant();
        $operation = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/cancelled-listener');
        $candidate = $this->produceCandidate($tenant, $operation, $path);
        $cancelled = new CanceledException('Listener cancelled');
        $this->app->make(Dispatcher::class)->listen(TenantExported::class, static fn () => throw $cancelled);

        $this->assertSame($cancelled, $this->capture(fn () => $this->completeExport($tenant, $operation, $path, $candidate)));
        $result = $this->exporter()->export($tenant->getTenantKey(), $operation, 'tenancy-export', $path, $this->asOf);
        $this->assertTrue($result->completed);
        $this->assertSame($candidate->toJson(), $result->manifest?->toJson());
    }

    /**
     * Apply the pre- and post-boundary event failure contracts.
     */
    public function testAppliesExportBoundaryEventFailureContracts(): void
    {
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $this->app->instance(ExceptionHandler::class, $exceptions);
        $events = $this->app->make(Dispatcher::class);
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/events');
        $preBoundaryFailure = new RuntimeException(
            'Export pre-boundary listener failed.',
        );
        $events->listen(
            TenantExporting::class,
            static fn () => throw $preBoundaryFailure,
        );

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
                initial: true,
            ),
        );

        $this->assertSame($preBoundaryFailure, $exception);
        $this->assertSame([], $this->disk()->allFiles());

        $events->forget(TenantExporting::class);
        $exporting = 0;
        $exported = 0;
        $postBoundaryFailure = new RuntimeException(
            'Export post-boundary listener failed.',
        );
        $exceptions->expects('report')->with(Argument::same($postBoundaryFailure));
        $events->listen(
            TenantExporting::class,
            static function () use (&$exporting): void {
                ++$exporting;
            },
        );
        $events->listen(
            TenantExported::class,
            static function () use (
                &$exported,
                $postBoundaryFailure,
            ): void {
                ++$exported;

                throw $postBoundaryFailure;
            },
        );

        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $manifest = $this->completeExport(
            $tenant,
            $operationUuid,
            $path,
            $candidate,
        );
        $redelivery = $this->exporter()->export(
            $tenant->getTenantKey(),
            $operationUuid,
            'tenancy-export',
            $path,
            $this->asOf,
            $candidate,
            initial: true,
        );

        $this->assertSame(1, $exporting);
        $this->assertSame(1, $exported);
        $this->assertTrue($redelivery->completed);
        $this->assertSame(
            $manifest->toJson(),
            $redelivery->manifest?->toJson(),
        );
    }

    /**
     * Refuse unexpected package groups while ignoring unrelated files.
     */
    public function testFinalContinuityRefusesOnlyUnexpectedPackageGroups(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/continuity');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $disk = $this->disk();
        $unrelated = "{$path->prefix}/notes/operator.txt";
        $unexpected = "{$path->prefix}/tables/t-removed/"
            . '0000000000000000001.ndjson';
        $this->assertTrue($disk->put($unrelated, 'keep'));
        $this->assertTrue($disk->put($unexpected, 'unexpected'));
        $exception = null;

        for ($delivery = 0; $delivery < 100; ++$delivery) {
            try {
                $result = $this->exporter()->export(
                    $tenant->getTenantKey(),
                    $operationUuid,
                    'tenancy-export',
                    $path,
                    $this->asOf,
                    $candidate,
                );
            } catch (Throwable $throwable) {
                $exception = $throwable;

                break;
            }

            $this->assertFalse($result->completed);
        }

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'unexpected package-owned group',
            $exception->getMessage(),
        );
        $this->assertTrue($disk->exists($unrelated));
        $this->assertFalse($disk->exists($path->manifest()));
    }

    /**
     * Delete an invalid temporary tail after the source ends at its predecessor.
     */
    public function testDeletesInvalidTemporaryTailWithoutRemainingRows(): void
    {
        $tenant = $this->tenantWithExportRows(3);
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/deleted-tail');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        [$group, $sequence] = $this->tableTail(
            $candidate,
            'export_nodes',
        );
        $tail = TenantArchiveObject::create($group, $sequence);
        $tailPath = $path->temporaryObject(
            $operationUuid,
            $tail->path,
        );
        $this->corruptBody($this->disk(), $tailPath);
        $lastKey = DB::table('export_nodes')
            ->where('tenant_id', $tenant->getTenantKey())
            ->orderByDesc('id')
            ->value('id');
        $this->assertIsString($lastKey);
        $this->assertSame(
            1,
            DB::table('export_nodes')
                ->where('id', $lastKey)
                ->delete(),
        );
        $repaired = null;

        for ($delivery = 0; $delivery < 100; ++$delivery) {
            $result = $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
            );

            if ($result->manifest !== null) {
                $repaired = $result->manifest;

                break;
            }
        }

        $this->assertNotNull($repaired);
        $entry = $repaired->tableOrFail('export_nodes');
        $this->assertSame(2, $entry['row_count']);
        $this->assertSame(2, $entry['object_count']);
        $this->assertFalse($this->disk()->exists($tailPath));
    }

    /**
     * Refuse repair when both a temporary tail and its predecessor are corrupt.
     */
    public function testRefusesCorruptTemporaryTailAndPredecessor(): void
    {
        $tenant = $this->tenantWithExportRows(3);
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/corrupt-predecessor');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        [$group, $sequence] = $this->tableTail(
            $candidate,
            'export_nodes',
        );
        $disk = $this->disk();

        foreach ([$sequence - 1, $sequence] as $corruptSequence) {
            $object = TenantArchiveObject::create(
                $group,
                $corruptSequence,
            );
            $this->corruptBody(
                $disk,
                $path->temporaryObject(
                    $operationUuid,
                    $object->path,
                ),
            );
        }

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'found invalid archive state',
            $exception->getMessage(),
        );
        $this->assertInstanceOf(
            TenantImportException::class,
            $exception->getPrevious(),
        );
    }

    /**
     * Refuse a final object whose verified header changes during copy.
     */
    public function testRefusesPostCopyObjectDivergence(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/copy-divergence');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $publisher = $this->inspectablePublisher();
        $publisher->divergeFinalVerification = true;

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $publisher->publish(
                $this->disk(),
                'tenancy-export',
                $path,
                $candidate,
            ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'changed while it was copied',
            $exception->getMessage(),
        );
        $this->assertFalse($this->disk()->exists($path->manifest()));
    }

    /**
     * Refuse a manifest that does not read back exactly after publication.
     */
    public function testRefusesPublishedManifestReadBackMismatch(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/manifest-read-back');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $publisher = $this->inspectablePublisher();
        $publisher->publishedReplacement = new TenantArchiveManifest(
            operationUuid: $candidate->operationUuid,
            tenantKey: $candidate->tenantKey,
            exportedAt: '2026-07-29T00:00:00.000000Z',
            schemaFingerprint: $candidate->schemaFingerprint,
            sourceDriver: $candidate->sourceDriver,
            rootTable: $candidate->rootTable,
            tables: $candidate->tables,
            globalReferences: $candidate->globalReferences,
            globalMorphs: $candidate->globalMorphs,
        );
        $exception = null;

        for ($delivery = 0; $delivery < 100; ++$delivery) {
            try {
                $publisher->publish(
                    $this->disk(),
                    'tenancy-export',
                    $path,
                    $candidate,
                );
            } catch (Throwable $throwable) {
                $exception = $throwable;

                break;
            }
        }

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'the published manifest did not read back exactly',
            $exception->getMessage(),
        );
    }

    /**
     * Reuse an identical committed manifest without repeating its event.
     */
    public function testPublishReusesIdenticalCommittedManifest(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/publish-redelivery');
        $exported = 0;
        $this->app->make(Dispatcher::class)->listen(
            TenantExported::class,
            static function () use (&$exported): void {
                ++$exported;
            },
        );
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $committed = $this->completeExport(
            $tenant,
            $operationUuid,
            $path,
            $candidate,
        );

        $redelivery = $this->inspectablePublisher()->publish(
            $this->disk(),
            'tenancy-export',
            $path,
            $candidate,
        );

        $this->assertTrue($redelivery->completed);
        $this->assertSame(
            $committed->toJson(),
            $redelivery->manifest?->toJson(),
        );
        $this->assertSame(1, $exported);
    }

    /**
     * Refuse a final group with a sequence beyond its expected count.
     */
    public function testRefusesFinalTailBeyondExpectedObjectCount(): void
    {
        $tenant = $this->createArchivedTenant();
        $operationUuid = (string) Str::uuid7();
        $path = TenantArchivePath::from('exports/stale-final-tail');
        $candidate = $this->produceCandidate(
            $tenant,
            $operationUuid,
            $path,
        );
        $groups = $candidate->expectedGroups();
        $group = null;

        foreach ($groups as $name => $facts) {
            if ($facts['object_count'] > 0) {
                $group = $name;

                break;
            }
        }

        $this->assertIsString($group);
        $expected = $groups[$group];
        $disk = $this->disk();
        $last = TenantArchiveObject::create(
            $group,
            $expected['object_count'],
        );
        $stale = TenantArchiveObject::create(
            $group,
            $expected['object_count'] + 1,
        );
        $this->assertTrue($disk->copy(
            $path->temporaryObject(
                $operationUuid,
                $last->path,
            ),
            $path->finalObject($last->path),
        ));
        $this->assertTrue($disk->put(
            $path->finalObject($stale->path),
            'stale',
        ));

        $exception = $this->capture(
            fn (): ExportDeliveryResult => $this
                ->inspectablePublisher()
                ->publish(
                    $disk,
                    'tenancy-export',
                    $path,
                    $candidate,
                ),
        );

        $this->assertInstanceOf(
            TenantDataOperationException::class,
            $exception,
        );
        $this->assertStringContainsString(
            'beyond expected object count',
            $exception->getMessage(),
        );
        $this->assertFalse($disk->exists($path->manifest()));
    }

    /**
     * Create a tenant with the requested number of export rows.
     */
    private function tenantWithExportRows(int $rows): Tenant
    {
        $this->createOwnedTable('export_nodes');
        $tenant = $this->createArchivedTenant();

        for ($index = 0; $index < $rows; ++$index) {
            DB::table('export_nodes')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->getTenantKey(),
            ]);
        }

        return $tenant;
    }

    /**
     * Produce one complete temporary export and return its candidate.
     */
    private function produceCandidate(
        Tenant $tenant,
        string $operationUuid,
        TenantArchivePath $path,
    ): TenantArchiveManifest {
        $candidate = null;
        $deliveries = 0;

        do {
            $result = $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
                $candidate,
                initial: $deliveries === 0,
            );
            $candidate = $result->manifest;
            $this->assertFalse($result->completed);
            $this->assertLessThan(100, ++$deliveries);
        } while ($candidate === null);

        return $candidate;
    }

    /**
     * Read temporary archive objects for one group through the production reader.
     *
     * @return list<array<string, mixed>>
     */
    private function temporaryObjectRows(
        TenantArchiveManifest $manifest,
        TenantArchivePath $path,
        string $group,
        int $expectedObjects = 1,
    ): array {
        $expected = $manifest->expectedGroups()[$group];
        $this->assertSame($expectedObjects, $expected['object_count']);

        $reader = $this->app->make(TenantArchiveObjectReader::class);
        $rows = [];

        for ($sequence = 1; $sequence <= $expectedObjects; ++$sequence) {
            $object = TenantArchiveObject::create($group, $sequence);
            $objectPath = $path->temporaryObject(
                $manifest->operationUuid,
                $object->path,
            );

            array_push($rows, ...$reader->read(
                disk: $this->disk(),
                path: $objectPath,
                object: $object,
                operationUuid: $manifest->operationUuid,
                groupIdentity: $expected['identity'],
                callback: static fn (
                    TenantArchiveObjectHeader $_header,
                    mixed $stream,
                ): array => iterator_to_array(
                    $reader->rows($stream, $objectPath),
                    preserve_keys: false,
                ),
            ));
        }

        return $rows;
    }

    /**
     * Publish a candidate through the public exporter.
     */
    private function completeExport(
        Tenant $tenant,
        string $operationUuid,
        TenantArchivePath $path,
        TenantArchiveManifest $candidate,
    ): TenantArchiveManifest {
        $deliveries = 0;

        do {
            $result = $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
                $candidate,
            );
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertNotNull($result->manifest);

        return $result->manifest;
    }

    /**
     * Publish until one expected final object exists.
     */
    private function publishUntilObjectExists(
        Tenant $tenant,
        string $operationUuid,
        TenantArchivePath $path,
        TenantArchiveManifest $candidate,
        string $group,
        int $sequence,
    ): void {
        $object = TenantArchiveObject::create($group, $sequence);
        $deliveries = 0;

        while (! $this->disk()->exists(
            $path->finalObject($object->path),
        )) {
            $result = $this->exporter()->export(
                $tenant->getTenantKey(),
                $operationUuid,
                'tenancy-export',
                $path,
                $this->asOf,
                $candidate,
            );
            $this->assertFalse($result->completed);
            $this->assertLessThan(100, ++$deliveries);
        }

        $this->assertFalse($this->disk()->exists($path->manifest()));
    }

    /**
     * Return one table group's name and final sequence.
     *
     * @return array{string, int}
     */
    private function tableTail(
        TenantArchiveManifest $manifest,
        string $table,
    ): array {
        $entry = $manifest->tableOrFail($table);
        $this->assertGreaterThanOrEqual(3, $entry['object_count']);

        return [
            TenantArchiveGroup::table($table),
            $entry['object_count'],
        ];
    }

    /**
     * Replace one archive object's body without changing its header.
     */
    private function corruptBody(
        FilesystemAdapter $disk,
        string $path,
    ): void {
        $contents = $disk->get($path);
        $this->assertIsString($contents);
        $this->assertTrue($disk->put(
            $path,
            substr(
                $contents,
                0,
                TenantArchiveObjectHeader::BYTE_LENGTH,
            ) . "{}\n",
        ));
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
     * Create one tenant-owned export fixture table.
     */
    private function createOwnedTable(
        string $name,
        ?Closure $callback = null,
    ): void {
        $this->createTable(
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
     * Create one exporter fixture table.
     */
    private function createTable(
        string $name,
        Closure $callback,
    ): void {
        Schema::create($name, $callback);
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
     * Capture one thrown exception.
     */
    private function capture(Closure $callback): Throwable
    {
        try {
            $callback();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        $this->fail('Expected the callback to throw.');
    }

    /**
     * Return the public tenant exporter.
     */
    private function exporter(): TenantExporter
    {
        return $this->app->make(TenantExporter::class);
    }

    /**
     * Return the publisher test subclass.
     */
    private function inspectablePublisher(): InspectableTenantArchivePublisher
    {
        return $this->app->make(InspectableTenantArchivePublisher::class);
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

class InspectableTenantArchivePublisher extends TenantArchivePublisher
{
    public bool $divergeFinalVerification = false;

    public ?TenantArchiveManifest $publishedReplacement = null;

    private int $verificationReads = 0;

    /**
     * Optionally simulate a final object changing during its copy.
     */
    protected function verifyObject(
        FilesystemContract $disk,
        string $path,
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
        ?TenantArchiveObjectHeader $previous,
    ): TenantArchiveObjectHeader {
        $header = parent::verifyObject(
            $disk,
            $path,
            $object,
            $operationUuid,
            $groupIdentity,
            $previous,
        );

        // copyTemporaryObject() verifies the temp object first and its newly
        // copied final object second.
        if (
            $this->divergeFinalVerification
            && ++$this->verificationReads === 2
        ) {
            $checksum = (
                $header->bodyChecksum[0] === '0' ? '1' : '0'
            ) . substr($header->bodyChecksum, 1);

            return TenantArchiveObjectHeader::create(
                group: $object->group,
                operationUuid: $operationUuid,
                groupIdentity: $groupIdentity,
                sequence: $object->sequence,
                rowCount: $header->rowCount,
                bodyChecksum: $checksum,
                objectBytes: $header->objectBytes,
                rowBytes: $header->rowBytes,
                largestRowBytes: $header->largestRowBytes,
                previous: $previous,
            );
        }

        return $header;
    }

    /**
     * Optionally simulate a manifest changing during read-back.
     */
    public function readCommittedManifest(
        FilesystemContract $disk,
        string $diskName,
        TenantArchivePath $path,
    ): ?TenantArchiveManifest {
        $manifest = parent::readCommittedManifest(
            $disk,
            $diskName,
            $path,
        );

        return $manifest !== null
            ? $this->publishedReplacement ?? $manifest
            : null;
    }
}
