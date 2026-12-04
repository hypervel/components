<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\Schema;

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

        Schema::create($tableNames['permissions'], static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->tenantUnique('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            $table->tenantUnique(['name', 'guard_name']);
        });

        Schema::create($tableNames['roles'], static function (Blueprint $table) use ($teams, $teamForeignKey): void {
            $table->id();
            $table->tenantUuid();
            $table->tenantUnique('id');

            if ($teams) {
                $table->string($teamForeignKey)->nullable();
                $table->index($teamForeignKey, 'roles_team_foreign_key_index');
            }

            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            if ($teams) {
                $table->tenantUnique([$teamForeignKey, 'name', 'guard_name']);
            } else {
                $table->tenantUnique(['name', 'guard_name']);
            }
        });

        Schema::create($tableNames['model_has_permissions'], static function (Blueprint $table) use ($tableNames, $modelMorphKey, $pivotPermission, $teams, $teamForeignKey): void {
            $table->tenantUuid();
            $table->unsignedBigInteger($pivotPermission);
            $table->string('model_type');
            $table->uuid($modelMorphKey);
            $table->boolean('is_denied')->default(false);
            $table->index([$modelMorphKey, 'model_type'], 'model_has_permissions_model_id_model_type_index');

            $table->sameTenantForeign($tableNames['permissions'], $pivotPermission)
                ->cascadeOnDelete();

            if ($teams) {
                $table->string($teamForeignKey);
                $table->index($teamForeignKey, 'model_has_permissions_team_foreign_key_index');

                $table->primary(['tenant_id', $teamForeignKey, $pivotPermission, $modelMorphKey, 'model_type'], 'model_has_permissions_permission_model_type_primary');
            } else {
                $table->primary(['tenant_id', $pivotPermission, $modelMorphKey, 'model_type'], 'model_has_permissions_permission_model_type_primary');
            }
        });

        Schema::create($tableNames['model_has_roles'], static function (Blueprint $table) use ($tableNames, $modelMorphKey, $pivotRole, $teams, $teamForeignKey): void {
            $table->tenantUuid();
            $table->unsignedBigInteger($pivotRole);
            $table->string('model_type');
            $table->uuid($modelMorphKey);
            $table->index([$modelMorphKey, 'model_type'], 'model_has_roles_model_id_model_type_index');

            $table->sameTenantForeign($tableNames['roles'], $pivotRole)
                ->cascadeOnDelete();

            if ($teams) {
                $table->string($teamForeignKey);
                $table->index($teamForeignKey, 'model_has_roles_team_foreign_key_index');

                $table->primary(['tenant_id', $teamForeignKey, $pivotRole, $modelMorphKey, 'model_type'], 'model_has_roles_role_model_type_primary');
            } else {
                $table->primary(['tenant_id', $pivotRole, $modelMorphKey, 'model_type'], 'model_has_roles_role_model_type_primary');
            }
        });

        Schema::create($tableNames['role_has_permissions'], static function (Blueprint $table) use ($tableNames, $pivotRole, $pivotPermission): void {
            $table->tenantUuid();
            $table->unsignedBigInteger($pivotPermission);
            $table->unsignedBigInteger($pivotRole);
            $table->boolean('is_denied')->default(false);

            $table->sameTenantForeign($tableNames['permissions'], $pivotPermission)
                ->cascadeOnDelete();

            $table->sameTenantForeign($tableNames['roles'], $pivotRole)
                ->cascadeOnDelete();

            $table->primary(['tenant_id', $pivotPermission, $pivotRole], 'role_has_permissions_permission_id_role_id_primary');
        });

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
