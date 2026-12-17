<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Testing\ParallelTesting;
use PHPUnit\Framework\Attributes\TestWith;

use function array_any;
use function str_contains;
use function touch;

class MigrationSchemaWarningTest extends TestCase
{
    use DatabaseTruncation;

    protected string $tempRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempRoot = ParallelTesting::tempDir('TenancyMigrationSchemaWarningTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->tempRoot);
        $files->makeDirectory($this->tempRoot, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempRoot);

        parent::tearDown();
    }

    public function testUpwardMigrationWarnsAboutUnclassifiedTablesWithoutFailingExitCode(): void
    {
        $path = $this->createMigrationDirectory([
            '2026_12_15_000001_create_unclassified_widgets_table.php' => <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('migration_warn_widgets', function (Blueprint $table): void {
                            $table->uuid('id')->primary();
                        });
                    }

                    public function down(): void
                    {
                        Schema::dropIfExists('migration_warn_widgets');
                    }
                };
                PHP,
        ]);

        try {
            $exitCode = Artisan::call('migrate', [
                '--path' => $path,
                '--realpath' => true,
            ]);
            $output = Artisan::output();

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString('WARN', $output);
            $this->assertStringContainsString('migration_warn_widgets', $output);
            $this->assertStringContainsString('$table->tenantUuid()', $output);
            $this->assertStringContainsString('schema.global_tables', $output);
            $this->assertStringContainsString('config/tenancy.php', $output);
            $this->assertStringContainsString('tenancy:schema:check', $output);
        } finally {
            Schema::dropIfExists('migration_warn_widgets');
        }
    }

    public function testUpwardMigrationEmitsNoWarningWhenEveryTableIsClassified(): void
    {
        $path = $this->createMigrationDirectory([
            '2026_12_15_000002_create_owned_widgets_table.php' => <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('migration_owned_widgets', function (Blueprint $table): void {
                            $table->uuid('id')->primary();
                            $table->tenantUuid();
                        });
                    }

                    public function down(): void
                    {
                        Schema::dropIfExists('migration_owned_widgets');
                    }
                };
                PHP,
        ]);

        try {
            $exitCode = Artisan::call('migrate', [
                '--path' => $path,
                '--realpath' => true,
            ]);
            $output = Artisan::output();

            $this->assertSame(0, $exitCode);
            $this->assertStringNotContainsString('Unclassified tables found', $output);
        } finally {
            Schema::dropIfExists('migration_owned_widgets');
        }
    }

    public function testPretendRollbackNoPendingAndSkippedBatchesRunZeroCatalogQueries(): void
    {
        $unclassifiedPath = $this->createMigrationDirectory([
            '2026_12_15_000003_create_unclassified_audit_table.php' => <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('migration_pretend_audit', function (Blueprint $table): void {
                            $table->uuid('id')->primary();
                        });
                    }

                    public function down(): void
                    {
                        Schema::dropIfExists('migration_pretend_audit');
                    }
                };
                PHP,
        ]);

        $skippedPath = $this->createMigrationDirectory([
            '2026_12_15_000004_skipped_migration.php' => <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;

                return new class extends Migration {
                    public function shouldRun(): bool
                    {
                        return false;
                    }

                    public function up(): void
                    {
                    }
                };
                PHP,
        ]);

        // Pre-existing unclassified table ensures a catalog scan would warn if triggered.
        Schema::create('migration_existing_unclassified', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });

        try {
            $queries = [];
            DB::connection()->listen(static function (QueryExecuted $query) use (&$queries): void {
                $queries[] = $query->sql;
            });

            // 1. Pretend run
            $queries = [];
            Artisan::call('migrate', [
                '--path' => $unclassifiedPath,
                '--realpath' => true,
                '--pretend' => true,
            ]);
            $this->assertStringNotContainsString('Unclassified tables found', Artisan::output());
            $this->assertFalse($this->hasCatalogScan($queries));

            // 2. All-skipped batch (shouldRun() === false)
            $queries = [];
            Artisan::call('migrate', [
                '--path' => $skippedPath,
                '--realpath' => true,
            ]);
            $this->assertStringNotContainsString('Unclassified tables found', Artisan::output());
            $this->assertFalse($this->hasCatalogScan($queries));

            // 3. Apply upward, then verify no-pending and rollback skip catalog scans
            Artisan::call('migrate', [
                '--path' => $unclassifiedPath,
                '--realpath' => true,
            ]);
            $this->assertStringContainsString('migration_pretend_audit', Artisan::output());

            $queries = [];
            Artisan::call('migrate', [
                '--path' => $unclassifiedPath,
                '--realpath' => true,
            ]);
            $this->assertStringNotContainsString('Unclassified tables found', Artisan::output());
            $this->assertFalse($this->hasCatalogScan($queries));

            $queries = [];
            Artisan::call('migrate:rollback', [
                '--path' => $unclassifiedPath,
                '--realpath' => true,
                '--step' => 1,
            ]);
            $this->assertStringNotContainsString('Unclassified tables found', Artisan::output());
            $this->assertFalse($this->hasCatalogScan($queries));
        } finally {
            Schema::dropIfExists('migration_pretend_audit');
            Schema::dropIfExists('migration_existing_unclassified');
        }
    }

    public function testUnrelatedDatabaseMigrationDoesNotWarnOrInspectTenantDatabase(): void
    {
        $database = $this->app->make(DatabaseManager::class);
        $database->purge('unrelated_migrate_db');

        config()->set('database.connections.unrelated_migrate_db', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]);

        $path = $this->createMigrationDirectory([
            '2026_12_15_000005_create_unrelated_table.php' => <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('unrelated_records', function (Blueprint $table): void {
                            $table->uuid('id')->primary();
                        });
                    }
                };
                PHP,
        ]);

        Schema::create('tenant_db_unclassified_probe', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });

        try {
            $tenantConnection = DB::connection()->getName();
            $tenantQueries = [];
            DB::connection()->listen(static function (QueryExecuted $query) use (&$tenantQueries, $tenantConnection): void {
                if ($query->connectionName === $tenantConnection) {
                    $tenantQueries[] = $query->sql;
                }
            });

            $exitCode = Artisan::call('migrate', [
                '--database' => 'unrelated_migrate_db',
                '--path' => $path,
                '--realpath' => true,
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertStringNotContainsString('Unclassified tables found', Artisan::output());
            $this->assertSame([], $tenantQueries);
        } finally {
            Schema::dropIfExists('tenant_db_unclassified_probe');
            $database->purge('unrelated_migrate_db');
        }
    }

    public function testBatchBeforeTenantsTableExistsEmitsNoWarning(): void
    {
        $defaultConnection = config('database.default');
        $database = $this->app->make(DatabaseManager::class);
        $database->purge('pre_root_migrate_db');

        config()->set([
            'database.default' => 'pre_root_migrate_db',
            'database.connections.pre_root_migrate_db' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);

        $path = $this->createMigrationDirectory([
            '2026_12_15_000006_create_early_table.php' => <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('early_unclassified', function (Blueprint $table): void {
                            $table->uuid('id')->primary();
                        });
                    }
                };
                PHP,
        ]);

        try {
            $exitCode = Artisan::call('migrate', [
                '--path' => $path,
                '--realpath' => true,
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertStringNotContainsString('Unclassified tables found', Artisan::output());
        } finally {
            config()->set('database.default', $defaultConnection);
            $database->purge('pre_root_migrate_db');
        }
    }

    #[TestWith([null, true], 'default')]
    #[TestWith(['tenant_pooled_alias::write', true], 'write route')]
    #[TestWith(['tenant_pooled_alias::read', false], 'read route')]
    public function testMigrationsConnectionRoutingMatchesTenantDatabase(?string $databaseOption, bool $expectsWarning): void
    {
        $defaultConnection = config('database.default');
        $database = $this->app->make(DatabaseManager::class);
        $database->purge('tenant_pooled_alias');

        $sqliteFile = $this->tempRoot . '/routed-' . Str::uuid7() . '.sqlite';
        touch($sqliteFile);

        config()->set([
            'database.default' => 'tenant_pooled_alias',
            'database.connections.tenant_direct_target' => [
                'driver' => 'sqlite',
                'database' => $sqliteFile,
                'foreign_key_constraints' => true,
            ],
            'database.connections.tenant_pooled_alias' => [
                'driver' => 'sqlite',
                'database' => $sqliteFile,
                'foreign_key_constraints' => true,
                'migrations_connection' => 'tenant_direct_target',
            ],
            'queue.connections.routed_db' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'custom_routed_jobs',
            ],
        ]);

        $path = $this->createMigrationDirectory([
            '2026_12_15_000007_create_routed_tables.php' => <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('tenants', function (Blueprint $table): void {
                            $table->uuid('id')->primary();
                        });
                        Schema::create('custom_routed_jobs', function (Blueprint $table): void {
                            $table->id();
                        });
                        Schema::create('routed_unclassified', function (Blueprint $table): void {
                            $table->uuid('id')->primary();
                        });
                    }
                };
                PHP,
        ]);

        $arguments = [
            '--path' => $path,
            '--realpath' => true,
        ];

        if ($databaseOption !== null) {
            $arguments['--database'] = $databaseOption;
        }

        try {
            $exitCode = Artisan::call('migrate', $arguments);
            $output = Artisan::output();

            $this->assertSame(0, $exitCode);

            if ($expectsWarning) {
                $this->assertStringContainsString('routed_unclassified', $output);
                $this->assertStringNotContainsString('custom_routed_jobs', $output);
            } else {
                $this->assertStringNotContainsString('Unclassified tables found', $output);
            }
        } finally {
            config()->set('database.default', $defaultConnection);
            $database->purge('tenant_pooled_alias');
            $database->purge('tenant_direct_target');
        }
    }

    /**
     * Create a temporary migration directory containing the given files.
     *
     * @param array<string, string> $files
     */
    protected function createMigrationDirectory(array $files): string
    {
        $directory = $this->tempRoot . '/migrations-' . Str::uuid7();
        $filesystem = new Filesystem;
        $filesystem->makeDirectory($directory, 0755, true);

        foreach ($files as $name => $contents) {
            $filesystem->put($directory . '/' . $name, $contents);
        }

        return $directory;
    }

    /**
     * Determine whether any recorded SQL statement was a schema catalog scan.
     *
     * @param list<string> $queries
     */
    protected function hasCatalogScan(array $queries): bool
    {
        return array_any(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'pragma_table_list')
                || str_contains($sql, 'table_xinfo'),
        );
    }
}
