<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Permission\Database\Postgres;

use Hypervel\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\Access\Authorizable;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithPostgresRls;
use Hypervel\Tests\Tenancy\TestCase;

use function dirname;

#[RequiresDatabase('pgsql')]
class PermissionTenancyRlsTest extends TestCase
{
    use InteractsWithPostgresRls;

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
        $this->withIsolatedPostgresRls(
            'permission',
            [
                'roles',
                'permissions',
                'role_has_permissions',
                'model_has_roles',
                'model_has_permissions',
            ],
            static function (): void {
                $permissionMigration = require dirname(__DIR__, 5) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php';
                $permissionMigration->up();

                Schema::create('rls_permission_users', static function (Blueprint $table): void {
                    $table->id();
                    $table->string('name');
                });
            },
            function (TenancyManager $tenancy): void {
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
            },
            globalTables: ['rls_permission_users'],
        );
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
