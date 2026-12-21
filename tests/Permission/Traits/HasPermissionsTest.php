<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Traits;

use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Permission\Contracts\Permission;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Events\PermissionAttachedEvent;
use Hypervel\Permission\Events\PermissionDetachedEvent;
use Hypervel\Permission\Exceptions\GuardDoesNotMatch;
use Hypervel\Permission\Exceptions\PermissionDoesNotExist;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\ClassInvoker;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Tests\Permission\Fixtures\Models\SoftDeletingUser;
use Hypervel\Tests\Permission\Fixtures\Models\TestRolePermissionsEnum;
use Hypervel\Tests\Permission\Fixtures\Models\User;
use Hypervel\Tests\Permission\Fixtures\Models\UserWithoutHasRoles;
use Hypervel\Tests\Permission\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;

use function is_object;

class HasPermissionsCustomPivot extends MorphPivot
{
}

class HasPermissionsCustomPivotUser extends UserWithoutHasRoles
{
    use HasRoles {
        permissions as traitPermissions;
    }

    /**
     * Get the permissions relation through the custom pivot.
     */
    public function permissions(): BelongsToMany
    {
        return $this->traitPermissions()->using(HasPermissionsCustomPivot::class);
    }
}

class HasPermissionsTest extends TestCase
{
    public function testItCanAssignAPermissionToAUser(): void
    {
        $this->testUser->givePermissionTo($this->testUserPermission);

        $this->assertTrue($this->testUser->hasPermissionTo($this->testUserPermission));
    }

    public function testItCanCheckAPermissionByItsId(): void
    {
        $this->testUser->givePermissionTo($this->testUserPermission);

        $this->assertTrue($this->testUser->hasPermissionTo($this->testUserPermission->getKey()));
    }

    public function testItCanAssignAPermissionToAUserWithANonDefaultGuard(): void
    {
        $testUserPermission = app(Permission::class)->create([
            'name' => 'edit-articles',
            'guard_name' => 'api',
        ]);

        $this->testUser->givePermissionTo($testUserPermission);

        $this->assertTrue($this->testUser->hasPermissionTo($testUserPermission));
    }

    public function testItThrowsAnExceptionWhenAssigningAPermissionThatDoesNotExist(): void
    {
        $this->expectException(PermissionDoesNotExist::class);

        $this->testUser->givePermissionTo('permission-does-not-exist');
    }

    public function testItThrowsAnExceptionWhenAssigningAPermissionToAUserFromADifferentGuard(): void
    {
        try {
            $this->testUser->givePermissionTo($this->testAdminPermission);
            $this->fail('Expected guard mismatch exception was not thrown.');
        } catch (GuardDoesNotMatch) {
        }

        $this->expectException(PermissionDoesNotExist::class);

        $this->testUser->givePermissionTo('admin-permission');
    }

    public function testItCanRevokeAPermissionFromAUser(): void
    {
        $this->testUser->givePermissionTo($this->testUserPermission);

        $this->assertTrue($this->testUser->hasPermissionTo($this->testUserPermission));

        $this->testUser->revokePermissionTo($this->testUserPermission);

        $this->assertFalse($this->testUser->hasPermissionTo($this->testUserPermission));
    }

    public function testItSilentlyIgnoresValuesThatCannotBeResolvedToAPermission(): void
    {
        $this->testUser->givePermissionTo(['edit-articles', true]);

        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles'));
        $this->assertCount(1, $this->testUser->permissions);
    }

    public function testItCanRevokeAPermissionWhenUsingACustomPivotClassWithoutTeams(): void
    {
        $this->useAuthUserModel(HasPermissionsCustomPivotUser::class);

        $user = HasPermissionsCustomPivotUser::create(['email' => 'custom-pivot-permissions-without-teams@test.com']);

        $user->givePermissionTo('edit-articles', 'edit-news');

        $this->assertSame(['edit-articles', 'edit-news'], $user->getPermissionNames()->sort()->values()->all());

        $user->revokePermissionTo('edit-articles');

        $this->assertSame(['edit-news'], $user->getPermissionNames()->sort()->values()->all());

        $user->syncPermissions([]);

        $this->assertEmpty($user->getPermissionNames());
    }

    public function testItCanAssignAndRemoveAPermissionUsingEnums(): void
    {
        $enum = TestRolePermissionsEnum::ViewArticles;

        app(Permission::class)->findOrCreate($enum->value, 'web');

        $this->testUser->givePermissionTo($enum);

        $this->assertTrue($this->testUser->hasPermissionTo($enum));
        $this->assertTrue($this->testUser->hasAnyPermission($enum));
        $this->assertTrue($this->testUser->hasDirectPermission($enum));

        $this->testUser->revokePermissionTo($enum);

        $this->assertFalse($this->testUser->hasPermissionTo($enum));
        $this->assertFalse($this->testUser->hasAnyPermission($enum));
        $this->assertFalse($this->testUser->hasDirectPermission($enum));
    }

    public function testItCanScopeUsersUsingEnums(): void
    {
        $enum1 = TestRolePermissionsEnum::ViewArticles;
        $enum2 = TestRolePermissionsEnum::EditArticles;
        app(Permission::class)->findOrCreate($enum1->value, 'web');
        app(Permission::class)->findOrCreate($enum2->value, 'web');

        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        User::create(['email' => 'user3@test.com']);
        $user1->givePermissionTo([$enum1, $enum2]);
        $this->testUserRole->givePermissionTo($enum2);
        $user2->assignRole('testRole');

        $this->assertCount(2, User::permission($enum2)->get());
        $this->assertCount(1, User::permission([$enum1])->get());
        $this->assertCount(2, User::withoutPermission([$enum1])->get());
        $this->assertCount(1, User::withoutPermission([$enum2])->get());
    }

    public function testItCanScopeUsersUsingAString(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        User::create(['email' => 'user3@test.com']);
        $user1->givePermissionTo(['edit-articles', 'edit-news']);
        $this->testUserRole->givePermissionTo('edit-articles');
        $user2->assignRole('testRole');

        $this->assertCount(2, User::permission('edit-articles')->get());
        $this->assertCount(1, User::permission(['edit-news'])->get());
        $this->assertCount(2, User::withoutPermission('edit-news')->get());
    }

    public function testItCanScopeUsersUsingPermissionIds(): void
    {
        // The inherited test covers both upstream's integer IDs and the custom permission model's UUIDs.
        $articles = $this->testUserPermission->getKey();
        $news = $this->testUserPermission::findByName('edit-news')->getKey();
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        User::create(['email' => 'user3@test.com']);
        $user1->givePermissionTo([$articles, $news]);
        $this->testUserRole->givePermissionTo($articles);
        $user2->assignRole('testRole');

        $this->assertCount(2, User::permission($articles)->get());
        $this->assertCount(1, User::permission([$news])->get());
        $this->assertCount(2, User::withoutPermission([$news])->get());
    }

    public function testItCanScopeUsersUsingAnArray(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->givePermissionTo(['edit-articles', 'edit-news']);
        $this->testUserRole->givePermissionTo('edit-articles');
        $user2->assignRole('testRole');
        $user3->assignRole('testRole2');

        $this->assertCount(2, User::permission(['edit-articles', 'edit-news'])->get());
        $this->assertCount(1, User::permission(['edit-news'])->get());
        $this->assertCount(2, User::withoutPermission(['edit-news'])->get());
    }

    public function testItCanScopeUsersWhenMultiplePermissionsShareTheSameRole(): void
    {
        User::all()->each(fn ($item) => $item->delete());

        $user = User::create(['email' => 'user@test.com']);
        $this->testUserRole->givePermissionTo(['edit-articles', 'edit-news']);
        $user->assignRole('testRole');

        $this->assertCount(1, User::permission(['edit-articles', 'edit-news'])->get());
        $this->assertTrue(User::permission(['edit-articles', 'edit-news'])->first()->is($user));
    }

    public function testItCanScopeUsersUsingACollection(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $user1->givePermissionTo(['edit-articles', 'edit-news']);
        $this->testUserRole->givePermissionTo('edit-articles');
        $user2->assignRole('testRole');
        $user3->assignRole('testRole2');

        $this->assertCount(2, User::permission(collect(['edit-articles', 'edit-news']))->get());
        $this->assertCount(1, User::permission(collect(['edit-news']))->get());
        $this->assertCount(2, User::withoutPermission(collect(['edit-news']))->get());

        $permissions = collect(['edit-articles', 'edit-news'])->reverse();
        $this->assertCount(2, User::permission($permissions)->get());
        $this->assertCount(1, User::withoutPermission($permissions)->get());
    }

    public function testItCanScopeUsersUsingAnObject(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user1->givePermissionTo($this->testUserPermission->name);

        $this->assertCount(1, User::permission($this->testUserPermission)->get());
        $this->assertCount(1, User::permission([$this->testUserPermission])->get());
        $this->assertCount(1, User::permission(collect([$this->testUserPermission]))->get());
        $this->assertCount(0, User::withoutPermission(collect([$this->testUserPermission]))->get());
    }

    #[DataProvider('permissionScopeProvider')]
    public function testPermissionScopesRejectKeylessModelInputs(string $scope, bool $mixed): void
    {
        Model::preventAccessingMissingAttributes(false);

        $keylessPermission = app(Permission::class)->select(['name', 'guard_name'])->where('name', 'edit-blog')->firstOrFail();
        $permissions = $mixed ? [$this->testUserPermission, $keylessPermission] : $keylessPermission;

        $this->expectException(MissingAttributeException::class);
        $this->expectExceptionMessageIsOrContains($keylessPermission->getKeyName());

        User::query()->{$scope}($permissions)->get();
    }

    /**
     * Provide permission scopes with keyless model inputs.
     */
    public static function permissionScopeProvider(): array
    {
        return [
            'permission with keyless model' => ['permission', false],
            'permission with mixed models' => ['permission', true],
            'without permission with keyless model' => ['withoutPermission', false],
            'without permission with mixed models' => ['withoutPermission', true],
        ];
    }

    public function testItCanScopeUsersWithoutDirectPermissionsOnlyRole(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        $user3 = User::create(['email' => 'user3@test.com']);
        $this->testUserRole->givePermissionTo('edit-articles');
        $user1->assignRole('testRole');
        $user2->assignRole('testRole');
        $user3->assignRole('testRole2');

        $this->assertCount(2, User::permission('edit-articles')->get());
        $this->assertCount(1, User::withoutPermission('edit-articles')->get());
    }

    public function testItCanScopeUsersWithOnlyDirectPermission(): void
    {
        User::all()->each(fn ($item) => $item->delete());
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);
        User::create(['email' => 'user3@test.com']);
        $user1->givePermissionTo(['edit-news']);
        $user2->givePermissionTo(['edit-articles', 'edit-news']);

        $this->assertCount(2, User::permission('edit-news')->get());
        $this->assertCount(1, User::withoutPermission('edit-news')->get());
    }

    public function testItThrowsAnExceptionWhenCallingHasPermissionToWithAnInvalidType(): void
    {
        $user = User::create(['email' => 'user1@test.com']);

        $this->expectException(PermissionDoesNotExist::class);

        $user->hasPermissionTo(new stdClass);
    }

    public function testItThrowsAnExceptionWhenCallingHasPermissionToWithNull(): void
    {
        $user = User::create(['email' => 'user1@test.com']);

        $this->expectException(PermissionDoesNotExist::class);

        $user->hasPermissionTo(null);
    }

    public function testItThrowsAnExceptionWhenCallingHasDirectPermissionWithAnInvalidType(): void
    {
        $user = User::create(['email' => 'user1@test.com']);

        $this->expectException(PermissionDoesNotExist::class);

        $user->hasDirectPermission(new stdClass);
    }

    public function testItThrowsAnExceptionWhenCallingHasDirectPermissionWithNull(): void
    {
        $user = User::create(['email' => 'user1@test.com']);

        $this->expectException(PermissionDoesNotExist::class);

        $user->hasDirectPermission(null);
    }

    public function testItThrowsAnExceptionWhenTryingToScopeANonExistingPermission(): void
    {
        try {
            User::permission('not defined permission')->get();
            $this->fail('Expected permission does not exist exception was not thrown.');
        } catch (PermissionDoesNotExist) {
        }

        $this->expectException(PermissionDoesNotExist::class);

        User::withoutPermission('not defined permission')->get();
    }

    public function testItThrowsAnExceptionWhenTryingToScopeAPermissionFromAnotherGuard(): void
    {
        try {
            User::permission('testAdminPermission')->get();
            $this->fail('Expected permission does not exist exception was not thrown.');
        } catch (PermissionDoesNotExist) {
        }

        $this->expectException(PermissionDoesNotExist::class);

        User::withoutPermission('testAdminPermission')->get();
    }

    public function testItDoesntDetachPermissionsWhenUserSoftDeleting(): void
    {
        $user = SoftDeletingUser::create(['email' => 'test@example.com']);
        $user->givePermissionTo(['edit-news']);
        $user->delete();

        $user = SoftDeletingUser::withTrashed()->find($user->id);

        $this->assertTrue($user->hasPermissionTo('edit-news'));
    }

    public function testItCanGiveAndRevokeMultiplePermissions(): void
    {
        $this->testUserRole->givePermissionTo(['edit-articles', 'edit-news']);

        $this->assertSame(2, $this->testUserRole->permissions()->count());

        $this->testUserRole->revokePermissionTo(['edit-articles', 'edit-news']);

        $this->assertSame(0, $this->testUserRole->permissions()->count());
    }

    #[DataProvider('revokePermissionArrayKindProvider')]
    public function testItCanRevokeAnArrayOfPermissionsGivenByIdNameOrModel(string $kind): void
    {
        $articles = app(Permission::class)::findByName('edit-articles');
        $news = app(Permission::class)::findByName('edit-news');

        $this->testUserRole->givePermissionTo(['edit-articles', 'edit-news', 'edit-blog']);

        $this->testUserRole->revokePermissionTo(match ($kind) {
            'ids' => [$articles->getKey(), $news->getKey()],
            'names' => ['edit-articles', 'edit-news'],
            'ids and names' => [$articles->getKey(), 'edit-news'],
            'models and ids' => [$articles, $news->getKey()],
        });

        $this->assertSame(['edit-blog'], $this->testUserRole->fresh()->getPermissionNames()->all());
    }

    /**
     * Provide input kinds for revoking an array of permissions.
     */
    public static function revokePermissionArrayKindProvider(): array
    {
        return [
            'ids' => ['ids'],
            'names' => ['names'],
            'ids and names' => ['ids and names'],
            'models and ids' => ['models and ids'],
        ];
    }

    public function testItCanGiveAndRevokePermissionsModelsArray(): void
    {
        $models = [
            app(Permission::class)::where('name', 'edit-articles')->first(),
            app(Permission::class)::where('name', 'edit-news')->first(),
        ];

        $this->testUserRole->givePermissionTo($models);

        $this->assertSame(2, $this->testUserRole->permissions()->count());

        $this->testUserRole->revokePermissionTo($models);

        $this->assertSame(0, $this->testUserRole->permissions()->count());
    }

    public function testItCanRevokeAPermissionModelArrayWhenANameLooksLikeAUuid(): void
    {
        $permission = app(Permission::class)::create(['name' => '3fc16114-ec20-4be3-9fb0-35c328557001']);

        $this->testUserRole->givePermissionTo([$permission, 'edit-blog']);
        $this->testUserRole->revokePermissionTo([$permission]);

        $this->assertSame(['edit-blog'], $this->testUserRole->fresh()->getPermissionNames()->all());
    }

    public function testItCanGiveAndRevokePermissionsModelsCollection(): void
    {
        $models = app(Permission::class)::whereIn('name', ['edit-articles', 'edit-news'])->get();

        $this->testUserRole->givePermissionTo($models);

        $this->assertSame(2, $this->testUserRole->permissions()->count());

        $this->testUserRole->revokePermissionTo($models);

        $this->assertSame(0, $this->testUserRole->permissions()->count());
    }

    public function testItCanDetermineThatTheUserDoesNotHaveAPermission(): void
    {
        $this->assertFalse($this->testUser->hasPermissionTo('edit-articles'));
    }

    public function testItThrowsAnExceptionWhenThePermissionDoesNotExist(): void
    {
        $this->expectException(PermissionDoesNotExist::class);

        $this->testUser->hasPermissionTo('does-not-exist');
    }

    public function testItThrowsAnExceptionWhenThePermissionDoesNotExistForThisGuard(): void
    {
        $this->expectException(PermissionDoesNotExist::class);

        $this->testUser->hasPermissionTo('does-not-exist', 'web');
    }

    public function testItCanRejectAUserThatDoesNotHaveAnyPermissionsAtAll(): void
    {
        $user = new User;

        $this->assertFalse($user->hasPermissionTo('edit-articles'));
    }

    public function testItCanDetermineThatTheUserHasAnyOfThePermissionsDirectly(): void
    {
        $this->assertFalse($this->testUser->hasAnyPermission('edit-articles'));

        $this->testUser->givePermissionTo('edit-articles');

        $this->assertTrue($this->testUser->hasAnyPermission('edit-news', 'edit-articles'));

        $this->testUser->givePermissionTo('edit-news');
        $this->testUser->revokePermissionTo($this->testUserPermission);

        $this->assertTrue($this->testUser->hasAnyPermission('edit-articles', 'edit-news'));
        $this->assertFalse($this->testUser->hasAnyPermission('edit-blog', 'Edit News', ['Edit News']));
    }

    public function testItCanDetermineThatTheUserHasAnyOfThePermissionsDirectlyUsingAnArray(): void
    {
        $this->assertFalse($this->testUser->hasAnyPermission(['edit-articles']));

        $this->testUser->givePermissionTo('edit-articles');

        $this->assertTrue($this->testUser->hasAnyPermission(['edit-news', 'edit-articles']));

        $this->testUser->givePermissionTo('edit-news');
        $this->testUser->revokePermissionTo($this->testUserPermission);

        $this->assertTrue($this->testUser->hasAnyPermission(['edit-articles', 'edit-news']));
    }

    public function testItCanDetermineThatTheUserHasAnyOfThePermissionsViaRole(): void
    {
        $this->testUserRole->givePermissionTo('edit-articles');

        $this->testUser->assignRole('testRole');

        $this->assertTrue($this->testUser->hasAnyPermission('edit-news', 'edit-articles'));
        $this->assertFalse($this->testUser->hasAnyPermission('edit-blog', 'Edit News', ['Edit News']));
    }

    public function testItCanDetermineThatTheUserHasAllOfThePermissionsDirectly(): void
    {
        $this->testUser->givePermissionTo('edit-articles', 'edit-news');

        $this->assertTrue($this->testUser->hasAllPermissions('edit-articles', 'edit-news'));

        $this->testUser->revokePermissionTo('edit-articles');

        $this->assertFalse($this->testUser->hasAllPermissions('edit-articles', 'edit-news'));
        $this->assertFalse($this->testUser->hasAllPermissions(['edit-articles', 'edit-news'], 'edit-blog'));
    }

    public function testItCanDetermineThatTheUserHasAllOfThePermissionsDirectlyUsingAnArray(): void
    {
        $this->assertFalse($this->testUser->hasAllPermissions(['edit-articles', 'edit-news']));

        $this->testUser->revokePermissionTo('edit-articles');

        $this->assertFalse($this->testUser->hasAllPermissions(['edit-news', 'edit-articles']));

        $this->testUser->givePermissionTo('edit-news');
        $this->testUser->revokePermissionTo($this->testUserPermission);

        $this->assertFalse($this->testUser->hasAllPermissions(['edit-articles', 'edit-news']));
    }

    public function testItCanDetermineThatTheUserHasAllOfThePermissionsViaRole(): void
    {
        $this->testUserRole->givePermissionTo('edit-articles', 'edit-news');

        $this->testUser->assignRole('testRole');

        $this->assertTrue($this->testUser->hasAllPermissions('edit-articles', 'edit-news'));
    }

    public function testItCanDetermineThatUserHasDirectPermission(): void
    {
        $this->testUser->givePermissionTo('edit-articles');
        $this->assertTrue($this->testUser->hasDirectPermission('edit-articles'));
        $this->assertSame(['edit-articles'], $this->testUser->getDirectPermissions()->pluck('name')->all());

        $this->testUser->revokePermissionTo('edit-articles');
        $this->assertFalse($this->testUser->hasDirectPermission('edit-articles'));

        $this->testUser->assignRole('testRole');
        $this->testUserRole->givePermissionTo('edit-articles');
        $this->assertFalse($this->testUser->hasDirectPermission('edit-articles'));
    }

    public function testItCanListAllThePermissionsViaRolesOfUser(): void
    {
        app(Role::class)->findByName('testRole2')->givePermissionTo('edit-news');

        $this->testUserRole->givePermissionTo('edit-articles');
        $this->testUser->assignRole('testRole', 'testRole2');

        $this->assertSame(
            ['edit-articles', 'edit-news'],
            $this->testUser->getPermissionsViaRoles()->pluck('name')->sort()->values()->all(),
        );
    }

    public function testViaRolePermissionPivotsAreCompleteAndDoNotAliasTheCatalog(): void
    {
        $this->testUserRole->givePermissionTo('edit-articles');
        $this->testUserRole->denyPermissionTo('edit-news');
        $this->testUser->assignRole('testRole');

        $registrar = $this->app->make(PermissionRegistrar::class);
        $catalogPermission = $registrar->getPermissions(['name' => 'edit-articles'], true)->firstOrFail();
        $catalogRole = $catalogPermission->getRelation('roles')->sole();
        $catalogPivot = $catalogRole->getRelation('pivot');
        $liveCatalogPivot = $this->testUserPermission->roles()->firstOrFail()->getRelation('pivot');

        $this->assertInstanceOf(Pivot::class, $catalogPivot);
        $this->assertInstanceOf(Pivot::class, $liveCatalogPivot);
        $this->assertSame($registrar->pivotPermission, $catalogPivot->getForeignKey());
        $this->assertSame($registrar->pivotRole, $catalogPivot->getRelatedKey());
        $this->assertSame(
            (new ClassInvoker($liveCatalogPivot))->getDeleteQuery()->toSql(),
            (new ClassInvoker($catalogPivot))->getDeleteQuery()->toSql(),
        );
        $this->assertSame(
            (new ClassInvoker($liveCatalogPivot))->getDeleteQuery()->getBindings(),
            (new ClassInvoker($catalogPivot))->getDeleteQuery()->getBindings(),
        );

        $viaPermission = $this->testUser->getPermissionsViaRoles()->firstWhere('name', 'edit-articles');
        $this->assertInstanceOf(Model::class, $viaPermission);
        $viaPivot = $viaPermission->getRelation('pivot');
        $liveViaPivot = $this->testUserRole->permissions()->firstOrFail()->getRelation('pivot');

        $this->assertInstanceOf(Pivot::class, $viaPivot);
        $this->assertInstanceOf(Pivot::class, $liveViaPivot);
        $this->assertNotSame($catalogPivot, $viaPivot);
        $this->assertSame($registrar->pivotRole, $viaPivot->getForeignKey());
        $this->assertSame($registrar->pivotPermission, $viaPivot->getRelatedKey());
        $this->assertSame(
            (new ClassInvoker($liveViaPivot))->getDeleteQuery()->toSql(),
            (new ClassInvoker($viaPivot))->getDeleteQuery()->toSql(),
        );
        $this->assertSame(
            (new ClassInvoker($liveViaPivot))->getDeleteQuery()->getBindings(),
            (new ClassInvoker($viaPivot))->getDeleteQuery()->getBindings(),
        );

        $viaPivot->setAttribute('is_denied', true);

        $this->assertFalse((bool) $catalogPivot->getAttribute('is_denied'));
        $this->assertFalse($this->testUser->hasDeniedPermissionViaRoles('edit-articles'));
    }

    public function testItCanListAllTheCoupledPermissionsBothDirectlyAndViaRoles(): void
    {
        $this->testUser->givePermissionTo('edit-news');

        $this->testUserRole->givePermissionTo('edit-articles');
        $this->testUser->assignRole('testRole');

        $this->assertSame(
            ['edit-articles', 'edit-news'],
            $this->testUser->getAllPermissions()->pluck('name')->sort()->values()->all(),
        );
    }

    public function testItCanSyncMultiplePermissions(): void
    {
        $this->testUser->givePermissionTo('edit-news');

        $this->testUser->syncPermissions('edit-articles', 'edit-blog');

        $this->assertTrue($this->testUser->hasDirectPermission('edit-articles'));
        $this->assertTrue($this->testUser->hasDirectPermission('edit-blog'));
        $this->assertFalse($this->testUser->hasDirectPermission('edit-news'));
    }

    public function testItCanAvoidSyncDuplicatedPermissions(): void
    {
        $this->testUser->syncPermissions('edit-articles', 'edit-blog', 'edit-blog');

        $this->assertTrue($this->testUser->hasDirectPermission('edit-articles'));
        $this->assertTrue($this->testUser->hasDirectPermission('edit-blog'));
    }

    public function testItCanAvoidDetachOnPermissionThatDoesNotExistSync(): void
    {
        $this->testUser->syncPermissions('edit-articles');

        try {
            $this->testUser->syncPermissions('permission-does-not-exist');
            $this->fail('Expected permission does not exist exception was not thrown.');
        } catch (PermissionDoesNotExist) {
            $this->assertTrue($this->testUser->hasDirectPermission('edit-articles'));
            $this->assertFalse($this->testUser->checkPermissionTo('permission-does-not-exist'));
        }
    }

    public function testItCanSyncMultiplePermissionsById(): void
    {
        $this->testUser->givePermissionTo('edit-news');

        $ids = app(Permission::class)::whereIn('name', ['edit-articles', 'edit-blog'])->pluck($this->testUserPermission->getKeyName());

        $this->testUser->syncPermissions($ids);

        $this->assertTrue($this->testUser->hasDirectPermission('edit-articles'));
        $this->assertTrue($this->testUser->hasDirectPermission('edit-blog'));
        $this->assertFalse($this->testUser->hasDirectPermission('edit-news'));
    }

    public function testItSyncPermissionIgnoresNullInputs(): void
    {
        $this->testUser->givePermissionTo('edit-news');

        $ids = app(Permission::class)::whereIn('name', ['edit-articles', 'edit-blog'])->pluck($this->testUserPermission->getKeyName());

        $ids->push(null);

        $this->testUser->syncPermissions($ids);

        $this->assertTrue($this->testUser->hasDirectPermission('edit-articles'));
        $this->assertTrue($this->testUser->hasDirectPermission('edit-blog'));
        $this->assertFalse($this->testUser->hasDirectPermission('edit-news'));
    }

    public function testItSyncPermissionErrorDoesNotDetachPermissions(): void
    {
        $this->testUser->givePermissionTo('edit-news');

        try {
            $this->testUser->syncPermissions('edit-articles', 'permission-that-does-not-exist');
            $this->fail('Expected permission does not exist exception was not thrown.');
        } catch (PermissionDoesNotExist) {
            $this->assertTrue($this->testUser->fresh()->hasDirectPermission('edit-news'));
        }
    }

    #[DataProvider('permissionMutationProvider')]
    public function testPermissionMutationsRejectKeylessModelInputs(string $method, bool $mixed): void
    {
        Model::preventAccessingMissingAttributes(false);

        $this->testUser->givePermissionTo('edit-news');
        $keylessPermission = app(Permission::class)->select(['name', 'guard_name'])->where('name', 'edit-blog')->firstOrFail();
        $permissions = $mixed ? [$this->testUserPermission, $keylessPermission] : [$keylessPermission];
        $argument = $mixed ? $permissions : $keylessPermission;

        try {
            $this->testUser->{$method}($argument);
            $this->fail('Expected a missing permission key exception was not thrown.');
        } catch (MissingAttributeException $exception) {
            $this->assertStringContainsString($keylessPermission->getKeyName(), $exception->getMessage());
        }

        $this->assertTrue($this->testUser->fresh()->hasDirectPermission('edit-news'));
    }

    /**
     * Provide permission mutations with keyless model inputs.
     */
    public static function permissionMutationProvider(): array
    {
        return [
            'grant keyless permission' => ['givePermissionTo', false],
            'grant mixed permissions' => ['givePermissionTo', true],
            'deny keyless permission' => ['denyPermissionTo', false],
            'revoke keyless permission' => ['revokePermissionTo', false],
            'revoke mixed permissions' => ['revokePermissionTo', true],
            'sync keyless permission' => ['syncPermissions', false],
            'sync mixed permissions' => ['syncPermissions', true],
            'sync mixed permission effects' => ['syncPermissionEffects', true],
        ];
    }

    #[DataProvider('permissionOwnerMutationProvider')]
    public function testPermissionMutationsRejectAKeylessPersistedSubjectBeforeMutation(
        string $method,
        array $arguments,
    ): void {
        Model::preventAccessingMissingAttributes(false);

        $this->testUser->givePermissionTo('edit-news');
        $keylessUser = User::query()
            ->select('email')
            ->where('email', $this->testUser->email)
            ->firstOrFail();

        try {
            $keylessUser->{$method}(...$arguments);
            $this->fail('Expected a missing subject key exception was not thrown.');
        } catch (MissingAttributeException $exception) {
            $this->assertStringContainsString($keylessUser->getKeyName(), $exception->getMessage());
        }

        $user = $this->testUser->fresh();

        $this->assertTrue($user->hasDirectPermission('edit-news'));
        $this->assertFalse($user->hasDirectPermission('edit-articles'));
        $this->assertFalse($user->hasDeniedPermission('edit-blog'));
    }

    /**
     * Provide permission mutations for a keyless persisted subject.
     */
    public static function permissionOwnerMutationProvider(): array
    {
        return [
            'give permission' => ['givePermissionTo', ['edit-articles']],
            'deny permission' => ['denyPermissionTo', ['edit-blog']],
            'sync permissions' => ['syncPermissions', ['edit-articles']],
            'sync permission effects' => ['syncPermissionEffects', [['edit-articles'], ['edit-blog']]],
            'revoke permission' => ['revokePermissionTo', ['edit-news']],
        ];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMissingPermissionKeysCannotMatchEachOther(bool $role): void
    {
        Model::preventAccessingMissingAttributes(false);
        $subject = $role ? $this->testUserRole : $this->testUser;
        $subject->givePermissionTo('edit-articles')->load('permissions:name,guard_name');
        $other = app(Permission::class)->select('name', 'guard_name')->where('name', 'edit-blog')->firstOrFail();

        $this->expectException(MissingAttributeException::class);
        if ($role) {
            $subject->hasPermissionTo($other);
        } else {
            $subject->hasDirectPermission($other);
        }
    }

    public function testRevokingAPermissionModelArrayUsesThePrimaryKeyWithoutRequiringName(): void
    {
        Model::preventAccessingMissingAttributes(false);
        $this->testUser->givePermissionTo('edit-articles');
        $permission = $this->testUserPermission->newQuery()
            ->select($this->testUserPermission->getKeyName(), 'guard_name')
            ->findOrFail($this->testUserPermission->getKey());

        $this->assertTrue($this->testUser->hasPermissionTo($permission));

        $this->testUser->revokePermissionTo([$permission]);

        $this->assertFalse($this->testUser->fresh()->hasDirectPermission('edit-articles'));
    }

    public function testItDoesNotRemoveAlreadyAssociatedPermissionsWhenAssigningNewPermissions(): void
    {
        $this->testUser->givePermissionTo('edit-news');
        $this->testUser->givePermissionTo('edit-articles');

        $this->assertTrue($this->testUser->fresh()->hasDirectPermission('edit-news'));
    }

    public function testItDoesNotThrowAnExceptionWhenAssigningAPermissionThatIsAlreadyAssigned(): void
    {
        $this->testUser->givePermissionTo('edit-news');
        $this->testUser->givePermissionTo('edit-news');

        $this->assertTrue($this->testUser->fresh()->hasDirectPermission('edit-news'));
    }

    public function testItCanSyncPermissionsToAModelThatIsNotPersisted(): void
    {
        $user = new User(['email' => 'test@user.com']);
        $user->syncPermissions('edit-articles');
        $user->save();
        $user->save(); // test save same model twice

        $this->assertTrue($user->hasPermissionTo('edit-articles'));

        $user->syncPermissions('edit-articles');
        $this->assertTrue($user->hasPermissionTo('edit-articles'));
        $this->assertTrue($user->fresh()->hasPermissionTo('edit-articles'));
    }

    public function testQueuedSyncPermissionsReplacesEarlierQueuedPermissionAssignments(): void
    {
        $user = new User(['email' => 'queued-sync@example.com']);

        $user->givePermissionTo('edit-news');
        $user->syncPermissions('edit-articles');
        $user->save();

        $user->refresh();

        $this->assertSame(1, $user->permissions()->count());
        $this->assertTrue($user->hasPermissionTo('edit-articles'));
        $this->assertFalse($user->hasPermissionTo('edit-news'));
    }

    public function testQueuedSyncPermissionsReplacesEarlierQueuedDeniedPermissionAssignment(): void
    {
        $user = new User(['email' => 'queued-sync-denied@example.com']);

        $user->denyPermissionTo('edit-articles');
        $user->syncPermissions('edit-articles');
        $user->save();

        $user->refresh();

        $this->assertSame(1, $user->permissions()->count());
        $this->assertTrue($user->hasPermissionTo('edit-articles'));
        $this->assertFalse($user->hasDeniedPermission('edit-articles'));
    }

    public function testItDoesNotRunUnnecessarySqlsWhenAssigningNewPermissions(): void
    {
        $permission2 = app(Permission::class)->where('name', 'edit-news')->first();

        DB::enableQueryLog();
        $this->testUser->syncPermissions($this->testUserPermission, $permission2);
        DB::disableQueryLog();

        $necessaryQueriesCount = 2;

        // A database cache store also reads the assignment token and invalidates the user's
        // permission cache entry (SQLite lock precheck, acquire, delete and release).
        if ($this->usesDatabaseCacheStore()) {
            $necessaryQueriesCount += 5;
        }

        $this->assertCount($necessaryQueriesCount, DB::getQueryLog());
    }

    public function testItCallingGivePermissionToBeforeSavingObjectDoesntInterfereWithOtherObjects(): void
    {
        $user = new User(['email' => 'test@user.com']);
        $user->givePermissionTo('edit-news');
        $user->save();

        $user2 = new User(['email' => 'test2@user.com']);
        $user2->givePermissionTo('edit-articles');

        DB::enableQueryLog();
        $user2->save();
        DB::disableQueryLog();

        $this->assertTrue($user->fresh()->hasPermissionTo('edit-news'));
        $this->assertFalse($user->fresh()->hasPermissionTo('edit-articles'));

        $this->assertTrue($user2->fresh()->hasPermissionTo('edit-articles'));
        $this->assertFalse($user2->fresh()->hasPermissionTo('edit-news'));
        // A database cache store also invalidates the new user's permission cache entry
        // (SQLite lock precheck, acquire, delete and release).
        $this->assertCount($this->usesDatabaseCacheStore() ? 6 : 2, DB::getQueryLog()); // avoid unnecessary sync
    }

    public function testItCallingSyncPermissionsBeforeSavingObjectDoesntInterfereWithOtherObjects(): void
    {
        $user = new User(['email' => 'test@user.com']);
        $user->syncPermissions('edit-news');
        $user->save();

        $user2 = new User(['email' => 'test2@user.com']);
        $user2->syncPermissions('edit-articles');

        DB::enableQueryLog();
        $user2->save();
        DB::disableQueryLog();

        $this->assertTrue($user->fresh()->hasPermissionTo('edit-news'));
        $this->assertFalse($user->fresh()->hasPermissionTo('edit-articles'));

        $this->assertTrue($user2->fresh()->hasPermissionTo('edit-articles'));
        $this->assertFalse($user2->fresh()->hasPermissionTo('edit-news'));
        // A database cache store also invalidates the new user's permission cache entry
        // (SQLite lock precheck, acquire, delete and release).
        $this->assertCount($this->usesDatabaseCacheStore() ? 6 : 2, DB::getQueryLog()); // avoid unnecessary sync
    }

    public function testItCanRetrievePermissionNames(): void
    {
        $this->testUser->givePermissionTo('edit-news', 'edit-articles');

        $this->assertSame(['edit-articles', 'edit-news'], $this->testUser->getPermissionNames()->sort()->values()->all());
    }

    public function testItCanCheckManyDirectPermissions(): void
    {
        $this->testUser->givePermissionTo(['edit-articles', 'edit-news']);

        $this->assertTrue($this->testUser->hasAllDirectPermissions(['edit-news', 'edit-articles']));
        $this->assertTrue($this->testUser->hasAllDirectPermissions('edit-news', 'edit-articles'));
        $this->assertFalse($this->testUser->hasAllDirectPermissions(['edit-articles', 'edit-news', 'edit-blog']));
        $this->assertFalse($this->testUser->hasAllDirectPermissions(['edit-articles', 'edit-news'], 'edit-blog'));
    }

    public function testItCanCheckIfThereIsAnyOfTheDirectPermissionsGiven(): void
    {
        $this->testUser->givePermissionTo(['edit-articles', 'edit-news']);

        $this->assertTrue($this->testUser->hasAnyDirectPermission(['edit-news', 'edit-blog']));
        $this->assertTrue($this->testUser->hasAnyDirectPermission('edit-news', 'edit-blog'));
        $this->assertFalse($this->testUser->hasAnyDirectPermission('edit-blog', 'Edit News', ['Edit News']));
    }

    public function testItCanCheckPermissionBasedOnLoggedInUserGuard(): void
    {
        $this->testUser->givePermissionTo(app(Permission::class)::create([
            'name' => 'do_that',
            'guard_name' => 'api',
        ]));

        $response = $this->actingAs($this->testUser, 'api')
            ->json('GET', '/check-api-guard-permission');

        $response->assertJson(['status' => true]);
    }

    public function testItCanRejectPermissionBasedOnLoggedInUserGuard(): void
    {
        app(Permission::class)::create([
            'name' => 'do_that',
            'guard_name' => 'api',
        ]);

        $assignedPermission = app(Permission::class)::create([
            'name' => 'do_that',
            'guard_name' => 'web',
        ]);

        $this->testUser->givePermissionTo($assignedPermission);

        $response = $this->withExceptionHandling()
            ->actingAs($this->testUser, 'api')
            ->json('GET', '/check-api-guard-permission');

        $response->assertJson(['status' => false]);
    }

    public function testItFiresAnEventWhenAPermissionIsAdded(): void
    {
        Event::fake();
        app('config')->set('permission.events_enabled', true);

        $this->testUser->givePermissionTo(['edit-articles', 'edit-news']);

        $ids = app(Permission::class)::whereIn('name', ['edit-articles', 'edit-news'])
            ->pluck($this->testUserPermission->getKeyName())
            ->toArray();

        Event::assertDispatched(PermissionAttachedEvent::class, function (PermissionAttachedEvent $event) use ($ids): bool {
            return $event->model instanceof User
                && $event->model->hasPermissionTo('edit-news')
                && $event->model->hasPermissionTo('edit-articles')
                && $ids === $event->permissionsOrIds;
        });
    }

    public function testItDoesNotFireAnEventWhenEventsAreNotEnabled(): void
    {
        Event::fake();
        app('config')->set('permission.events_enabled', false);

        $this->testUser->givePermissionTo(['edit-articles', 'edit-news']);

        Event::assertNotDispatched(PermissionAttachedEvent::class);
    }

    public function testItFiresAnEventWhenAPermissionIsRemoved(): void
    {
        Event::fake();
        app('config')->set('permission.events_enabled', true);

        $permissions = app(Permission::class)::whereIn('name', ['edit-articles', 'edit-news'])->get();

        $this->testUser->givePermissionTo($permissions);
        $this->testUser->revokePermissionTo($permissions);

        Event::assertDispatched(PermissionDetachedEvent::class, function (PermissionDetachedEvent $event) use ($permissions): bool {
            return $event->model instanceof User
                && ! $event->model->hasPermissionTo('edit-news')
                && ! $event->model->hasPermissionTo('edit-articles')
                && $event->permissionsOrIds === $permissions;
        });
    }

    public function testItFiresDetachEventWhenSyncingPermissions(): void
    {
        // Grant before faking, so the attached assertion only matches the sync's event.
        $this->testUser->givePermissionTo('edit-articles', 'edit-news');

        Event::fake([PermissionDetachedEvent::class, PermissionAttachedEvent::class]);
        app('config')->set('permission.events_enabled', true);

        $this->testUser->syncPermissions('edit-articles');

        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles'));
        $this->assertFalse($this->testUser->hasPermissionTo('edit-news'));

        Event::assertDispatched(PermissionDetachedEvent::class, function (PermissionDetachedEvent $event): bool {
            $names = collect($event->permissionsOrIds)->map(
                fn (mixed $permission): string => is_object($permission)
                    ? $permission->name
                    : app(Permission::class)::findById($permission)->name
            );

            return $event->model instanceof User
                && ! $event->model->hasPermissionTo('edit-news')
                && $names->contains('edit-news');
        });

        Event::assertDispatched(PermissionAttachedEvent::class, function (PermissionAttachedEvent $event): bool {
            return $event->model instanceof User
                && $event->model->hasPermissionTo('edit-articles');
        });
    }

    public function testItCanBeGivenAPermissionOnRoleWhenLazyLoadingIsRestricted(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());

        $testRole = app(Role::class)->with('permissions')->get()->first();

        $testRole->givePermissionTo('edit-articles');

        $this->assertTrue($testRole->hasPermissionTo('edit-articles'));
    }

    public function testItCanBeGivenAPermissionOnUserWhenLazyLoadingIsRestricted(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());

        User::create(['email' => 'other@user.com']);
        $testUser = User::with('permissions')->get()->first();

        $testUser->givePermissionTo('edit-articles');

        $this->assertTrue($testUser->hasPermissionTo('edit-articles'));
    }
}
