<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\TestWith;

use function array_any;
use function count;
use function dirname;
use function strlen;

#[WithConfig('database.default', 'testing')]
class TenancyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const array OWNED_TABLES = [
        'tenant_domains',
        'session_handoff_tokens',
        'impersonation_tokens',
    ];

    private const array CORE_TOKEN_TABLE_INDEXES = [
        'session_handoff_tokens' => 'session_handoff_tokens_tenant_id_index',
        'impersonation_tokens' => 'impersonation_tokens_tenant_id_index',
    ];

    private const array ADDITIVE_TOKEN_TABLE_INDEXES = [
        'session_handoff_tokens' => 'session_handoff_tokens_tenant_lookup_index',
        'impersonation_tokens' => 'impersonation_tokens_tenant_lookup_index',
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
    ];

    private const string ACCESS_GRANT_MIGRATION = '2026_07_23_000500_create_tenant_access_grants_table.php';

    private const string NOTIFICATION_MIGRATION = '2026_07_23_000600_add_tenant_id_to_notifications_table.php';

    private const string PERSONAL_ACCESS_TOKEN_MIGRATION = '2026_07_23_000700_create_tenant_bound_personal_access_tokens_table.php';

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
            $this->assertFalse(Schema::hasIndex(
                $table,
                self::ADDITIVE_TOKEN_TABLE_INDEXES[$table],
            ));
        }
    }

    /**
     * Assert the token-table index migration can be reversed and reapplied.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTokenTableIndexMigrationCanBeReversedAndReapplied(bool $partialIndex): void
    {
        $migration = $this->tokenTableIndexMigration();

        $this->dropTokenTableIndexes(self::CORE_TOKEN_TABLE_INDEXES);

        try {
            if ($partialIndex) {
                foreach (self::CORE_TOKEN_TABLE_INDEXES as $table => $index) {
                    Schema::table($table, static function (Blueprint $table) use ($index): void {
                        $table->index('tenant_id', $index)->whereNotNull('expires_at');
                    });
                }
            }

            $migration->up();

            foreach (self::ADDITIVE_TOKEN_TABLE_INDEXES as $table => $index) {
                $this->assertTrue(Schema::hasIndex($table, $index));
            }

            $migration->down();

            foreach (self::ADDITIVE_TOKEN_TABLE_INDEXES as $table => $index) {
                $this->assertFalse(Schema::hasIndex($table, $index));
            }

            $migration->up();

            foreach (self::ADDITIVE_TOKEN_TABLE_INDEXES as $table => $index) {
                $this->assertTrue(Schema::hasIndex($table, $index));
            }
        } finally {
            $migration->down();
            if ($partialIndex) {
                $this->dropTokenTableIndexes(self::CORE_TOKEN_TABLE_INDEXES);
            }
            $this->createTokenTableIndexes(self::CORE_TOKEN_TABLE_INDEXES);
        }
    }

    /**
     * Assert the additive migration preserves existing covering indexes.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTokenTableIndexMigrationPreservesExistingCoveringIndexes(bool $expression): void
    {
        $migration = $this->tokenTableIndexMigration();
        $coveringIndexes = [
            'session_handoff_tokens' => 'session_handoff_tokens_tenant_expiry_index',
            'impersonation_tokens' => 'impersonation_tokens_tenant_expiry_index',
        ];

        $this->dropTokenTableIndexes(self::CORE_TOKEN_TABLE_INDEXES);

        try {
            foreach ($coveringIndexes as $table => $index) {
                Schema::table($table, static function (Blueprint $table) use ($index, $expression): void {
                    if ($expression) {
                        $table->rawIndex('tenant_id, lower(id)', $index);
                    } else {
                        $table->index(['tenant_id', 'expires_at'], $index);
                    }
                });
            }

            $migration->up();

            foreach (self::ADDITIVE_TOKEN_TABLE_INDEXES as $table => $index) {
                $this->assertFalse(Schema::hasIndex($table, $index));
            }

            $migration->down();

            foreach ($coveringIndexes as $table => $index) {
                $this->assertTrue(Schema::hasIndex($table, $index));
            }
        } finally {
            foreach ($coveringIndexes as $table => $index) {
                if (! Schema::hasIndex($table, $index)) {
                    continue;
                }

                Schema::table($table, static function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }

            $this->createTokenTableIndexes(self::CORE_TOKEN_TABLE_INDEXES);
        }
    }

    /**
     * Assert published tenancy migrations are portable and exactly reversible.
     */
    public function testPublishedMigrationsArePortableAndExactlyReversible(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->timestamp('created_at')->nullable();
        });
        $applied = [];

        try {
            foreach ([
                self::ACCESS_GRANT_MIGRATION,
                self::NOTIFICATION_MIGRATION,
                self::PERSONAL_ACCESS_TOKEN_MIGRATION,
            ] as $file) {
                $migration = $this->publishedMigration($file);
                $migration->up();
                $applied[] = $migration;
            }

            foreach ([
                'tenant_access_grants',
                'notifications',
                'personal_access_tokens',
            ] as $table) {
                $this->assertTrue($this->hasTenantLeadingIndex($table));
                $this->assertTrue(Schema::hasForeignKey(
                    $table,
                    ['tenant_id'],
                ));
            }

            $this->assertTrue(Schema::hasIndex(
                'tenant_access_grants',
                ['tenant_id', 'subject_type', 'subject_id'],
                'unique',
            ));

            $this->assertTrue(Schema::hasColumn('notifications', 'tenant_id'));
            $this->assertTrue(Schema::hasIndex(
                'notifications',
                ['tenant_id', 'created_at'],
            ));

            $this->assertPortableIdentifierBudget();

            $this->reverseMigrations($applied);

            $this->assertFalse(Schema::hasTable('tenant_access_grants'));
            $this->assertFalse(Schema::hasTable('personal_access_tokens'));
            $this->assertFalse(Schema::hasColumn('notifications', 'tenant_id'));
            $this->assertFalse(Schema::hasIndex(
                'notifications',
                ['tenant_id', 'created_at'],
            ));
            $this->assertFalse(Schema::hasForeignKey(
                'notifications',
                ['tenant_id'],
            ));
            $this->assertTrue(Schema::hasColumn('notifications', 'created_at'));
        } finally {
            $this->reverseMigrations($applied);
            Schema::dropIfExists('notifications');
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
     * Drop the named token-table indexes.
     *
     * @param array<string, string> $indexes
     */
    private function dropTokenTableIndexes(array $indexes): void
    {
        foreach ($indexes as $table => $index) {
            Schema::table($table, static function (Blueprint $table) use ($index): void {
                $table->dropIndex($index);
            });
        }
    }

    /**
     * Create the named token-table tenant indexes.
     *
     * @param array<string, string> $indexes
     */
    private function createTokenTableIndexes(array $indexes): void
    {
        foreach ($indexes as $table => $index) {
            Schema::table($table, static function (Blueprint $table) use ($index): void {
                $table->index('tenant_id', $index);
            });
        }
    }

    /**
     * Load the token-table index migration.
     */
    private function tokenTableIndexMigration(): Migration
    {
        $migration = require dirname(__DIR__, 2)
            . '/src/tenancy/database/migrations/2026_08_10_000000_add_tenant_indexes_to_token_tables.php';

        return $migration;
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
     * Load a published tenancy migration.
     */
    private function publishedMigration(string $file): Migration
    {
        $migration = require dirname(__DIR__, 2)
            . "/src/tenancy/database/publish/{$file}";

        return $migration;
    }
}
