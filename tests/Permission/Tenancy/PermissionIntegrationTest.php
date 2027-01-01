<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Tenancy;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUlids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\Access\Authorizable;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Permission\Exceptions\PermissionPartitionNotResolved;
use Hypervel\Permission\Exceptions\PermissionPartitionViolation;
use Hypervel\Permission\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Permission\Support\PermissionPartition;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Facades\Gate;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Tenancy\Fixtures\RunsTenantDataOperations;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use UnitEnum;

use function array_column;
use function array_filter;
use function array_values;
use function dirname;
use function serialize;
use function str_contains;
use function str_repeat;
use function str_starts_with;

#[WithConfig('database.default', 'testing')]
class PermissionIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use RunsTenantDataOperations;
    use VerifiesDoubles;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PermissionServiceProvider::class,
        ];
    }

    /**
     * Define the partitioned Permission environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'auth.providers.users.model' => PermissionTenantUser::class,
            'permission.teams' => true,
            'permission.column_names.team_foreign_key' => 'team_id',
            'tenancy.schema.global_tables' => ['permission_tenant_users'],
        ]);
    }

    /**
     * Prepare the stock conditional Permission schema and subject table.
     */
    protected function setUpInCoroutine(): void
    {
        (require dirname(__DIR__, 3) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php')->up();

        Schema::create('permission_tenant_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
    }

    public function testGraphUsesPermissionAssignmentPrimaryKeys(): void
    {
        $nodes = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), null, 'table');

        $this->assertSame(['tenant_id', 'team_id', 'role_id', 'model_id', 'model_type'], $nodes['model_has_roles']->effectivePortableKey());
        $this->assertSame(['tenant_id', 'team_id', 'permission_id', 'model_id', 'model_type'], $nodes['model_has_permissions']->effectivePortableKey());
        $this->assertSame(['tenant_id', 'permission_id', 'role_id'], $nodes['role_has_permissions']->effectivePortableKey());
    }

    public function testStockModelsUseUuidPrimaryKeysAndPreserveCustomKeySubclasses(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        setPermissionsTeamId(1);

        $role = Role::create(['name' => 'editor']);
        $otherRole = Role::create(['name' => 'viewer']);
        $permission = Permission::findOrCreate('articles.edit');

        $this->assertTrue(Str::isUuid((string) $role->getKey()));
        $this->assertTrue(Str::isUuid((string) $permission->getKey()));
        $this->assertFalse($role->getIncrementing());
        $this->assertSame('string', $role->getKeyType());
        $this->assertSame($tenant->id, $role->tenant_id);
        $this->assertSame($tenant->id, $permission->tenant_id);

        $ulidRole = UlidPermissionRole::create(['name' => 'ulid-role']);
        $this->assertTrue($ulidRole->usesUniqueIds());
        $this->assertTrue(Str::isUlid((string) $ulidRole->getKey()));
        $this->assertSame($ulidRole->id, $ulidRole->resolveRouteBindingQuery(UlidPermissionRole::query(), $ulidRole->id)->first()?->id);
        $this->assertNull($ulidRole->resolveRouteBindingQuery(UlidPermissionRole::query(), (string) Str::ulid())->first());
        try {
            $ulidRole->resolveRouteBindingQuery(UlidPermissionRole::query(), 'not-a-ulid');
            $this->fail('Expected ModelNotFoundException for invalid ULID route binding on UlidPermissionRole.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $customStringRole = new CustomStringKeyPermissionRole(['name' => 'custom-string-role']);
        $customStringRole->id = 'custom-slug';
        $customStringRole->save();
        $this->assertFalse($customStringRole->usesUniqueIds());
        $this->assertFalse($customStringRole->getIncrementing());
        $this->assertSame('string', $customStringRole->getKeyType());
        $this->assertNull($customStringRole->newUniqueId());
        $this->assertSame('custom-slug', $customStringRole->resolveRouteBindingQuery(CustomStringKeyPermissionRole::query(), 'custom-slug')->first()?->id);
        $this->assertNull($customStringRole->resolveRouteBindingQuery(CustomStringKeyPermissionRole::query(), 'missing-slug')->first());

        $methodOverrideStringRole = new MethodOverrideStringKeyPermissionRole(['name' => 'method-override-role']);
        $methodOverrideStringRole->id = 'method-override-slug';
        $methodOverrideStringRole->save();
        $this->assertFalse($methodOverrideStringRole->usesUniqueIds());
        $this->assertFalse($methodOverrideStringRole->getIncrementing());
        $this->assertSame('string', $methodOverrideStringRole->getKeyType());
        $this->assertNull($methodOverrideStringRole->newUniqueId());
        $this->assertSame('method-override-slug', $methodOverrideStringRole->resolveRouteBindingQuery(MethodOverrideStringKeyPermissionRole::query(), 'method-override-slug')->first()?->id);
        $this->assertNull($methodOverrideStringRole->resolveRouteBindingQuery(MethodOverrideStringKeyPermissionRole::query(), 'missing-method-slug')->first());

        $intOverrideRole = new ExplicitIntegerPermissionRole;
        $this->assertFalse($intOverrideRole->usesUniqueIds());
        $this->assertTrue($intOverrideRole->getIncrementing());
        $this->assertSame('int', $intOverrideRole->getKeyType());

        Schema::create('integer_permission_roles', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        try {
            foreach ([
                'property-incrementing' => PropertyIncrementingIntegerPermissionRole::class,
                'property-key-type' => PropertyKeyTypeIntegerPermissionRole::class,
            ] as $name => $roleClass) {
                $integerRole = new $roleClass(['name' => $name]);
                $integerRole->setTable('integer_permission_roles');
                $integerRole->save();
                $this->assertFalse($integerRole->usesUniqueIds());
                $this->assertTrue($integerRole->getIncrementing());
                $this->assertSame('int', $integerRole->getKeyType());
                $this->assertIsInt($integerRole->id);
                $this->assertSame($tenant->id, $integerRole->tenant_id);
            }
        } finally {
            Schema::dropIfExists('integer_permission_roles');
        }

        $nullableRole = new NullableCustomIdPermissionRole;
        $this->assertSame('custom-nullable-id', $nullableRole->newUniqueId());
        $this->assertSame($role->id, $role->resolveRouteBindingQuery(Role::query(), $role->id)->first()?->id);
        $this->assertSame($otherRole->id, $role->resolveRouteBindingQuery(Role::query(), $otherRole->id)->first()?->id);
        $this->assertNull($role->resolveRouteBindingQuery(Role::query(), (string) Str::uuid7())->first());

        try {
            $role->resolveRouteBindingQuery(Role::query(), 'not-a-uuid');
            $this->fail('Expected ModelNotFoundException for invalid UUID route binding on stock tenant Role.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testStockModelsPreserveNullableUniqueIdContractWithoutTenancyPartitioning(): void
    {
        PermissionRegistrar::flushState();

        $role = new Role;
        $permission = new Permission;

        $this->assertNull($role->newUniqueId());
        $this->assertNull($permission->newUniqueId());
        $this->assertSame([], $role->uniqueIds());
        $this->assertTrue($role->getIncrementing());
        $this->assertSame('int', $role->getKeyType());

        $nullableRole = new NullableCustomIdPermissionRole;
        $this->assertNull($nullableRole->newUniqueId());
    }

    public function testResolvesTheCurrentTenantAsPermissionPartition(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $partition = $this->app
            ->make(PermissionRegistrar::class)
            ->resolvePartition();

        $this->assertNotNull($partition);
        $this->assertSame('tenant_id', $partition->column);
        $this->assertSame($tenant->id, $partition->value);
        $this->assertTrue(PermissionRegistrar::partitioningEnabled());
        $this->assertSame(
            'tenant_id',
            PermissionRegistrar::partitionColumn(),
        );
    }

    #[Group('tenancy-security-invariant-permission-row-partition')]
    public function testPermissionPartitionRequiresTenantContext(): void
    {
        $this->expectException(PermissionPartitionNotResolved::class);
        $this->expectExceptionMessage('tenant_id');

        $this->app
            ->make(PermissionRegistrar::class)
            ->resolvePartition();
    }

    #[Group('tenancy-security-invariant-permission-row-partition')]
    public function testPermissionCatalogAndCacheArePartitionedByTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $registrar = $this->app->make(PermissionRegistrar::class);
        setPermissionsTeamId(1);

        $this->app->make(TenancyManager::class)->setTenant($first);
        Role::create(['name' => 'member']);
        Permission::create(['name' => 'articles.first']);
        $firstPermissions = $registrar->getPermissions();
        $firstRoles = $registrar->getRoles();
        $firstKey = $registrar->getCacheKey();

        $this->assertSame(['articles.first'], $firstPermissions->pluck('name')->all());
        $this->assertSame([$first->id], $firstPermissions->pluck('tenant_id')->all());
        $this->assertSame(['member'], $firstRoles->pluck('name')->all());
        $this->assertSame([$first->id], $firstRoles->pluck('tenant_id')->all());

        $this->app->make(TenancyManager::class)->setTenant($second);
        Role::create(['name' => 'member']);
        Permission::create(['name' => 'articles.second']);
        $secondPermissions = $registrar->getPermissions();
        $secondRoles = $registrar->getRoles();
        $secondKey = $registrar->getCacheKey();

        $this->assertSame(['articles.second'], $secondPermissions->pluck('name')->all());
        $this->assertSame([$second->id], $secondPermissions->pluck('tenant_id')->all());
        $this->assertSame(['member'], $secondRoles->pluck('name')->all());
        $this->assertSame([$second->id], $secondRoles->pluck('tenant_id')->all());

        $this->app->make(TenancyManager::class)->setTenant($first);
        $restoredPermissions = $registrar->getPermissions();
        $restoredRoles = $registrar->getRoles();

        $this->assertSame(['articles.first'], $restoredPermissions->pluck('name')->all());
        $this->assertSame([$first->id], $restoredPermissions->pluck('tenant_id')->all());
        $this->assertSame(['member'], $restoredRoles->pluck('name')->all());
        $this->assertSame([$first->id], $restoredRoles->pluck('tenant_id')->all());

        // Read the first explicit cache key while the other tenant is ambient.
        $this->app->make(TenancyManager::class)->setTenant($second);

        $this->assertNotSame($firstKey, $secondKey);
        $this->assertStringContainsString($first->id, $firstKey);
        $this->assertStringContainsString($second->id, $secondKey);

        $firstEntry = $registrar->getCacheRepository()->get($firstKey);
        $secondEntry = $registrar->getCacheRepository()->get($secondKey);

        $this->assertIsArray($firstEntry);
        $this->assertSame('present', $firstEntry['__hypervel_model_cache']);
        $this->assertIsArray($firstEntry['value']);
        $this->assertIsArray($secondEntry);
        $this->assertSame('present', $secondEntry['__hypervel_model_cache']);
        $this->assertIsArray($secondEntry['value']);

        $firstPayload = $firstEntry['value'];
        $secondPayload = $secondEntry['value'];

        $this->assertSame(
            ['articles.first'],
            collect($firstPayload['permissions'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$first->id],
            collect($firstPayload['permissions'])->pluck('attributes.tenant_id')->all(),
        );
        $this->assertSame(
            ['member'],
            collect($firstPayload['roles'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$first->id],
            collect($firstPayload['roles'])->pluck('attributes.tenant_id')->all(),
        );
        $this->assertSame(
            ['articles.second'],
            collect($secondPayload['permissions'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$second->id],
            collect($secondPayload['permissions'])->pluck('attributes.tenant_id')->all(),
        );
        $this->assertSame(
            ['member'],
            collect($secondPayload['roles'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$second->id],
            collect($secondPayload['roles'])->pluck('attributes.tenant_id')->all(),
        );
    }

    #[Group('tenancy-security-invariant-permission-row-partition')]
    public function testPermissionTeamsDoNotReplaceTenantPartitioning(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        setPermissionsTeamId(10);
        $first = Role::create(['name' => 'member']);
        setPermissionsTeamId(20);
        $second = Role::create(['name' => 'member']);

        $this->assertSame($tenant->id, $first->tenant_id);
        $this->assertSame($tenant->id, $second->tenant_id);
        $this->assertSame(10, $first->team_id);
        $this->assertSame(20, $second->team_id);
        $this->assertSame(
            $tenant->id,
            $this->app
                ->make(PermissionRegistrar::class)
                ->resolvePartition()
                ?->value,
        );
    }

    public function testFrozenTenantBlocksAllPermissionMutationsWhileAllowingReadsAndCentralSubjectCleanup(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $registrar = $this->app->make(PermissionRegistrar::class);
        setPermissionsTeamId(1);

        $user = PermissionTenantUser::query()->create(['name' => 'Alice']);

        $tenancy->setTenant($first);
        $role = Role::create(['name' => 'editor']);
        $otherRole = Role::create(['name' => 'viewer']);
        $permission = Permission::create(['name' => 'articles.edit']);
        $otherPermission = Permission::create(['name' => 'articles.view']);
        $role->givePermissionTo($permission);
        $user->assignRole($role);
        $user->givePermissionTo($permission);

        // Prime shared cache for the first tenant before freezing it.
        $this->assertTrue($user->hasRole('editor'));
        $this->assertTrue($user->hasPermissionTo('articles.edit'));
        $this->assertTrue(Gate::forUser($user)->allows('articles.edit'));
        $catalogKey = $registrar->getCacheKey();
        $this->assertNotNull($registrar->getCacheRepository()->get($catalogKey));

        // Capture a relation under the first tenant before switching tenants.
        $capturedRolesRelation = $user->roles();

        $tenancy->setTenant($second);
        $secondRole = Role::create(['name' => 'member']);
        $user->assignRole($secondRole);
        $this->assertTrue($user->hasRole('member'));

        // Mutating a relation captured under another tenant fails closed with context mismatch.
        try {
            $capturedRolesRelation->attach([$otherRole->id]);
            $this->fail('Expected captured relation partition mismatch.');
        } catch (PermissionPartitionViolation $exception) {
            $this->assertStringContainsString($first->id, $exception->getMessage());
            $this->assertStringContainsString($second->id, $exception->getMessage());
        }

        // Freeze the first tenant (archived) and verify reads stay permitted while every write path fails closed.
        DB::table('tenants')->where('id', $first->id)->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => now(),
        ]);
        $archivedFirst = Tenant::query()->findOrFail($first->id);
        $tenancy->setTenant($archivedFirst);

        $this->assertTrue($user->hasRole('editor'));
        $this->assertTrue($user->hasPermissionTo('articles.edit'));
        $this->assertCount(2, $registrar->getRoles());

        $mutations = [
            'role create' => static fn () => Role::create(['name' => 'blocked']),
            'permission create' => static fn () => Permission::create(['name' => 'blocked.perm']),
            'role update' => static function () use ($role): void {
                $role->name = 'renamed';
                $role->save();
            },
            'role saveQuietly' => static function () use ($role): void {
                $role->name = 'quiet-rename';
                $role->saveQuietly();
            },
            'role delete' => static fn () => $role->delete(),
            'role deleteQuietly' => static fn () => $role->deleteQuietly(),
            'assignRole' => static fn () => $user->assignRole($otherRole),
            'removeRole' => static fn () => $user->removeRole($role),
            'syncRoles' => static fn () => $user->syncRoles([$otherRole]),
            'givePermissionTo' => static fn () => $user->givePermissionTo($otherPermission),
            'denyPermissionTo' => static fn () => $user->denyPermissionTo($otherPermission),
            'syncPermissionEffects' => static fn () => $user->syncPermissionEffects([$otherPermission]),
            'revokePermissionTo' => static fn () => $user->revokePermissionTo($permission),
            'role assignToModels' => static fn () => $otherRole->assignToModels($user),
            'role removeFromModels' => static fn () => $role->removeFromModels($user),
            'role syncModels' => static fn () => $role->syncModels([]),
            'pivot attach batch' => static fn () => $user->roles()->attach([$otherRole->id]),
            'pivot detach' => static fn () => $user->roles()->detach([$role->id]),
            'pivot updateExistingPivot' => static fn () => $user->permissions()->updateExistingPivot($permission->id, ['is_denied' => true]),
            'custom pivot attach' => static fn () => $user->customPivotRoles()->attach([$otherRole->id]),
        ];

        foreach ($mutations as $label => $mutation) {
            try {
                $mutation();
                $this->fail("Expected TenantArchivedException for [{$label}].");
            } catch (TenantArchivedException) {
                $this->addToAssertionCount(1);
            }
        }

        // Denied mutations must not have altered the frozen tenant's rows or evicted its shared catalog cache.
        $this->assertSame(2, DB::table('roles')->where('tenant_id', $first->id)->count());
        $this->assertSame('editor', DB::table('roles')->where('tenant_id', $first->id)->where('id', $role->id)->value('name'));
        $this->assertSame(2, DB::table('permissions')->where('tenant_id', $first->id)->count());
        $this->assertSame([$role->id], DB::table('model_has_roles')->where('tenant_id', $first->id)->where('model_id', $user->id)->pluck('role_id')->all());
        $this->assertSame([0], DB::table('model_has_permissions')->where('tenant_id', $first->id)->where('model_id', $user->id)->pluck('is_denied')->map(static fn (mixed $v): int => (int) $v)->all());
        $this->assertNotNull($registrar->getCacheRepository()->get($catalogKey));

        // Soft-deletable custom role deleting must also throw before invalidating the shared cache.
        Schema::table('roles', static function (Blueprint $table): void {
            $table->softDeletes();
        });
        $softRole = SoftDeletablePermissionRole::query()->findOrFail($role->id);
        try {
            $softRole->delete();
            $this->fail('Expected TenantArchivedException for soft-deletable role.');
        } catch (TenantArchivedException) {
            $this->assertNotNull($registrar->getCacheRepository()->get($catalogKey));
        }

        // Only the finalizer may write to an incomplete import.
        $shell = Tenant::factory()->create(['slug' => 'shell', 'status' => TenantStatus::Provisioning]);
        DB::table('tenants')->where('id', $shell->id)->update([
            'imported_manifest_hash' => str_repeat('a', 32),
            'import_finalization' => '{"skipped_rows":[]}',
        ]);
        $shell = Tenant::query()->findOrFail($shell->id);
        $tenancy->withImportFinalization($shell, $shell->imported_manifest_hash, function (): void {
            $admin = new PermissionTenantUser(['name' => 'Admin']);
            $admin->assignRole(Role::create(['name' => 'admin']));
            $admin->givePermissionTo(Permission::create(['name' => 'users.manage']));
            $admin->getConnection()->transaction(fn () => $admin->save());

            $this->assertTrue($admin->hasRole('admin'));
            $this->assertTrue($admin->hasDirectPermission('users.manage'));
        });
        $tenancy->setTenant($shell);
        try {
            Role::create(['name' => 'shell-role']);
            $this->fail('Expected TenantLifecycleException for provisioning import shell.');
        } catch (TenantLifecycleException) {
            $this->addToAssertionCount(1);
        }

        // Central hard deletion of a shared subject cleans up assignments across partitions.
        $tenancy->forgetTenant();
        $user->delete();
        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $user->id)->count());
        $this->assertSame(0, DB::table('model_has_permissions')->where('model_id', $user->id)->count());
    }

    public function testBootTimeModelSettersWorkWithoutActiveTenant(): void
    {
        $registrar = $this->app->make(PermissionRegistrar::class);
        $this->app->make(TenancyManager::class)->forgetTenant();

        $registrar->setRoleClass(CustomPermissionRoleSubclass::class);
        $registrar->setPermissionClass(CustomPermissionModelSubclass::class);
        $registrar->setTeamClass(PermissionTenantUser::class);

        $this->assertSame(CustomPermissionRoleSubclass::class, $registrar->getRoleClass());
        $this->assertSame(CustomPermissionModelSubclass::class, $registrar->getPermissionClass());
        $this->assertSame(PermissionTenantUser::class, $registrar->getTeamClass());
    }

    public function testPermissionMaintenanceCommandsScopeToActiveTenantAndFailClosedCentrally(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $registrar = $this->app->make(PermissionRegistrar::class);
        $user = PermissionTenantUser::query()->create(['name' => 'Bob']);

        $tenancy->forgetTenant();
        try {
            Artisan::call('permission:create-role', ['name' => 'orphan']);
            $this->fail('Expected permission:create-role to fail closed without a tenant.');
        } catch (PermissionPartitionNotResolved) {
            $this->addToAssertionCount(1);
        }

        setPermissionsTeamId(1);
        $tenancy->forTenant($second, static function () use ($registrar, $user): void {
            $secondRole = Role::create(['name' => 'second-only']);
            $secondPermission = Permission::create(['name' => 'second.perm']);
            $secondRole->givePermissionTo($secondPermission);
            $user->assignRole($secondRole);
            $registrar->getRoles();
        });
        $secondCacheKey = $tenancy->forTenant($second, static fn (): string => $registrar->getCacheKey());
        $this->assertNotNull($registrar->getCacheRepository()->get($secondCacheKey));

        $tenancy->forTenant($first, function () use ($user, $registrar): void {
            $this->assertSame(0, Artisan::call('permission:create-permission', ['name' => 'posts.publish']));
            $this->assertSame(0, Artisan::call('permission:create-role', [
                'name' => 'publisher',
                'permissions' => 'posts.publish',
                '--team-id' => '1',
            ]));
            $this->assertSame(0, Artisan::call('permission:assign-role', [
                'name' => 'publisher',
                'userId' => (string) $user->id,
                'guard' => 'web',
                'userModelNamespace' => PermissionTenantUser::class,
                '--team-id' => '1',
            ]));
            $output = $this->artisan('permission:show')->assertSuccessful()->output();
            $this->assertStringContainsString('publisher', $output);
            $this->assertStringNotContainsString('second-only', $output);

            $registrar->getRoles();
            $firstCacheKey = $registrar->getCacheKey();
            $this->assertNotNull($registrar->getCacheRepository()->get($firstCacheKey));
            $this->assertSame(0, Artisan::call('permission:cache-reset'));
            $this->assertNull($registrar->getCacheRepository()->get($firstCacheKey));
        });

        // Second tenant's catalog, assignments, and cache remain untouched.
        $this->assertNotNull($registrar->getCacheRepository()->get($secondCacheKey));
        $tenancy->forTenant($second, function () use ($user): void {
            $this->assertFalse($user->hasRole('publisher'));
            $this->assertTrue($user->hasRole('second-only'));
            $this->assertTrue($user->hasPermissionTo('second.perm'));
            $this->assertSame(['second-only'], Role::query()->pluck('name')->all());
        });
        $tenancy->forTenant($first, function () use ($user): void {
            $this->assertTrue($user->hasRole('publisher'));
            $this->assertTrue($user->hasPermissionTo('posts.publish'));
        });
    }

    public function testPurgeAndImportEvictPermissionCachesWithoutWritingPermanentPurgeTokens(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $registrar = $this->app->make(PermissionRegistrar::class);
        $user = PermissionTenantUser::query()->create(['name' => 'Carol']);
        setPermissionsTeamId(1);

        $tenancy->forTenant($tenant, function () use ($user): void {
            $role = Role::create(['name' => 'owner']);
            $permission = Permission::create(['name' => 'billing.manage']);
            $role->givePermissionTo($permission);
            $user->assignRole($role);
            $this->assertTrue($user->hasPermissionTo('billing.manage'));
        });

        $catalogKey = $tenancy->forTenant($tenant, static fn (): string => $registrar->getCacheKey());
        $tokenKey = PermissionRegistrar::MODEL_CACHE_TOKEN_KEY . ':partition:' . (new PermissionPartition('tenant_id', $tenant->id))->cacheSegment();
        $this->assertNotNull($registrar->getCacheRepository()->get($catalogKey));
        $this->assertNotNull($registrar->getCacheRepository()->get($tokenKey));

        $this->archiveTenant($tenant);

        // Export the tenant with its Permission rows before purging it.
        $exportRoot = ParallelTesting::tempDir('PermissionIntegrationExport-' . Str::uuid7());
        config([
            'tenancy.export.disk' => 'tenancy-export',
            'filesystems.disks.tenancy-export' => [
                'driver' => 'local',
                'root' => $exportRoot,
            ],
            'queue.connections.tenancy-data' => [
                'driver' => 'redis',
                'connection' => 'default',
                'queue' => 'tenancy-data',
                'retry_after' => 3900,
                'block_for' => null,
                'after_commit' => true,
            ],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);

        try {
            $path = TenantArchivePath::from('permission/export-' . $tenant->id);
            $manifest = $this->exportTenant($tenant, $path);

            // Purge the tenant and assert both catalog and assignment token keys are deleted, not replaced with forever tokens.
            $external = Double::for(TenantExternalStatePurger::class)->strict();
            $external->allows('deleteFiles');
            $external->allows('deleteExternalState');
            $this->app->instance(TenantExternalStatePurger::class, $external);

            $this->assertTrue($this->purgeTenant($tenant)->completed);

            $this->assertNull($registrar->getCacheRepository()->get($catalogKey));
            $this->assertNull($registrar->getCacheRepository()->get($tokenKey));

            // Seed stale entries under the soon-to-be-imported tenant's keys to prove import evicts them before activation.
            $registrar->getCacheRepository()->put($tokenKey, 'stale-token-before-import', ttl: null);
            $registrar->getCacheRepository()->put($catalogKey, [
                '__hypervel_model_cache' => 'present',
                'value' => ['permissions' => [], 'roles' => [], 'hasDeniedRolePermissions' => false],
            ], 3600);

            $this->assertTrue($this->importTenant($manifest, $path)->completed);
            $this->assertNull($registrar->getCacheRepository()->get($catalogKey));
            $this->assertNull($registrar->getCacheRepository()->get($tokenKey));

            $restored = Tenant::query()->findOrFail($tenant->id);
            $tenancy->forTenant($restored, function () use ($user, $registrar, $tokenKey): void {
                $this->assertTrue($user->hasPermissionTo('billing.manage'));
                $this->assertNotSame('stale-token-before-import', $registrar->getCacheRepository()->get($tokenKey));
            });
        } finally {
            $this->app->make('files')->deleteDirectory($exportRoot);
        }
    }

    /**
     * @param class-string $model
     */
    #[DataProvider('invalidPermissionModelProvider')]
    public function testRejectsIncompatiblePermissionModels(
        string $key,
        string $model,
        string $message,
    ): void {
        $this->app->make('config')->set(
            "permission.models.{$key}",
            $model,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->app->make(TenancyIntegration::class)->initialize();
    }

    /**
     * @return iterable<string, array{string, class-string, string}>
     */
    public static function invalidPermissionModelProvider(): iterable
    {
        yield 'role' => [
            'role',
            InvalidPermissionModel::class,
            'role model',
        ];
        yield 'permission' => [
            'permission',
            InvalidPermissionModel::class,
            'Permission model',
        ];
        yield 'tenant-scoped role' => [
            'role',
            TenantScopedPermissionRole::class,
            'must not use',
        ];
        yield 'tenant-scoped permission' => [
            'permission',
            TenantScopedPermissionModel::class,
            'must not use',
        ];
    }

    #[DataProvider('tenantCacheStoreProvider')]
    public function testRejectsTenantCacheDriverInPermissionCacheConfiguration(
        array $cacheConfig,
        ?string $permissionStore,
    ): void {
        $this->app->make('config')->set([
            'cache.default' => $cacheConfig['default'],
            'cache.stores' => $cacheConfig['stores'],
            'permission.cache.store' => $permissionStore,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[tenant] cache driver');

        $this->app->make(TenancyIntegration::class)->initialize();
    }

    /**
     * @return iterable<string, array{array{default: string, stores: array<string, mixed>}, null|string}>
     */
    public static function tenantCacheStoreProvider(): iterable
    {
        yield 'direct tenant store' => [
            [
                'default' => 'array',
                'stores' => [
                    'array' => ['driver' => 'array'],
                    'tenant' => ['driver' => 'tenant', 'store' => 'array'],
                ],
            ],
            'tenant',
        ];
        yield 'application default resolving to tenant store' => [
            [
                'default' => 'tenant',
                'stores' => [
                    'array' => ['driver' => 'array'],
                    'tenant' => ['driver' => 'tenant', 'store' => 'array'],
                ],
            ],
            null,
        ];
        yield 'literal default store' => [
            [
                'default' => 'array',
                'stores' => [
                    'array' => ['driver' => 'array'],
                    'default' => ['driver' => 'tenant', 'store' => 'array'],
                ],
            ],
            'default',
        ];
        yield 'stack wrapping tenant store' => [
            [
                'default' => 'array',
                'stores' => [
                    'array' => ['driver' => 'array'],
                    'tenant' => ['driver' => 'tenant', 'store' => 'array'],
                    'layered' => ['driver' => 'stack', 'stores' => ['tenant']],
                ],
            ],
            'layered',
        ];
    }

    public function testTranslatesAClosedPartitionRegistrationSlot(): void
    {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('before the Permission registrar');

        $this->app->make(TenancyIntegration::class)->register();
    }

    public function testEvictionTreatsEmptyPartitionsAsSuccessAndThrowsWhenEntriesSurvive(): void
    {
        $store = new SurvivingForgetArrayStore;
        $cache = $this->app->make(CacheManager::class);
        $cache->extend('surviving_forget', static fn () => new CacheRepository($store));
        config()->set([
            'cache.stores.surviving_forget' => ['driver' => 'surviving_forget'],
            'permission.cache.store' => 'surviving_forget',
        ]);

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->initializeCache();

        $emptyPartition = new PermissionPartition('tenant_id', (string) Str::uuid7());

        $registrar->evictPartitionCache($emptyPartition);
        $registrar->evictPartitionCaches([$emptyPartition]);

        $survivingPartition = new PermissionPartition('tenant_id', (string) Str::uuid7());
        $catalogKey = $registrar->cacheKey . ':partition:' . $survivingPartition->cacheSegment();
        $tokenKey = PermissionRegistrar::MODEL_CACHE_TOKEN_KEY . ':partition:' . $survivingPartition->cacheSegment();

        $store->blockedKey = $catalogKey;
        $registrar->getCacheRepository()->put($catalogKey, ['__hypervel_model_cache' => 'present', 'value' => []], 3600);

        try {
            $registrar->evictPartitionCache($survivingPartition);
            $this->fail('Expected surviving catalog key to fail single-partition eviction.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cache store [surviving_forget] rejected forget().', $exception->getMessage());
        }

        $registrar->getCacheRepository()->put($tokenKey, 'old-token', ttl: null);
        try {
            $registrar->forgetCachedPermissionsFor($survivingPartition);
            $this->fail('Expected a failed catalog reset.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cache store [surviving_forget] rejected forget().', $exception->getMessage());
        }
        $this->assertNotSame('old-token', $store->get($tokenKey));
        $this->assertIsString($store->get($tokenKey));

        $store->blockedKey = $tokenKey;
        $registrar->getCacheRepository()->forget($catalogKey);
        $registrar->getCacheRepository()->put($tokenKey, 'stale-token', ttl: null);

        $singleException = null;

        try {
            $registrar->evictPartitionCache($survivingPartition);
        } catch (RuntimeException $exception) {
            $singleException = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $singleException);
        $this->assertSame('Cache store [surviving_forget] rejected forget().', $singleException->getMessage());

        $batchException = null;

        try {
            $registrar->evictPartitionCaches([$emptyPartition, $survivingPartition]);
        } catch (RuntimeException $exception) {
            $batchException = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $batchException);
        $this->assertSame('Cache store [surviving_forget] rejected forgetMany().', $batchException->getMessage());
        $this->assertSame('stale-token', $store->get($tokenKey));
    }

    public function testAssignmentCancellationReportsTheDisplacedCatalogFailure(): void
    {
        Exceptions::fake();
        $failure = new RuntimeException('catalog');
        $cancellation = new CanceledException;
        Event::listen(ForgettingKey::class, static function (ForgettingKey $event) use ($failure, $cancellation): void {
            throw str_starts_with($event->key, PermissionRegistrar::MODEL_CACHE_TOKEN_KEY) ? $cancellation : $failure;
        });

        $partition = new PermissionPartition('tenant_id', (string) Str::uuid7());

        try {
            $this->app->make(PermissionRegistrar::class)->evictPartitionCache($partition);
            $this->fail('Expected assignment cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $failure);
    }

    public function testTeamsUpgradeRejectsIncompletePartialSchemaAndAllowsRetryAfterCompletedDdl(): void
    {
        $createMigration = require dirname(__DIR__, 3) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php';
        $createMigration->down();

        config()->set('permission.teams', false);
        $createMigration->up();
        config()->set('permission.teams', true);

        $upgradeMigration = require dirname(__DIR__, 3) . '/src/permission/database/migrations/add_teams_fields.php.stub';

        // Simulate a partial failure on roles: team_id added without replacing the unique constraint.
        Schema::table('roles', static function (Blueprint $table): void {
            $table->unsignedBigInteger('team_id')->nullable();
        });

        $rolesException = null;

        try {
            $upgradeMigration->up();
        } catch (RuntimeException $exception) {
            $rolesException = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $rolesException);
        $this->assertSame(
            'Permission teams upgrade is incomplete on the roles table. Repair the team indexes and unique constraints before retrying.',
            $rolesException->getMessage(),
        );

        // Also reject a partial roles upgrade where the new team unique index exists alongside the old non-team unique index.
        Schema::table('roles', static function (Blueprint $table): void {
            $table->tenantUnique(['team_id', 'name', 'guard_name'], Schema::qualifyIndexName('roles_tenant_team_name_guard_uq'));
        });

        $coexistingRolesException = null;

        try {
            $upgradeMigration->up();
        } catch (RuntimeException $exception) {
            $coexistingRolesException = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $coexistingRolesException);
        $this->assertSame(
            'Permission teams upgrade is incomplete on the roles table. Repair the team indexes and unique constraints before retrying.',
            $coexistingRolesException->getMessage(),
        );

        // Simulate a partial failure on a pivot table: team_id added without replacing the primary key or adding the tenant index.
        $createMigration->down();
        config()->set('permission.teams', false);
        $createMigration->up();
        config()->set('permission.teams', true);

        Schema::table('model_has_roles', static function (Blueprint $table): void {
            $table->unsignedBigInteger('team_id')->default(1);
        });

        $pivotException = null;

        try {
            $upgradeMigration->up();
        } catch (RuntimeException $exception) {
            $pivotException = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $pivotException);
        $this->assertSame(
            'Permission teams upgrade is incomplete on the model_has_roles table. Repair the primary key, index, and foreign key before retrying.',
            $pivotException->getMessage(),
        );

        $createMigration->down();
        config()->set('permission.teams', false);
        $createMigration->up();
        config()->set('permission.teams', true);

        $upgradeMigration->up();
        $upgradeMigration->up();

        $this->assertTrue(Schema::hasIndex('roles', ['tenant_id', 'team_id', 'name', 'guard_name'], 'unique'));
        $this->assertTrue(Schema::hasIndex('model_has_roles', ['tenant_id', 'team_id', 'role_id', 'model_id', 'model_type'], 'primary'));
        $this->assertTrue(Schema::hasForeignKey('model_has_roles', ['tenant_id', 'role_id']));
        $this->assertTrue(Schema::hasForeignKey('model_has_permissions', ['tenant_id', 'permission_id']));
    }

    public function testQueuedPermissionAssignmentsFlushAcrossTenantsAndRejectStaleDirectRelations(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        [$first, $second, $roleA, $permissionA, $roleB, $permissionB] = $this->createQueuedAssignmentTenants($tenancy);

        $sharedUser = new PermissionTenantUser(['name' => 'Shared Central Save']);
        $this->queueAssignmentsAcrossTenants($tenancy, $sharedUser, $first, $roleA, $permissionA, $second, $roleB, $permissionB);

        $this->assertNull($tenancy->tenantKey());
        $sharedUser->save();
        $this->assertNull($tenancy->tenantKey());

        $tenancy->forTenant($first, function () use ($sharedUser): void {
            $this->assertSame(['editor-a'], $sharedUser->getRoleNames()->all());
            $this->assertSame(['publish-a'], $sharedUser->getDirectPermissions()->pluck('name')->all());
        });
        $tenancy->forTenant($second, function () use ($sharedUser): void {
            $this->assertSame(['editor-b'], $sharedUser->getRoleNames()->all());
            $this->assertSame(['publish-b'], $sharedUser->getDirectPermissions()->pluck('name')->all());
        });

        $staleRelation = $tenancy->forTenant($first, static fn () => $sharedUser->roles());
        $staleException = null;

        try {
            $tenancy->forTenant($second, static fn () => $staleRelation->attach($roleA->getKey()));
        } catch (PermissionPartitionViolation $exception) {
            $staleException = $exception;
        }

        $this->assertInstanceOf(PermissionPartitionViolation::class, $staleException);
    }

    public function testCrossConnectionQueuedPermissionAssignmentsFlushAfterCommitOutsideTenantScope(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $registrar = $this->app->make(PermissionRegistrar::class);
        [$first, $second, $roleA, $permissionA, $roleB, $permissionB] = $this->createQueuedAssignmentTenants($tenancy);

        config()->set('database.connections.permission_shared_subjects', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $originalRoleClass = $registrar->getRoleClass();
        $originalPermissionClass = $registrar->getPermissionClass();

        try {
            $registrar->setRoleClass(TestingConnectionPermissionRole::class);
            $registrar->setPermissionClass(TestingConnectionPermissionModel::class);

            Schema::connection('permission_shared_subjects')->create('permission_cross_connection_users', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
            });

            $crossUser = new CrossConnectionPermissionTenantUser(['name' => 'Cross Connection User']);

            DB::connection('permission_shared_subjects')->transaction(function () use ($tenancy, $first, $second, $crossUser, $roleA, $permissionA, $roleB, $permissionB): void {
                $this->queueAssignmentsAcrossTenants($tenancy, $crossUser, $first, $roleA, $permissionA, $second, $roleB, $permissionB);

                $crossUser->save();

                $this->assertSame(
                    0,
                    DB::table('model_has_roles')
                        ->where('model_id', $crossUser->getKey())
                        ->where('model_type', $crossUser->getMorphClass())
                        ->count(),
                );
            });

            $this->assertNull($tenancy->tenantKey());
            $tenancy->forTenant($first, function () use ($crossUser): void {
                $this->assertSame(['editor-a'], $crossUser->getRoleNames()->all());
                $this->assertSame(['publish-a'], $crossUser->getDirectPermissions()->pluck('name')->all());
            });
            $tenancy->forTenant($second, function () use ($crossUser): void {
                $this->assertSame(['editor-b'], $crossUser->getRoleNames()->all());
                $this->assertSame(['publish-b'], $crossUser->getDirectPermissions()->pluck('name')->all());
            });
        } finally {
            $registrar->setRoleClass($originalRoleClass);
            $registrar->setPermissionClass($originalPermissionClass);
            DB::purge('permission_shared_subjects');
        }
    }

    public function testFrozenTenantRollsBackQueuedPermissionAssignmentsAndRestoresCallerContext(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        [$first, $second, $roleA, $permissionA, $roleB, $permissionB] = $this->createQueuedAssignmentTenants($tenancy);
        $third = $this->tenant('queued-third');

        $rollbackUser = new PermissionTenantUser(['name' => 'Frozen Rollback User']);
        $cleanupUser = new PermissionTenantUser(['name' => 'Cleanup Privilege User']);
        $this->queueAssignmentsAcrossTenants($tenancy, $rollbackUser, $first, $roleA, $permissionA, $second, $roleB, $permissionB);
        $tenancy->forTenant($first, static fn () => $cleanupUser->assignRole($roleA));
        $tenancy->forTenant($second, static fn () => $cleanupUser->assignRole($roleB));

        config()->set('tenancy.data_operations.lock_store', 'array');
        $archivedSecond = $this->app->make(ArchiveTenant::class)->handle($second);

        $frozenFromThird = null;
        $tenancy->forTenant($third, function () use ($tenancy, $third, $rollbackUser, &$frozenFromThird): void {
            try {
                $rollbackUser->save();
            } catch (TenantArchivedException $exception) {
                $frozenFromThird = $exception;
            }

            $this->assertSame($third->getTenantKey(), $tenancy->tenantKey());
            $this->assertFalse($tenancy->isBypassed());
        });

        $this->assertInstanceOf(TenantArchivedException::class, $frozenFromThird);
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

        $frozenFromCleanup = null;
        $tenancy->forTenant($archivedSecond, function () use ($tenancy, $archivedSecond, $cleanupUser, &$frozenFromCleanup): void {
            $tenancy->withExternalStateCleanup(function () use ($tenancy, $archivedSecond, $cleanupUser, &$frozenFromCleanup): void {
                try {
                    $cleanupUser->save();
                } catch (TenantArchivedException $exception) {
                    $frozenFromCleanup = $exception;
                }

                $this->assertSame($archivedSecond->getTenantKey(), $tenancy->tenantKey());
                $this->assertTrue($tenancy->captureState()?->externalStateCleanup ?? false);
            });
        });

        $this->assertInstanceOf(TenantArchivedException::class, $frozenFromCleanup);
        $this->assertSame(
            0,
            DB::table('model_has_roles')
                ->where('model_id', $cleanupUser->getKey())
                ->where('model_type', $cleanupUser->getMorphClass())
                ->count(),
        );
    }

    public function testStockTenantCatalogCacheBuildStreamsUuidLinksAndDeniesIdenticallyToEagerLoading(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(10);

        $tenantA = $this->tenant('cache-build-a');
        $tenantB = $this->tenant('cache-build-b');

        $tenancy->forTenant($tenantB, static function (): void {
            $otherRole = Role::create(['name' => 'other-editor', 'guard_name' => 'web']);
            $otherPermission = Permission::create(['name' => 'other-publish', 'guard_name' => 'web']);
            $otherRole->givePermissionTo($otherPermission);
        });

        $tenancy->forTenant($tenantA, function () use ($registrar): void {
            $editor = Role::create(['name' => 'editor', 'guard_name' => 'web']);
            $reviewer = Role::create(['name' => 'reviewer', 'guard_name' => 'web']);
            $publish = Permission::create(['name' => 'publish', 'guard_name' => 'web']);
            $delete = Permission::create(['name' => 'delete', 'guard_name' => 'web']);

            $editor->givePermissionTo($publish);
            $editor->denyPermissionTo($delete);
            $reviewer->givePermissionTo([$publish, $delete]);

            $stock = new PermissionRegistrar(
                $this->app->make(ConfigRepository::class),
                $this->app,
                $this->app->make(ModelCacheCoordinator::class),
            );
            $stock->forgetCachedPermissions();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertTrue($stock->hasDeniedRolePermissions());
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            $linkQueries = array_values(array_filter(
                $queries,
                static fn (string $sql): bool => str_contains($sql, 'role_has_permissions'),
            ));
            $this->assertCount(1, $linkQueries);
            $this->assertStringContainsString('role_key', $linkQueries[0]);
            $this->assertStringContainsString('permission_key', $linkQueries[0]);
            $this->assertStringContainsString('is_denied', $linkQueries[0]);
            $this->assertStringNotContainsString('"roles".*', $linkQueries[0]);

            $stockPayload = $stock->getCacheRepository()->get($stock->getCacheKey())['value'];

            $eager = new class($this->app->make(ConfigRepository::class), $this->app, $this->app->make(ModelCacheCoordinator::class)) extends PermissionRegistrar {};
            $eager->forgetCachedPermissions();
            $this->assertTrue($eager->hasDeniedRolePermissions());
            $eagerPayload = $eager->getCacheRepository()->get($eager->getCacheKey())['value'];

            $this->assertSame(serialize($eagerPayload), serialize($stockPayload));

            $user = PermissionTenantUser::create(['name' => 'Cache Build User']);
            $user->assignRole($editor, $reviewer);
            $registrar->clearPermissionsCollection();
            $this->assertTrue($user->hasPermissionTo('publish'));
            $this->assertFalse($user->hasPermissionTo('delete'));
            $this->assertSame(['delete'], $user->getDeniedPermissions()->pluck('name')->all());
        });
    }

    /**
     * Create two tenants with matching role and permission catalogs for queued-assignment tests.
     *
     * @return array{Tenant, Tenant, Role, Permission, Role, Permission}
     */
    private function createQueuedAssignmentTenants(TenancyManager $tenancy): array
    {
        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(10);

        $first = $this->tenant('queued-first');
        $second = $this->tenant('queued-second');

        [$roleA, $permissionA] = $tenancy->forTenant($first, static fn (): array => [
            Role::create(['name' => 'editor-a', 'guard_name' => 'web']),
            Permission::create(['name' => 'publish-a', 'guard_name' => 'web']),
        ]);
        [$roleB, $permissionB] = $tenancy->forTenant($second, static fn (): array => [
            Role::create(['name' => 'editor-b', 'guard_name' => 'web']),
            Permission::create(['name' => 'publish-b', 'guard_name' => 'web']),
        ]);

        return [$first, $second, $roleA, $permissionA, $roleB, $permissionB];
    }

    /**
     * Queue role and direct permission assignments on an unsaved subject across two tenants.
     */
    private function queueAssignmentsAcrossTenants(
        TenancyManager $tenancy,
        PermissionTenantUser $user,
        Tenant $first,
        Role $roleA,
        Permission $permissionA,
        Tenant $second,
        Role $roleB,
        Permission $permissionB,
    ): void {
        $tenancy->forTenant($first, static function () use ($user, $roleA, $permissionA): void {
            $user->assignRole($roleA);
            $user->givePermissionTo($permissionA);
        });
        $tenancy->forTenant($second, static function () use ($user, $roleB, $permissionB): void {
            $user->assignRole($roleB);
            $user->givePermissionTo($permissionB);
        });
    }

    /**
     * Create a persisted tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::factory()->create(['slug' => $slug]);
    }
}

class PermissionTenantUser extends Model implements AuthorizableContract
{
    use Authorizable;
    use HasRoles;

    public bool $timestamps = false;

    protected ?string $table = 'permission_tenant_users';

    protected array $guarded = [];

    protected string $guard_name = 'web';

    public function customPivotRoles()
    {
        return $this->roles()->using(CustomPermissionPivot::class);
    }
}

class CustomPermissionPivot extends Pivot
{
}

class UlidPermissionRole extends Role
{
    use HasUlids;
}

class CustomStringKeyPermissionRole extends Role
{
    public bool $incrementing = false;

    protected string $keyType = 'string';
}

class MethodOverrideStringKeyPermissionRole extends Role
{
    public function getIncrementing(): bool
    {
        return false;
    }

    public function getKeyType(): string
    {
        return 'string';
    }
}

class SurvivingForgetArrayStore extends ArrayStore
{
    public ?string $blockedKey = null;

    public function forget(string $key): bool
    {
        if ($key === $this->blockedKey) {
            return false;
        }

        return parent::forget($key);
    }
}

class ExplicitIntegerPermissionRole extends Role
{
    public function usesUniqueIds(): bool
    {
        return false;
    }
}

class PropertyIncrementingIntegerPermissionRole extends Role
{
    public bool $incrementing = true;
}

class PropertyKeyTypeIntegerPermissionRole extends Role
{
    protected string $keyType = 'int';
}

class NullableCustomIdPermissionRole extends Role
{
    public function newUniqueId(): ?string
    {
        return parent::newUniqueId() !== null ? 'custom-nullable-id' : null;
    }
}

class SoftDeletablePermissionRole extends Role
{
    use SoftDeletes;
}

class CustomPermissionRoleSubclass extends Role
{
}

class CustomPermissionModelSubclass extends Permission
{
}

class TenantScopedPermissionRole extends Role
{
    use TenantScoped;
}

class TenantScopedPermissionModel extends Permission
{
    use TenantScoped;
}

class InvalidPermissionModel extends Model
{
}

class CrossConnectionPermissionTenantUser extends PermissionTenantUser
{
    protected UnitEnum|string|null $connection = 'permission_shared_subjects';

    protected ?string $table = 'permission_cross_connection_users';
}

class TestingConnectionPermissionRole extends Role
{
    protected UnitEnum|string|null $connection = 'testing';
}

class TestingConnectionPermissionModel extends Permission
{
    protected UnitEnum|string|null $connection = 'testing';
}
