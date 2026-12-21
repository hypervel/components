<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission\Traits;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Exceptions\TeamNotSelected;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Permission\Fixtures\Models\User;

class TeamHasAssignedModelsTest extends HasAssignedModelsTest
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

    public function testItAssignsModelsInTheCurrentTeamEvenWhenTheyHaveTheRoleInAnotherTeam(): void
    {
        $user = User::create(['email' => 'team-user@test.com']);

        setPermissionsTeamId(1);
        $this->testUserRole->assignToModels($user);

        setPermissionsTeamId(2);
        $this->testUserRole->assignToModels($user);

        $this->assertSame(2, $this->roleAssignmentsFor($user));
        $this->assertTrue($this->hasRoleInTeam($user, $this->testUserRole, 1));
        $this->assertTrue($this->hasRoleInTeam($user, $this->testUserRole, 2));
    }

    public function testItOnlyRemovesModelsFromTheCurrentTeam(): void
    {
        $user = User::create(['email' => 'team-user@test.com']);

        setPermissionsTeamId(1);
        $user->assignRole($this->testUserRole);
        setPermissionsTeamId(2);
        $user->assignRole($this->testUserRole);

        $this->testUserRole->removeFromModels($user);

        $this->assertSame(1, $this->roleAssignmentsFor($user));
        $this->assertTrue($this->hasRoleInTeam($user, $this->testUserRole, 1));
        $this->assertFalse($this->hasRoleInTeam($user, $this->testUserRole, 2));
    }

    public function testItOnlySyncsModelsInTheCurrentTeam(): void
    {
        $teamOneUser = User::create(['email' => 'team-one@test.com']);
        $teamTwoUser = User::create(['email' => 'team-two@test.com']);
        $newUser = User::create(['email' => 'new@test.com']);

        setPermissionsTeamId(1);
        $teamOneUser->assignRole($this->testUserRole);
        setPermissionsTeamId(2);
        $teamTwoUser->assignRole($this->testUserRole);

        $this->testUserRole->syncModels([$newUser]);

        $this->assertTrue($this->hasRoleInTeam($teamOneUser, $this->testUserRole, 1));
        $this->assertFalse($this->hasRoleInTeam($teamTwoUser, $this->testUserRole, 2));
        $this->assertTrue($this->hasRoleInTeam($newUser, $this->testUserRole, 2));
        $this->assertFalse($this->hasRoleInTeam($newUser, $this->testUserRole, 1));
    }

    public function testItClearsModelsOnlyInCurrentTeamWhenSyncingEmptyList(): void
    {
        $user1 = User::create(['email' => 'user1@test.com']);
        $user2 = User::create(['email' => 'user2@test.com']);

        setPermissionsTeamId(1);
        $user1->assignRole($this->testUserRole);

        setPermissionsTeamId(2);
        $user2->assignRole($this->testUserRole);

        setPermissionsTeamId(1);
        $this->testUserRole->syncModels([]);

        $this->assertFalse($user1->fresh()->hasRole($this->testUserRole));

        setPermissionsTeamId(2);
        $this->assertTrue($user2->fresh()->hasRole($this->testUserRole));
    }

    public function testRawIdsWithExplicitModelClassHonorCurrentTeam(): void
    {
        $user = User::create(['email' => 'user1@test.com']);

        setPermissionsTeamId(2);
        $this->testUserRole->assignToModels($user->getKey(), User::class);

        setPermissionsTeamId(1);
        $this->testUserRole->assignToModels($user->getKey(), User::class);
        $this->testUserRole->removeFromModels($user->getKey(), User::class);

        $this->assertSame(1, $this->roleAssignmentsFor($user));
        $this->assertFalse($user->fresh()->hasRole($this->testUserRole));

        setPermissionsTeamId(2);
        $this->assertTrue($user->fresh()->hasRole($this->testUserRole));
    }

    public function testReverseModelMutationsRequireASelectedTeam(): void
    {
        setPermissionsTeamId(null);

        foreach (['assignToModels', 'removeFromModels', 'syncModels'] as $method) {
            try {
                $this->testUserRole->{$method}([]);
                $this->fail('Expected the teamless reverse mutation to be rejected.');
            } catch (TeamNotSelected $exception) {
                $this->assertStringContainsString('current team', $exception->getMessage());
            }
        }
    }

    /**
     * Check whether a user has a role in the given team.
     */
    private function hasRoleInTeam(User $user, Role $role, int $teamId): bool
    {
        setPermissionsTeamId($teamId);

        return $user->fresh()->hasRole($role);
    }

    /**
     * Count the user's assignments of the test role across all teams.
     */
    private function roleAssignmentsFor(User $user): int
    {
        return DB::table(Config::modelHasRolesTable())
            ->where(app(PermissionRegistrar::class)->pivotRole, $this->testUserRole->getKey())
            ->where(Config::morphKey(), $user->getKey())
            ->count();
    }
}
