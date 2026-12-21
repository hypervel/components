<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Traits;

use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Permission\Contracts\Permission;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Events\RoleAttachedEvent;
use Hypervel\Permission\Events\RoleDetachedEvent;
use Hypervel\Permission\Exceptions\GuardDoesNotMatch;
use Hypervel\Permission\Exceptions\RoleDoesNotExist;
use Hypervel\Permission\Exceptions\TeamsNotEnabled;
use Hypervel\Permission\Support\Config;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Tests\Permission\Fixtures\Models\Admin;
use Hypervel\Tests\Permission\Fixtures\Models\SoftDeletingUser;
use Hypervel\Tests\Permission\Fixtures\Models\TestRolePermissionsEnum;
use Hypervel\Tests\Permission\Fixtures\Models\User;
use Hypervel\Tests\Permission\Fixtures\Models\UserWithoutHasRoles;
use Hypervel\Tests\Permission\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use stdClass;
use TypeError;

class HasRolesCustomPivot extends MorphPivot
{
}

class HasRolesCustomPivotUser extends UserWithoutHasRoles
{
    use HasRoles {
        roles as traitRoles;
    }

    /**
     * Get the roles relation through the custom pivot.
     */
    public function roles(): BelongsToMany
    {
        return $this->traitRoles()->using(HasRolesCustomPivot::class);
    }
}

enum HasRolesIntegerRoleName: int
{
    case Seven = 7;
}

enum HasRolesUuidRoleName: string
{
    case Auditor = '0b5c3f3e-9d7a-4c1e-8f2a-6b1d2e3f4a5b';
}

class HasRolesTest extends TestCase
{
    public function testItCanDetermineThatTheUserDoesNotHaveARole(): void
    {
        $this->assertFalse($this->testUser->hasRole('testRole'));

        $role = app(Role::class)->findOrCreate('testRoleInWebGuard', 'web');

        $this->assertFalse($this->testUser->hasRole($role));

        $this->testUser->assignRole($role);
        $this->assertTrue($this->testUser->hasRole($role));
        $this->assertTrue($this->testUser->hasRole($role->name));
        $this->assertTrue($this->testUser->hasRole($role->name, $role->guard_name));
        $this->assertTrue($this->testUser->hasRole([$role->name, 'fakeRole'], $role->guard_name));
        $this->assertTrue($this->testUser->hasRole($role->getKey(), $role->guard_name));
        $this->assertTrue($this->testUser->hasRole([$role->getKey(), 'fakeRole'], $role->guard_name));

        $this->assertFalse($this->testUser->hasRole($role->name, 'fakeGuard'));
        $this->assertFalse($this->testUser->hasRole([$role->name, 'fakeRole'], 'fakeGuard'));
        $this->assertFalse($this->testUser->hasRole($role->getKey(), 'fakeGuard'));
        $this->assertFalse($this->testUser->hasRole([$role->getKey(), 'fakeRole'], 'fakeGuard'));

        $role = app(Role::class)->findOrCreate('testRoleInWebGuard2', 'web');
        $this->assertFalse($this->testUser->hasRole($role));
    }

    public function testItCanAssignAndRemoveARoleUsingEnums(): void
    {
        $enum1 = TestRolePermissionsEnum::UserManager;
        $enum2 = TestRolePermissionsEnum::Writer;
        $enum3 = TestRolePermissionsEnum::CastedEnum1;
        $enum4 = TestRolePermissionsEnum::CastedEnum2;

        app(Role::class)->findOrCreate($enum1->value, 'web');
        app(Role::class)->findOrCreate($enum2->value, 'web');
        app(Role::class)->findOrCreate($enum3->value, 'web');
        app(Role::class)->findOrCreate($enum4->value, 'web');

        $this->assertFalse($this->testUser->hasRole($enum1));
        $this->assertFalse($this->testUser->hasRole($enum2));
        $this->assertFalse($this->testUser->hasRole($enum3));
        $this->assertFalse($this->testUser->hasRole($enum4));
        $this->assertFalse($this->testUser->hasRole('user-manager'));
        $this->assertFalse($this->testUser->hasRole('writer'));
        $this->assertFalse($this->testUser->hasRole('casted_enum-1'));
        $this->assertFalse($this->testUser->hasRole('casted_enum-2'));

        $this->testUser->assignRole($enum1);
        $this->testUser->assignRole($enum2);
        $this->testUser->assignRole($enum3);
        $this->testUser->assignRole($enum4);

        $this->assertTrue($this->testUser->hasRole($enum1));
        $this->assertTrue($this->testUser->hasRole($enum2));
        $this->assertTrue($this->testUser->hasRole($enum3));
        $this->assertTrue($this->testUser->hasRole($enum4));

        $this->assertTrue($this->testUser->hasRole([$enum1, 'writer']));
        $this->assertTrue($this->testUser->hasRole([$enum3, 'casted_enum-2']));

        $this->assertTrue($this->testUser->hasAllRoles([$enum1, $enum2, $enum3, $enum4]));
        $this->assertTrue($this->testUser->hasAllRoles(['user-manager', 'writer', 'casted_enum-1', 'casted_enum-2']));
        $this->assertFalse($this->testUser->hasAllRoles([$enum1, $enum2, $enum3, $enum4, 'not exist']));
        $this->assertFalse($this->testUser->hasAllRoles(['user-manager', 'writer', 'casted_enum-1', 'casted_enum-2', 'not exist']));

        $this->assertTrue($this->testUser->hasExactRoles([$enum4, $enum3, $enum2, $enum1]));
        $this->assertTrue($this->testUser->hasExactRoles(['user-manager', 'writer', 'casted_enum-1', 'casted_enum-2']));

        $this->testUser->removeRole($enum1);

        $this->assertFalse($this->testUser->hasRole($enum1));
    }

    public function testRoleChecksMatchBackedEnumValuesAgainstRoleNames(): void
    {
        $role = app(Role::class);
        $roleWithKeySeven = $role->forceCreate([$role->getKeyName() => 7, 'name' => 'key-seven', 'guard_name' => 'web']);
        $roleNamedSeven = $role->findOrCreate('7', 'web');
        $roleNamedUuid = $role->findOrCreate(HasRolesUuidRoleName::Auditor->value, 'web');

        $this->testUser->assignRole($roleWithKeySeven);

        $this->assertFalse($this->testUser->hasRole(HasRolesIntegerRoleName::Seven));

        $this->testUser->assignRole($roleNamedSeven, $roleNamedUuid);

        $this->assertTrue($this->testUser->hasRole(HasRolesIntegerRoleName::Seven));
        $this->assertTrue($this->testUser->hasRole(HasRolesUuidRoleName::Auditor, 'web'));
        $this->assertFalse($this->testUser->hasRole(HasRolesUuidRoleName::Auditor, 'admin'));
        $this->assertTrue($this->testUser->hasAnyRole('missing', HasRolesUuidRoleName::Auditor));
        $this->assertTrue($this->testUser->hasAllRoles(HasRolesUuidRoleName::Auditor));
        $this->assertTrue($this->testUser->hasAllRoles([HasRolesIntegerRoleName::Seven, HasRolesUuidRoleName::Auditor]));
        $this->assertTrue($this->testUser->hasExactRoles(['key-seven', HasRolesIntegerRoleName::Seven, HasRolesUuidRoleName::Auditor]));
    }

    public function testItCanScopeARoleUsingEnums(): void
    {
        $enum1 = TestRolePermissionsEnum::UserManager;
        $enum2 = TestRolePermissionsEnum::Writer;
        app(Role::class)->findOrCreate($enum1->value, 'web');
        app(Role::class)->findOrCreate($enum2->value, 'web');

        User::all()->each(fn ($item) => $item->delete());
        User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        User::create(['email' => 'user3@test.com']);

        // assign only one user to a role
        $user2->assignRole($enum1);
        $this->assertTrue($user2->hasRole($enum1));
        $this->assertFalse($user2->hasRole($enum2));

        $this->assertCount(1, User::role($enum1)->get());
        $this->assertCount(0, User::role($enum2)->get());
        $this->assertCount(3, User::withoutRole($enum2)->get());
    }

    public function testItCanConvertPipeStringsToArraysStrippingOnlyMatchedSurroundingQuotes(): void
    {
        $convert = function (string $pipeString): array {
            $method = new ReflectionMethod($this->testUser, 'convertPipeToArray');

            return $method->invoke($this->testUser, $pipeString);
        };

        // Unquoted input splits on the pipe.
        $this->assertSame(['writer', 'admin'], $convert('writer|admin'));

        // Matched surrounding quotes are stripped before splitting.
        $this->assertSame(['writer', 'admin'], $convert("'writer|admin'"));
        $this->assertSame(['writer', 'admin'], $convert('"writer|admin"'));

        // Mismatched quotes (leading quote only) must NOT be stripped: the leading
        // quote is part of the first value. The previous self-comparison bug made
        // this guard dead and incorrectly stripped the quote.
        $this->assertSame(["'writer", 'admin'], $convert("'writer|admin"));

        // Matching surrounding characters that aren't quotes must NOT be stripped.
        $this->assertSame(['xwriter', 'adminx'], $convert('xwriter|adminx'));

        // Very short strings are just stripped of pipes and returned as a single value.
        $this->assertSame(['a'], $convert('a|'));
        $this->assertSame([''], $convert('|'));
    }

    public function testItCanCheckExactRolesUsingAPipeDelimitedString(): void
    {
        $this->testUser->assignRole('testRole', 'testRole2');

        $this->assertTrue($this->testUser->hasExactRoles('testRole|testRole2'));
        $this->assertFalse($this->testUser->hasExactRoles('testRole|testRole2|testRole3'));
    }

    public function testItCanAssignAndRemoveARole(): void
    {
        $this->assertFalse($this->testUser->hasRole('testRole'));

        $this->testUser->assignRole('testRole');

        $this->assertTrue($this->testUser->hasRole('testRole'));

        $this->testUser->removeRole('testRole');

        $this->assertFalse($this->testUser->hasRole('testRole'));
    }

    public function testItCanRemoveARoleWhenUsingACustomPivotClassWithoutTeams(): void
    {
        $this->useAuthUserModel(HasRolesCustomPivotUser::class);

        $user = HasRolesCustomPivotUser::create(['email' => 'custom-pivot-without-teams@test.com']);

        $user->assignRole('testRole', 'testRole2');

        $this->assertSame(['testRole', 'testRole2'], $user->getRoleNames()->sort()->values()->all());

        $user->removeRole('testRole');

        $this->assertSame(['testRole2'], $user->getRoleNames()->sort()->values()->all());

        $user->syncRoles([]);

        $this->assertEmpty($user->getRoleNames());
    }

    public function testItRemovesARoleAndReturnsRoles(): void
    {
        $this->testUser->assignRole('testRole');
        $this->testUser->assignRole('testRole2');

        $this->assertTrue($this->testUser->hasRole(['testRole', 'testRole2']));

        $roles = $this->testUser->removeRole('testRole');

        $this->assertFalse($roles->hasRole('testRole'));
        $this->assertTrue($roles->hasRole('testRole2'));
    }

    public function testItCanAssignAndRemoveARoleOnAPermission(): void
    {
        $this->testUserPermission->assignRole('testRole');

        $this->assertTrue($this->testUserPermission->hasRole('testRole'));

        $this->testUserPermission->removeRole('testRole');

        $this->assertFalse($this->testUserPermission->hasRole('testRole'));
    }

    public function testItCanAssignAndRemoveARoleUsingAnObject(): void
    {
        $this->testUser->assignRole($this->testUserRole);

        $this->assertTrue($this->testUser->hasRole($this->testUserRole));

        $this->testUser->removeRole($this->testUserRole);

        $this->assertFalse($this->testUser->hasRole($this->testUserRole));
    }

    public function testItCanAssignAndRemoveARoleUsingAnId(): void
    {
        $this->testUser->assignRole($this->testUserRole->getKey());

        $this->assertTrue($this->testUser->hasRole($this->testUserRole));

        $this->testUser->removeRole($this->testUserRole->getKey());

        $this->assertFalse($this->testUser->hasRole($this->testUserRole));
    }

    public function testItCanAssignAndRemoveMultipleRolesAtOnce(): void
    {
        $this->testUser->assignRole($this->testUserRole->getKey(), 'testRole2');

        $this->assertTrue($this->testUser->hasRole('testRole'));
        $this->assertTrue($this->testUser->hasRole('testRole2'));

        $this->testUser->removeRole($this->testUserRole->getKey(), 'testRole2');

        $this->assertFalse($this->testUser->hasRole('testRole'));
        $this->assertFalse($this->testUser->hasRole('testRole2'));
    }

    public function testItCanAssignAndRemoveMultipleRolesUsingAnArray(): void
    {
        $this->testUser->assignRole([$this->testUserRole->getKey(), 'testRole2']);

        $this->assertTrue($this->testUser->hasRole('testRole'));
        $this->assertTrue($this->testUser->hasRole('testRole2'));

        $this->testUser->removeRole([$this->testUserRole->getKey(), 'testRole2']);

        $this->assertFalse($this->testUser->hasRole('testRole'));
        $this->assertFalse($this->testUser->hasRole('testRole2'));
    }

    public function testItDoesNotRemoveAlreadyAssociatedRolesWhenAssigningNewRoles(): void
    {
        $this->testUser->assignRole($this->testUserRole->getKey());
        $this->testUser->assignRole('testRole2');

        $this->assertTrue($this->testUser->fresh()->hasRole('testRole'));
    }

    public function testItDoesNotThrowAnExceptionWhenAssigningARoleThatIsAlreadyAssigned(): void
    {
        $this->testUser->assignRole($this->testUserRole->getKey());
        $this->testUser->assignRole($this->testUserRole->getKey());

        $this->assertTrue($this->testUser->fresh()->hasRole('testRole'));
        $this->assertSame(1, $this->testUser->roles()->count());
    }

    public function testItThrowsAnExceptionWhenAssigningARoleThatDoesNotExist(): void
    {
        $this->expectException(RoleDoesNotExist::class);

        $this->testUser->assignRole('evil-emperor');
    }

    public function testItCanOnlyAssignRolesFromTheCorrectGuard(): void
    {
        $this->expectException(RoleDoesNotExist::class);

        $this->testUser->assignRole('testAdminRole');
    }

    public function testItThrowsAnExceptionWhenAssigningARoleFromADifferentGuard(): void
    {
        $this->expectException(GuardDoesNotMatch::class);

        $this->testUser->assignRole($this->testAdminRole);
    }

    public function testItIgnoresNullRolesWhenSyncing(): void
    {
        $this->testUser->assignRole('testRole');

        $this->testUser->syncRoles('testRole2', null);

        $this->assertFalse($this->testUser->hasRole('testRole'));
        $this->assertTrue($this->testUser->hasRole('testRole2'));
    }

    public function testItCanSyncRolesFromAString(): void
    {
        $this->testUser->assignRole('testRole');

        $this->testUser->syncRoles('testRole2');

        $this->assertFalse($this->testUser->hasRole('testRole'));
        $this->assertTrue($this->testUser->hasRole('testRole2'));
    }

    public function testItCanSyncRolesFromAStringOnAPermission(): void
    {
        $this->testUserPermission->assignRole('testRole');

        $this->testUserPermission->syncRoles('testRole2');

        $this->assertFalse($this->testUserPermission->hasRole('testRole'));
        $this->assertTrue($this->testUserPermission->hasRole('testRole2'));
    }

    public function testItCanAvoidSyncDuplicatedRoles(): void
    {
        $this->testUser->syncRoles('testRole', 'testRole', 'testRole2');

        $this->assertTrue($this->testUser->hasRole('testRole'));
        $this->assertTrue($this->testUser->hasRole('testRole2'));
    }

    public function testItCanAvoidDetachOnRoleThatDoesNotExistSync(): void
    {
        $this->testUser->syncRoles('testRole');

        try {
            $this->testUser->syncRoles('role-does-not-exist');
            $this->fail('Expected role does not exist exception was not thrown.');
        } catch (RoleDoesNotExist) {
            $this->assertTrue($this->testUser->hasRole('testRole'));
            $this->assertFalse($this->testUser->hasRole('role-does-not-exist'));
        }
    }

    public function testItCanSyncMultipleRoles(): void
    {
        $this->testUser->syncRoles('testRole', 'testRole2');

        $this->assertTrue($this->testUser->hasRole('testRole'));
        $this->assertTrue($this->testUser->hasRole('testRole2'));
    }

    public function testItCanSyncMultipleRolesFromAnArray(): void
    {
        $this->testUser->syncRoles(['testRole', 'testRole2']);

        $this->assertTrue($this->testUser->hasRole('testRole'));
        $this->assertTrue($this->testUser->hasRole('testRole2'));
    }

    public function testItWillRemoveAllRolesWhenAnEmptyArrayIsPassedToSyncRoles(): void
    {
        $this->testUser->assignRole('testRole');
        $this->testUser->assignRole('testRole2');

        $this->testUser->syncRoles([]);

        $this->assertFalse($this->testUser->hasRole('testRole'));
        $this->assertFalse($this->testUser->hasRole('testRole2'));
    }

    public function testItSyncRolesErrorDoesNotDetachRoles(): void
    {
        $this->testUser->assignRole('testRole');

        try {
            $this->testUser->syncRoles('testRole2', 'role-that-does-not-exist');
            $this->fail('Expected role does not exist exception was not thrown.');
        } catch (RoleDoesNotExist) {
            $this->assertTrue($this->testUser->fresh()->hasRole('testRole'));
        }
    }

    #[DataProvider('roleMutationProvider')]
    public function testRoleMutationsRejectKeylessModelInputs(string $method, bool $mixed): void
    {
        Model::preventAccessingMissingAttributes(false);

        $this->testUser->assignRole('testRole2');
        $keylessRole = app(Role::class)->select(['name', 'guard_name'])->where('name', 'testRole')->firstOrFail();
        $roles = $mixed ? [$this->testUserRole, $keylessRole] : [$keylessRole];

        try {
            $this->testUser->{$method}($roles);
            $this->fail('Expected a missing role key exception was not thrown.');
        } catch (MissingAttributeException $exception) {
            $this->assertStringContainsString($keylessRole->getKeyName(), $exception->getMessage());
        }

        $this->assertTrue($this->testUser->fresh()->hasRole('testRole2'));
    }

    /**
     * Provide role mutations with keyless model inputs.
     */
    public static function roleMutationProvider(): array
    {
        return [
            'assign keyless role' => ['assignRole', false],
            'assign mixed roles' => ['assignRole', true],
            'remove keyless role' => ['removeRole', false],
            'remove mixed roles' => ['removeRole', true],
            'sync keyless role' => ['syncRoles', false],
            'sync mixed roles' => ['syncRoles', true],
        ];
    }

    #[DataProvider('roleOwnerMutationProvider')]
    public function testRoleMutationsRejectAKeylessPersistedSubjectBeforeMutation(string $method, string $role): void
    {
        Model::preventAccessingMissingAttributes(false);

        $this->testUser->assignRole('testRole2');
        $keylessUser = User::query()
            ->select('email')
            ->where('email', $this->testUser->email)
            ->firstOrFail();

        try {
            $keylessUser->{$method}($role);
            $this->fail('Expected a missing subject key exception was not thrown.');
        } catch (MissingAttributeException $exception) {
            $this->assertStringContainsString($keylessUser->getKeyName(), $exception->getMessage());
        }

        $this->assertTrue($this->testUser->fresh()->hasRole('testRole2'));
        $this->assertFalse($this->testUser->fresh()->hasRole('testRole'));
    }

    /**
     * Provide role mutations for a keyless persisted subject.
     */
    public static function roleOwnerMutationProvider(): array
    {
        return [
            'assign role' => ['assignRole', 'testRole'],
            'remove role' => ['removeRole', 'testRole2'],
            'sync roles' => ['syncRoles', 'testRole'],
        ];
    }

    public function testSavingACleanKeylessPersistedSubjectDoesNotRequireItsKey(): void
    {
        Model::preventAccessingMissingAttributes(false);

        $keylessUser = User::query()
            ->select('email')
            ->where('email', $this->testUser->email)
            ->firstOrFail();

        $this->assertTrue($keylessUser->save());
        $this->assertTrue($keylessUser->exists);
        $this->assertNull($keylessUser->getKey());
    }

    public function testItWillSyncRolesToAModelThatIsNotPersisted(): void
    {
        $user = new User(['email' => 'test@user.com']);
        $user->syncRoles([$this->testUserRole]);
        $user->save();
        $user->save(); // test save same model twice

        $this->assertTrue($user->hasRole($this->testUserRole));

        $user->syncRoles([$this->testUserRole]);
        $this->assertTrue($user->hasRole($this->testUserRole));
        $this->assertTrue($user->fresh()->hasRole($this->testUserRole));
    }

    public function testItDoesNotRunUnnecessarySqlsWhenAssigningNewRoles(): void
    {
        $role2 = app(Role::class)->where('name', 'testRole2')->first();

        DB::enableQueryLog();
        $this->testUser->syncRoles($this->testUserRole, $role2);
        DB::disableQueryLog();

        // Teams add no query: the sync reads the current team's pivot rows directly
        // instead of reloading the relation.
        $necessaryQueriesCount = 2;

        // A database cache store also reads the assignment token and invalidates the user's
        // role cache entry (SQLite lock precheck, acquire, delete and release).
        if ($this->usesDatabaseCacheStore()) {
            $necessaryQueriesCount += 5;
        }

        $this->assertCount($necessaryQueriesCount, DB::getQueryLog());
    }

    public function testItCallingSyncRolesBeforeSavingObjectDoesntInterfereWithOtherObjects(): void
    {
        $user = new User(['email' => 'test@user.com']);
        $user->syncRoles('testRole');
        $user->save();

        $user2 = new User(['email' => 'admin@user.com']);
        $user2->syncRoles('testRole2');

        DB::enableQueryLog();
        $user2->save();
        DB::disableQueryLog();

        $this->assertTrue($user->fresh()->hasRole('testRole'));
        $this->assertFalse($user->fresh()->hasRole('testRole2'));

        $this->assertTrue($user2->fresh()->hasRole('testRole2'));
        $this->assertFalse($user2->fresh()->hasRole('testRole'));
        // A database cache store also invalidates the new user's role cache entry
        // (SQLite lock precheck, acquire, delete and release).
        $this->assertCount($this->usesDatabaseCacheStore() ? 6 : 2, DB::getQueryLog()); // avoid unnecessary sync
    }

    public function testItCallingAssignRoleBeforeSavingObjectDoesntInterfereWithOtherObjects(): void
    {
        $user = new User(['email' => 'test@user.com']);
        $user->assignRole('testRole');
        $user->save();

        $adminUser = new User(['email' => 'admin@user.com']);
        $adminUser->assignRole('testRole2');

        DB::enableQueryLog();
        $adminUser->save();
        DB::disableQueryLog();

        $this->assertTrue($user->fresh()->hasRole('testRole'));
        $this->assertFalse($user->fresh()->hasRole('testRole2'));

        $this->assertTrue($adminUser->fresh()->hasRole('testRole2'));
        $this->assertFalse($adminUser->fresh()->hasRole('testRole'));
        // A database cache store also invalidates the new user's role cache entry
        // (SQLite lock precheck, acquire, delete and release).
        $this->assertCount($this->usesDatabaseCacheStore() ? 6 : 2, DB::getQueryLog()); // avoid unnecessary sync
    }

    public function testItThrowsAnExceptionWhenSyncingARoleFromAnotherGuard(): void
    {
        try {
            $this->testUser->syncRoles('testRole', 'testAdminRole');
            $this->fail('Expected role does not exist exception was not thrown.');
        } catch (RoleDoesNotExist) {
        }

        $this->expectException(GuardDoesNotMatch::class);

        $this->testUser->syncRoles('testRole', $this->testAdminRole);
    }

    public function testItDeletesPivotTableEntriesWhenDeletingModels(): void
    {
        $user = User::create(['email' => 'user@test.com']);

        $user->assignRole('testRole');
        $user->givePermissionTo('edit-articles');

        $this->assertDatabaseHas('model_has_permissions', [config('permission.column_names.model_morph_key') => $user->id]);
        $this->assertDatabaseHas('model_has_roles', [config('permission.column_names.model_morph_key') => $user->id]);

        $user->delete();

        $this->assertDatabaseMissing('model_has_permissions', [config('permission.column_names.model_morph_key') => $user->id]);
        $this->assertDatabaseMissing('model_has_roles', [config('permission.column_names.model_morph_key') => $user->id]);
    }

    public function testItCanScopeUsersUsingAString(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user1->assignRole('testRole');
        $user2->assignRole('testRole2');

        $this->assertCount(1, User::role('testRole')->get());
    }

    public function testItCanWithoutscopeUsersUsingAString(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->assignRole('testRole');
        $user2->assignRole('testRole2');
        $user3->assignRole('testRole2');

        $this->assertCount(1, User::withoutRole('testRole2')->get());
    }

    public function testItCanScopeUsersUsingAnArray(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');

        $this->assertCount(1, User::role([$this->testUserRole])->get());
        $this->assertCount(2, User::role(['testRole', 'testRole2'])->get());
    }

    public function testItCanWithoutscopeUsersUsingAnArray(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');
        $user3->assignRole('testRole2');

        $this->assertCount(2, User::withoutRole([$this->testUserRole])->get());
        $this->assertCount(0, User::withoutRole([$this->testUserRole->name, 'testRole2'])->get());
    }

    public function testItCanScopeUsersUsingAnArrayOfIdsAndNames(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');

        $firstAssignedRoleName = $this->testUserRole->name;
        $secondAssignedRoleId = app(Role::class)->findByName('testRole2')->getKey();

        $this->assertCount(2, User::role([$firstAssignedRoleName, $secondAssignedRoleId])->get());
    }

    public function testItCanWithoutscopeUsersUsingAnArrayOfIdsAndNames(): void
    {
        app(Role::class)->create(['name' => 'testRole3']);

        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');
        $user3->assignRole('testRole2');

        $firstAssignedRoleName = $this->testUserRole->name;
        $unassignedRoleId = app(Role::class)->findByName('testRole3')->getKey();

        $this->assertCount(2, User::withoutRole([$firstAssignedRoleName, $unassignedRoleId])->get());
    }

    public function testItCanScopeUsersUsingACollection(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');

        $this->assertCount(1, User::role([$this->testUserRole])->get());
        $this->assertCount(2, User::role(collect(['testRole', 'testRole2']))->get());
    }

    public function testItCanWithoutscopeUsersUsingACollection(): void
    {
        app(Role::class)->create(['name' => 'testRole3']);

        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole');
        $user3->assignRole('testRole2');

        $this->assertCount(1, User::withoutRole([$this->testUserRole])->get());
        $this->assertCount(1, User::withoutRole(collect(['testRole', 'testRole3']))->get());
    }

    public function testItCanScopeUsersUsingAnObject(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');

        $this->assertCount(1, User::role($this->testUserRole)->get());
        $this->assertCount(1, User::role([$this->testUserRole])->get());
        $this->assertCount(1, User::role(collect([$this->testUserRole]))->get());
    }

    public function testItCanWithoutscopeUsersUsingAnObject(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->assignRole($this->testUserRole);
        $user2->assignRole('testRole2');
        $user3->assignRole('testRole2');

        $this->assertCount(2, User::withoutRole($this->testUserRole)->get());
        $this->assertCount(2, User::withoutRole([$this->testUserRole])->get());
        $this->assertCount(2, User::withoutRole(collect([$this->testUserRole]))->get());
    }

    #[DataProvider('roleScopeProvider')]
    public function testRoleScopesRejectKeylessModelInputs(string $scope, bool $mixed): void
    {
        Model::preventAccessingMissingAttributes(false);

        $keylessRole = app(Role::class)->select(['name', 'guard_name'])->where('name', 'testRole2')->firstOrFail();
        $roles = $mixed ? [$this->testUserRole, $keylessRole] : $keylessRole;

        $this->expectException(MissingAttributeException::class);
        $this->expectExceptionMessageIsOrContains($keylessRole->getKeyName());

        User::query()->{$scope}($roles)->get();
    }

    /**
     * Provide role scopes with keyless model inputs.
     */
    public static function roleScopeProvider(): array
    {
        return [
            'role with keyless model' => ['role', false],
            'role with mixed models' => ['role', true],
            'without role with keyless model' => ['withoutRole', false],
            'without role with mixed models' => ['withoutRole', true],
        ];
    }

    public function testItCanScopeAgainstASpecificGuard(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user1->assignRole('testRole');
        $user2->assignRole('testRole2');

        $this->assertCount(1, User::role('testRole', 'web')->get());

        $user3 = Admin::create(['email' => 'user3@test.com']);
        $user4 = Admin::create(['email' => 'user4@test.com']);
        $user5 = Admin::create(['email' => 'user5@test.com']);
        $testAdminRole2 = app(Role::class)->create(['name' => 'testAdminRole2', 'guard_name' => 'admin']);
        $user3->assignRole($this->testAdminRole);
        $user4->assignRole($this->testAdminRole);
        $user5->assignRole($testAdminRole2);

        $this->assertCount(2, Admin::role('testAdminRole', 'admin')->get());
        $this->assertCount(1, Admin::role('testAdminRole2', 'admin')->get());
    }

    public function testItCanWithoutscopeAgainstASpecificGuard(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->assignRole('testRole');
        $user2->assignRole('testRole2');
        $user3->assignRole('testRole2');

        $this->assertCount(2, User::withoutRole('testRole', 'web')->get());

        Admin::all()->each(fn ($item) => $item->delete());
        $user4 = Admin::create(['email' => 'user4@test.com']);
        $user5 = Admin::create(['email' => 'user5@test.com']);
        $user6 = Admin::create(['email' => 'user6@test.com']);
        $testAdminRole2 = app(Role::class)->create(['name' => 'testAdminRole2', 'guard_name' => 'admin']);
        $user4->assignRole($this->testAdminRole);
        $user5->assignRole($this->testAdminRole);
        $user6->assignRole($testAdminRole2);

        $this->assertCount(1, Admin::withoutRole('testAdminRole', 'admin')->get());
        $this->assertCount(2, Admin::withoutRole('testAdminRole2', 'admin')->get());
    }

    public function testItCanScopeAgainstAZeroNamedGuard(): void
    {
        config()->set('auth.guards.0', [
            'driver' => 'session',
            'provider' => 'users',
        ]);

        $user = User::create(['email' => 'zero-guard@test.com']);
        $role = app(Role::class)->create(['name' => 'zeroGuardRole', 'guard_name' => '0']);
        $webRole = app(Role::class)->create(['name' => 'emptyGuardFallbackRole', 'guard_name' => 'web']);
        $user->assignRole($role, $webRole);

        $this->assertSame([$user->getKey()], User::role('zeroGuardRole', '0')->pluck('id')->all());
        $this->assertSame([$user->getKey()], User::role('emptyGuardFallbackRole', '')->pluck('id')->all());
    }

    public function testRoleChecksDistinguishNumericGuardNames(): void
    {
        $this->testUser->setAttribute('guard_name', '01');
        $role = app(Role::class)->create(['name' => 'editor', 'guard_name' => '01']);
        $this->testUser->assignRole($role);

        foreach ([$role->name, $role->getKey(), $role, $this->testUser->roles] as $input) {
            $this->assertTrue($this->testUser->hasRole($input, '01'));
            $this->assertFalse($this->testUser->hasRole($input, '1'));
        }
        $this->assertFalse($this->testUser->hasAllRoles(['editor'], '1'));

        $this->expectException(GuardDoesNotMatch::class);
        $this->testUser->assignRole(app(Role::class)->create(['name' => 'other', 'guard_name' => '1']));
    }

    public function testRoleChecksHonorAZeroNamedGuard(): void
    {
        config()->set('auth.guards.0', [
            'driver' => 'session',
            'provider' => 'users',
        ]);

        $user = User::create(['email' => 'zero-role-checks@test.com']);
        $zeroRole = app(Role::class)->create(['name' => 'zeroGuardRole', 'guard_name' => '0']);
        $webRole = app(Role::class)->create(['name' => 'webOnlyRole', 'guard_name' => 'web']);
        $user->assignRole($zeroRole, $webRole);

        $this->assertTrue($user->hasRole($zeroRole->getKey(), '0'));
        $this->assertFalse($user->hasRole($webRole->getKey(), '0'));
        $this->assertTrue($user->hasRole($zeroRole->name, '0'));
        $this->assertFalse($user->hasRole($webRole->name, '0'));
        $this->assertTrue($user->hasRole(collect([$user->roles->firstWhere('guard_name', '0')]), '0'));
        $this->assertFalse($user->hasRole(collect([$user->roles->firstWhere('guard_name', 'web')]), '0'));
        $this->assertTrue($user->hasAllRoles([$zeroRole->name], '0'));
        $this->assertFalse($user->hasAllRoles([$zeroRole->name, $webRole->name], '0'));
        $this->assertTrue($user->hasRole($webRole->getKey(), ''));
        $this->assertTrue($user->hasRole($webRole->name, ''));
        $this->assertTrue($user->hasRole(collect([$user->roles->firstWhere('guard_name', 'web')]), ''));
        $this->assertTrue($user->hasAllRoles([$webRole->name], ''));
    }

    public function testItThrowsAnExceptionWhenTryingToScopeARoleFromAnotherGuard(): void
    {
        $this->expectException(RoleDoesNotExist::class);

        User::role('testAdminRole')->get();
    }

    public function testItThrowsAnExceptionWhenTryingToCallWithoutscopeOnARoleFromAnotherGuard(): void
    {
        $this->expectException(RoleDoesNotExist::class);

        User::withoutRole('testAdminRole')->get();
    }

    public function testItThrowsAnExceptionWhenTryingToScopeANonExistingRole(): void
    {
        $this->expectException(RoleDoesNotExist::class);

        User::role('role not defined')->get();
    }

    public function testItThrowsAnExceptionWhenTryingToUseWithoutscopeOnANonExistingRole(): void
    {
        $this->expectException(RoleDoesNotExist::class);

        User::withoutRole('role not defined')->get();
    }

    public function testItCanDetermineThatAUserHasOneOfTheGivenRoles(): void
    {
        $roleModel = app(Role::class);

        $roleModel->create(['name' => 'second role']);

        $this->assertFalse($this->testUser->hasRole($roleModel->all()));

        $this->testUser->assignRole($this->testUserRole);

        $this->assertTrue($this->testUser->hasRole($roleModel->all()));
        $this->assertTrue($this->testUser->hasAnyRole($roleModel->all()));
        $this->assertTrue($this->testUser->hasAnyRole('testRole'));
        $this->assertFalse($this->testUser->hasAnyRole('role does not exist'));
        $this->assertTrue($this->testUser->hasAnyRole(['testRole']));
        $this->assertTrue($this->testUser->hasAnyRole(['testRole', 'role does not exist']));
        $this->assertFalse($this->testUser->hasAnyRole(['role does not exist']));
        $this->assertTrue($this->testUser->hasAnyRole('testRole', 'role does not exist'));
    }

    #[DataProvider('permissionModelsProvider')]
    public function testItCanDetermineThatAUserHasOneOfTheRolesInASupportCollection(bool $customModels): void
    {
        if ($customModels) {
            $this->setUpCustomModels();
        }

        $writer = app(Role::class)->create(['name' => TestRolePermissionsEnum::Writer->value]);
        $collections = [
            collect(['role does not exist', 'testRole']),
            collect([$this->testAdminRole->getKey(), $this->testUserRole->getKey()]),
            collect([TestRolePermissionsEnum::Writer]),
            collect([$this->testUserRole->fresh()]),
            collect(['missing' => 'role does not exist', 'assigned' => $this->testUserRole->fresh()]),
        ];

        foreach ($collections as $roles) {
            $this->assertFalse($this->testUser->hasRole($roles));
        }

        $this->testUser->assignRole($this->testUserRole, $writer);

        foreach ($collections as $roles) {
            $this->assertTrue($this->testUser->hasRole($roles));
            $this->assertTrue($this->testUser->hasRole($roles, 'web'));
            $this->assertFalse($this->testUser->hasRole($roles, 'admin'));
            $this->assertTrue($this->testUser->hasAnyRole($roles));
        }

        $this->assertFalse($this->testUser->hasRole(collect()));
        $this->assertFalse($this->testUser->hasAnyRole(collect()));
        $this->assertFalse($this->testUser->hasRole(collect(['role does not exist'])));
        $this->assertFalse($this->testUser->hasRole(collect([$this->testAdminRole])));
    }

    public function testItDistinguishesSameNamedRolesOnDifferentGuardsInCollections(): void
    {
        $webRole = app(Role::class)->create(['name' => TestRolePermissionsEnum::Writer->value, 'guard_name' => 'web']);
        $apiRole = app(Role::class)->create(['name' => TestRolePermissionsEnum::Writer->value, 'guard_name' => 'api']);

        $this->testUser->assignRole($apiRole);

        $collections = [
            collect([$apiRole->name]),
            collect([TestRolePermissionsEnum::Writer]),
            collect([$apiRole->getKey()]),
            collect([$apiRole->fresh()]),
            $apiRole->newCollection([$apiRole->fresh()]),
        ];

        foreach ($collections as $roles) {
            $this->assertTrue($this->testUser->hasRole($roles));
            $this->assertTrue($this->testUser->hasRole($roles, 'api'));
            $this->assertFalse($this->testUser->hasRole($roles, 'web'));
        }

        $this->assertFalse($this->testUser->hasRole(collect([$webRole])));
        $this->assertFalse($this->testUser->hasRole($webRole->newCollection([$webRole])));
    }

    public function testItCanDetermineThatAUserHasAllOfTheGivenRoles(): void
    {
        $roleModel = app(Role::class);

        $this->assertFalse($this->testUser->hasAllRoles($roleModel->first()));
        $this->assertFalse($this->testUser->hasAllRoles('testRole'));
        $this->assertFalse($this->testUser->hasAllRoles($roleModel->all()));

        $roleModel->create(['name' => 'second role']);

        $this->testUser->assignRole($this->testUserRole);

        $this->assertTrue($this->testUser->hasAllRoles('testRole'));
        $this->assertTrue($this->testUser->hasAllRoles('testRole', 'web'));
        $this->assertFalse($this->testUser->hasAllRoles('testRole', 'fakeGuard'));

        $this->assertFalse($this->testUser->hasAllRoles(['testRole', 'second role']));
        $this->assertFalse($this->testUser->hasAllRoles(['testRole', 'second role'], 'web'));

        $this->testUser->assignRole('second role');

        $this->assertTrue($this->testUser->hasAllRoles(['testRole', 'second role']));
        $this->assertTrue($this->testUser->hasAllRoles(['testRole', 'second role'], 'web'));
        $this->assertFalse($this->testUser->hasAllRoles(['testRole', 'second role'], 'fakeGuard'));
    }

    public function testItCanDetermineThatAUserHasExactAllOfTheGivenRoles(): void
    {
        $roleModel = app(Role::class);

        $this->assertFalse($this->testUser->hasExactRoles($roleModel->first()));
        $this->assertFalse($this->testUser->hasExactRoles('testRole'));
        $this->assertFalse($this->testUser->hasExactRoles($roleModel->all()));

        $roleModel->create(['name' => 'second role']);

        $this->testUser->assignRole($this->testUserRole);

        $this->assertTrue($this->testUser->hasExactRoles('testRole'));
        $this->assertTrue($this->testUser->hasExactRoles('testRole', 'web'));
        $this->assertFalse($this->testUser->hasExactRoles('testRole', 'fakeGuard'));

        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'second role']));
        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'second role'], 'web'));

        $this->testUser->assignRole('second role');

        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'second role']));
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'second role'], 'web'));
        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'second role'], 'fakeGuard'));

        $roleModel->create(['name' => 'third role']);
        $this->testUser->assignRole('third role');

        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'second role']));
        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'second role'], 'web'));
        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'second role'], 'fakeGuard'));
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'second role', 'third role']));
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'second role', 'third role'], 'web'));
        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'second role', 'third role'], 'fakeGuard'));
    }

    #[DataProvider('exactRolesGuardProvider')]
    public function testItOnlyCountsRolesOfTheGivenGuardWhenCheckingExactRoles(array|string $roles, ?string $guard, bool $expected): void
    {
        app(Role::class)->create(['name' => 'apiRole', 'guard_name' => 'api']);

        $this->testUser->assignRole('testRole');
        $this->testUser->assignRole(app(Role::class)->findByName('apiRole', 'api'));

        $this->assertSame($expected, $this->testUser->hasExactRoles($roles, $guard));
    }

    /**
     * Provide role and guard combinations for exact-role checks.
     */
    public static function exactRolesGuardProvider(): array
    {
        return [
            'web role on web guard' => ['testRole', 'web', true],
            'api role on api guard' => ['apiRole', 'api', true],
            'both roles without guard' => [['testRole', 'apiRole'], null, true],
            'one role without guard' => ['testRole', null, false],
            'both roles on web guard' => [['testRole', 'apiRole'], 'web', false],
            'api role on web guard' => ['apiRole', 'web', false],
            'web role on unknown guard' => ['testRole', 'fakeGuard', false],
        ];
    }

    public function testItCanDetermineThatAUserDoesNotHaveARoleFromAnotherGuard(): void
    {
        $this->assertFalse($this->testUser->hasRole('testAdminRole'));
        $this->assertFalse($this->testUser->hasRole($this->testAdminRole));

        $this->testUser->assignRole('testRole');

        $this->assertTrue($this->testUser->hasAnyRole(['testRole', 'testAdminRole']));
        $this->assertFalse($this->testUser->hasAnyRole('testAdminRole', $this->testAdminRole));
    }

    #[DataProvider('roleModelGuardProvider')]
    public function testItRespectsTheGuardWhenCheckingRoleModels(?string $guard, bool $expected): void
    {
        $this->testUser->assignRole($this->testUserRole);

        $this->assertSame($expected, $this->testUser->hasRole($this->testUserRole, $guard));
        $this->assertSame($expected, $this->testUser->hasRole([$this->testUserRole], $guard));
        $this->assertSame($expected, $this->testUser->hasAllRoles($this->testUserRole, $guard));
        $this->assertSame($expected, $this->testUser->hasAllRoles([$this->testUserRole], $guard));
    }

    /**
     * Provide guard filters for role model checks.
     */
    public static function roleModelGuardProvider(): array
    {
        return [
            'no guard filter' => [null, true],
            'matching guard' => ['web', true],
            'different guard' => ['admin', false],
        ];
    }

    public function testExactRolesMustMatchEachAssignmentOnce(): void
    {
        $this->testUser->assignRole('testRole', 'testRole2');
        $this->assertFalse($this->testUser->hasExactRoles(['testRole', 'testRole']));
        $this->assertFalse($this->testUser->hasExactRoles([$this->testUserRole, 'testRole']));

        $other = app(Role::class)->create(['name' => 'testRole', 'guard_name' => 'api']);
        $this->testUser->syncRoles($this->testUserRole, $other);
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', 'testRole']));
        $this->assertTrue($this->testUser->hasExactRoles(['testRole', $this->testUserRole]));
        $this->assertFalse($this->testUser->hasExactRoles([$this->testUserRole, $this->testUserRole]));
        $this->assertFalse($this->testUser->hasExactRoles([$this->testUserRole, 'testRole'], 'web'));
    }

    public function testRoleModelsDoNotMatchASameNamedRoleFromAnotherGuard(): void
    {
        $adminRole = app(Role::class)->create(['name' => 'testRole', 'guard_name' => 'admin']);
        $this->testUser->assignRole($this->testUserRole);

        $this->assertFalse($this->testUser->hasAllRoles([$adminRole]));
        $this->assertFalse($this->testUser->hasExactRoles($adminRole));
        $this->assertFalse($this->testUser->hasExactRoles([$adminRole]));
        $this->assertTrue($this->testUser->hasAllRoles([$this->testUserRole, 'testRole']));
        $this->assertTrue($this->testUser->hasExactRoles([$this->testUserRole]));
    }

    public function testItCanCheckAgainstAnyMultipleRolesUsingMultipleArguments(): void
    {
        $this->testUser->assignRole('testRole');

        $this->assertTrue($this->testUser->hasAnyRole($this->testAdminRole, ['testRole'], 'This Role Does Not Even Exist'));
    }

    public function testItReturnsFalseInsteadOfAnExceptionWhenCheckingAgainstAnyUndefinedRolesUsingMultipleArguments(): void
    {
        $this->assertFalse($this->testUser->hasAnyRole('This Role Does Not Even Exist', $this->testAdminRole));
    }

    public function testItThrowsAnExceptionIfAnUnsupportedTypeIsPassedToHasRoles(): void
    {
        $this->expectException(TypeError::class);

        $this->testUser->hasRole(new class {});
    }

    public function testItChecksSupportCollectionItemsLikeArrayItemsAndStopsAtTheFirstMatchingRole(): void
    {
        $this->testUser->assignRole($this->testUserRole);

        foreach ([[null], [false], [1.5], [new stdClass]] as $roles) {
            try {
                $this->testUser->hasRole(collect($roles));
                $this->fail('Expected TypeError for unsupported collection item in hasRole().');
            } catch (TypeError) {
            }

            try {
                $this->testUser->hasAnyRole(collect($roles));
                $this->fail('Expected TypeError for unsupported collection item in hasAnyRole().');
            } catch (TypeError) {
            }
        }

        $this->assertTrue($this->testUser->hasRole(collect(['testRole', null])));

        $this->expectException(TypeError::class);
        $this->testUser->hasRole(collect([null, 'testRole']));
    }

    public function testItCanRetrieveRoleNames(): void
    {
        $this->testUser->assignRole('testRole', 'testRole2');

        $this->assertSame(['testRole', 'testRole2'], $this->testUser->getRoleNames()->sort()->values()->all());
    }

    public function testItDoesNotDetachRolesWhenUserSoftDeleting(): void
    {
        $user = SoftDeletingUser::create(['email' => 'test@example.com']);
        $user->assignRole('testRole');
        $user->delete();

        $user = SoftDeletingUser::withTrashed()->find($user->id);

        $this->assertTrue($user->hasRole('testRole'));
    }

    public function testItFiresAnEventWhenARoleIsAdded(): void
    {
        Event::fake();
        app('config')->set('permission.events_enabled', true);

        $this->testUser->assignRole(['testRole', 'testRole2']);

        $roleIds = app(Role::class)::whereIn('name', ['testRole', 'testRole2'])
            ->pluck($this->testUserRole->getKeyName())
            ->toArray();

        Event::assertDispatched(RoleAttachedEvent::class, function (RoleAttachedEvent $event) use ($roleIds): bool {
            return $event->model instanceof User
                && $event->model->hasRole('testRole')
                && $event->model->hasRole('testRole2')
                && $event->rolesOrIds === $roleIds;
        });
    }

    public function testItFiresAnEventWhenARoleIsRemoved(): void
    {
        Event::fake();
        app('config')->set('permission.events_enabled', true);

        $this->testUser->assignRole('testRole', 'testRole2');
        $this->testUser->removeRole('testRole', 'testRole2');

        $roleIds = app(Role::class)::whereIn('name', ['testRole', 'testRole2'])
            ->pluck($this->testUserRole->getKeyName())
            ->toArray();

        Event::assertDispatched(RoleDetachedEvent::class, function (RoleDetachedEvent $event) use ($roleIds): bool {
            return $event->model instanceof User
                && ! $event->model->hasRole('testRole')
                && ! $event->model->hasRole('testRole2')
                && $event->rolesOrIds === $roleIds;
        });
    }

    public function testItCanBeGivenARoleOnPermissionWhenLazyLoadingIsRestricted(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());

        $testPermission = app(Permission::class)->with('roles')->get()->first();

        $testPermission->assignRole('testRole');

        $this->assertTrue($testPermission->hasRole('testRole'));
    }

    public function testItCanBeGivenARoleOnUserWhenLazyLoadingIsRestricted(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());

        User::create(['email' => 'other@user.com']);
        $user = User::with('roles')->get()->first();
        $user->assignRole('testRole');

        $this->assertTrue($user->hasRole('testRole'));
    }

    public function testItFiresDetachEventWhenSyncingRoles(): void
    {
        Event::fake([RoleDetachedEvent::class, RoleAttachedEvent::class]);
        app('config')->set('permission.events_enabled', true);

        $this->testUser->assignRole('testRole', 'testRole2');

        app(Role::class)->create(['name' => 'testRole3']);

        $this->testUser->syncRoles('testRole3');

        $this->assertFalse($this->testUser->hasRole('testRole'));
        $this->assertFalse($this->testUser->hasRole('testRole2'));
        $this->assertTrue($this->testUser->hasRole('testRole3'));

        $removedRoleIds = app(Role::class)::whereIn('name', ['testRole', 'testRole2'])
            ->pluck($this->testUserRole->getKeyName())
            ->toArray();

        Event::assertDispatched(RoleDetachedEvent::class, function (RoleDetachedEvent $event) use ($removedRoleIds): bool {
            return $event->model instanceof User
                && ! $event->model->hasRole('testRole')
                && ! $event->model->hasRole('testRole2')
                && $event->rolesOrIds === $removedRoleIds;
        });

        $attachedRoleIds = app(Role::class)::whereIn('name', ['testRole3'])
            ->pluck($this->testUserRole->getKeyName())
            ->toArray();

        Event::assertDispatched(RoleAttachedEvent::class, function (RoleAttachedEvent $event) use ($attachedRoleIds): bool {
            return $event->model instanceof User
                && $event->model->hasRole('testRole3')
                && $event->rolesOrIds === $attachedRoleIds;
        });
    }

    #[DataProvider('permissionModelsProvider')]
    public function testCanQueryTheDisabledTeamsRelationWithoutMigratingTeamColumns(bool $customModels): void
    {
        if (Config::teamsEnabled()) {
            $this->markTestSkipped('Covers the teams relation while teams are disabled.');
        }

        if ($customModels) {
            $this->setUpCustomModels();
        }

        $this->testUser->givePermissionTo($this->testUserPermission);
        $this->testUser->assignRole($this->testUserRole);

        $this->assertInstanceOf(BelongsToMany::class, $this->testUser->teams());
        $this->assertEmpty($this->testUser->teams()->get());
        $this->assertEmpty($this->testUser->teams()->wherePivot(fn ($query) => $query->where('model_type', $this->testUser->getMorphClass()))->get());
        $this->assertFalse($this->testUser->teams()->exists());
        $this->assertEmpty($this->testUser->teams()->allRelatedIds());
        $this->assertSame([$this->testUserPermission->getKey()], $this->testUser->permissions()->get()->modelKeys());
        $this->assertSame([$this->testUserRole->getKey()], $this->testUser->roles()->get()->modelKeys());
    }

    #[DataProvider('permissionModelsProvider')]
    public function testCanEagerlyLoadDisabledTeamsWithoutMigratingTeamColumns(bool $customModels): void
    {
        if (Config::teamsEnabled()) {
            $this->markTestSkipped('Covers the teams relation while teams are disabled.');
        }

        if ($customModels) {
            $this->setUpCustomModels();
        }

        $this->testUser->givePermissionTo($this->testUserPermission);
        $otherUser = User::create(['email' => 'without-permissions@example.com']);

        $users = User::with(['teams', 'permissions'])->withCount('teams')->get();

        foreach ($users as $user) {
            $this->assertTrue($user->relationLoaded('teams'));
            $this->assertEmpty($user->teams);
            $this->assertSame(0, $user->teams_count);
        }

        $this->assertSame([$this->testUserPermission->getKey()], $users->find($this->testUser->getKey())->permissions->modelKeys());
        $this->assertEmpty($users->find($otherUser->getKey())->permissions);
        $this->assertSame(0, User::whereHas('teams')->count());
        $this->assertEqualsCanonicalizing(
            [$this->testUser->getKey(), $otherUser->getKey()],
            User::whereDoesntHave('teams')->get()->modelKeys(),
        );
    }

    /**
     * Provide the default and custom UUID permission models.
     */
    public static function permissionModelsProvider(): array
    {
        return [
            'default models' => [false],
            'custom UUID models' => [true],
        ];
    }

    public function testWritesThroughTheDisabledTeamsRelationAreRejectedWithoutChangingDirectPermissions(): void
    {
        if (Config::teamsEnabled()) {
            $this->markTestSkipped('Covers the teams relation while teams are disabled.');
        }

        $this->testUser->givePermissionTo($this->testUserPermission);
        $permissionModel = $this->app->make(Permission::class);
        $newsPermission = $permissionModel::findByName('edit-news')->getKey();
        $articlesPermission = $this->testUserPermission->getKey();
        $permissionCount = $permissionModel::count();

        $writes = [
            'attach' => fn () => $this->testUser->teams()->attach($newsPermission),
            'attach with a custom pivot' => fn () => $this->testUser->teams()->using(MorphPivot::class)->attach($newsPermission),
            'sync' => fn () => $this->testUser->teams()->sync([$newsPermission]),
            'sync matching a direct permission' => fn () => $this->testUser->teams()->sync([$articlesPermission]),
            'toggle' => fn () => $this->testUser->teams()->toggle([$articlesPermission]),
            'detach' => fn () => $this->testUser->teams()->detach(),
            'detach with a custom pivot' => fn () => $this->testUser->teams()->using(MorphPivot::class)->detach(),
            'updateExistingPivot' => fn () => $this->testUser->teams()->updateExistingPivot($articlesPermission, ['model_type' => 'other']),
            'save' => fn () => $this->testUser->teams()->save($permissionModel->newInstance(['name' => 'saved-team'])),
            'create' => fn () => $this->testUser->teams()->create(['name' => 'created-team']),
            'forceCreate' => fn () => $this->testUser->teams()->forceCreate(['name' => 'force-created-team']),
        ];

        foreach ($writes as $method => $write) {
            try {
                $write();
                $this->fail("Expected {$method} to be rejected.");
            } catch (TeamsNotEnabled) {
            }
        }

        $this->assertSame(['edit-articles'], $this->testUser->fresh()->getPermissionNames()->all());
        $this->assertSame($permissionCount, $permissionModel::count());
    }
}
