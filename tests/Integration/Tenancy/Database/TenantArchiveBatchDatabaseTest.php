<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Facades\Storage;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantArchiveStatementLimits;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;
use Hypervel\Tests\Tenancy\Fixtures\RunsTenantDataOperations;
use Hypervel\Tests\Tenancy\Fixtures\UploadTransformer;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;

use function array_column;
use function array_search;
use function intdiv;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function str_contains;
use function str_repeat;
use function strlen;
use function strtolower;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantArchiveBatchDatabaseTest extends TestCase
{
    use InteractsWithTenancyDatabases;
    use RunsTenantDataOperations;
    use VerifiesDoubles;

    private string $tempDir;

    /**
     * Use a local archive disk and declare both dependencies on the catalog.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $this->tempDir = ParallelTesting::tempDir('TenantArchiveBatch');
        $app->make('config')->set([
            'filesystems.disks.tenancy-export' => ['driver' => 'local', 'root' => $this->tempDir],
            'queue.connections.tenancy-test' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'tenancy.export.disk' => 'tenancy-export',
            'tenancy.domains.platform_domains' => [],
            'tenancy.schema.global_tables' => ['catalog'],
            'tenancy.schema.global_references' => [[
                'table' => 'items', 'columns' => ['region', 'edition'],
                'foreign_table' => 'catalog', 'foreign_columns' => ['region', 'edition'],
                'compatibility_columns' => ['details'],
            ]],
            'tenancy.schema.global_morphs' => [[
                'table' => 'items', 'morph' => 'subject', 'alias' => 'catalog',
                'target_table' => 'catalog', 'target_key' => 'id',
                'compatibility_columns' => ['details'],
            ]],
        ]);
    }

    /**
     * Remove the temporary archive.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testStagesFilesOutsideTransactionsAndReplaysBinaryPreviews(): void
    {
        config()->set([
            'tenancy.schema.global_references' => [],
            'tenancy.schema.global_morphs' => [],
            'tenancy.schema.global_tables' => [],
            'filesystems.disks.uploads' => ['driver' => 'tenant', 'disk' => 'tenancy-export'],
        ]);
        $this->app->make(TenantTablePolicyRegistrar::class)->register('tests', new TenantTablePolicy(table: 'uploads', transformer: UploadTransformer::class));
        $this->withIsolatedTenantSchema(function (): void {
            try {
                Schema::create('uploads', static function (Blueprint $table): void {
                    $table->uuid('id')->primary();
                    $table->tenantUuid();
                    $table->unique(['tenant_id', 'id']);
                    $table->string('row');
                    $table->string('files');
                    $table->binary('preview')->nullable();
                });
                $tenant = $this->app->make(CreateTenant::class)->handle(['name' => 'Files', 'slug' => 'files']);
                $key = $tenant->getTenantKey();
                $id = (string) Str::uuid7();
                DB::table('uploads')->insert(['id' => $id, 'tenant_id' => $key, 'row' => 'kept', 'files' => 'source']);
                $disk = Storage::disk('tenancy-export');
                $disk->put('empty', '');
                $disk->put('source', "\0\xff");
                $this->archiveTenant($tenant);
                $path = TenantArchivePath::from('exports/attachments');
                $manifest = $this->exportTenant($tenant, $path);
                DB::table('uploads')->delete();
                DB::table('tenant_domains')->where('tenant_id', $key)->delete();
                DB::table('tenants')->where('id', $key)->delete();
                $this->app->make(UploadTransformer::class)->onWrite = function (): void {
                    $this->assertSame(0, DB::transactionLevel());
                };

                $this->importTenant($manifest, $path);
                $this->assertSame($id, DB::table('uploads')->value('files'));
                $this->assertSame("\0\xff", $disk->get("{$key}/{$id}"));
            } finally {
                Schema::dropIfExists('uploads');
            }
        });
    }

    public function testImportsAndReplaysCompositePagesAndDistinctGlobalDependencies(): void
    {
        $this->withIsolatedTenantSchema(function (string $connectionName, string $driver): void {
            try {
                $this->createTables($driver);
                $connection = DB::connection();
                if ($connection instanceof MySqlConnection) {
                    $packetReads = 0;
                    $connection->listen(static function (QueryExecuted $query) use (&$packetReads): void {
                        if (str_contains($query->sql, 'max_allowed_packet')) {
                            ++$packetReads;
                        }
                    });
                }

                $create = $this->app->make(CreateTenant::class);
                $tenant = $create->handle(['name' => 'First', 'slug' => 'first']);
                $other = $create->handle(['name' => 'Second', 'slug' => 'second']);
                $this->seedItems($driver, $tenant->getTenantKey(), $other->getTenantKey());
                $this->archiveTenant($tenant);

                $path = TenantArchivePath::from('exports/batches');
                $manifest = $this->exportTenant($tenant, $path);
                $this->assertSame(2, $manifest->tableOrFail('items')['object_count']);
                $this->assertSame(1002, $manifest->tableOrFail('items')['row_count']);
                $this->assertSame(1001, $manifest->globalReferences[0]['fact_count']);
                $this->assertSame(1001, $manifest->globalMorphs[0]['fact_count']);

                DB::table('items')->where('tenant_id', $tenant->getTenantKey())->delete();
                DB::table('tenant_domains')->where('tenant_id', $tenant->getTenantKey())->delete();
                $root = DB::table('tenants')->where('id', $tenant->getTenantKey());

                if ($connection instanceof MySqlConnection) {
                    $this->assertSame(0, $packetReads, 'Ordinary creation and export need no packet lookup.');

                    // Exercise the manifest check without changing the server's packet limit.
                    $data = json_decode($manifest->toJson(), true, flags: JSON_THROW_ON_ERROR);
                    $index = array_search('items', array_column($data['tables'], 'name'), true);
                    $data['tables'][$index]['largest_row_bytes'] = (int) DB::scalar('select @@SESSION.max_allowed_packet');
                    $disk = Storage::disk('tenancy-export');
                    $oversized = TenantArchiveManifest::fromJson(json_encode($data, JSON_THROW_ON_ERROR));
                    $disk->put($path->manifest(), $oversized->toJson());
                    $preflight = fn () => $this->app->make(TenantImporter::class)->preflightImport('tenancy-export', $path);
                    $root->update([
                        'status' => TenantStatus::Provisioning->value,
                        'activated_at' => null,
                        'archived_at' => null,
                        'purge_eligible_at' => null,
                        'imported_manifest_hash' => $manifest->hash(),
                    ]);
                    $this->assertThrows($preflight, TenantImportException::class, 'insert for [items]');
                    $root->update(['imported_manifest_hash' => $oversized->hash()]);
                    $this->assertSame($oversized->hash(), $preflight()->hash());
                    $root->delete();
                    $this->assertThrows($preflight, TenantImportException::class, 'insert for [items]');
                    $disk->put($path->manifest(), $manifest->toJson());

                    Tenant::creating(static function () use (&$packetReads): void {
                        $packetReads = 0;
                    });
                    Tenant::created(function () use (&$packetReads): void {
                        $this->assertSame(1, $packetReads, 'Check the final shell bindings after creating listeners run.');
                    });
                } else {
                    $root->delete();
                }

                $setup = Double::for(TenantImportFinalizer::class)->strict();
                $setup->expects('finalize')->resolves(function () use ($manifest, $tenant): void {
                    $this->assertSame(0, DB::transactionLevel());
                    $pending = Tenant::findOrFail($manifest->tenantKey);
                    $this->assertSame(['skipped_rows' => []], $pending->import_finalization);
                    $this->assertTrue($pending->updated_at->equalTo($tenant->updated_at));
                });
                $this->app->instance('test.archive-setup', $setup);
                $this->app->tag('test.archive-setup', TenantImportFinalizer::TAG);
                $this->travel(1)->day();
                $this->importTenant($manifest, $path);
                $active = Tenant::findOrFail($manifest->tenantKey);
                $this->assertNull($active->import_finalization);
                $this->assertTrue($active->updated_at->equalTo($tenant->updated_at));

                $items = DB::table('items')->where('tenant_id', $tenant->getTenantKey());
                $this->assertSame(1002, $items->count());
                $this->assertSame(1, DB::table('items')->where('tenant_id', $other->getTenantKey())->count());
                $this->assertSame('€', $items->where('sequence', 1001)->value('label'));
            } finally {
                Schema::dropIfExists('items');
                Schema::dropIfExists('catalog');
            }
        });
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testPacketLimitsIncludeFixedBindingsAndRespectTheWritersPrepareMode(): void
    {
        $connection = DB::connection();
        $this->assertInstanceOf(MySqlConnection::class, $connection);
        $limits = new class extends TenantArchiveStatementLimits {
            /**
             * Force small batches on the real writer.
             */
            public function packetLimit(MySqlConnection $connection): int
            {
                return 1024;
            }
        };
        $pdo = $connection->getPdo();
        $original = $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        $lookup = static fn (array $keys, string $tenant): array => iterator_to_array($limits->batches(
            $connection,
            $keys,
            8192,
            strlen('select id from items where tenant_id = ? and id in (?)'),
            3,
            [$tenant],
            'items',
            'lookup',
        ));
        try {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
            $keys = [['id' => str_repeat("'", 200)], ['id' => str_repeat("'", 200)]];
            $this->assertCount(1, $lookup($keys, 'a'));
            $this->assertCount(2, $lookup($keys, str_repeat("'", 100)));

            // Escaping leaves room for six tenant bytes before the packet reaches 1024.
            $body = str_repeat("'", 480);
            $this->assertCount(1, $lookup([['id' => $body]], 'tenant'));
            $this->assertThrows(
                static fn () => $lookup([['id' => $body]], 'tenant1'),
                TenantImportException::class,
                'lookup for [items] requires at least 1024 bytes',
            );

            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            $this->assertCount(1, $lookup([['id' => $body]], 'tenant1'));

            // One native string has 17 bytes of overhead at this length.
            $limits->ensureRootFits($connection, 'tenants', ['settings' => str_repeat("'", 1006)]);
            $this->assertThrows(
                static fn () => $limits->ensureRootFits($connection, 'tenants', ['settings' => str_repeat("'", 1007)]),
                TenantImportException::class,
                'insert for [tenants] requires at least 1024 bytes',
            );
        } finally {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $original);
        }
    }

    /**
     * Exercise parent affinity and collation on SQLite and JSON equality on PostgreSQL.
     */
    private function createTables(string $driver): void
    {
        Schema::create('catalog', static function (Blueprint $table) use ($driver): void {
            $table->uuid('id')->primary();
            $region = $table->string('region');
            if ($driver === 'sqlite') {
                $region->collation('NOCASE');
            }
            $table->string('edition');
            $table->unique(['region', 'edition']);
            $table->json('details');
        });

        Schema::create('items', static function (Blueprint $table) use ($driver): void {
            $table->tenantUuid();
            $table->integer('sequence');
            $table->string('region');
            $table->primary(['tenant_id', 'sequence', 'region']);
            if ($driver === 'sqlite') {
                $table->integer('edition');
            } else {
                $table->string('edition');
            }
            $table->foreign(['region', 'edition'])->references(['region', 'edition'])->on('catalog');
            $table->uuidMorphs('subject');
            $table->text('label')->nullable();
            $table->decimal('amount', 12, 2);
            $table->binary('payload');
            $table->jsonb('attributes');
        });
    }

    /**
     * Repeat one reference across the page boundary and overlap a second tenant's key.
     */
    private function seedItems(string $driver, string $tenant, string $other): void
    {
        $catalog = $items = [];
        for ($index = 0; $index <= 1000; ++$index) {
            $id = (string) Str::uuid7();
            $region = $index % 2 === 0 ? 'East' : 'West';
            $edition = (string) (1 + intdiv($index, 2));
            $catalog[] = ['id' => $id, 'region' => $region, 'edition' => $edition, 'details' => '{"name":"€"}'];
            $items[] = [
                'tenant_id' => $tenant, 'sequence' => $index,
                'region' => $driver === 'sqlite' ? strtolower($region) : $region,
                'edition' => $edition, 'subject_type' => 'catalog', 'subject_id' => $id,
                'label' => $index === 0 ? '€' : null, 'amount' => '12.34', 'attributes' => '{"x":true}',
                'payload' => match ($driver) {
                    'pgsql' => '\x610062',
                    'sqlite' => new BinaryParameter("a\0b"),
                    default => "a\0b",
                },
            ];
        }
        if ($driver === 'sqlite') {
            // Numeric comparison would also match this unreferenced text key.
            $catalog[] = ['id' => (string) Str::uuid7(), 'region' => 'East', 'edition' => '01', 'details' => '{}'];
        }
        $items[] = ['sequence' => 1001] + $items[0];
        $items[] = ['tenant_id' => $other] + $items[0];

        DB::table('catalog')->insert($catalog);
        DB::table('items')->insert($items);
    }
}
