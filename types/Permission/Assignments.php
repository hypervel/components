<?php

declare(strict_types=1);

namespace Hypervel\Types\Permission;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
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
