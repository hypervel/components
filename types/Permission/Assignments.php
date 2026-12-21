<?php

declare(strict_types=1);

namespace Hypervel\Types\Permission;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Permission\Contracts\Permission as PermissionContract;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\Traits\HasPermissions;
use Hypervel\Permission\Traits\HasRoles;

function test(User $user): void
{
    Role::findByName('writer')->givePermissionTo('edit articles');
    Permission::findOrCreate('edit articles')->assignRole('writer');
    $user->roles()->first()?->givePermissionTo('publish articles');
    $user->getAllPermissions()->first()?->assignRole('editor');
    $user->syncPermissions(collect(['edit articles', null]));
    $user->assignRole(['writer', null]);
}

class User extends Model
{
    use HasRoles;
}

class RoleGrant extends Pivot
{
}

class CustomRole extends Role
{
    /**
     * Get the permissions assigned to this role.
     *
     * @return BelongsToMany<Model&PermissionContract, $this, RoleGrant>
     */
    public function permissions(): BelongsToMany
    {
        return parent::permissions()->using(RoleGrant::class);
    }
}

class UserGrant extends MorphPivot
{
}

class UserWithCustomPivot extends Model
{
    use HasPermissions {
        permissions as protected traitPermissions;
    }

    /**
     * Get the user's direct permissions.
     *
     * @return BelongsToMany<Model&PermissionContract, $this, UserGrant>
     */
    public function permissions(): BelongsToMany
    {
        return $this->traitPermissions()->using(UserGrant::class);
    }
}
