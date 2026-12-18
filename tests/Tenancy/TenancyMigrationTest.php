<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Console\OutputStyle;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_any;
use function array_map;
use function count;
use function dirname;
use function glob;
use function Hypervel\Filesystem\glob_quote;
use function sort;
use function strcmp;
use function strlen;
use function strtolower;

#[WithConfig('database.default', 'testing')]
class TenancyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const array OWNED_TABLES = [
        'tenant_domains',
        'session_handoff_tokens',
        'impersonation_tokens',
        'tenant_access_grants',
    ];

    private const array CORE_TOKEN_TABLE_INDEXES = [
        'session_handoff_tokens' => 'session_handoff_tokens_tenant_id_index',
        'impersonation_tokens' => 'impersonation_tokens_tenant_id_index',
    ];

    private const array PORTABLE_IDENTIFIER_TABLES = [
        'tenants',
        'tenant_domains',
        'session_handoff_tokens',
        'impersonation_tokens',
        'tenant_purge_records',
        'tenant_access_grants',
        'notifications',
        'personal_access_tokens',
        'activity_log',
    ];

    private const string ACCESS_GRANT_MIGRATION = '2026_07_23_000500_create_tenant_access_grants_table.php';

    private const string SANCTUM_MIGRATION = '2023_08_03_000000_create_personal_access_tokens_table.php';

    private const string ACTIVITY_LOG_MIGRATION = '2026_08_04_000000_create_activity_log_table.php';

    /**
     * Assert installed tenant-owned tables have a tenant-leading index.
     */
    public function testInstalledTenantTablesHaveTenantLeadingIndexes(): void
    {
        foreach (self::OWNED_TABLES as $table) {
            $this->assertTrue(
                $this->hasTenantLeadingIndex($table),
                "Table [{$table}] does not have an index beginning with [tenant_id].",
            );
        }

        foreach (self::CORE_TOKEN_TABLE_INDEXES as $table => $index) {
            $this->assertTrue(Schema::hasIndex($table, $index));
        }

        $this->assertTrue(Schema::hasForeignKey('tenant_access_grants', ['tenant_id']));
        $this->assertTrue(Schema::hasIndex(
            'tenant_access_grants',
            ['tenant_id', 'subject_type', 'subject_id'],
            'unique',
        ));
    }

    /**
     * Assert the tenant root migration sorts ahead of standard skeleton user migrations and seeds the landlord.
     */
    public function testRootMigrationSortsFirstAndSeedsLandlord(): void
    {
        $files = array_map(basename(...), glob(glob_quote(dirname(__DIR__, 2) . '/src/tenancy/database/migrations') . '/*.php') ?: []);
        sort($files);
        $skeletonFiles = array_map(basename(...), glob(glob_quote(dirname(__DIR__, 2) . '/skeletons/hypervel/database/migrations') . '/*.php') ?: []);
        sort($skeletonFiles);

        $this->assertNotEmpty($skeletonFiles);
        $this->assertSame('0000_00_00_000000_create_tenants_table.php', $files[0] ?? null);
        $this->assertLessThan(0, strcmp($files[0], $skeletonFiles[0]));
        $this->assertTrue(DB::table('tenants')->where('id', Tenant::LANDLORD_KEY)->exists());
    }

    /**
     * Assert the access-grants migration runs only when the configured model uses the stock table,
     * and rollback still drops the stock table after a later config change.
     */
    public function testAccessGrantsMigrationShouldRunAndRollbackBehavior(): void
    {
        $migrationPath = dirname(__DIR__, 2) . '/src/tenancy/database/migrations/' . self::ACCESS_GRANT_MIGRATION;
        $migration = $this->packageMigration(self::ACCESS_GRANT_MIGRATION);

        $this->assertTrue($migration->shouldRun());

        config()->set('tenancy.access_grants.model', CustomTableMigrationAccessGrant::class);
        $this->assertFalse($migration->shouldRun());

        $output = new BufferedOutput;
        /** @var Migrator $migrator */
        $migrator = $this->app->make('migrator');
        $migrator->setOutput(new OutputStyle(new ArrayInput([]), $output));

        try {
            $migrator->runPending([$migrationPath], ['pretend' => true]);
            $rendered = $output->fetch();
            $this->assertStringContainsString($migrator->getMigrationName($migrationPath), $rendered);
            $this->assertStringContainsString('SKIPPED', $rendered);
            $this->assertStringNotContainsString('create table', strtolower($rendered));

            $migration->down();
            $this->assertFalse(Schema::hasTable('tenant_access_grants'));
        } finally {
            config()->set('tenancy.access_grants.model', TenantAccessGrant::class);
            if (! Schema::hasTable('tenant_access_grants')) {
                $migration->up();
            }
        }
    }

    /**
     * Assert token and access-grant migrations honor the configured morph key type and prefixed indexes.
     */
    #[DataProvider('morphKeyLayoutProvider')]
    public function testMigrationsFollowConfiguredMorphKeyTypeAndTablePrefixes(
        string $morphKeyType,
        string $expectedColumnType,
    ): void {
        config()->set('database.connections.tenancy_prefixed', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => 'app_',
            'prefix_indexes' => true,
            'foreign_key_constraints' => true,
        ]);

        SchemaBuilder::defaultMorphKeyType($morphKeyType);
        $previousDefault = config()->string('database.default');
        config()->set('database.default', 'tenancy_prefixed');

        try {
            foreach ([
                '0000_00_00_000000_create_tenants_table.php',
                '2026_07_23_000200_create_session_handoff_tokens_table.php',
                '2026_07_23_000300_create_impersonation_tokens_table.php',
                self::ACCESS_GRANT_MIGRATION,
            ] as $file) {
                $this->packageMigration($file)->up();
            }

            $schema = Schema::connection('tenancy_prefixed');

            $this->assertSame($expectedColumnType, $schema->getColumnType('session_handoff_tokens', 'user_id'));
            $this->assertSame($expectedColumnType, $schema->getColumnType('impersonation_tokens', 'user_id'));
            $this->assertSame($expectedColumnType, $schema->getColumnType('impersonation_tokens', 'source_actor_id'));
            $this->assertSame($expectedColumnType, $schema->getColumnType('tenant_access_grants', 'subject_id'));

            $this->assertTrue($schema->hasIndex('session_handoff_tokens', 'app_session_handoff_tokens_tenant_id_index'));
            $this->assertTrue($schema->hasIndex('impersonation_tokens', 'app_impersonation_tokens_tenant_id_index'));
        } finally {
            config()->set('database.default', $previousDefault);
        }
    }

    /**
     * Provide morph key layouts and their expected SQLite column type names.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function morphKeyLayoutProvider(): iterable
    {
        yield 'integer' => ['int', 'integer'];
        yield 'uuid' => ['uuid', 'varchar'];
        yield 'ulid' => ['ulid', 'varchar'];
    }

    /**
     * Assert generated and package tenancy migrations are portable and exactly reversible.
     */
    public function testPublishedMigrationsArePortableAndExactlyReversible(): void
    {
        $applied = [];
        $generatedNotificationMigrations = [];

        try {
            $this->artisan('make:notifications-table')->assertSuccessful();
            $generatedNotificationMigrations = glob(database_path('migrations/*_create_notifications_table.php')) ?: [];
            $this->assertCount(1, $generatedNotificationMigrations);

            /** @var Migration $notificationMigration */
            $notificationMigration = require $generatedNotificationMigrations[0];

            foreach ([
                $notificationMigration,
                $this->sanctumMigration(self::SANCTUM_MIGRATION),
                $this->activityLogMigration(self::ACTIVITY_LOG_MIGRATION),
            ] as $migration) {
                $migration->up();
                $applied[] = $migration;
            }

            foreach ([
                'tenant_access_grants',
                'notifications',
                'personal_access_tokens',
                'activity_log',
            ] as $table) {
                $this->assertTrue($this->hasTenantLeadingIndex($table));
                $this->assertTrue(Schema::hasForeignKey(
                    $table,
                    ['tenant_id'],
                ));
            }

            $this->assertTrue(Schema::hasColumn('notifications', 'tenant_id'));
            $this->assertTrue(Schema::hasIndex(
                'notifications',
                'notifications_tenant_notifiable_index',
            ));
            $this->assertTrue(Schema::hasIndex(
                'notifications',
                ['tenant_id', 'notifiable_type', 'notifiable_id', 'created_at'],
            ));
            $this->assertFalse(Schema::hasIndex(
                'notifications',
                ['notifiable_type', 'notifiable_id'],
            ));

            $this->assertSame('varchar', Schema::getColumnType('activity_log', 'id'));
            $this->assertTrue(Schema::hasIndex(
                'activity_log',
                'activity_log_tenant_created_at_id_index',
            ));
            $this->assertFalse(Schema::hasIndex('activity_log', ['tenant_id']));

            $this->assertPortableIdentifierBudget();

            $this->reverseMigrations($applied);

            $this->assertFalse(Schema::hasTable('personal_access_tokens'));
            $this->assertFalse(Schema::hasTable('notifications'));
            $this->assertFalse(Schema::hasTable('activity_log'));
        } finally {
            $this->reverseMigrations($applied);
            Schema::dropIfExists('notifications');
            Schema::dropIfExists('activity_log');

            $files = new Filesystem;
            foreach ($generatedNotificationMigrations as $file) {
                $files->delete($file);
            }
        }
    }

    /**
     * Assert every package index leaves the full supported prefix budget.
     */
    private function assertPortableIdentifierBudget(): void
    {
        foreach (self::PORTABLE_IDENTIFIER_TABLES as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                if ($index['primary']) {
                    continue;
                }

                $this->assertLessThanOrEqual(
                    54,
                    strlen($index['name']),
                    "Index [{$index['name']}] on [{$table}] exceeds 54 bytes.",
                );
            }
        }
    }

    /**
     * Determine whether a table has an index beginning with its tenant key.
     */
    private function hasTenantLeadingIndex(string $table): bool
    {
        return array_any(
            Schema::getIndexes($table),
            static fn (array $index): bool => ! $index['partial']
                && ($index['key_columns'][0] ?? null) === 'tenant_id',
        );
    }

    /**
     * Reverse applied migrations in dependency order.
     *
     * @param list<Migration> $migrations
     */
    private function reverseMigrations(array &$migrations): void
    {
        for ($index = count($migrations) - 1; $index >= 0; --$index) {
            $migration = $migrations[$index];
            unset($migrations[$index]);
            $migration->down();
        }
    }

    /**
     * Load a package tenancy migration.
     */
    private function packageMigration(string $file): Migration
    {
        $migration = require dirname(__DIR__, 2)
            . "/src/tenancy/database/migrations/{$file}";

        return $migration;
    }

    /**
     * Load a Sanctum migration.
     */
    private function sanctumMigration(string $file): Migration
    {
        $migration = require dirname(__DIR__, 2)
            . "/src/sanctum/database/migrations/{$file}";

        return $migration;
    }

    /**
     * Load an Activity Log migration.
     */
    private function activityLogMigration(string $file): Migration
    {
        $migration = require dirname(__DIR__, 2)
            . "/src/activity-log/database/publish/{$file}";

        return $migration;
    }
}

class CustomTableMigrationAccessGrant extends TenantAccessGrant
{
    protected ?string $table = 'app_tenant_access_grants';
}
