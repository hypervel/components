<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Tenancy;

use Hypervel\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Attributes\Table;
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
use Hypervel\Support\Facades\Gate;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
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

use function array_column;
use function dirname;
use function str_repeat;
use function strtolower;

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
        $permission = Permission::findOrCreate('articles.edit');

        $this->assertTrue(Str::isUuid((string) $role->getKey()));
        $this->assertTrue(Str::isUuid((string) $permission->getKey()));
        $this->assertFalse($role->getIncrementing());
        $this->assertSame('string', $role->getKeyType());
        $this->assertSame($tenant->id, $role->tenant_id);
        $this->assertSame($tenant->id, $permission->tenant_id);

        $ulidRole = new UlidPermissionRole;
        $ulid = (string) $ulidRole->newUniqueId();
        $this->assertTrue($ulidRole->usesUniqueIds());
        $this->assertTrue(Str::isUlid($ulid));
        $this->assertStringContainsString(
            'where',
            strtolower($ulidRole->resolveRouteBindingQuery(UlidPermissionRole::query(), $ulid)->toSql()),
        );
        try {
            $ulidRole->resolveRouteBindingQuery(UlidPermissionRole::query(), 'not-a-ulid');
            $this->fail('Expected ModelNotFoundException for invalid ULID route binding on UlidPermissionRole.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $customStringRole = new CustomStringKeyPermissionRole;
        $this->assertFalse($customStringRole->usesUniqueIds());
        $this->assertFalse($customStringRole->getIncrementing());
        $this->assertSame('string', $customStringRole->getKeyType());
        $this->assertNull($customStringRole->newUniqueId());

        $attributedStringRole = new AttributedCustomStringKeyPermissionRole;
        $this->assertFalse($attributedStringRole->usesUniqueIds());
        $this->assertFalse($attributedStringRole->getIncrementing());
        $this->assertSame('string', $attributedStringRole->getKeyType());
        $this->assertNull($attributedStringRole->newUniqueId());
        $this->assertStringContainsString(
            'where',
            strtolower($attributedStringRole->resolveRouteBindingQuery(AttributedCustomStringKeyPermissionRole::query(), 'custom-attributed-slug')->toSql()),
        );

        $intOverrideRole = new ExplicitIntegerPermissionRole;
        $this->assertFalse($intOverrideRole->usesUniqueIds());
        $this->assertTrue($intOverrideRole->getIncrementing());
        $this->assertSame('int', $intOverrideRole->getKeyType());

        $nullableRole = new NullableCustomIdPermissionRole;
        $this->assertSame('custom-nullable-id', $nullableRole->newUniqueId());
        $this->assertSame($role->id, $role->resolveRouteBindingQuery(Role::query(), $role->id)->first()?->id);

        try {
            $role->resolveRouteBindingQuery(Role::query(), 'not-a-uuid');
            $this->fail('Expected ModelNotFoundException for invalid UUID route binding on stock tenant Role.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->assertStringContainsString(
            'where',
            strtolower($customStringRole->resolveRouteBindingQuery(CustomStringKeyPermissionRole::query(), 'custom-slug')->toSql()),
        );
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

        // Denied delete must not have evicted the frozen tenant's shared catalog cache.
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

        // Provisioning import shells are also read-only.
        $shell = Tenant::factory()->create(['slug' => 'shell', 'status' => TenantStatus::Provisioning]);
        DB::table('tenants')->where('id', $shell->id)->update([
            'imported_manifest_hash' => str_repeat('a', 64),
        ]);
        $shell = Tenant::query()->findOrFail($shell->id);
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
            $this->assertSame(0, Artisan::call('permission:show'));
            $output = Artisan::output();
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
            $registrar->getCacheRepository()->forever($tokenKey, 'stale-token-before-import');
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
        string $permissionStore,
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
     * @return iterable<string, array{array{default: string, stores: array<string, mixed>}, string}>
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
        yield 'default sentinel resolving to tenant store' => [
            [
                'default' => 'tenant',
                'stores' => [
                    'array' => ['driver' => 'array'],
                    'tenant' => ['driver' => 'tenant', 'store' => 'array'],
                ],
            ],
            'default',
        ];
        yield 'failover wrapping tenant store' => [
            [
                'default' => 'array',
                'stores' => [
                    'array' => ['driver' => 'array'],
                    'tenant' => ['driver' => 'tenant', 'store' => 'array'],
                    'fallback' => ['driver' => 'failover', 'stores' => ['tenant', 'array']],
                ],
            ],
            'fallback',
        ];
        yield 'stack wrapping tenant store' => [
            [
                'default' => 'array',
                'stores' => [
                    'array' => ['driver' => 'array'],
                    'tenant' => ['driver' => 'tenant', 'store' => 'array'],
                    'layered' => ['driver' => 'stack', 'stores' => ['array', 'tenant']],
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

#[Table(keyType: 'string', incrementing: false)]
class AttributedCustomStringKeyPermissionRole extends Role
{
}

class ExplicitIntegerPermissionRole extends Role
{
    public function usesUniqueIds(): bool
    {
        return false;
    }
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
