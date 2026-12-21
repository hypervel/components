<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Integration;

use Closure;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Permission\Contracts\Permission;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Models\Permission as PermissionModel;
use Hypervel\Permission\Models\Role as RoleModel;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\DefineDatabase;
use Hypervel\Tests\Permission\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use UnitEnum;

use function array_column;
use function array_filter;
use function array_values;
use function serialize;
use function str_contains;

class EagerLoadingPermissionRegistrar extends PermissionRegistrar
{
    /**
     * Get permissions with their roles using eager loading.
     */
    protected function getPermissionsWithRoles(?string $permissionClass = null): Collection
    {
        $permissionClass ??= $this->permissionClass;

        return $permissionClass::select()->with('roles')->get();
    }
}

class PermissionWithConstrainedRoles extends PermissionModel
{
    protected ?string $table = 'permissions';

    /**
     * A permission can be applied to roles excluding auditors.
     */
    public function roles(): BelongsToMany
    {
        return parent::roles()
            ->where('roles.name', '!=', 'auditor')
            ->orderByDesc('roles.name');
    }
}

class PermissionWithAfterQueryRoles extends PermissionModel
{
    protected ?string $table = 'permissions';

    /**
     * A permission can be applied to roles filtered after the query runs.
     */
    public function roles(): BelongsToMany
    {
        return parent::roles()->afterQuery(
            fn ($roles) => $roles->reject(fn ($role) => $role->name === 'writer')->values()
        );
    }
}

class RoleWithEagerLoadedPermissions extends RoleModel
{
    protected ?string $table = 'roles';

    protected array $with = ['permissions'];
}

class RoleWithCustomHydration extends RoleModel
{
    protected ?string $table = 'roles';

    /**
     * Create a new model instance that is existing.
     */
    public function newFromBuilder(array|object $attributes = [], UnitEnum|string|null $connection = null): static
    {
        $role = parent::newFromBuilder($attributes, $connection);
        $role->name = 'hydrated-' . $role->name;

        return $role;
    }
}

class PermissionCacheBuildTest extends TestCase
{
    /**
     * @var array<int, array{class-string<Model>, string}>
     */
    private array $registeredScopes = [];

    protected function tearDown(): void
    {
        $scopes = Model::getAllGlobalScopes();

        foreach ($this->registeredScopes as [$model, $name]) {
            unset($scopes[$model][$name]);
        }

        Model::setAllGlobalScopes($scopes);
        $this->registeredScopes = [];

        parent::tearDown();
    }

    public function testItBuildsTheSameCacheAsEagerLoadingTheRoles(): void
    {
        $this->seedLinks();

        $this->assertSameCacheAsEagerLoading();
    }

    public function testItBuildsTheSameCacheAsEagerLoadingWithDeniedRolePermissions(): void
    {
        $this->seedLinks();

        $roles = $this->app->make(Role::class);
        $roles::findByName('editor')->denyPermissionTo('review');
        $roles::findByName('writer')->denyPermissionTo('edit-news');

        $this->assertSameCacheAsEagerLoading();

        $registrar = $this->newRegistrar();
        $registrar->forgetCachedPermissions();

        $this->assertTrue($registrar->hasDeniedRolePermissions());

        $this->testUser->assignRole('editor', 'writer');
        $this->assertTrue($this->testUser->hasPermissionTo('publish'));
        $this->assertFalse($this->testUser->hasPermissionTo('review'));
        $this->assertFalse($this->testUser->hasPermissionTo('edit-news'));
        $this->assertEqualsCanonicalizing(
            ['review', 'edit-news'],
            $this->testUser->getDeniedPermissions()->pluck('name')->all(),
        );
    }

    #[DefineDatabase('usesTeams', defer: false)]
    public function testItBuildsTheSameCacheAsEagerLoadingTheRolesWithTeams(): void
    {
        $this->setUpTeams();

        $this->seedLinks(['team_test_id' => 1]);
        $this->app->make(Role::class)->create(['name' => 'global', 'team_test_id' => null])->givePermissionTo('publish');
        setPermissionsTeamId(2);
        $this->app->make(Role::class)->create(['name' => 'writer', 'team_test_id' => 2])->givePermissionTo('publish');

        $this->assertSameCacheAsEagerLoading();
    }

    public function testItBuildsTheSameCacheAsEagerLoadingTheRolesWithUuidKeysAndSoftDeletes(): void
    {
        $this->setUpCustomModels();

        $this->seedLinks();
        $this->app->make(Role::class)->findByName('reviewer')->delete();
        $this->app->make(Permission::class)->findByName('audit')->delete();

        $this->assertSameCacheAsEagerLoading();
    }

    public function testItBuildsTheSameCacheAsEagerLoadingTheRolesWithGlobalScopes(): void
    {
        $this->seedLinks();

        $this->addScope(Role::class, 'hide-editor', fn ($query) => $query->where('name', '!=', 'editor'));
        $this->addScope(Permission::class, 'hide-review', fn ($query) => $query->where('name', '!=', 'review'));

        $this->assertSameCacheAsEagerLoading();
    }

    public function testItBuildsTheSameCacheAsEagerLoadingWhenNoRoleHasAPermission(): void
    {
        $this->assertSameCacheAsEagerLoading();
    }

    public function testItStreamsRolePermissionLinksWithoutHydratingRolesPerLink(): void
    {
        $this->seedLinks();

        $registrar = $this->newRegistrar();
        $registrar->forgetCachedPermissions();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $registrar->hasDeniedRolePermissions();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $linkQuery = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'role_has_permissions'),
        ));

        $this->assertCount(1, $linkQuery);
        $this->assertStringContainsString('role_key', $linkQuery[0]);
        $this->assertStringContainsString('permission_key', $linkQuery[0]);
        $this->assertStringContainsString('is_denied', $linkQuery[0]);
        $this->assertStringNotContainsString('"roles".*', $linkQuery[0]);

        $this->assertSameCacheAsEagerLoading();

        $permissions = $registrar->getPermissions();
        $this->assertSame(
            ['editor', 'writer'],
            $permissions->firstWhere('name', 'publish')->roles->pluck('name')->sort()->values()->all(),
        );
    }

    public function testItBuildsTheSameCacheAsEagerLoadingThroughACustomisedRolesRelation(): void
    {
        $this->seedLinks();

        $this->app->make(PermissionRegistrar::class)->setPermissionClass(PermissionWithConstrainedRoles::class);

        $this->assertSameCacheAsEagerLoading();

        $permissions = (new ReflectionMethod(PermissionRegistrar::class, 'getPermissionsWithRoles'))
            ->invoke($this->newRegistrar());

        $this->assertEmpty($permissions->firstWhere('name', 'audit')->roles);
        $this->assertSame(['writer', 'editor'], $permissions->firstWhere('name', 'publish')->roles->pluck('name')->all());
    }

    public function testItBuildsTheSameCacheAsEagerLoadingWhenTheRolesRelationHasAfterQueryCallbacks(): void
    {
        $this->seedLinks();

        $this->app->make(PermissionRegistrar::class)->setPermissionClass(PermissionWithAfterQueryRoles::class);

        $this->assertSameCacheAsEagerLoading();

        $permissions = (new ReflectionMethod(PermissionRegistrar::class, 'getPermissionsWithRoles'))
            ->invoke($this->newRegistrar());

        $this->assertSame(['editor'], $permissions->firstWhere('name', 'publish')->roles->pluck('name')->all());
    }

    // Laravel only runs after-query callbacks registered on the relation, not ones a global scope adds.
    public function testItBuildsTheSameCacheAsEagerLoadingWhenARoleGlobalScopeAddsAnAfterQueryCallback(): void
    {
        $this->seedLinks();

        $this->addScope(Role::class, 'hide-writer', fn ($query) => $query->afterQuery(
            fn ($roles) => $roles->reject(fn ($role) => $role->name === 'writer')->values()
        ));

        $this->assertSameCacheAsEagerLoading();

        $permissions = (new ReflectionMethod(PermissionRegistrar::class, 'getPermissionsWithRoles'))
            ->invoke($this->newRegistrar());

        $this->assertSame(['writer', 'editor'], $permissions->firstWhere('name', 'publish')->roles->pluck('name')->all());
    }

    public function testItBuildsTheSameCacheAsEagerLoadingWhenTheRoleModelEagerLoadsRelations(): void
    {
        $this->seedLinks();

        $this->app->make(PermissionRegistrar::class)->setRoleClass(RoleWithEagerLoadedPermissions::class);

        $this->assertSameCacheAsEagerLoading();
    }

    #[DataProvider('retrievedListenerProvider')]
    public function testItPreservesRoleRetrievedObserversAndTheirCachedAttributes(bool $wildcard): void
    {
        $this->seedLinks();

        $retrieved = [];
        $observe = function ($role) use (&$retrieved): void {
            $retrieved[] = $role->getKey();
            $role->name = 'observed-' . $role->name;
        };

        if ($wildcard) {
            Event::listen('eloquent.retrieved: *', function ($event, $models) use ($observe): void {
                if ($models[0] instanceof RoleModel) {
                    $observe($models[0]);
                }
            });
        } else {
            RoleModel::retrieved($observe);
        }

        $registrar = $this->newRegistrar();
        $registrar->forgetCachedPermissions();
        $permissions = $registrar->getPermissions();

        // 10 linked role rows from getPermissionsWithRoles() plus 8 roles from getRolesForCache().
        $this->assertCount(18, $retrieved);
        $this->assertSame(
            ['observed-writer', 'observed-editor'],
            $permissions->firstWhere('name', 'publish')->roles->pluck('name')->all(),
        );

        $this->assertSameCacheAsEagerLoading();
    }

    /**
     * Provide direct and wildcard retrieved listener modes.
     */
    public static function retrievedListenerProvider(): array
    {
        return [
            'direct listener' => [false],
            'wildcard listener' => [true],
        ];
    }

    public function testItPreservesCustomRoleHydrationInTheCache(): void
    {
        $this->seedLinks();

        $this->app->make(PermissionRegistrar::class)->setRoleClass(RoleWithCustomHydration::class);

        $this->assertSameCacheAsEagerLoading();
    }

    public function testItPreservesPivotDataForCustomRegistrarsCallingTheParentLoader(): void
    {
        $this->seedLinks();

        $registrar = new class($this->app->make(ConfigRepository::class), $this->app, $this->app->make(ModelCacheCoordinator::class)) extends PermissionRegistrar {
            public function getPermissionsWithRoles(?string $permissionClass = null): Collection
            {
                return parent::getPermissionsWithRoles($permissionClass);
            }
        };

        $permission = $registrar->getPermissionsWithRoles()->firstWhere('name', 'publish');

        $this->assertSame(
            $permission->getKey(),
            $permission->roles->first()->pivot->getAttribute($registrar->pivotPermission),
        );
    }

    public function testItPreservesWildcardAuthorizationAfterRebuildingAndReloadingTheCache(): void
    {
        $this->assertWildcardAuthorizationAfterRebuildingAndReloadingTheCache();
    }

    #[DefineDatabase('usesTeams', defer: false)]
    public function testItPreservesWildcardAuthorizationAfterRebuildingAndReloadingTheCacheWithTeams(): void
    {
        $this->setUpTeams();

        $this->assertWildcardAuthorizationAfterRebuildingAndReloadingTheCache();
    }

    /**
     * Verify wildcard authorization works identically across cold and warm catalog loads.
     */
    private function assertWildcardAuthorizationAfterRebuildingAndReloadingTheCache(): void
    {
        config()->set('permission.enable_wildcard_permission', true);
        $this->app->make(Permission::class)->create(['name' => 'posts.*']);
        $role = $this->app->make(Role::class)->create(['name' => 'publisher']);
        $role->givePermissionTo('posts.*');
        $this->testUser->assignRole($role);
        $this->assertSameCacheAsEagerLoading();

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (['cold', 'warm'] as $state) {
            $registrar->clearPermissionsCollection();
            $this->testUser->unsetRelation('roles')->unsetRelation('permissions');

            $permission = $registrar->getPermissions(['name' => 'posts.*', 'guard_name' => 'web'])->sole();

            $this->assertSame(['publisher'], $permission->roles->pluck('name')->all(), $state);
            $this->assertTrue($this->testUser->hasPermissionTo($permission), $state);
            $this->assertTrue($this->testUser->hasPermissionTo('posts.edit'), $state);
            $this->assertFalse($this->testUser->hasPermissionTo('users.edit'), $state);
        }
    }

    /**
     * Create a fresh stock PermissionRegistrar instance.
     */
    private function newRegistrar(): PermissionRegistrar
    {
        return new PermissionRegistrar(
            $this->app->make(ConfigRepository::class),
            $this->app,
            $this->app->make(ModelCacheCoordinator::class),
        );
    }

    /**
     * Build the cache with the given registrar and return the stored payload.
     *
     * @return array<string, mixed>
     */
    private function snapshot(PermissionRegistrar $registrar): array
    {
        $registrar->forgetCachedPermissions();
        $registrar->hasDeniedRolePermissions();

        return $registrar->getCacheRepository()->get($registrar->getCacheKey())['value'];
    }

    /**
     * Assert the stock registrar produces the exact same cached payload as eager loading.
     */
    private function assertSameCacheAsEagerLoading(): void
    {
        $snapshot = $this->snapshot($this->newRegistrar());
        $eagerLoaded = $this->snapshot(new EagerLoadingPermissionRegistrar(
            $this->app->make(ConfigRepository::class),
            $this->app,
            $this->app->make(ModelCacheCoordinator::class),
        ));

        $this->assertSame(serialize($eagerLoaded), serialize($snapshot));
    }

    /**
     * Register a global scope on the bound model class and track it for teardown.
     */
    private function addScope(string $contract, string $name, Closure $scope): void
    {
        /** @var class-string<Model> $model */
        $model = $this->app->make($contract)::class;
        $model::addGlobalScope($name, $scope);

        $this->registeredScopes[] = [$model, $name];
    }

    /**
     * Seed overlapping role-permission links, an unused role and an unassigned permission.
     *
     * @param array<string, mixed> $roleAttributes
     */
    private function seedLinks(array $roleAttributes = []): void
    {
        $roles = [];
        foreach (['writer', 'editor', 'reviewer', 'auditor', 'unused'] as $name) {
            $roles[$name] = $this->app->make(Role::class)->create(['name' => $name] + $roleAttributes);
        }

        foreach (['publish', 'review', 'audit'] as $name) {
            $this->app->make(Permission::class)->create(['name' => $name]);
        }

        $roles['reviewer']->givePermissionTo(['review', 'edit-articles']);
        $roles['writer']->givePermissionTo(['edit-articles', 'edit-news', 'publish']);
        $roles['editor']->givePermissionTo(['publish', 'edit-articles', 'review']);
        $roles['auditor']->givePermissionTo(['audit', 'edit-news']);
    }
}
