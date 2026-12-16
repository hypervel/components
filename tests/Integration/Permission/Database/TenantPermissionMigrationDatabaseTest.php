<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Permission\Database;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Auth\Access\Authorizable;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Permission\Support\PermissionPartition;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_any;
use function array_column;
use function array_diff;
use function array_map;
use function array_values;
use function bin2hex;
use function dirname;
use function glob;
use function is_file;
use function random_bytes;
use function unlink;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantPermissionMigrationDatabaseTest extends TestCase
{
    use InteractsWithTenancyDatabases;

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
            PermissionServiceProvider::class,
        ];
    }

    /**
     * Define the integration test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.cache.store' => 'array',
        ]);
    }

    /**
     * @param array<string, string> $tableNames
     * @param array<string, string> $columnNames
     */
    #[DataProvider('migrationLayoutProvider')]
    public function testTenantPermissionMigrationBuildsValidSchemaIndexesAndCompositeForeignKeys(
        bool $teams,
        bool $uuidMorphKey,
        array $tableNames,
        array $columnNames,
    ): void {
        $this->withIsolatedTenantSchema(function (string $runConnection, string $driver) use ($teams, $uuidMorphKey, $tableNames, $columnNames): void {
            $config = $this->app->make(ConfigRepository::class);
            $config->set([
                'permission.teams' => $teams,
                'permission.table_names' => $tableNames,
                'permission.column_names' => $columnNames,
            ]);

            $permissionMigration = require dirname(__DIR__, 4) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php';

            try {
                if ($uuidMorphKey) {
                    Schema::morphUsingUuids();
                } else {
                    Schema::defaultMorphKeyType('int');
                }

                $permissionMigration->up();
                $schema = $this->app->make(DatabaseManager::class)->connection($runConnection)->getSchemaBuilder();

                // Both model pivot tables have the subject-leading index [morphKey, model_type, tenant_id]
                // and roles/permissions use UUID primary keys without a redundant standalone tenant_id index.
                $morphKey = $columnNames['model_morph_key'];
                $pivotRole = $columnNames['role_pivot_key'];
                $pivotPermission = $columnNames['permission_pivot_key'];

                $this->assertTrue($this->hasIndexColumns($schema, $tableNames['model_has_roles'], [$morphKey, 'model_type', 'tenant_id']));
                $this->assertTrue($this->hasIndexColumns($schema, $tableNames['model_has_permissions'], [$morphKey, 'model_type', 'tenant_id']));
                $this->assertTrue($this->hasIndexColumns($schema, $tableNames['role_has_permissions'], ['tenant_id', $pivotRole]));
                $this->assertFalse($this->hasIndexColumns($schema, $tableNames['roles'], ['tenant_id']));
                $this->assertFalse($this->hasIndexColumns($schema, $tableNames['permissions'], ['tenant_id']));

                if ($teams) {
                    $this->assertTrue($this->hasIndexColumns($schema, $tableNames['model_has_roles'], ['tenant_id', $pivotRole]));
                    $this->assertTrue($this->hasIndexColumns($schema, $tableNames['model_has_permissions'], ['tenant_id', $pivotPermission]));
                }

                // TenantTableGraph accepts all five Permission tables for archive portability.
                $nodes = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), null, 'table');
                foreach ($tableNames as $tableName) {
                    $this->assertArrayHasKey($tableName, $nodes);
                }

                // Verify same-tenant composite foreign key enforcement rejects cross-tenant role assignments.
                $first = Tenant::factory()->create(['slug' => 'alpha-' . bin2hex(random_bytes(3))]);
                $second = Tenant::factory()->create(['slug' => 'beta-' . bin2hex(random_bytes(3))]);

                $roleId = (string) Str::uuid7();
                $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);
                $roleRow = [
                    'id' => $roleId,
                    'tenant_id' => $first->id,
                    'name' => 'editor',
                    'guard_name' => 'web',
                ];
                if ($teams) {
                    $roleRow[$columnNames['team_foreign_key']] = 1;
                }
                $connection->table($tableNames['roles'])->insert($roleRow);

                $subjectId = $uuidMorphKey ? (string) Str::uuid7() : 42;
                $sameTenantPivot = [
                    'tenant_id' => $first->id,
                    $pivotRole => $roleId,
                    $morphKey => $subjectId,
                    'model_type' => 'App\Models\User',
                ];
                if ($teams) {
                    $sameTenantPivot[$columnNames['team_foreign_key']] = 1;
                }

                // Confirm the same-tenant row inserts cleanly so the cross-tenant failure proves FK enforcement.
                $connection->table($tableNames['model_has_roles'])->insert($sameTenantPivot);
                $this->assertSame(1, $connection->table($tableNames['model_has_roles'])->where('tenant_id', $first->id)->count());

                $crossTenantPivot = [
                    ...$sameTenantPivot,
                    'tenant_id' => $second->id,
                ];

                try {
                    $connection->table($tableNames['model_has_roles'])->insert($crossTenantPivot);
                    $this->fail("Expected cross-tenant composite FK rejection on [{$driver}].");
                } catch (QueryException $exception) {
                    $this->assertStringContainsStringIgnoringCase('foreign key', $exception->getMessage());
                    $this->assertSame(0, $connection->table($tableNames['model_has_roles'])->where('tenant_id', $second->id)->count());
                }
            } finally {
                try {
                    $permissionMigration->down();
                } finally {
                    Schema::defaultMorphKeyType('int');
                }
            }

            foreach ($tableNames as $tableName) {
                $this->assertFalse(Schema::hasTable($tableName));
            }
        }, 'p_');
    }

    /**
     * @return iterable<string, array{bool, bool, array<string, string>, array<string, string>}>
     */
    public static function migrationLayoutProvider(): iterable
    {
        yield 'default non-teams integer morph key' => [false, false, ...self::defaultLayout()];

        yield 'teams uuid morph key custom tables and columns' => [true, true, ...self::customLayout()];
    }

    /**
     * @param array<string, string> $tableNames
     * @param array<string, string> $columnNames
     */
    #[DataProvider('teamsUpgradeLayoutProvider')]
    public function testTeamsUpgradeStubUpgradesPopulatedTenantTablesAndEvictsAllPartitionCaches(
        array $tableNames,
        array $columnNames,
    ): void {
        $this->withIsolatedTenantSchema(function (string $runConnection, string $driver) use ($tableNames, $columnNames): void {
            $config = $this->app->make(ConfigRepository::class);
            $config->set([
                'permission.teams' => false,
                'permission.table_names' => $tableNames,
                'permission.column_names' => $columnNames,
                'tenancy.schema.global_tables' => ['permission_upgrade_users'],
            ]);

            $permissionMigration = require dirname(__DIR__, 4) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php';

            try {
                $permissionMigration->up();

                Schema::create('permission_upgrade_users', static function (Blueprint $table): void {
                    $table->id();
                    $table->string('name');
                });

                $registrar = $this->app->make(PermissionRegistrar::class);
                $registrar->initializeCache();

                $tenancy = $this->app->make(TenancyManager::class);
                $first = Tenant::factory()->create(['slug' => 'alpha-' . bin2hex(random_bytes(3))]);
                $second = Tenant::factory()->create(['slug' => 'beta-' . bin2hex(random_bytes(3))]);
                $user = PermissionUpgradeUser::query()->create(['name' => 'Dana']);
                // Populate non-team tenant roles, permissions, assignments, and warm caches for both tenants.
                $firstRoleId = $tenancy->forTenant($first, function () use ($user): string {
                    $role = Role::create(['name' => 'manager']);
                    $permission = Permission::create(['name' => 'projects.manage']);
                    $role->givePermissionTo($permission);
                    $user->assignRole($role);
                    $this->assertTrue($user->hasPermissionTo('projects.manage'));

                    return (string) $role->getKey();
                });

                $tenancy->forTenant($second, function () use ($user): void {
                    $role = Role::create(['name' => 'manager']);
                    $permission = Permission::create(['name' => 'reports.read']);
                    $role->givePermissionTo($permission);
                    $user->assignRole($role);
                    $this->assertTrue($user->hasPermissionTo('reports.read'));
                });

                $firstCatalogKey = $tenancy->forTenant($first, static fn (): string => $registrar->getCacheKey());
                $secondCatalogKey = $tenancy->forTenant($second, static fn (): string => $registrar->getCacheKey());
                $firstTokenKey = PermissionRegistrar::MODEL_CACHE_TOKEN_KEY . ':partition:' . (new PermissionPartition('tenant_id', $first->id))->cacheSegment();
                $secondTokenKey = PermissionRegistrar::MODEL_CACHE_TOKEN_KEY . ':partition:' . (new PermissionPartition('tenant_id', $second->id))->cacheSegment();

                $cache = $registrar->getCacheRepository();
                $this->assertNotNull($cache->get($firstCatalogKey));
                $this->assertNotNull($cache->get($secondCatalogKey));
                $this->assertNotNull($cache->get($firstTokenKey));
                $this->assertNotNull($cache->get($secondTokenKey));

                // Enable teams and generate + run the upgrade migration through permission:setup-teams.
                $config->set('permission.teams', true);
                $registrar->initializeCache();

                $beforeFiles = glob(database_path('migrations/*_add_teams_fields.php')) ?: [];
                $generatedPath = null;

                try {
                    $exitCode = Artisan::call('permission:setup-teams', ['--no-interaction' => true]);
                    $this->assertSame(0, $exitCode);

                    $afterFiles = glob(database_path('migrations/*_add_teams_fields.php')) ?: [];
                    $created = array_values(array_diff($afterFiles, $beforeFiles));
                    $this->assertCount(1, $created);
                    $generatedPath = $created[0];

                    (require $generatedPath)->up();
                    Role::flushGuardableColumns();
                } finally {
                    if ($generatedPath !== null && is_file($generatedPath)) {
                        unlink($generatedPath);
                    }
                }

                // Cache entries for both tenants were evicted without writing permanent forever tokens.
                $this->assertNull($cache->get($firstCatalogKey));
                $this->assertNull($cache->get($secondCatalogKey));
                $this->assertNull($cache->get($firstTokenKey));
                $this->assertNull($cache->get($secondTokenKey));

                // Upgraded schema preserves composite indexes, passes archive graph checks, and allows
                // same-named roles in distinct teams within one tenant while still blocking cross-tenant FKs.
                $pivotRole = $columnNames['role_pivot_key'];
                $pivotPermission = $columnNames['permission_pivot_key'];
                $teamKey = $columnNames['team_foreign_key'];
                $morphKey = $columnNames['model_morph_key'];

                $schema = $this->app->make(DatabaseManager::class)->connection($runConnection)->getSchemaBuilder();
                $this->assertTrue($this->hasIndexColumns($schema, $tableNames['model_has_roles'], ['tenant_id', $pivotRole]));
                $this->assertTrue($this->hasIndexColumns($schema, $tableNames['model_has_permissions'], ['tenant_id', $pivotPermission]));

                $nodes = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), null, 'table');
                $this->assertSame(['tenant_id', $teamKey, $pivotRole, $morphKey, 'model_type'], $nodes[$tableNames['model_has_roles']]->effectivePortableKey());
                $this->assertSame(['tenant_id', $teamKey, $pivotPermission, $morphKey, 'model_type'], $nodes[$tableNames['model_has_permissions']]->effectivePortableKey());

                $tenancy->forTenant($first, function () use ($user, $teamKey): void {
                    setPermissionsTeamId(1);
                    $this->assertTrue($user->hasRole('manager'));
                    $this->assertTrue($user->hasPermissionTo('projects.manage'));

                    $teamOneRole = Role::create(['name' => 'lead']);
                    $this->assertSame(1, $teamOneRole->{$teamKey});

                    setPermissionsTeamId(2);
                    $teamTwoRole = Role::create(['name' => 'lead']);
                    $this->assertSame(2, $teamTwoRole->{$teamKey});
                    $this->assertNotSame($teamOneRole->getKey(), $teamTwoRole->getKey());
                });

                $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);
                $sameTenantUpgradedPivot = [
                    'tenant_id' => $first->id,
                    $teamKey => 2,
                    $pivotRole => $firstRoleId,
                    $morphKey => $user->id,
                    'model_type' => PermissionUpgradeUser::class,
                ];
                $connection->table($tableNames['model_has_roles'])->insert($sameTenantUpgradedPivot);

                try {
                    $connection->table($tableNames['model_has_roles'])->insert([
                        ...$sameTenantUpgradedPivot,
                        'tenant_id' => $second->id,
                    ]);
                    $this->fail("Expected cross-tenant composite FK rejection after teams upgrade on [{$driver}].");
                } catch (QueryException $exception) {
                    $this->assertStringContainsStringIgnoringCase('foreign key', $exception->getMessage());
                    $this->assertSame(
                        0,
                        $connection->table($tableNames['model_has_roles'])
                            ->where('tenant_id', $second->id)
                            ->where($pivotRole, $firstRoleId)
                            ->count(),
                    );
                }
            } finally {
                try {
                    Schema::dropIfExists('permission_upgrade_users');
                } finally {
                    $permissionMigration->down();
                }
            }
        }, 'p_');
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function teamsUpgradeLayoutProvider(): iterable
    {
        yield 'default tables and columns' => self::defaultLayout();

        yield 'custom tables and columns' => self::customLayout();
    }

    #[RequiresDatabase(['pgsql', 'sqlite'])]
    public function testFreshPermissionMigrationRollsBackTransactionalDdlWhenCacheEvictionFails(): void
    {
        $this->withIsolatedTenantSchema(function (string $runConnection, string $driver): void {
            $tenant = Tenant::factory()->create(['slug' => 'rollback-' . bin2hex(random_bytes(3))]);

            Cache::extend('failing-permission-migration', static fn (): CacheRepository => new CacheRepository(new class extends ArrayStore {
                public function forget(string $key): bool
                {
                    return false;
                }
            }));

            $config = $this->app->make(ConfigRepository::class);
            $config->set([
                'cache.stores.failing-permission-migration' => ['driver' => 'failing-permission-migration'],
                'permission.cache.store' => 'failing-permission-migration',
            ]);

            $registrar = $this->app->make(PermissionRegistrar::class);
            $registrar->initializeCache();

            $catalogKey = $this->app->make(TenancyManager::class)->forTenant($tenant, static fn (): string => $registrar->getCacheKey());
            Cache::store('failing-permission-migration')->put($catalogKey, ['stale' => true], 60);

            $permissionMigration = require dirname(__DIR__, 4) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php';
            $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);

            $this->assertTrue($permissionMigration->withinTransaction);

            if ($driver === 'pgsql') {
                $this->assertTrue($connection->getSchemaGrammar()->supportsSchemaTransactions());
            }

            $caught = null;

            try {
                $connection->transaction(static function () use ($permissionMigration): void {
                    $permissionMigration->up();
                });
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(RuntimeException::class, $caught);
            $this->assertStringContainsString('Unable to evict permission cache key', $caught->getMessage());

            foreach (self::defaultLayout()[0] as $tableName) {
                $this->assertFalse(Schema::hasTable($tableName), "Expected transactional DDL rollback to drop [{$tableName}].");
            }
        }, 'p_');
    }

    /**
     * Return the default Permission table and column layout.
     *
     * @return array{array<string, string>, array<string, string>}
     */
    private static function defaultLayout(): array
    {
        return [
            [
                'roles' => 'roles',
                'permissions' => 'permissions',
                'model_has_permissions' => 'model_has_permissions',
                'model_has_roles' => 'model_has_roles',
                'role_has_permissions' => 'role_has_permissions',
            ],
            [
                'role_pivot_key' => 'role_id',
                'permission_pivot_key' => 'permission_id',
                'model_morph_key' => 'model_id',
                'team_foreign_key' => 'team_id',
            ],
        ];
    }

    /**
     * Return the custom Permission table and column layout with long names.
     *
     * @return array{array<string, string>, array<string, string>}
     */
    private static function customLayout(): array
    {
        return [
            [
                'roles' => 'custom_roles',
                'permissions' => 'custom_permissions',
                'model_has_permissions' => 'custom_model_has_permissions',
                'model_has_roles' => 'custom_model_has_roles',
                'role_has_permissions' => 'custom_role_has_permissions',
            ],
            [
                'role_pivot_key' => 'custom_role_id',
                'permission_pivot_key' => 'custom_permission_id',
                'model_morph_key' => 'custom_subject_id',
                'team_foreign_key' => 'custom_team_id',
            ],
        ];
    }

    /**
     * Determine whether a table has an index with the exact column sequence.
     *
     * @param list<string> $columns
     */
    private function hasIndexColumns(SchemaBuilder $schema, string $table, array $columns): bool
    {
        return array_any(
            $schema->getIndexes($table),
            static fn (array $index): bool => array_map(strtolower(...), $index['columns']) === array_map(strtolower(...), $columns),
        );
    }
}

class PermissionUpgradeUser extends Model implements AuthorizableContract
{
    use Authorizable;
    use HasRoles;

    public bool $timestamps = false;

    protected ?string $table = 'permission_upgrade_users';

    protected array $guarded = [];

    protected string $guard_name = 'web';
}
