<?php

declare(strict_types=1);

namespace Hypervel\Permission\Contracts;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Permission\Exceptions\PermissionDoesNotExist;
use Hypervel\Permission\Models\Permission as PermissionModel;
use UnitEnum;

/**
 * @property int|string $id
 * @property string $name
 * @property null|string $guard_name
 *
 * @mixin PermissionModel
 *
 * @phpstan-require-extends Model
 */
interface Permission
{
    /**
     * Get the roles that have this permission.
     *
     * @return BelongsToMany<covariant Model&Role, covariant Model&self, *, *>
     */
    public function roles(): BelongsToMany;

    /**
     * Find a permission by its name.
     *
     * @return Model&self
     *
     * @throws PermissionDoesNotExist
     */
    public static function findByName(UnitEnum|string $name, ?string $guardName): self;

    /**
     * Find a permission by its id.
     *
     * @return Model&self
     *
     * @throws PermissionDoesNotExist
     */
    public static function findById(int|string $id, ?string $guardName): self;

    /**
     * Find or Create a permission by its name and guard name.
     *
     * @return Model&self
     */
    public static function findOrCreate(UnitEnum|string $name, ?string $guardName): self;
}
