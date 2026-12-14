<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database\Sqlite;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Tenancy\TestCase;

use function strtolower;

#[RequiresDatabase('sqlite')]
class TenantImporterCollationTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    /**
     * Configure the SQLite importer fixture.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $this->tempDir = ParallelTesting::tempDir(
            'TenantImporterCollation',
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
     * Remove the SQLite importer fixture.
     */
    protected function tearDownInCoroutine(): void
    {
        Schema::dropIfExists('import_codes');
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
     * Import natural keys without inferring progress from destination order.
     */
    public function testImportsNaturalKeysAcrossOppositeCollations(): void
    {
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'test',
            new TenantTablePolicy(
                table: 'import_codes',
                portableKey: ['tenant_id', 'code'],
            ),
        );
        $this->createImportCodesTable('BINARY');
        $tenant = $this->createArchivedTenant();
        DB::table('import_codes')->insert([
            [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->getTenantKey(),
                'code' => 'Z',
            ],
            [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->getTenantKey(),
                'code' => 'a',
            ],
        ]);
        $path = TenantArchivePath::from('imports/opposite-collations');
        $manifest = $this->export($tenant, $path);

        Schema::drop('import_codes');
        $this->createImportCodesTable('NOCASE');
        DB::table('tenant_domains')
            ->where('tenant_id', $tenant->getTenantKey())
            ->delete();
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->delete();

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

        $this->assertEqualsCanonicalizing(
            ['Z', 'a'],
            DB::table('import_codes')
                ->where('tenant_id', $tenant->getTenantKey())
                ->pluck('code')
                ->all(),
        );
    }

    /**
     * Create the SQLite natural-key fixture table.
     */
    private function createImportCodesTable(string $collation): void
    {
        Schema::create(
            'import_codes',
            static function (Blueprint $table) use ($collation): void {
                $table->uuid('id')->primary();
                $table->tenantUuid();
                $table->string('code')->collation($collation);
                $table->unique(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'code']);
            },
        );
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
     * Publish one complete archive.
     */
    private function export(
        Tenant $tenant,
        TenantArchivePath $path,
    ): TenantArchiveManifest {
        $operationUuid = (string) Str::uuid7();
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
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertNotNull($result->manifest);

        return $result->manifest;
    }
}
