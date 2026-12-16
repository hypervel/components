<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Permission\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $tableNames = config()->nullableArray('permission.table_names', null);

        throw_if($tableNames === null || $tableNames === [], 'Error: config/permission.php not loaded. Run [php artisan config:clear] and try again.');

        $teams = config()->boolean('permission.teams');
        $columnNames = config()->array('permission.column_names');
        $pivotRole = $columnNames['role_pivot_key'] ?? PermissionRegistrar::DEFAULT_ROLE_PIVOT_KEY;
        $pivotPermission = $columnNames['permission_pivot_key'] ?? PermissionRegistrar::DEFAULT_PERMISSION_PIVOT_KEY;
        $teamForeignKey = array_key_exists('team_foreign_key', $columnNames)
            ? $columnNames['team_foreign_key']
            : PermissionRegistrar::DEFAULT_TEAM_FOREIGN_KEY;
        $modelMorphKey = $columnNames['model_morph_key'];

        throw_if($teams && $teamForeignKey === '', 'Error: team_foreign_key on config/permission.php not loaded. Run [php artisan config:clear] and try again.');

        $usesTenancy = Container::getInstance()->bound(TenancyManager::class);

        Schema::create($tableNames['permissions'], static function (Blueprint $table) use ($usesTenancy): void {
            if ($usesTenancy) {
                $table->uuid('id')->primary();
                $table->tenantUuid(indexed: false);
                $table->tenantUnique('id', Schema::qualifyIndexName('permissions_tenant_id_uq'));
            } else {
                $table->id();
            }

            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            if ($usesTenancy) {
                $table->tenantUnique(['name', 'guard_name'], Schema::qualifyIndexName('permissions_tenant_name_guard_uq'));
            } else {
                $table->unique(['name', 'guard_name']);
            }
        });

        Schema::create($tableNames['roles'], static function (Blueprint $table) use ($usesTenancy, $teams, $teamForeignKey): void {
            if ($usesTenancy) {
                $table->uuid('id')->primary();
                $table->tenantUuid(indexed: false);
                $table->tenantUnique('id', Schema::qualifyIndexName('roles_tenant_id_uq'));
            } else {
                $table->id();
            }

            if ($teams) {
                $table->unsignedBigInteger($teamForeignKey)->nullable();

                if (! $usesTenancy) {
                    $table->index($teamForeignKey, 'roles_team_foreign_key_index');
                }
            }

            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            if ($usesTenancy) {
                $table->tenantUnique(
                    $teams ? [$teamForeignKey, 'name', 'guard_name'] : ['name', 'guard_name'],
                    Schema::qualifyIndexName($teams ? 'roles_tenant_team_name_guard_uq' : 'roles_tenant_name_guard_uq'),
                );
            } elseif ($teams) {
                $table->unique([$teamForeignKey, 'name', 'guard_name']);
            } else {
                $table->unique(['name', 'guard_name']);
            }
        });

        Schema::create($tableNames['model_has_permissions'], static function (Blueprint $table) use ($usesTenancy, $tableNames, $modelMorphKey, $pivotPermission, $teams, $teamForeignKey): void {
            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
                $table->uuid($pivotPermission);
            } else {
                $table->unsignedBigInteger($pivotPermission);
            }

            $table->string('model_type');

            if ($usesTenancy) {
                $table->morphKey($modelMorphKey);
            } else {
                $table->unsignedBigInteger($modelMorphKey);
            }

            $table->boolean('is_denied')->default(false);

            if ($usesTenancy) {
                $table->index([$modelMorphKey, 'model_type', 'tenant_id'], Schema::qualifyIndexName('model_has_permissions_subject_idx'));
                $table->sameTenantForeign(
                    $tableNames['permissions'],
                    $pivotPermission,
                    name: Schema::qualifyIndexName('model_has_permissions_tenant_fk'),
                )->cascadeOnDelete();
            } else {
                $table->index([$modelMorphKey, 'model_type'], 'model_has_permissions_model_id_model_type_index');
                $table->foreign($pivotPermission)
                    ->references('id')
                    ->on($tableNames['permissions'])
                    ->cascadeOnDelete();
            }

            if ($teams) {
                $table->unsignedBigInteger($teamForeignKey);

                if ($usesTenancy) {
                    $table->index(['tenant_id', $pivotPermission], Schema::qualifyIndexName('model_has_permissions_tenant_idx'));
                    $table->primary(['tenant_id', $teamForeignKey, $pivotPermission, $modelMorphKey, 'model_type'], 'model_has_permissions_permission_model_type_primary');
                } else {
                    $table->index($teamForeignKey, 'model_has_permissions_team_foreign_key_index');
                    $table->primary([$teamForeignKey, $pivotPermission, $modelMorphKey, 'model_type'], 'model_has_permissions_permission_model_type_primary');
                }
            } elseif ($usesTenancy) {
                $table->primary(['tenant_id', $pivotPermission, $modelMorphKey, 'model_type'], 'model_has_permissions_permission_model_type_primary');
            } else {
                $table->primary([$pivotPermission, $modelMorphKey, 'model_type'], 'model_has_permissions_permission_model_type_primary');
            }
        });

        Schema::create($tableNames['model_has_roles'], static function (Blueprint $table) use ($usesTenancy, $tableNames, $modelMorphKey, $pivotRole, $teams, $teamForeignKey): void {
            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
                $table->uuid($pivotRole);
            } else {
                $table->unsignedBigInteger($pivotRole);
            }

            $table->string('model_type');

            if ($usesTenancy) {
                $table->morphKey($modelMorphKey);
                $table->index([$modelMorphKey, 'model_type', 'tenant_id'], Schema::qualifyIndexName('model_has_roles_subject_idx'));
                $table->sameTenantForeign(
                    $tableNames['roles'],
                    $pivotRole,
                    name: Schema::qualifyIndexName('model_has_roles_tenant_fk'),
                )->cascadeOnDelete();
            } else {
                $table->unsignedBigInteger($modelMorphKey);
                $table->index([$modelMorphKey, 'model_type'], 'model_has_roles_model_id_model_type_index');
                $table->foreign($pivotRole)
                    ->references('id')
                    ->on($tableNames['roles'])
                    ->cascadeOnDelete();
            }

            if ($teams) {
                $table->unsignedBigInteger($teamForeignKey);

                if ($usesTenancy) {
                    $table->index(['tenant_id', $pivotRole], Schema::qualifyIndexName('model_has_roles_tenant_idx'));
                    $table->primary(['tenant_id', $teamForeignKey, $pivotRole, $modelMorphKey, 'model_type'], 'model_has_roles_role_model_type_primary');
                } else {
                    $table->index($teamForeignKey, 'model_has_roles_team_foreign_key_index');
                    $table->primary([$teamForeignKey, $pivotRole, $modelMorphKey, 'model_type'], 'model_has_roles_role_model_type_primary');
                }
            } elseif ($usesTenancy) {
                $table->primary(['tenant_id', $pivotRole, $modelMorphKey, 'model_type'], 'model_has_roles_role_model_type_primary');
            } else {
                $table->primary([$pivotRole, $modelMorphKey, 'model_type'], 'model_has_roles_role_model_type_primary');
            }
        });

        Schema::create($tableNames['role_has_permissions'], static function (Blueprint $table) use ($usesTenancy, $tableNames, $pivotRole, $pivotPermission): void {
            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
                $table->uuid($pivotPermission);
                $table->uuid($pivotRole);
            } else {
                $table->unsignedBigInteger($pivotPermission);
                $table->unsignedBigInteger($pivotRole);
            }

            $table->boolean('is_denied')->default(false);

            if ($usesTenancy) {
                $table->sameTenantForeign(
                    $tableNames['permissions'],
                    $pivotPermission,
                    name: Schema::qualifyIndexName('role_has_permissions_perm_fk'),
                )->cascadeOnDelete();
                $table->sameTenantForeign(
                    $tableNames['roles'],
                    $pivotRole,
                    name: Schema::qualifyIndexName('role_has_permissions_role_fk'),
                )->cascadeOnDelete();
                $table->index(['tenant_id', $pivotRole], Schema::qualifyIndexName('role_has_permissions_role_idx'));
                $table->primary(['tenant_id', $pivotPermission, $pivotRole], 'role_has_permissions_permission_id_role_id_primary');
            } else {
                $table->foreign($pivotPermission)
                    ->references('id')
                    ->on($tableNames['permissions'])
                    ->cascadeOnDelete();
                $table->foreign($pivotRole)
                    ->references('id')
                    ->on($tableNames['roles'])
                    ->cascadeOnDelete();
                $table->primary([$pivotPermission, $pivotRole], 'role_has_permissions_permission_id_role_id_primary');
            }
        });

        if ($usesTenancy) {
            app(TenancyIntegration::class)->evictAllTenantCaches(Schema::getConnection());

            return;
        }

        $cacheStore = config()->string('permission.cache.store', 'default');
        $cache = app('cache')->store($cacheStore !== 'default' ? $cacheStore : null);

        $cache->forget(config()->string('permission.cache.keys.roles', PermissionRegistrar::ROLE_CATALOG_CACHE_KEY));

        // A new assignment token stops models whose keys are reused from reading the old tables' cached assignments.
        $cache->forget(config()->string('permission.cache.keys.model_token', PermissionRegistrar::MODEL_CACHE_TOKEN_KEY));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tableNames = config()->nullableArray('permission.table_names', null);

        throw_if($tableNames === null || $tableNames === [], 'Error: config/permission.php not found and defaults could not be merged. Please publish the package configuration before proceeding, or drop the tables manually.');

        Schema::dropIfExists($tableNames['role_has_permissions']);
        Schema::dropIfExists($tableNames['model_has_roles']);
        Schema::dropIfExists($tableNames['model_has_permissions']);
        Schema::dropIfExists($tableNames['roles']);
        Schema::dropIfExists($tableNames['permissions']);
    }
};
