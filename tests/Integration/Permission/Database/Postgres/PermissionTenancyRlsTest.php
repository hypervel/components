<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Permission\Database\Postgres;

use Hypervel\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\Access\Authorizable;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Tenancy\TestCase;

use function bin2hex;
use function dirname;
use function random_bytes;

#[RequiresDatabase('pgsql')]
class PermissionTenancyRlsTest extends TestCase
{
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PermissionServiceProvider::class,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'array',
            'permission.teams' => false,
            'tenancy.schema.global_tables' => ['rls_permission_users'],
        ]);
    }

    public function testQueuedPermissionAssignmentsSwitchPostgresRlsAcrossTenantsAndRollBackFrozenTenant(): void
    {
        $admin = DB::connection();
        $database = $this->app->make(DatabaseManager::class);
        $suffix = bin2hex(random_bytes(5));
        $schemaName = "permission_rls_{$suffix}";
        $role = "permission_runtime_{$suffix}";
        $adminConnectionName = $database->getDefaultConnection();
        $runtimeConnectionName = "permission-runtime-{$suffix}";
        $adminSchemaConnectionName = "permission-admin-{$suffix}";
        $base = (new ConfigurationUrlParser)->parseConfiguration(
            config()->array("database.connections.{$adminConnectionName}"),
        );

        $runtime = $base;
        $runtime['username'] = $role;
        $runtime['password'] = 'permission-test';
        $runtime['prefix'] = '';
        $runtime['search_path'] = [$schemaName];
        $runtime['read'] = [];
        $runtime['write'] = [];

        $adminSchemaConfig = $base;
        $adminSchemaConfig['prefix'] = '';
        $adminSchemaConfig['search_path'] = [$schemaName];

        $previousDefault = config()->string('database.default');
        $admin->statement("create role {$role} login password 'permission-test'");

        try {
            $admin->statement("create schema {$schemaName}");
            $admin->statement("grant usage on schema {$schemaName} to {$role}");

            config([
                "database.connections.{$adminSchemaConnectionName}" => $adminSchemaConfig,
                "database.connections.{$runtimeConnectionName}" => $runtime,
                'tenancy.rls.enabled' => true,
                'tenancy.rls.additional_connections' => [],
            ]);

            $database->usingConnection($adminSchemaConnectionName, static function (): void {
                $tenantsMigration = require dirname(__DIR__, 5) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php';
                $tenantsMigration->up();

                $permissionMigration = require dirname(__DIR__, 5) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php';
                $permissionMigration->up();

                Schema::create('rls_permission_users', static function (Blueprint $table): void {
                    $table->id();
                    $table->string('name');
                });
            });

            $tenantVar = config()->string('tenancy.rls.tenant_variable');
            $bypassVar = config()->string('tenancy.rls.bypass_variable');
            $permissionTables = [
                'roles',
                'permissions',
                'role_has_permissions',
                'model_has_roles',
                'model_has_permissions',
            ];

            $admin->statement("grant select, insert, update, delete on {$schemaName}.tenants, {$schemaName}.rls_permission_users to {$role}");
            $admin->statement("grant usage, select on all sequences in schema {$schemaName} to {$role}");

            foreach ($permissionTables as $table) {
                $admin->statement("grant select, insert, update, delete on {$schemaName}.{$table} to {$role}");
                $admin->statement("alter table {$schemaName}.{$table} enable row level security");
                $admin->statement("alter table {$schemaName}.{$table} force row level security");
                $admin->statement("create policy tenancy_isolation on {$schemaName}.{$table} using (
                    case when current_setting('{$bypassVar}', true) = 'true' then true
                    else tenant_id::text = nullif(current_setting('{$tenantVar}', true), '')
                    end
                ) with check (
                    case when current_setting('{$bypassVar}', true) = 'true' then true
                    else tenant_id::text = nullif(current_setting('{$tenantVar}', true), '')
                    end
                )");
            }

            config(['database.default' => $runtimeConnectionName]);
            $database->purge($runtimeConnectionName);
            $tenancy = $this->app->make(TenancyManager::class);
            PdoConnection::configureSessionUsing(new RlsSessionConfigurator($tenancy, $this->app->make('config')));

            $tenantA = Tenant::factory()->create(['slug' => 'perm-rls-alpha']);
            $tenantB = Tenant::factory()->create(['slug' => 'perm-rls-beta']);

            [$roleA, $permissionA] = $tenancy->forTenant($tenantA, static fn (): array => [
                Role::create(['name' => 'rls-editor-a', 'guard_name' => 'web']),
                Permission::create(['name' => 'rls-publish-a', 'guard_name' => 'web']),
            ]);
            [$roleB, $permissionB] = $tenancy->forTenant($tenantB, static fn (): array => [
                Role::create(['name' => 'rls-editor-b', 'guard_name' => 'web']),
                Permission::create(['name' => 'rls-publish-b', 'guard_name' => 'web']),
            ]);

            $sharedUser = new RlsPermissionUser(['name' => 'Shared RLS User']);
            $tenancy->forTenant($tenantA, static function () use ($sharedUser, $roleA, $permissionA): void {
                $sharedUser->assignRole($roleA);
                $sharedUser->givePermissionTo($permissionA);
            });
            $tenancy->forTenant($tenantB, static function () use ($sharedUser, $roleB, $permissionB): void {
                $sharedUser->assignRole($roleB);
                $sharedUser->givePermissionTo($permissionB);
            });

            // Save centrally so each queued write must switch the PostgreSQL RLS session to its captured tenant.
            $this->assertNull($tenancy->tenantKey());
            $sharedUser->save();
            $this->assertNull($tenancy->tenantKey());

            // Prove RLS blocks unscoped reads centrally after the flush completes.
            $this->assertSame(0, DB::table('model_has_roles')->count());
            $this->assertSame(0, DB::table('model_has_permissions')->count());

            $tenancy->forTenant($tenantA, function () use ($sharedUser): void {
                $this->assertSame(['rls-editor-a'], $sharedUser->getRoleNames()->all());
                $this->assertSame(['rls-publish-a'], $sharedUser->getDirectPermissions()->pluck('name')->all());
                $this->assertSame(1, DB::table('model_has_roles')->count());
                $this->assertSame(1, DB::table('model_has_permissions')->count());
            });
            $tenancy->forTenant($tenantB, function () use ($sharedUser): void {
                $this->assertSame(['rls-editor-b'], $sharedUser->getRoleNames()->all());
                $this->assertSame(['rls-publish-b'], $sharedUser->getDirectPermissions()->pluck('name')->all());
                $this->assertSame(1, DB::table('model_has_roles')->count());
                $this->assertSame(1, DB::table('model_has_permissions')->count());
            });

            // Freezing the second tenant rolls back A's queued role and direct permission when B's queued direct permission fails.
            $rollbackUser = new RlsPermissionUser(['name' => 'Rollback RLS User']);
            $tenancy->forTenant($tenantA, static function () use ($rollbackUser, $roleA, $permissionA): void {
                $rollbackUser->assignRole($roleA);
                $rollbackUser->givePermissionTo($permissionA);
            });
            $tenancy->forTenant($tenantB, static function () use ($rollbackUser, $permissionB): void {
                $rollbackUser->givePermissionTo($permissionB);
            });

            config()->set('tenancy.data_operations.lock_store', 'array');
            $this->app->make(ArchiveTenant::class)->handle($tenantB);

            $caught = null;
            $tenancy->forTenant($tenantA, function () use ($tenancy, $tenantA, $rollbackUser, &$caught): void {
                try {
                    $rollbackUser->save();
                } catch (TenantArchivedException $exception) {
                    $caught = $exception;
                }

                $this->assertSame($tenantA->getTenantKey(), $tenancy->tenantKey());
            });

            $this->assertInstanceOf(TenantArchivedException::class, $caught);
            $tenancy->forTenant($tenantA, function () use ($rollbackUser): void {
                $this->assertSame(
                    0,
                    DB::table('model_has_roles')
                        ->where('model_id', $rollbackUser->getKey())
                        ->where('model_type', $rollbackUser->getMorphClass())
                        ->count(),
                );
                $this->assertSame(
                    0,
                    DB::table('model_has_permissions')
                        ->where('model_id', $rollbackUser->getKey())
                        ->where('model_type', $rollbackUser->getMorphClass())
                        ->count(),
                );
            });
        } finally {
            config(['database.default' => $previousDefault]);
            $database->purge($runtimeConnectionName);
            $database->purge($adminSchemaConnectionName);
            $admin->statement("drop schema if exists {$schemaName} cascade");
            $admin->statement("drop role if exists {$role}");
        }
    }
}

class RlsPermissionUser extends Model implements AuthorizableContract
{
    use Authorizable;
    use HasRoles;

    public bool $timestamps = false;

    protected ?string $table = 'rls_permission_users';

    protected array $guarded = [];

    protected string $guard_name = 'web';
}
