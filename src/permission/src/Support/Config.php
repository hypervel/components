<?php

declare(strict_types=1);

namespace Hypervel\Permission\Support;

use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Contracts\Permission;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Contracts\Wildcard;
use Hypervel\Permission\Exceptions\TeamModelNotConfigured;
use Hypervel\Permission\Exceptions\TeamsNotEnabled;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\WildcardPermission;

class Config
{
    // Eloquent derives the morph-type column from the relation name.
    public const string MORPH_NAME = 'model';

    public const string MORPH_TYPE = self::MORPH_NAME . '_type';

    /**
     * Get the config repository.
     */
    protected static function repository(): Repository
    {
        return Container::getInstance()->make('config');
    }

    /**
     * Get the permission registrar.
     */
    protected static function registrar(): PermissionRegistrar
    {
        return Container::getInstance()->make(PermissionRegistrar::class);
    }

    /**
     * Determine if teams are enabled.
     */
    public static function teamsEnabled(): bool
    {
        return self::registrar()->teams;
    }

    /**
     * Ensure teams are enabled.
     */
    public static function ensureTeamsEnabled(): void
    {
        if (! self::teamsEnabled()) {
            throw TeamsNotEnabled::create();
        }
    }

    /**
     * Get the team model class.
     *
     * @return class-string<Model>
     */
    public static function teamModel(): string
    {
        self::ensureTeamsEnabled();

        $teamModel = self::registrar()->getTeamClass();

        if (! $teamModel) {
            throw TeamModelNotConfigured::create();
        }

        return $teamModel;
    }

    /**
     * Get the model_has_roles table name.
     */
    public static function modelHasRolesTable(): string
    {
        return self::repository()->string('permission.table_names.model_has_roles');
    }

    /**
     * Get the model_has_permissions table name.
     */
    public static function modelHasPermissionsTable(): string
    {
        return self::repository()->string('permission.table_names.model_has_permissions');
    }

    /**
     * Get the role_has_permissions table name.
     */
    public static function roleHasPermissionsTable(): string
    {
        return self::repository()->string('permission.table_names.role_has_permissions');
    }

    /**
     * Get the roles table name.
     */
    public static function rolesTable(): string
    {
        return self::repository()->string('permission.table_names.roles');
    }

    /**
     * Get the permissions table name.
     */
    public static function permissionsTable(): string
    {
        return self::repository()->string('permission.table_names.permissions');
    }

    /**
     * Get the model morph key column.
     */
    public static function morphKey(): string
    {
        return self::repository()->string('permission.column_names.model_morph_key');
    }

    /**
     * Get the team foreign key column.
     */
    public static function teamForeignKey(): string
    {
        return self::registrar()->teamsKey;
    }

    /**
     * Get the default model class for raw permission assignments.
     *
     * @return null|class-string<Model>
     */
    public static function defaultModel(): ?string
    {
        // @phpstan-ignore return.type (the configured value is a class name)
        return self::repository()->nullableString('permission.models.default_model', null);
    }

    /**
     * Get the default auth guard name.
     */
    public static function defaultGuard(): string
    {
        return Container::getInstance()->make(AuthFactory::class)->getDefaultDriver();
    }

    /**
     * Get the role model class.
     *
     * @return class-string<Model&Role>
     */
    public static function roleModel(): string
    {
        return self::registrar()->getRoleClass();
    }

    /**
     * Get the permission model class.
     *
     * @return class-string<Model&Permission>
     */
    public static function permissionModel(): string
    {
        return self::registrar()->getPermissionClass();
    }

    /**
     * Determine if permission events are enabled.
     */
    public static function eventsEnabled(): bool
    {
        return self::repository()->boolean('permission.events_enabled');
    }

    /**
     * Determine if Passport client credentials should be checked.
     */
    public static function usePassportClientCredentials(): bool
    {
        return self::repository()->boolean('permission.use_passport_client_credentials');
    }

    /**
     * Determine if role names should be shown in exceptions.
     */
    public static function displayRoleInException(): bool
    {
        return self::repository()->boolean('permission.display_role_in_exception');
    }

    /**
     * Determine if permission names should be shown in exceptions.
     */
    public static function displayPermissionInException(): bool
    {
        return self::repository()->boolean('permission.display_permission_in_exception');
    }

    /**
     * Determine if wildcard permissions are enabled.
     */
    public static function wildcardPermissionsEnabled(): bool
    {
        return self::repository()->boolean('permission.enable_wildcard_permission');
    }

    /**
     * Get the wildcard permission class.
     *
     * @return class-string<Wildcard>
     */
    public static function wildcardPermissionClass(): string
    {
        // @phpstan-ignore return.type (the configured value is a class name)
        return self::repository()->string('permission.wildcard_permission', WildcardPermission::class);
    }
}
