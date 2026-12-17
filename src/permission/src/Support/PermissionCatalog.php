<?php

declare(strict_types=1);

namespace Hypervel\Permission\Support;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Pivot;

/**
 * The roles and permissions read from the cache for the current request or job.
 *
 * @internal
 */
final class PermissionCatalog
{
    public readonly PermissionCatalogModels $roles;

    public readonly PermissionCatalogModels $permissions;

    public readonly bool $hasDeniedRolePermissions;

    /**
     * The pivot each role-permission pivot is cloned from.
     */
    public ?Pivot $pivotPrototype = null;

    /**
     * The role each permission's copy of that role is cloned from, by position.
     *
     * @var array<int, Model>
     */
    public array $pivotRoles = [];

    /**
     * The positions of each role's permissions by role key, built when first asked for.
     *
     * @var null|array<array-key, list<int>>
     */
    public ?array $rolePermissions = null;

    /**
     * Create a permission catalog.
     *
     * @param array{permissions: array<int, array<string, mixed>>, roles: array<int, array<string, mixed>>, hasDeniedRolePermissions: bool} $payload
     */
    public function __construct(
        array $payload,
        public readonly PermissionRelationContext $context,
        public readonly ?string $defaultConnection,
    ) {
        $this->roles = new PermissionCatalogModels($payload['roles']);
        $this->permissions = new PermissionCatalogModels($payload['permissions']);
        $this->hasDeniedRolePermissions = (bool) $payload['hasDeniedRolePermissions'];
    }
}
