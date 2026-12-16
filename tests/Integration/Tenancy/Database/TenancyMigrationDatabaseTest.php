<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database;

use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\FrameworkGlobalTables;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;
use RuntimeException;
use Throwable;

use function array_any;
use function array_filter;
use function array_find;
use function array_slice;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function hash;
use function implode;
use function in_array;
use function random_bytes;
use function sort;
use function sprintf;
use function strlen;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenancyMigrationDatabaseTest extends TestCase
{
    use InteractsWithTenancyDatabases;

    /**
     * The tables owned by this test in dependency order.
     *
     * @var list<string>
     */
    private const array TABLES = [
        'tenants',
        'tenant_domains',
        'session_handoff_tokens',
        'impersonation_tokens',
        'tenant_purge_records',
        'tenant_access_grants',
        'notifications',
        'personal_access_tokens',
    ];

    /**
     * The complete tenancy migrations in timestamp and dependency order.
     *
     * @var list<string>
     */
    private const array MIGRATIONS = [
        'tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php',
        'tenancy/database/migrations/2026_07_23_000100_create_tenant_domains_table.php',
        'tenancy/database/migrations/2026_07_23_000200_create_session_handoff_tokens_table.php',
        'tenancy/database/migrations/2026_07_23_000300_create_impersonation_tokens_table.php',
        'tenancy/database/migrations/2026_07_23_000400_create_tenant_purge_records_table.php',
        'tenancy/database/migrations/2026_07_23_000500_create_tenant_access_grants_table.php',
        'tenancy/database/publish/2026_07_23_000600_add_tenant_id_to_notifications_table.php',
        'sanctum/database/migrations/2023_08_03_000000_create_personal_access_tokens_table.php',
    ];

    /**
     * Tables whose tenant foreign key needs a tenant-leading child index.
     *
     * @var list<string>
     */
    private const array TENANT_OWNED_TABLES = [
        'tenant_domains',
        'session_handoff_tokens',
        'impersonation_tokens',
        'tenant_access_grants',
        'notifications',
        'personal_access_tokens',
    ];

    private const array TOKEN_TABLE_INDEXES = [
        'session_handoff_tokens' => 'session_handoff_tokens_tenant_id_index',
        'impersonation_tokens' => 'impersonation_tokens_tenant_id_index',
    ];

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
        ];
    }

    /**
     * Prove published and additive tenancy migrations preserve query-owned indexes.
     */
    public function testTenantOwnershipIndexesAcrossSupportedDatabases(): void
    {
        $database = $this->app->make(DatabaseManager::class);
        $config = $this->app->make(ConfigRepository::class);
        $connectionName = $database->getDefaultConnection();
        $driver = $database->connection()->getDriverName();
        $runConnection = "tenancy_schema_{$driver}_" . bin2hex(random_bytes(4));
        $configuration = $config->array(
            "database.connections.{$connectionName}",
        );
        $tablePrefix = 't_' . bin2hex(random_bytes(3)) . '_';
        $this->assertSame(9, strlen($tablePrefix));
        $configuration['prefix'] = $tablePrefix;
        $configuration['prefix_indexes'] = true;
        $config->set("database.connections.{$runConnection}", $configuration);
        $database->purge($runConnection);

        try {
            $database->usingConnection(
                $runConnection,
                function () use (
                    $database,
                    $driver,
                    $runConnection,
                    $tablePrefix,
                ): void {
                    $connection = $database->connection($runConnection);
                    $schema = $connection->getSchemaBuilder();
                    $this->assertTenancyDatabaseEngine($connection, $driver);

                    if ($driver === 'sqlite') {
                        $schema->enableForeignKeyConstraints();
                    }

                    $schema->create('notifications', static function (Blueprint $table): void {
                        $table->uuid('id')->primary();
                        $table->timestamp('created_at')->nullable();
                    });
                    $migrations = $this->loadMigrations();
                    $applied = [];

                    try {
                        $applied = $this->migrateUp($migrations);
                        $this->assertCompleteSchema(
                            $schema,
                            $driver,
                            $tablePrefix,
                        );
                        $this->assertPortableFutureDates(
                            $connection,
                            $schema,
                            $driver,
                        );

                        $this->migrateDown($applied);

                        foreach (self::TABLES as $table) {
                            if ($table === 'notifications') {
                                $this->assertFalse($schema->hasColumn(
                                    $table,
                                    'tenant_id',
                                ));
                                continue;
                            }

                            $this->assertFalse($schema->hasTable($table));
                        }

                        $applied = $this->migrateUp($migrations);
                        $this->assertCompleteSchema(
                            $schema,
                            $driver,
                            $tablePrefix,
                        );
                        $this->assertPortableFutureDates(
                            $connection,
                            $schema,
                            $driver,
                        );
                    } finally {
                        try {
                            $this->migrateDown($applied);
                        } finally {
                            $this->dropMigrationTables($schema, self::TABLES);
                        }
                    }
                },
            );
        } finally {
            $database->purge($runConnection);
        }
    }

    public function testCleanupSweepsTablesAfterDownFailure(): void
    {
        $schema = $this->app
            ->make(DatabaseManager::class)
            ->connection()
            ->getSchemaBuilder();
        $tables = [
            'tenancy_cleanup_parent',
            'tenancy_cleanup_child',
        ];

        $this->dropMigrationTables($schema, $tables);
        Schema::create(
            $tables[0],
            static function (Blueprint $table): void {
                $table->id();
            },
        );
        Schema::create(
            $tables[1],
            static function (Blueprint $table): void {
                $table->id();
            },
        );

        $migrations = [
            new class extends Migration {
                /**
                 * Reverse the migration.
                 */
                public function down(): void
                {
                    Schema::dropIfExists('tenancy_cleanup_parent');
                }
            },
            new class extends Migration {
                /**
                 * Reverse the migration.
                 */
                public function down(): void
                {
                    throw new RuntimeException('Expected migration cleanup failure.');
                }
            },
        ];
        $failure = null;

        try {
            try {
                $this->migrateDown($migrations);
            } finally {
                $this->dropMigrationTables($schema, $tables);
            }
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }

        $this->assertSame(
            'Expected migration cleanup failure.',
            $failure?->getMessage(),
        );
        $this->assertSame([], $migrations);
        $this->assertFalse(Schema::hasTable($tables[0]));
        $this->assertFalse(Schema::hasTable($tables[1]));
    }

    /**
     * Prove lightweight unclassifiedTables() resolves tenant_id accurately with prefixes across all supported databases.
     */
    public function testLightweightUnclassifiedTablesWorksAcrossSupportedDatabasesWithPrefix(): void
    {
        $database = $this->app->make(DatabaseManager::class);
        $config = $this->app->make(ConfigRepository::class);
        $defaultConnection = $database->getDefaultConnection();
        $driver = $database->connection()->getDriverName();
        $runConnection = "tenancy_unclassified_{$driver}_" . bin2hex(random_bytes(4));
        $configuration = $config->array("database.connections.{$defaultConnection}");
        $tablePrefix = 'u_' . bin2hex(random_bytes(3)) . '_';
        $configuration['prefix'] = $tablePrefix;
        $configuration['prefix_indexes'] = true;
        $config->set("database.connections.{$runConnection}", $configuration);
        $database->purge($runConnection);

        $connection = $database->connection($runConnection);
        $schema = $connection->getSchemaBuilder();

        try {
            $database->usingConnection($runConnection, function () use ($database, $config, $schema, $runConnection): void {
                $previousDefault = $config->string('database.default');
                $config->set('database.default', $runConnection);

                try {
                    $schema->create('tenants', static function (Blueprint $table): void {
                        $table->uuid('id')->primary();
                    });
                    $schema->create('owned_items', static function (Blueprint $table): void {
                        $table->uuid('id')->primary();
                        $table->uuid('tenant_id');
                    });
                    $schema->create('jobs', static function (Blueprint $table): void {
                        $table->id();
                    });
                    $schema->create('unclassified_items', static function (Blueprint $table): void {
                        $table->uuid('id')->primary();
                    });

                    $graph = new TenantTableGraph(
                        $database,
                        $config,
                        new TenantTablePolicyRegistrar($config),
                        $this->app,
                        new FrameworkGlobalTables($config),
                    );

                    $unclassified = $graph->unclassifiedTables();

                    $this->assertContains('unclassified_items', $unclassified);
                    $this->assertNotContains('tenants', $unclassified);
                    $this->assertNotContains('owned_items', $unclassified);
                    $this->assertNotContains('jobs', $unclassified);
                } finally {
                    $config->set('database.default', $previousDefault);
                    $this->dropMigrationTables($schema, [
                        'unclassified_items',
                        'jobs',
                        'owned_items',
                        'tenants',
                    ]);
                }
            });
        } finally {
            $database->purge($runConnection);
        }
    }

    /**
     * Assert the complete tenancy schema and its portable identifiers.
     */
    private function assertCompleteSchema(
        SchemaBuilder $schema,
        string $driver,
        string $identifierPrefix,
    ): void {
        foreach (self::TABLES as $table) {
            $this->assertTrue($schema->hasTable($table));
            $this->assertForeignKeysHaveLeadingIndexes($schema, $table);
        }

        foreach (self::TENANT_OWNED_TABLES as $table) {
            $this->assertTrue($schema->hasColumn($table, 'tenant_id'));
            $this->assertNotSame(
                [],
                $this->tenantLeadingIndexes($schema, $table),
            );
            $this->assertTrue($schema->hasForeignKey($table, ['tenant_id']));
        }

        $this->assertTenantIndexIsExplicitAndNonRedundant(
            $schema,
            'session_handoff_tokens',
            $identifierPrefix . self::TOKEN_TABLE_INDEXES['session_handoff_tokens'],
        );
        $this->assertTenantIndexIsExplicitAndNonRedundant(
            $schema,
            'impersonation_tokens',
            $identifierPrefix . self::TOKEN_TABLE_INDEXES['impersonation_tokens'],
        );
        $this->assertSame(
            [['tenant_id', 'created_at']],
            $this->tenantLeadingIndexes($schema, 'notifications'),
        );
        $expiryIndex = array_find(
            $schema->getIndexes('personal_access_tokens'),
            static fn (array $index): bool => $index['name'] === $identifierPrefix . 'personal_access_tokens_expires_at_index',
        );
        $this->assertNotNull($expiryIndex);
        $this->assertSame(['expires_at'], $expiryIndex['columns']);
        $this->assertSame(
            in_array($driver, ['pgsql', 'sqlite'], true),
            $expiryIndex['partial'],
        );

        $this->assertIdentifiersArePrefixedAndPortable(
            $schema,
            $driver,
            $identifierPrefix,
        );
    }

    /**
     * Assert expiry and eligibility instants retain their portable range.
     */
    private function assertPortableFutureDates(
        ConnectionInterface $connection,
        SchemaBuilder $schema,
        string $driver,
    ): void {
        $dateTimeType = $driver === 'pgsql' ? 'timestamp' : 'datetime';

        foreach ([
            'tenants' => 'purge_eligible_at',
            'session_handoff_tokens' => 'expires_at',
            'impersonation_tokens' => 'expires_at',
            'personal_access_tokens' => 'expires_at',
        ] as $table => $column) {
            $metadata = collect($schema->getColumns($table))->keyBy('name');

            $this->assertSame($dateTimeType, $metadata[$column]['type_name']);
        }

        $future = '2040-01-02 03:04:05';
        $userId = 1;
        $sourceActorId = 2;
        $tokenableId = 3;
        $handoffId = (string) Str::uuid7();
        $impersonationId = (string) Str::uuid7();

        $connection->table('tenants')
            ->where('id', Tenant::LANDLORD_KEY)
            ->update(['purge_eligible_at' => $future]);
        $connection->table('session_handoff_tokens')->insert([
            'id' => $handoffId,
            'token_hash' => hash('sha256', "handoff-{$driver}"),
            'tenant_id' => Tenant::LANDLORD_KEY,
            'source_host' => 'source.example.com',
            'target_host' => 'target.example.com',
            'guard' => 'web',
            'provider' => 'users',
            'user_id' => $userId,
            'expires_at' => $future,
        ]);
        $connection->table('impersonation_tokens')->insert([
            'id' => $impersonationId,
            'token_hash' => hash('sha256', "impersonation-{$driver}"),
            'tenant_id' => Tenant::LANDLORD_KEY,
            'source_actor_type' => 'user',
            'source_actor_id' => $sourceActorId,
            'source_guard' => 'web',
            'source_host' => 'source.example.com',
            'target_host' => 'target.example.com',
            'target_guard' => 'web',
            'target_provider' => 'users',
            'user_id' => $userId,
            'expires_at' => $future,
        ]);
        $connection->table('personal_access_tokens')->insert([
            'tokenable_type' => 'user',
            'tokenable_id' => $tokenableId,
            'tenant_id' => Tenant::LANDLORD_KEY,
            'name' => 'Future expiry',
            'token' => hash('sha256', "personal-access-{$driver}"),
            'expires_at' => $future,
        ]);

        foreach ([
            ['tenants', 'id', Tenant::LANDLORD_KEY, 'purge_eligible_at'],
            ['session_handoff_tokens', 'id', $handoffId, 'expires_at'],
            ['impersonation_tokens', 'id', $impersonationId, 'expires_at'],
            ['personal_access_tokens', 'token', hash('sha256', "personal-access-{$driver}"), 'expires_at'],
        ] as [$table, $key, $value, $column]) {
            $this->assertSame(
                $future,
                $connection->table($table)->where($key, $value)->value($column),
            );
        }
    }

    /**
     * Assert every foreign key has its query-owned child index.
     */
    private function assertForeignKeysHaveLeadingIndexes(
        SchemaBuilder $schema,
        string $table,
    ): void {
        $indexes = $schema->getIndexes($table);

        foreach ($schema->getForeignKeys($table) as $foreignKey) {
            $this->assertTrue(
                array_any(
                    $indexes,
                    static fn (array $index): bool => array_slice(
                        $index['columns'],
                        0,
                        count($foreignKey['columns']),
                    ) === $foreignKey['columns'],
                ),
                sprintf(
                    'Foreign key [%s.%s] has no child index beginning with [%s].',
                    $table,
                    $foreignKey['name'] ?? implode('_', $foreignKey['columns']),
                    implode(', ', $foreignKey['columns']),
                ),
            );
        }
    }

    /**
     * Assert emitted database identifiers use the run prefix and byte budget.
     */
    private function assertIdentifiersArePrefixedAndPortable(
        SchemaBuilder $schema,
        string $driver,
        string $identifierPrefix,
    ): void {
        $indexCount = 0;
        $foreignKeyCount = 0;

        foreach (self::TABLES as $table) {
            foreach ($schema->getIndexes($table) as $index) {
                if ($index['primary']) {
                    continue;
                }

                ++$indexCount;
                $this->assertStringStartsWith(
                    $identifierPrefix,
                    $index['name'],
                );
                $this->assertLessThanOrEqual(63, strlen($index['name']));
            }

            foreach ($schema->getForeignKeys($table) as $foreignKey) {
                if ($foreignKey['name'] === null) {
                    continue;
                }

                ++$foreignKeyCount;
                $this->assertStringStartsWith(
                    $identifierPrefix,
                    $foreignKey['name'],
                );
                $this->assertLessThanOrEqual(
                    63,
                    strlen($foreignKey['name']),
                );
            }
        }

        $this->assertGreaterThan(0, $indexCount);

        if ($driver !== 'sqlite') {
            $this->assertGreaterThan(0, $foreignKeyCount);
        }
    }

    /**
     * Assert a standalone tenant index is explicit and not redundant.
     */
    private function assertTenantIndexIsExplicitAndNonRedundant(
        SchemaBuilder $schema,
        string $table,
        string $name,
    ): void {
        $tenantIndexes = array_values(array_filter(
            $schema->getIndexes($table),
            static fn (array $index): bool => ($index['columns'][0] ?? null)
                === 'tenant_id',
        ));
        $standalone = array_find(
            $tenantIndexes,
            static fn (array $index): bool => $index['columns'] === ['tenant_id'],
        );

        if ($standalone === null) {
            return;
        }

        $this->assertCount(
            1,
            $tenantIndexes,
            "Table [{$table}] has a redundant standalone tenant index.",
        );
        $this->assertSame($name, $standalone['name']);
    }

    /**
     * Return indexes beginning with the tenant key.
     *
     * @return list<list<string>>
     */
    private function tenantLeadingIndexes(
        SchemaBuilder $schema,
        string $table,
    ): array {
        $indexes = [];

        foreach ($schema->getIndexes($table) as $index) {
            if (($index['columns'][0] ?? null) === 'tenant_id') {
                $indexes[] = $index['columns'];
            }
        }

        sort($indexes);

        return $indexes;
    }

    /**
     * Load the complete tenancy migration set.
     *
     * @return list<Migration>
     */
    private function loadMigrations(): array
    {
        $migrations = [];

        foreach (self::MIGRATIONS as $path) {
            $migrations[] = $this->migration($path);
        }

        return $migrations;
    }

    /**
     * Apply migrations and return those that completed.
     *
     * @param list<Migration> $migrations
     * @return list<Migration>
     */
    private function migrateUp(array $migrations): array
    {
        $applied = [];

        try {
            foreach ($migrations as $migration) {
                $migration->up();
                $applied[] = $migration;
            }
        } catch (Throwable $exception) {
            try {
                $this->migrateDown($applied);
            } catch (Throwable) {
                // Preserve the migration failure when best-effort cleanup also fails.
            }

            throw $exception;
        }

        return $applied;
    }

    /**
     * Reverse migrations in dependency order.
     *
     * @param list<Migration> $migrations
     */
    private function migrateDown(array &$migrations): void
    {
        $failure = null;

        for ($index = count($migrations) - 1; $index >= 0; --$index) {
            $migration = $migrations[$index];
            unset($migrations[$index]);

            try {
                $migration->down();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Drop every test-owned table independently of migration rollback.
     *
     * @param list<string> $tables
     */
    private function dropMigrationTables(
        SchemaBuilder $schema,
        array $tables,
    ): void {
        $failure = null;

        for ($index = count($tables) - 1; $index >= 0; --$index) {
            try {
                $schema->dropIfExists($tables[$index]);
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Load a tenancy migration.
     */
    private function migration(string $path): Migration
    {
        $migration = require dirname(__DIR__, 4)
            . "/src/{$path}";

        return $migration;
    }
}
