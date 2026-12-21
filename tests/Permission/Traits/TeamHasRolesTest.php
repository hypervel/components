<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Traits;

use BadMethodCallException;
use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Events\RoleAttachedEvent;
use Hypervel\Permission\Events\RoleDetachedEvent;
use Hypervel\Permission\Exceptions\RoleDoesNotExist;
use Hypervel\Permission\Exceptions\TeamNotSelected;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Permission\Traits\HasPermissions;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Tests\Permission\Fixtures\Models\User;
use Hypervel\Tests\Permission\Fixtures\Models\UserWithoutHasRoles;
use UnitEnum;

class TeamHasRolesCustomPivot extends MorphPivot
{
}

class TeamHasRolesCustomPivotUser extends UserWithoutHasRoles
{
    use HasRoles {
        roles as traitRoles;
    }

    /**
     * Get the roles relation through the custom pivot.
     */
    public function roles(): BelongsToMany
    {
        return $this->traitRoles()
            ->withPivot('team_test_id')
            ->using(TeamHasRolesCustomPivot::class);
    }
}

class TeamHasRolesTest extends HasRolesTest
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('permission.teams', true);
    }

    protected function setUpInCoroutine(): void
    {
        $this->setUpTeams();
    }

    public function testItDeletesPivotTableEntriesWhenDeletingModelsFromHasRolesTest(): void
    {
        parent::testItDeletesPivotTableEntriesWhenDeletingModels();
    }

    public function testItDeletesPivotTableEntriesWhenDeletingModels(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);

        setPermissionsTeamId(1);
        $user1->assignRole('testRole');
        $user1->givePermissionTo('edit-articles');
        $user2->assignRole('testRole');
        $user2->givePermissionTo('edit-articles');
        setPermissionsTeamId(2);
        $user1->givePermissionTo('edit-news');

        $this->assertDatabaseHas('model_has_permissions', [config('permission.column_names.model_morph_key') => $user1->id]);
        $this->assertDatabaseHas('model_has_roles', [config('permission.column_names.model_morph_key') => $user1->id]);

        $user1->delete();

        setPermissionsTeamId(1);
        $this->assertDatabaseMissing('model_has_permissions', [config('permission.column_names.model_morph_key') => $user1->id]);
        $this->assertDatabaseMissing('model_has_roles', [config('permission.column_names.model_morph_key') => $user1->id]);
        $this->assertDatabaseHas('model_has_permissions', [config('permission.column_names.model_morph_key') => $user2->id]);
        $this->assertDatabaseHas('model_has_roles', [config('permission.column_names.model_morph_key') => $user2->id]);
    }

    public function testItCanAssignSameAndDifferentRolesOnSameUserDifferentTeams(): void
    {
        app(Role::class)->create(['name' => 'testRole3']); // team_test_id = 1 by main class
        app(Role::class)->create(['name' => 'testRole3', 'team_test_id' => 2]);
        app(Role::class)->create(['name' => 'testRole4', 'team_test_id' => null]); // global role

        $testRole3Team1 = app(Role::class)->where(['name' => 'testRole3', 'team_test_id' => 1])->first();
        $testRole3Team2 = app(Role::class)->where(['name' => 'testRole3', 'team_test_id' => 2])->first();
        $testRole4NoTeam = app(Role::class)->where(['name' => 'testRole4', 'team_test_id' => null])->first();

        $this->assertNotNull($testRole3Team1);
        $this->assertNotNull($testRole3Team2);
        $this->assertNotNull($testRole4NoTeam);

        setPermissionsTeamId(1);
        $this->testUser->assignRole('testRole', 'testRole2');

        // explicit load of roles to assert no mismatch
        // when same role assigned in diff teams
        // while old team's roles are loaded
        $this->testUser->load('roles');

        setPermissionsTeamId(2);
        $this->testUser->assignRole('testRole', 'testRole3');

        setPermissionsTeamId(1);
        $this->testUser->load('roles');

        $this->assertSame(['testRole', 'testRole2'], $this->testUser->getRoleNames()->sort()->values()->all());
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'testRole2']));

        $this->testUser->assignRole('testRole3', 'testRole4');
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'testRole2', 'testRole3', 'testRole4']));
        $this->assertTrue($this->testUser->hasRole($testRole3Team1)); // testRole3 team=1
        $this->assertTrue($this->testUser->hasRole($testRole4NoTeam)); // global role team=null

        setPermissionsTeamId(2);
        $this->testUser->load('roles');

        $this->assertSame(['testRole', 'testRole3'], $this->testUser->getRoleNames()->sort()->values()->all());
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'testRole3']));
        $this->assertTrue($this->testUser->hasRole($testRole3Team2)); // testRole3 team=2
        $this->testUser->assignRole('testRole4');
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'testRole3', 'testRole4']));
        $this->assertTrue($this->testUser->hasRole($testRole4NoTeam)); // global role team=null
    }

    public function testRoleLookupFindsGlobalAndCurrentTeamRolesOnly(): void
    {
        app(Role::class)->create(['name' => 'global-role', 'team_test_id' => null]);
        app(Role::class)->create(['name' => 'team-one-role', 'team_test_id' => 1]);
        app(Role::class)->create(['name' => 'team-two-role', 'team_test_id' => 2]);

        setPermissionsTeamId(1);

        $this->assertSame('global-role', app(Role::class)::findByName('global-role')->name);
        $this->assertSame('team-one-role', app(Role::class)::findByName('team-one-role')->name);

        try {
            app(Role::class)::findByName('team-two-role');
            $this->fail('Expected missing team role exception was not thrown.');
        } catch (RoleDoesNotExist) {
        }

        setPermissionsTeamId(2);

        $this->assertSame('team-two-role', app(Role::class)::findByName('team-two-role')->name);
    }

    public function testRoleLookupUsesFirstCatalogMatchForGlobalAndCurrentTeamRoleWithSameName(): void
    {
        app(Role::class)->create(['name' => 'shared-role', 'team_test_id' => null]);
        DB::table(Config::rolesTable())->insert([
            ['name' => 'shared-role', 'guard_name' => 'web', 'team_test_id' => 1],
            ['name' => 'shared-role', 'guard_name' => 'web', 'team_test_id' => 2],
        ]);

        foreach ([1, 2] as $team) {
            setPermissionsTeamId($team);
            $matches = app(PermissionRegistrar::class)->getRoles(['name' => 'shared-role', 'guard_name' => 'web']);

            $this->assertSame([null, $team], $matches->pluck('team_test_id')->all());
            $this->assertTrue($matches->first()->is(app(Role::class)::findByName('shared-role')));
        }
    }

    public function testFallbackRoleLookupFiltersTeamsBeforeSelectingOneResult(): void
    {
        DB::table(Config::rolesTable())->insert([
            [
                'name' => 'fallback-role',
                'guard_name' => 'web',
                'team_test_id' => 2,
            ],
            [
                'name' => 'fallback-role',
                'guard_name' => 'web',
                'team_test_id' => 1,
            ],
            [
                'name' => 'fallback-role',
                'guard_name' => 'web',
                'team_test_id' => null,
            ],
        ]);
        $registrar = app(PermissionRegistrar::class);

        setPermissionsTeamId(1);
        $teamRole = $registrar->getRoles([
            'name' => 'fallback-role',
            'guard_name' => 'web',
            'team_test_id' => [2, 1],
        ], true)->sole();
        $this->assertSame(1, $teamRole->team_test_id);

        setPermissionsTeamId(null);
        $globalRole = $registrar->getRoles([
            'name' => 'fallback-role',
            'guard_name' => 'web',
            'team_test_id' => [2, null],
        ], true)->sole();
        $this->assertNull($globalRole->team_test_id);
    }

    public function testIncompatibleRoleCatalogIsTeamFilteredAndLoadedOncePerCoroutine(): void
    {
        DB::table(Config::rolesTable())->insert([
            [
                'name' => 'standalone-role',
                'guard_name' => 'web',
                'team_test_id' => 2,
            ],
            [
                'name' => 'standalone-role',
                'guard_name' => 'web',
                'team_test_id' => 1,
            ],
        ]);
        setPermissionsTeamId(1);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $registrar = app(PermissionRegistrar::class);
        $parameters = [
            'name' => 'standalone-role',
            'guard_name' => 'web',
            'team_test_id' => [2, 1],
        ];
        $first = $registrar->getRoles($parameters, true, TeamFallbackRole::class)->sole();
        $second = $registrar->getRoles($parameters, true, TeamFallbackRole::class)->sole();

        $this->assertSame(1, $first->team_test_id);
        $this->assertTrue($first->is($second));
        $this->assertCount(1, DB::getQueryLog());
    }

    public function testRoleFindOrCreateCreatesCurrentTeamRoleWhenOnlyAnotherTeamHasSameName(): void
    {
        app(Role::class)->create(['name' => 'team-find-or-create', 'team_test_id' => 2]);

        setPermissionsTeamId(1);

        $role = app(Role::class)::findOrCreate('team-find-or-create');

        $this->assertSame(1, $role->team_test_id);
        $this->assertDatabaseHas(Config::rolesTable(), [
            'name' => 'team-find-or-create',
            'guard_name' => 'web',
            'team_test_id' => 1,
        ]);
        $this->assertSame(2, app(Role::class)->where('name', 'team-find-or-create')->count());
    }

    public function testRoleFindOrCreateReturnsGlobalRoleInCurrentTeamScope(): void
    {
        $globalRoleId = DB::table(Config::rolesTable())->insertGetId([
            'name' => 'global-find-or-create',
            'guard_name' => 'web',
            'team_test_id' => null,
        ]);

        setPermissionsTeamId(1);

        $role = app(Role::class)::findOrCreate('global-find-or-create');

        $this->assertSame($globalRoleId, $role->getKey());
        $this->assertNull($role->team_test_id);
        $this->assertSame(1, app(Role::class)->where('name', 'global-find-or-create')->count());
    }

    public function testItCanSyncOrRemoveRolesWithoutDetachOnDifferentTeams(): void
    {
        app(Role::class)->create(['name' => 'testRole3', 'team_test_id' => 2]);

        setPermissionsTeamId(1);
        $this->testUser->syncRoles('testRole', 'testRole2');

        setPermissionsTeamId(2);
        $this->testUser->syncRoles('testRole', 'testRole3');

        setPermissionsTeamId(1);
        $this->testUser->load('roles');

        $this->assertSame(['testRole', 'testRole2'], $this->testUser->getRoleNames()->sort()->values()->all());

        $this->testUser->removeRole('testRole');
        $this->assertSame(['testRole2'], $this->testUser->getRoleNames()->sort()->values()->all());

        setPermissionsTeamId(2);
        $this->testUser->load('roles');

        $this->assertSame(['testRole', 'testRole3'], $this->testUser->getRoleNames()->sort()->values()->all());
    }

    public function testItCanRemoveARoleFromOneTeamWhenUsingACustomPivotClass(): void
    {
        $this->useAuthUserModel(TeamHasRolesCustomPivotUser::class);

        app(Role::class)->create(['name' => 'testRole3', 'team_test_id' => 2]);

        $user = TeamHasRolesCustomPivotUser::create(['email' => 'custom-pivot-remove-role@test.com']);

        setPermissionsTeamId(1);
        $user->syncRoles('testRole', 'testRole2');

        setPermissionsTeamId(2);
        $user->syncRoles('testRole', 'testRole3');
        $user->load('roles');

        $this->assertSame(['testRole', 'testRole3'], $user->getRoleNames()->sort()->values()->all());

        setPermissionsTeamId(1);
        $user->load('roles');

        $this->assertSame(['testRole', 'testRole2'], $user->getRoleNames()->sort()->values()->all());

        $user->removeRole('testRole');

        $this->assertSame(['testRole2'], $user->getRoleNames()->sort()->values()->all());

        setPermissionsTeamId(2);
        $user->load('roles');

        $this->assertSame(['testRole', 'testRole3'], $user->getRoleNames()->sort()->values()->all());
    }

    public function testItDoesNothingWhenRemovingAnEmptySetOfRolesForOneTeamWhenUsingACustomPivotClass(): void
    {
        $this->useAuthUserModel(TeamHasRolesCustomPivotUser::class);

        $user = TeamHasRolesCustomPivotUser::create(['email' => 'custom-pivot-remove-empty-roles@test.com']);

        setPermissionsTeamId(1);
        $user->syncRoles('testRole', 'testRole2');

        $user->removeRole([]);

        $this->assertSame(['testRole', 'testRole2'], $user->getRoleNames()->sort()->values()->all());
    }

    public function testItCanSyncRolesForOneTeamWhenUsingACustomPivotClass(): void
    {
        $this->useAuthUserModel(TeamHasRolesCustomPivotUser::class);

        app(Role::class)->create(['name' => 'testRole3', 'team_test_id' => 2]);

        $user = TeamHasRolesCustomPivotUser::create(['email' => 'custom-pivot-sync-roles@test.com']);

        setPermissionsTeamId(1);
        $user->assignRole('testRole', 'testRole2');

        setPermissionsTeamId(2);
        $user->assignRole('testRole', 'testRole3');

        setPermissionsTeamId(1);
        $user->syncRoles('testRole2');

        $this->assertSame(['testRole2'], $user->getRoleNames()->sort()->values()->all());

        setPermissionsTeamId(2);
        $user->load('roles');

        $this->assertSame(['testRole', 'testRole3'], $user->getRoleNames()->sort()->values()->all());
    }

    public function testItCanSyncRolesWithEventsForOneTeamWhenUsingACustomPivotClass(): void
    {
        Event::fake([RoleDetachedEvent::class, RoleAttachedEvent::class]);
        app('config')->set('permission.events_enabled', true);
        $this->useAuthUserModel(TeamHasRolesCustomPivotUser::class);

        app(Role::class)->create(['name' => 'testRole3', 'team_test_id' => 2]);

        $user = TeamHasRolesCustomPivotUser::create(['email' => 'custom-pivot-sync-roles-events@test.com']);

        setPermissionsTeamId(1);
        $user->assignRole('testRole', 'testRole2');

        setPermissionsTeamId(2);
        $user->assignRole('testRole', 'testRole3');

        setPermissionsTeamId(1);
        $user->syncRoles('testRole2');

        $this->assertSame(['testRole2'], $user->getRoleNames()->sort()->values()->all());

        Event::assertDispatched(RoleDetachedEvent::class);

        setPermissionsTeamId(2);
        $user->load('roles');

        $this->assertSame(['testRole', 'testRole3'], $user->getRoleNames()->sort()->values()->all());
    }

    public function testItCanSyncToNoRolesForOneTeamWhenUsingACustomPivotClass(): void
    {
        $this->useAuthUserModel(TeamHasRolesCustomPivotUser::class);

        $user = TeamHasRolesCustomPivotUser::create(['email' => 'custom-pivot-sync-empty-roles@test.com']);

        setPermissionsTeamId(1);
        $user->assignRole('testRole', 'testRole2');

        setPermissionsTeamId(2);
        $user->assignRole('testRole');

        setPermissionsTeamId(1);
        $user->syncRoles([]);

        $this->assertEmpty($user->getRoleNames());

        setPermissionsTeamId(2);
        $user->load('roles');

        $this->assertSame(['testRole'], $user->getRoleNames()->sort()->values()->all());
    }

    public function testItCanScopeUsersOnDifferentTeams(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);

        setPermissionsTeamId(2);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');

        setPermissionsTeamId(1);
        $user1->assignRole('testRole');

        setPermissionsTeamId(2);
        $this->assertCount(1, User::role($this->testUserRole)->get());
        $this->assertCount(2, User::role(['testRole', 'testRole2'])->get());
        $this->assertCount(1, User::withoutRole('testRole')->get());

        setPermissionsTeamId(1);
        $this->assertCount(1, User::role($this->testUserRole)->get());
        $this->assertCount(0, User::role('testRole2')->get());
        $this->assertCount(1, User::withoutRole('testRole')->get());
    }

    public function testRoleMutationsRequireASelectedTeam(): void
    {
        setPermissionsTeamId(null);
        $unsavedUser = new User(['email' => 'teamless-queued-role@example.com']);

        $this->assertTeamNotSelected(fn () => $this->testUser->assignRole('testRole'));
        $this->assertTeamNotSelected(fn () => $this->testUser->removeRole('testRole'));
        $this->assertTeamNotSelected(fn () => $this->testUser->syncRoles());
        $this->assertTeamNotSelected(fn () => $unsavedUser->assignRole('testRole'));
    }

    public function testDirectRoleRelationWritesRequireASelectedTeam(): void
    {
        setPermissionsTeamId(null);
        $relation = $this->testUser->roles();
        $roleId = $this->testUserRole->getKey();

        $this->assertTeamNotSelected(fn () => $relation->attach($roleId));
        $this->assertTeamNotSelected(fn () => $relation->detach($roleId));
        $this->assertTeamNotSelected(fn () => $relation->toggle($roleId));
        $this->assertTeamNotSelected(fn () => $relation->sync([$roleId]));
        $this->assertTeamNotSelected(fn () => $relation->updateExistingPivot($roleId, []));
    }

    /**
     * Assert a team-scoped mutation rejects missing team context.
     */
    private function assertTeamNotSelected(Closure $mutation): void
    {
        try {
            $mutation();
            $this->fail('Expected the teamless mutation to be rejected.');
        } catch (TeamNotSelected $exception) {
            $this->assertStringContainsString('current team', $exception->getMessage());
        }
    }
}

class TeamFallbackRole extends Model implements Role
{
    use HasPermissions;

    protected array $guarded = [];

    protected ?string $table = 'roles';

    public static function findByName(UnitEnum|string $name, ?string $guardName): self
    {
        throw new BadMethodCallException;
    }

    public static function findById(int|string $id, ?string $guardName): self
    {
        throw new BadMethodCallException;
    }

    public static function findOrCreate(UnitEnum|string $name, ?string $guardName): self
    {
        throw new BadMethodCallException;
    }
}
