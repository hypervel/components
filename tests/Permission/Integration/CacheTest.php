<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Integration;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\DatabaseStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Console\Command;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Contracts\Permission;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Exceptions\PermissionDoesNotExist;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Permission\Fixtures\Models\User;
use Hypervel\Tests\Permission\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

use function array_filter;
use function dirname;

class CacheTest extends TestCase
{
    use VerifiesDoubles;

    protected PermissionRegistrar $registrar;

    protected int $cacheInitCount = 0;

    protected int $cacheLoadCount = 0;

    // Permissions, role pivots and the role catalog. Upstream doesn't cache roles,
    // so its count is 2 and its role lookups query the database instead.
    protected int $cacheRunCount = 3;

    protected function setUpInCoroutine(): void
    {
        $this->registrar = $this->app->make(PermissionRegistrar::class);

        $this->registrar->forgetCachedPermissions();

        DB::connection()->enableQueryLog();

        if ($this->registrar->getCacheStore() instanceof DatabaseStore) {
            // A cold entry is read once, then filled under a cache lock: SQLite precheck, acquire, read again,
            // refresh, write and release.
            $this->cacheInitCount = 1;
            $this->cacheLoadCount = 6;
        }
    }

    public function testItCanCacheThePermissions(): void
    {
        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItFlushesTheCacheWhenCreatingAPermission(): void
    {
        $this->app->make(Permission::class)->create(['name' => 'new']);

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItFlushesTheCacheWhenUpdatingAPermission(): void
    {
        $permission = $this->app->make(Permission::class)->create(['name' => 'new']);

        $permission->name = 'other name';
        $permission->save();

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItFlushesTheCacheWhenCreatingARole(): void
    {
        $this->app->make(Role::class)->create(['name' => 'new']);

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItFlushesTheCacheWhenUpdatingARole(): void
    {
        $role = $this->app->make(Role::class)->create(['name' => 'new']);

        $role->name = 'other name';
        $role->save();

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItShouldNotFlushTheCacheWhenRemovingAPermissionFromAUser(): void
    {
        $this->testUser->givePermissionTo('edit-articles');

        $this->registrar->getPermissions();

        $this->testUser->revokePermissionTo('edit-articles');

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount(0);
    }

    public function testItShouldNotFlushTheCacheWhenRemovingARoleFromAUser(): void
    {
        $this->testUser->assignRole('testRole');

        $this->registrar->getPermissions();

        $this->testUser->removeRole('testRole');

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount(0);
    }

    public function testItFlushesTheCacheWhenRemovingARoleFromAPermission(): void
    {
        $this->testUserPermission->assignRole('testRole');

        $this->registrar->getPermissions();

        $this->testUserPermission->removeRole('testRole');

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItFlushesTheCacheWhenAssigningAPermissionToARole(): void
    {
        $this->testUserRole->givePermissionTo('edit-articles');

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItShouldNotFlushTheCacheOnUserCreation(): void
    {
        $this->registrar->getPermissions();

        User::create(['email' => 'new']);

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount(0);
    }

    public function testItFlushesTheCacheWhenGivingAPermissionToARole(): void
    {
        $this->testUserRole->givePermissionTo($this->testUserPermission);

        $this->resetQueryCount();

        $this->registrar->getPermissions();

        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testNoOpPermissionSyncDoesNotFlushTheCache(): void
    {
        $this->testUserRole->givePermissionTo($this->testUserPermission);
        $this->registrar->getPermissions();

        $this->testUserRole->syncPermissions($this->testUserPermission);

        $this->resetQueryCount();
        $this->registrar->getPermissions();

        $this->assertQueryCount(0);
    }

    public function testNoOpPermissionEffectSyncDoesNotFlushTheCache(): void
    {
        $this->testUserRole->givePermissionTo($this->testUserPermission);
        $this->registrar->getPermissions();

        $this->testUserRole->syncPermissionEffects(allowed: [$this->testUserPermission]);

        $this->resetQueryCount();
        $this->registrar->getPermissions();

        $this->assertQueryCount(0);
    }

    public function testItUsesTheCacheForHasPermissionTo(): void
    {
        $this->testUserRole->givePermissionTo(['edit-articles', 'edit-news', 'Edit News']);
        $this->testUser->assignRole('testRole');
        $this->testUser->loadMissing('roles', 'permissions');

        // assignRole() loaded the catalog to find the role by name, so the first check is cached too.
        $this->resetQueryCount();
        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles'));
        $this->assertQueryCount(0);

        $this->resetQueryCount();
        $this->assertTrue($this->testUser->hasPermissionTo('edit-news'));
        $this->assertQueryCount(0);

        $this->resetQueryCount();
        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles'));
        $this->assertQueryCount(0);

        $this->resetQueryCount();
        $this->assertTrue($this->testUser->hasPermissionTo('Edit News'));
        $this->assertQueryCount(0);
    }

    public function testColdAuthorizationLoadsTheCatalogAndTheModelAssignmentsOnce(): void
    {
        $this->testUserRole->givePermissionTo('edit-articles');
        $this->testUser->assignRole('testRole');
        $this->registrar->forgetCachedPermissions();
        $this->resetQueryCount();

        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles'));

        // The catalog, the user's direct permissions and the user's roles are each filled once.
        // A database store also reads the assignment token.
        $this->assertQueryCount(
            $this->cacheRunCount + 2
            + 3 * ($this->cacheInitCount + $this->cacheLoadCount)
            + $this->cacheInitCount
        );
    }

    public function testDirectGrantDoesNotLoadRolesWhenNoRoleDeniesPermissions(): void
    {
        $this->testUser->givePermissionTo('edit-articles');
        $this->registrar->forgetCachedPermissions();
        $this->resetQueryCount();

        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles'));
        $this->assertQueryCount(
            $this->cacheRunCount + 1
            + 2 * ($this->cacheInitCount + $this->cacheLoadCount)
            + $this->cacheInitCount
        );
    }

    public function testEmptyAssignmentsDoNotLoadTheCatalog(): void
    {
        $this->resetQueryCount();

        $this->assertFalse($this->testUser->hasRole('testRole'));
        $this->assertFalse($this->testUser->hasDeniedPermission('edit-articles'));
        $this->assertQueryCount(2 + 2 * ($this->cacheInitCount + $this->cacheLoadCount) + $this->cacheInitCount);

        $this->testUser->load('roles');
        $this->resetQueryCount();

        $this->assertFalse($this->testUser->hasDeniedPermissionViaRoles('edit-articles'));
        $this->assertQueryCount(0);
    }

    public function testStrictRoleChecksTreatOmittedNamesAndGuardsAsMissing(): void
    {
        Model::preventAccessingMissingAttributes();
        $this->testUser->assignRole('testRole');

        $this->testUser->load('roles:id,guard_name');
        $this->assertFalse($this->testUser->hasRole('testRole'));

        $this->testUser->load('roles:id,name');
        $this->assertTrue($this->testUser->hasRole('testRole'));
        $this->assertFalse($this->testUser->hasRole('testRole', 'web'));
    }

    public function testItDifferentiatesTheCacheByGuardName(): void
    {
        // Upstream passes the guard name as a permission name, so its test throws on the
        // next line before reaching the guard check. Create that permission so it continues.
        $this->app->make(Permission::class)->create(['name' => 'web']);
        $this->testUserRole->givePermissionTo(['edit-articles', 'web']);
        $this->testUser->assignRole('testRole');
        $this->testUser->loadMissing('roles', 'permissions');

        // assignRole() loaded the catalog to find the role by name.
        $this->resetQueryCount();
        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles', 'web'));
        $this->assertQueryCount(0);

        $this->resetQueryCount();

        $this->expectException(PermissionDoesNotExist::class);

        $this->testUser->hasPermissionTo('edit-articles', 'admin');
    }

    public function testItUsesTheCacheForGetAllPermissions(): void
    {
        $this->testUserRole->givePermissionTo($expected = ['edit-articles', 'edit-news']);
        $this->testUser->assignRole('testRole');
        $this->testUser->loadMissing('roles.permissions', 'permissions');

        // assignRole() loaded the catalog to find the role by name.
        $this->resetQueryCount();
        $this->registrar->getPermissions();
        $this->assertQueryCount(0);

        $this->resetQueryCount();
        $actual = $this->testUser->getAllPermissions()->pluck('name')->sort()->values();

        $this->assertEquals(collect($expected), $actual);
        $this->assertQueryCount(0);
    }

    public function testItShouldNotOverHydrateRolesForGetAllPermissions(): void
    {
        $this->testUserRole->givePermissionTo(['edit-articles', 'edit-news']);
        $permissions = $this->registrar->getPermissions();
        $roles = $permissions->flatMap->roles;

        // Each role carries its own role-permission pivot with the deny flag, so permissions
        // can't share upstream's single role instance. The cache stores role attributes once.
        $this->assertNotSame($roles[0], $roles[1]);
        $this->assertSame($roles[0]->getKey(), $roles[1]->getKey());
        $this->assertNotSame(
            $roles[0]->pivot->getAttribute($this->registrar->pivotPermission),
            $roles[1]->pivot->getAttribute($this->registrar->pivotPermission),
        );

        $cacheEntry = $this->registrar->getCacheRepository()->get($this->registrar->getCacheKey());

        $this->assertSame('present', $cacheEntry['__hypervel_model_cache']);

        $payload = $cacheEntry['value'];

        $matchingRoles = array_filter(
            $payload['roles'],
            fn (array $role): bool => $role['attributes'][$this->testUserRole->getKeyName()] === $this->testUserRole->getKey(),
        );

        $this->assertCount(1, $matchingRoles);
    }

    public function testItCanResetTheCacheWithArtisanCommand(): void
    {
        Artisan::call('permission:create-permission', ['name' => 'new-permission']);

        $permissionClass = $this->app->make(Permission::class);

        $this->assertCount(1, $permissionClass::where('name', 'new-permission')->get());

        $this->resetQueryCount();
        $this->registrar->getPermissions();
        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);

        Artisan::call('permission:cache-reset');

        $this->resetQueryCount();
        $this->registrar->getPermissions();
        $this->assertQueryCount($this->cacheInitCount + $this->cacheLoadCount + $this->cacheRunCount);
    }

    public function testItShowsAnErrorWhenTheCacheExistsButCannotBeFlushed(): void
    {
        $registrar = Double::for($this->registrar)->passthru();
        $registrar->expects('forgetCachedPermissions')->returns(false);

        $cacheRepository = Double::for(Repository::class)->strict();
        $cacheRepository->allows('has')->with($registrar->cacheKey)->returns(true);
        $registrar->expects('getCacheRepository')->returns($cacheRepository);

        $this->app->instance(PermissionRegistrar::class, $registrar);

        $exitCode = Artisan::call('permission:cache-reset');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Unable to flush cache.', Artisan::output());
    }

    public function testCacheResetCommandSucceedsWhenCacheKeyIsAbsent(): void
    {
        $registrar = Double::for($this->registrar)->passthru();
        $registrar->expects('forgetCachedPermissions')->returns(false);

        $cacheRepository = Double::for(Repository::class)->strict();
        $cacheRepository->allows('has')->with($registrar->cacheKey)->returns(false);
        $registrar->expects('getCacheRepository')->returns($cacheRepository);

        $this->app->instance(PermissionRegistrar::class, $registrar);

        $exitCode = Artisan::call('permission:cache-reset');

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringNotContainsString('Unable to flush cache.', Artisan::output());
    }

    public function testAssignmentTokenRotationFailureThrowsImmediatelyAndAfterCommit(): void
    {
        $store = new class extends ArrayStore {
            public function forever(string $key, mixed $value): bool
            {
                return false;
            }
        };

        Cache::extend('failing-token-rotation', static fn (): CacheRepository => new CacheRepository($store, ['store' => 'failing-token-rotation']));

        $originalStore = config('permission.cache.store');
        config()->set([
            'cache.stores.failing-token-rotation' => ['driver' => 'failing-token-rotation'],
            'permission.cache.store' => 'failing-token-rotation',
        ]);
        $this->registrar->initializeCache();

        try {
            $catalogKey = $this->registrar->getCacheKey();
            $this->registrar->getCacheRepository()->put($catalogKey, ['stale-catalog'], 60);

            $caught = null;

            try {
                $this->registrar->forgetCachedPermissions();
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(RuntimeException::class, $caught);
            $this->assertStringContainsString('Unable to rotate permission assignment cache token', $caught->getMessage());
            $this->assertStringContainsString('[failing-token-rotation]', $caught->getMessage());
            $this->assertNull($this->registrar->getCacheRepository()->get($catalogKey));

            // A committed transaction surfaces failed token rotation after commit.
            $caughtCommit = null;

            try {
                DB::transaction(function (): void {
                    $this->registrar->rotateModelAssignmentCacheTokenAfterMutation(null);
                });
            } catch (RuntimeException $exception) {
                $caughtCommit = $exception;
            }

            $this->assertInstanceOf(RuntimeException::class, $caughtCommit);
            $this->assertStringContainsString('Unable to rotate permission assignment cache token', $caughtCommit->getMessage());
        } finally {
            config()->set('permission.cache.store', $originalStore);
            $this->registrar->initializeCache();
        }
    }

    public function testNullCacheStoreAllowsResetAndAssignmentCacheTokenRotation(): void
    {
        $originalStore = config('permission.cache.store');
        config()->set([
            'cache.stores.null' => ['driver' => 'null'],
            'permission.cache.store' => 'null',
        ]);
        $this->registrar->initializeCache();

        try {
            $this->assertTrue($this->registrar->forgetCachedPermissions());

            DB::transaction(function (): void {
                $this->registrar->rotateModelAssignmentCacheTokenAfterMutation(null);
            });

            $this->artisan('permission:cache-reset')->assertSuccessful();
        } finally {
            config()->set('permission.cache.store', $originalStore);
            $this->registrar->initializeCache();
        }
    }

    public function testStandaloneCreateMigrationEvictsBeforeDdlAndRecoversAfterCacheRepair(): void
    {
        $store = new class extends ArrayStore {
            public bool $failForget = true;

            public function forget(string $key): bool
            {
                if ($this->failForget) {
                    return false;
                }

                return parent::forget($key);
            }
        };

        Cache::extend('recoverable-standalone-migration', static fn (): CacheRepository => new CacheRepository($store, ['store' => 'recoverable-standalone-migration']));

        $originalPermission = config()->array('permission');
        $originalDatabase = config()->string('database.default');
        $tables = [
            'roles' => 'standalone_recover_roles',
            'permissions' => 'standalone_recover_permissions',
            'model_has_permissions' => 'standalone_recover_model_has_permissions',
            'model_has_roles' => 'standalone_recover_model_has_roles',
            'role_has_permissions' => 'standalone_recover_role_has_permissions',
        ];
        config()->set([
            'database.default' => 'standalone_recover',
            'database.connections.standalone_recover' => config()->array('database.connections.testing'),
            'cache.stores.recoverable-standalone-migration' => ['driver' => 'recoverable-standalone-migration'],
            'permission.table_names' => $tables,
            'permission.cache.store' => 'recoverable-standalone-migration',
            'permission.cache.keys.roles' => 'standalone.recover.roles',
            'permission.cache.keys.model_token' => 'standalone.recover.token',
        ]);
        DB::purge('standalone_recover');

        Cache::store('recoverable-standalone-migration')->put('standalone.recover.roles', ['stale' => true], 60);

        $migration = require dirname(__DIR__, 3) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php';

        try {
            // Dry-run pretend must leave the warm cache untouched and not trigger eviction failures.
            DB::pretend(static fn () => $migration->up());
            $this->assertNotNull(Cache::store('recoverable-standalone-migration')->get('standalone.recover.roles'));

            foreach ($tables as $tableName) {
                $this->assertFalse(Schema::hasTable($tableName));
            }

            $caught = null;

            try {
                $migration->up();
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(RuntimeException::class, $caught);
            $this->assertStringContainsString('Unable to evict permission cache key [standalone.recover.roles]', $caught->getMessage());
            $this->assertStringContainsString('[recoverable-standalone-migration]', $caught->getMessage());

            foreach ($tables as $tableName) {
                $this->assertFalse(Schema::hasTable($tableName), "Expected pre-DDL eviction failure to leave [{$tableName}] uncreated.");
            }

            // Repair the same backend with the stale key still present and retry.
            $store->failForget = false;
            $this->assertNotNull(Cache::store('recoverable-standalone-migration')->get('standalone.recover.roles'));

            $migration->up();

            foreach ($tables as $tableName) {
                $this->assertTrue(Schema::hasTable($tableName), "Expected retry after cache recovery to create [{$tableName}].");
            }

            $this->assertNull(Cache::store('recoverable-standalone-migration')->get('standalone.recover.roles'));
        } finally {
            $store->failForget = false;
            $migration->down();
            config()->set([
                'permission' => $originalPermission,
                'database.default' => $originalDatabase,
            ]);
            DB::purge('standalone_recover');
            $this->registrar->initializeCache();
        }
    }

    protected function resetQueryCount(): void
    {
        DB::flushQueryLog();
    }

    protected function assertQueryCount(int $expected): void
    {
        $this->assertCount($expected, DB::getQueryLog());
    }
}
