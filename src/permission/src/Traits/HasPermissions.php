<?php

declare(strict_types=1);

namespace Hypervel\Permission\Traits;

use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Permission\Contracts\Permission;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Contracts\Wildcard;
use Hypervel\Permission\Events\PermissionAttachedEvent;
use Hypervel\Permission\Events\PermissionDetachedEvent;
use Hypervel\Permission\Exceptions\GuardDoesNotMatch;
use Hypervel\Permission\Exceptions\PermissionDoesNotExist;
use Hypervel\Permission\Exceptions\PermissionPartitionViolation;
use Hypervel\Permission\Exceptions\WildcardPermissionInvalidArgument;
use Hypervel\Permission\Exceptions\WildcardPermissionNotImplementsContract;
use Hypervel\Permission\Guard;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Relations\PartitionedBelongsToMany;
use Hypervel\Permission\Relations\PartitionedMorphToMany;
use Hypervel\Permission\Support\Config;
use Hypervel\Permission\Support\PermissionPartition;
use Hypervel\Permission\Support\PermissionRelationContext;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use stdClass;
use UnitEnum;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_string;
use function is_subclass_of;
use function method_exists;

/**
 * @phpstan-type PermissionValue int|(Model&Permission)|string|UnitEnum
 * @phpstan-type PermissionSelection PermissionValue|array<array-key, PermissionValue>|Collection<array-key, PermissionValue>
 * @phpstan-type PermissionInput PermissionValue|array<array-key, PermissionInput>|Collection<array-key, PermissionInput>
 * @phpstan-type PermissionAssignment null|PermissionValue|array<array-key, PermissionAssignment>|Collection<array-key, PermissionAssignment>
 */
trait HasPermissions
{
    use BuildsPermissionRelations;

    /** @var null|class-string<Model&Permission> */
    private ?string $permissionClass = null;

    private ?string $wildcardClass = null;

    /**
     * @var array<string, array{context: PermissionRelationContext, pivotClass: class-string<Pivot>, permissions: array<string, array{id: int|string, is_denied: bool}>}>
     */
    private array $queuedPermissionAssignments = [];

    /**
     * Get the permission registrar.
     */
    protected function permissionRegistrar(): PermissionRegistrar
    {
        return Container::getInstance()->make(PermissionRegistrar::class);
    }

    /**
     * Get the event dispatcher.
     */
    protected function eventDispatcher(): Dispatcher
    {
        return Container::getInstance()->make(Dispatcher::class);
    }

    /**
     * Boot permission cleanup and queued assignment handling.
     */
    public static function bootHasPermissions(): void
    {
        static::deleting(function (Model $model): void {
            if (! static::shouldDeletePermissionAssignments($model)) {
                return;
            }

            if ($model instanceof Permission || $model instanceof Role) {
                static::permissionRecordDeletionPartition(
                    $model,
                    Container::getInstance()->make(PermissionRegistrar::class),
                );
            }
        });

        static::deleted(function (Model $model): void {
            if (! static::shouldDeletePermissionAssignments($model)) {
                return;
            }

            if ($model instanceof Permission) {
                return;
            }

            $registrar = Container::getInstance()->make(PermissionRegistrar::class);
            $modelKey = $model->getKey();

            if ($model instanceof Role) {
                $partition = static::permissionRecordDeletionPartition($model, $registrar);

                $registrar->runPermissionStorageMutationAfterSubjectCommit(
                    $model->getConnection(),
                    static fn () => $registrar->getPermissionConnection()->transaction(
                        static fn () => static::deletePermissionRecordAssignments(
                            $modelKey,
                            Config::modelHasRolesTable(),
                            $registrar->pivotRole,
                            $partition,
                        ),
                    ),
                );

                return;
            }

            $morphType = $model->getMorphClass();

            $registrar->runPermissionStorageMutationAfterSubjectCommit(
                $model->getConnection(),
                static function () use ($modelKey, $morphType, $registrar): void {
                    $registrar->getPermissionConnection()->transaction(
                        static function () use ($modelKey, $morphType, $registrar): void {
                            $contexts = static::deleteSubjectAssignments(
                                $morphType,
                                $modelKey,
                                Config::modelHasPermissionsTable(),
                            );

                            if ($contexts === null) {
                                $registrar->invalidateModelPermissionCacheForIdentityAfterMutation(
                                    $morphType,
                                    (string) $modelKey,
                                    null,
                                    null,
                                );

                                return;
                            }

                            foreach ($contexts as $context) {
                                $registrar->invalidateModelPermissionCacheForIdentityAfterMutation(
                                    $morphType,
                                    (string) $modelKey,
                                    $context->partition,
                                    $context->team,
                                );
                            }
                        },
                    );
                },
            );

            $registrar->forgetLoadedRelationProvenance($model, 'permissions');
        });

        static::saved(static function (self $model): void {
            if (! $model->hasQueuedPermissionAssignments()) {
                return;
            }

            $model->permissionRegistrar()->runPermissionStorageMutationAfterSubjectCommit(
                $model->getConnection(),
                static fn () => $model->flushQueuedPermissionAssignments(),
            );
        });
    }

    /**
     * Delete the model and its permission assignments atomically.
     */
    public function delete(): int|bool|null
    {
        if (! $this->exists || ! static::shouldDeletePermissionAssignments($this)) {
            return parent::delete();
        }

        return $this->getConnectionForWrite()->transaction(
            fn (): int|bool|null => parent::delete(),
        );
    }

    /**
     * Determine whether deleting the model removes permission assignments.
     */
    protected static function shouldDeletePermissionAssignments(Model $model): bool
    {
        return ! method_exists($model, 'isForceDeleting') || $model->isForceDeleting();
    }

    /**
     * Delete one kind of assignment for a hard-deleted subject.
     *
     * @return null|array<int, PermissionRelationContext>
     */
    protected static function deleteSubjectAssignments(
        string $morphType,
        mixed $modelKey,
        string $table,
    ): ?array {
        $registrar = Container::getInstance()->make(PermissionRegistrar::class);
        $connection = $registrar->getPermissionConnection();
        $morphKey = Config::morphKey();
        $partitionColumn = PermissionRegistrar::partitionColumn();

        if ($partitionColumn === null && ! $registrar->teams) {
            $connection->table($table)
                ->where($morphKey, $modelKey)
                ->where(Config::MORPH_TYPE, $morphType)
                ->delete();

            return null;
        }

        $columns = [];

        if ($partitionColumn !== null) {
            $columns[] = $partitionColumn;
        }

        if ($registrar->teams) {
            $columns[] = $registrar->teamsKey;
        }

        $scopes = $connection->table($table)
            ->select($columns)
            ->where($morphKey, $modelKey)
            ->where(Config::MORPH_TYPE, $morphType)
            ->distinct()
            ->get();
        $contexts = [];

        foreach ($scopes as $scope) {
            $contexts[] = new PermissionRelationContext(
                $partitionColumn === null ? null : new PermissionPartition($partitionColumn, $scope->{$partitionColumn}),
                $registrar->teams,
                $registrar->teams ? $scope->{$registrar->teamsKey} : null,
            );
        }

        $connection->table($table)
            ->where($morphKey, $modelKey)
            ->where(Config::MORPH_TYPE, $morphType)
            ->delete();

        return $contexts;
    }

    /**
     * Delete assignment pivots owned by a Role or Permission record.
     */
    protected static function deletePermissionRecordAssignments(
        mixed $modelKey,
        string $modelAssignmentsTable,
        string $pivotKey,
        ?PermissionPartition $partition,
    ): void {
        $registrar = Container::getInstance()->make(PermissionRegistrar::class);
        $connection = $registrar->getPermissionConnection();
        $modelAssignments = $connection
            ->table($modelAssignmentsTable)
            ->where($pivotKey, $modelKey);
        $rolePermissions = $connection
            ->table(Config::roleHasPermissionsTable())
            ->where($pivotKey, $modelKey);

        if ($partition) {
            $modelAssignments->where($partition->column, $partition->value);
            $rolePermissions->where($partition->column, $partition->value);
        }

        $modelAssignments->delete();
        $rolePermissions->delete();
    }

    /**
     * Resolve and validate a permission record's deletion partition.
     */
    protected static function permissionRecordDeletionPartition(
        Model $model,
        PermissionRegistrar $registrar,
    ): ?PermissionPartition {
        $partition = PermissionRegistrar::partitioningEnabled()
            ? $registrar->partitionFromRecord($model)
            : null;

        if (! $partition) {
            return null;
        }

        /** @var PermissionPartition $current */
        $current = $registrar->resolvePartition();

        if ($current->column !== $partition->column
            || ! $current->matches($partition->value)) {
            throw PermissionPartitionViolation::forModel(
                $model,
                $current,
                $partition->value,
            );
        }

        return $partition;
    }

    /**
     * Get the permission model class.
     *
     * @return class-string<Model&Permission>
     */
    public function getPermissionClass(): string
    {
        if (! $this->permissionClass) {
            $this->permissionClass = $this->permissionRegistrar()->getPermissionClass();
        }

        return $this->permissionClass;
    }

    /**
     * Get the wildcard permission class.
     */
    public function getWildcardClass(): string
    {
        if (! is_null($this->wildcardClass)) {
            return $this->wildcardClass;
        }

        $this->wildcardClass = '';

        if (Config::wildcardPermissionsEnabled()) {
            $this->wildcardClass = Config::wildcardPermissionClass();

            if (! is_subclass_of($this->wildcardClass, Wildcard::class)) {
                throw WildcardPermissionNotImplementsContract::create();
            }
        }

        return $this->wildcardClass;
    }

    /**
     * A model may have multiple direct permissions.
     *
     * @return BelongsToMany<Model&Permission, $this, *>
     */
    public function permissions(): BelongsToMany
    {
        return $this->permissionAssignmentRelation();
    }

    /**
     * Build the direct permission assignment relation for a captured context.
     *
     * @return BelongsToMany<Model&Permission, $this, *>
     */
    protected function permissionAssignmentRelation(
        ?PermissionRelationContext $context = null,
    ): BelongsToMany {
        $registrar = $this->permissionRegistrar();
        $teamScoped = $registrar->teams && ! $this instanceof Role;

        return $this->permissionMorphToMany(
            Config::permissionModel(),
            Config::modelHasPermissionsTable(),
            Config::morphKey(),
            $registrar->pivotPermission,
            'permissions',
            teamScoped: $teamScoped,
            context: $context,
        )->withPivot('is_denied');
    }

    /**
     * Get the immutable context captured by a permission assignment relation.
     *
     * @param BelongsToMany<*, *, *, *> $relation
     */
    protected function permissionRelationContext(BelongsToMany $relation): PermissionRelationContext
    {
        /** @var PartitionedBelongsToMany<*, *>|PartitionedMorphToMany<*, *> $relation */
        return $relation->getPermissionRelationContext();
    }

    /**
     * Forget an assignment relation loaded for an earlier context.
     */
    protected function forgetStalePermissionRelation(PermissionRegistrar $registrar, string $relation): void
    {
        if ($this->relationLoaded($relation)
            && ! $registrar->loadedRelationIsCurrent($this, $relation)) {
            $this->unsetRelation($relation);
        }
    }

    /**
     * Get cached direct permission assignments for this model.
     *
     * @return Collection<int, Model&Permission>
     */
    protected function getCachedDirectPermissions(): Collection
    {
        $model = $this;
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);

        $this->forgetStalePermissionRelation($registrar, 'permissions');

        if ($this instanceof Role || $this instanceof Permission || ! $model->exists || $this->relationLoaded('permissions')) {
            return $this->relationCollection($this, 'permissions');
        }

        // @phpstan-ignore argument.type (the registrar returns models of the validated permission class)
        return $registrar->rememberModelDirectPermissions($model, function () use ($context, $model, $registrar): Collection {
            $permissionKey = Guard::getModelKeyName($this->getPermissionClass());
            $assignments = $registrar->rememberModelPermissionAssignments(
                $model,
                fn (): array => $this->permissionAssignmentRelation($context)
                    ->get()
                    ->map(fn (Model $permission): array => [
                        $permissionKey => $permission->getKey(),
                        'is_denied' => $this->pivotIsDenied($permission),
                    ])
                    ->values()
                    ->all(),
            );

            if ($assignments === [] && $this->getPermissionClass() === $registrar->getPermissionClass()) {
                return new Collection;
            }

            $permissions = $registrar->getPermissions(
                [$permissionKey => array_column($assignments, $permissionKey)],
                false,
                $this->getPermissionClass(),
            )->keyBy(fn (Model $permission): string => (string) $permission->getKey());

            // Each pivot is cloned from this one. None points back at its permission, so the memoized
            // collection holds no reference cycles and is freed without the garbage collector.
            $pivotInstance = MorphPivot::fromRawAttributes($model, [], Config::modelHasPermissionsTable(), true)
                ->setPivotKeys(Config::morphKey(), $registrar->pivotPermission)
                ->setMorphType(Config::MORPH_TYPE)
                ->setMorphClass($model->getMorphClass());
            $pivotAttributes = [
                $registrar->pivotPermission => null,
                Config::morphKey() => $model->getKey(),
                Config::MORPH_TYPE => $model->getMorphClass(),
                'is_denied' => false,
            ];
            $pivotConstraints = [];

            if ($registrar->teams) {
                $pivotAttributes[$registrar->teamsKey] = $context->team;
            }

            if ($context->partition) {
                $pivotAttributes[$context->partition->column] = $context->partition->value;
                $pivotConstraints[] = ['where', [$context->partition->column, '=', $context->partition->value]];
            }

            if ($context->teamScoped) {
                $pivotConstraints[] = $context->team === null
                    ? ['whereNull', [$registrar->teamsKey]]
                    : ['where', [$registrar->teamsKey, '=', $context->team]];
            }

            if ($pivotConstraints !== []) {
                $pivotInstance->setPivotConstraints([$pivotConstraints]);
            }

            return Collection::make($assignments)
                ->map(function (array $assignment) use ($permissions, $permissionKey, $pivotAttributes, $pivotInstance, $registrar): ?Model {
                    $permission = $permissions->get((string) $assignment[$permissionKey]);

                    // A soft-deleted permission keeps its assignment rows but leaves the catalog.
                    if ($permission === null) {
                        return null;
                    }

                    $pivotAttributes[$registrar->pivotPermission] = $permission->getKey();
                    $pivotAttributes['is_denied'] = (bool) $assignment['is_denied'];

                    $permission = clone $permission;
                    // Like live relation pivots, write through the permission storage connection, not the subject's.
                    $pivot = (clone $pivotInstance)
                        ->setConnection($permission->getConnectionName())
                        ->setRawAttributes($pivotAttributes, true);
                    $permission->setRelation('pivot', $pivot);

                    return $permission;
                })
                ->filter()
                ->values();
        });
    }

    /**
     * Get direct permissions for a model-returning public API.
     *
     * @return Collection<int, Model&Permission>
     */
    protected function directPermissionsForModelResult(): Collection
    {
        if (! $this->exists) {
            return $this->getCachedDirectPermissions();
        }

        $registrar = $this->permissionRegistrar();

        if ($registrar->getAssignmentPivotClass($this, 'permissions') === Pivot::class) {
            return $this->getCachedDirectPermissions();
        }

        return $this->relationCollection($this, 'permissions');
    }

    /**
     * Return allowed direct permissions.
     *
     * @return Collection<int, Model&Permission>
     */
    protected function allowedDirectPermissions(): Collection
    {
        return $this->getCachedDirectPermissions()
            ->reject(fn (Model $permission): bool => $this->pivotIsDenied($permission))
            ->values();
    }

    /**
     * Scope the model query to certain permissions only.
     *
     * @param Builder<static> $query
     * @param PermissionSelection $permissions
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (callers can apply the permission filter directly to a builder)
    public function scopePermission(
        Builder $query,
        array|Collection|int|Permission|string|UnitEnum $permissions,
        bool $without = false,
    ): Builder {
        $permissions = $this->convertToPermissionModels($permissions);
        $permissionIds = array_map(
            fn ($permission) => $this->requireModelKey($permission),
            $permissions,
        );
        $effectivePermission = fn (Builder $query): Builder => $this->whereEffectivePermission(
            $query,
            $permissionIds,
        );

        return $without
            ? $query->whereNot($effectivePermission)
            : $query->where($effectivePermission);
    }

    /**
     * Add an effective permission predicate for the given permission ids.
     *
     * @param Builder<static> $query
     * @param array<array-key, int|string> $permissionIds
     * @return Builder<static>
     */
    protected function whereEffectivePermission(Builder $query, array $permissionIds): Builder
    {
        if ($permissionIds === []) {
            // No requested permissions means no effective grant; whereNot() turns this into the exact complement.
            $query->whereRaw('1 = 0');

            return $query;
        }

        foreach ($permissionIds as $permissionId) {
            $query->orWhere(
                fn (Builder $query) => $query
                    ->where(fn (Builder $query) => $this->wherePermissionEffect($query, $permissionId, false))
                    ->whereNot(fn (Builder $query) => $this->wherePermissionEffect($query, $permissionId, true))
            );
        }

        return $query;
    }

    /**
     * Add a permission-effect predicate for direct and role-granted permissions.
     *
     * @template TModel of Model
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    protected function wherePermissionEffect(Builder $query, int|string $permissionId, bool $denied): Builder
    {
        $query->whereHas(
            'permissions',
            fn (Builder $query) => $this->whereDirectPermissionEffect($query, $permissionId, $denied),
        );

        if (! $this instanceof Role) {
            $query->orWhereHas(
                'roles.permissions',
                fn (Builder $query) => $this->whereRolePermissionEffect($query, $permissionId, $denied),
            );
        }

        return $query;
    }

    /**
     * Add a direct permission-effect predicate.
     *
     * @template TModel of Model
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    protected function whereDirectPermissionEffect(Builder $query, int|string $permissionId, bool $denied): Builder
    {
        $permissionKey = Guard::getModelKeyName($this->getPermissionClass());
        $pivotTable = $this instanceof Role
            ? Config::roleHasPermissionsTable()
            : Config::modelHasPermissionsTable();

        return $query
            ->where(Config::permissionsTable() . ".{$permissionKey}", $permissionId)
            ->where("{$pivotTable}.is_denied", $denied);
    }

    /**
     * Add a role permission-effect predicate.
     *
     * @template TModel of Model
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    protected function whereRolePermissionEffect(Builder $query, int|string $permissionId, bool $denied): Builder
    {
        $permissionKey = Guard::getModelKeyName($this->getPermissionClass());

        return $query
            ->where(Config::permissionsTable() . ".{$permissionKey}", $permissionId)
            ->where(Config::roleHasPermissionsTable() . '.is_denied', $denied);
    }

    /**
     * Scope the model query to only those without certain permissions,
     * whether indirectly by role or by direct permission.
     *
     * @param Builder<static> $query
     * @param PermissionSelection $permissions
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (callers can exclude permissions directly on a supplied builder)
    public function scopeWithoutPermission(Builder $query, array|Collection|int|Permission|string|UnitEnum $permissions): Builder
    {
        return $this->scopePermission($query, $permissions, true);
    }

    /**
     * Convert the given permissions to permission models.
     *
     * @param PermissionSelection $permissions
     * @return array<array-key, Model&Permission>
     *
     * @throws PermissionDoesNotExist
     */
    protected function convertToPermissionModels(array|Collection|int|Permission|string|UnitEnum $permissions): array
    {
        if ($permissions instanceof Collection) {
            /** @var array<array-key, PermissionValue> $permissions */
            $permissions = $permissions->all();
        }

        $partition = $this->permissionRegistrar()->resolvePartition();

        // @phpstan-ignore return.type (an enum is never a permission model)
        return array_map(function ($permission) use ($partition) {
            if ($permission instanceof Permission) {
                $this->ensurePermissionMatchesPartition($permission, $partition);

                return $permission;
            }

            $permission = enum_value($permission);

            $method = is_int($permission) || PermissionRegistrar::isUid($permission) ? 'findById' : 'findByName';

            $permission = $this->getPermissionClass()::{$method}($permission, $this->getDefaultGuardName());
            $this->ensurePermissionMatchesPartition($permission, $partition);

            return $permission;
        }, Arr::wrap($permissions));
    }

    /**
     * Find a permission.
     *
     * @param int|Permission|string|UnitEnum $permission
     * @return Model&Permission
     *
     * @throws PermissionDoesNotExist
     */
    public function filterPermission(mixed $permission, ?string $guardName = null): Permission
    {
        $permission = enum_value($permission);

        if (is_int($permission) || PermissionRegistrar::isUid($permission)) {
            $permission = $this->getPermissionClass()::findById(
                $permission,
                $guardName ?? $this->getDefaultGuardName()
            );
        }

        if (is_string($permission)) {
            $permission = $this->getPermissionClass()::findByName(
                $permission,
                $guardName ?? $this->getDefaultGuardName()
            );
        }

        if (! $permission instanceof Permission) {
            throw new PermissionDoesNotExist;
        }

        $this->ensurePermissionMatchesPartition(
            $permission,
            $this->permissionRegistrar()->resolvePartition(),
        );

        /** @var Model&Permission $permission */
        return $permission;
    }

    /**
     * Determine if the model may perform the given permission.
     *
     * @param int|Permission|string|UnitEnum $permission
     *
     * @throws PermissionDoesNotExist
     */
    public function hasPermissionTo(mixed $permission, ?string $guardName = null): bool
    {
        if ($this->getWildcardClass()) {
            return $this->hasWildcardPermission($permission, $guardName);
        }

        $permission = $this->filterPermission($permission, $guardName);

        if ($this->hasDeniedPermission($permission)) {
            return false;
        }

        if ($this->hasDeniedPermissionViaRoles($permission)) {
            return false;
        }

        return $this->hasDirectPermission($permission) || $this->hasPermissionViaRole($permission);
    }

    /**
     * Validates a wildcard permission against all permissions of a user.
     *
     * @param int|Permission|string|UnitEnum $permission
     */
    protected function hasWildcardPermission(mixed $permission, ?string $guardName = null): bool
    {
        $guardName = $guardName ?? $this->getDefaultGuardName();

        $permission = enum_value($permission);

        if (is_int($permission) || PermissionRegistrar::isUid($permission)) {
            $permission = $this->getPermissionClass()::findById($permission, $guardName);
        }

        $registrar = $this->permissionRegistrar();

        if ($permission instanceof Permission) {
            $this->ensurePermissionMatchesPartition($permission, $registrar->resolvePartition());
            /** @var Model&Permission $permission */
            $guardName = Guard::getRoleOrPermissionGuard($permission);
            $permission = $this->permissionName($permission);
        }

        if (! is_string($permission)) {
            throw WildcardPermissionInvalidArgument::create();
        }

        $wildcard = Container::getInstance()->make($this->getWildcardClass(), ['record' => $this]);

        // A deny wins over every allow, so a denied pattern blocks the names it matches.
        if ($wildcard->implies($permission, $guardName, $registrar->getDeniedWildcardPermissionIndex($this))) {
            return false;
        }

        return $wildcard->implies($permission, $guardName, $registrar->getWildcardPermissionIndex($this));
    }

    /**
     * An alias to hasPermissionTo(), but avoids throwing an exception.
     *
     * @param int|Permission|string|UnitEnum $permission
     */
    public function checkPermissionTo(mixed $permission, ?string $guardName = null): bool
    {
        try {
            return $this->hasPermissionTo($permission, $guardName);
        } catch (PermissionDoesNotExist $e) {
            return false;
        }
    }

    /**
     * Determine if the model has any of the given permissions.
     *
     * @param PermissionInput ...$permissions
     */
    public function hasAnyPermission(mixed ...$permissions): bool
    {
        $permissions = collect($permissions)->flatten();

        foreach ($permissions as $permission) {
            if ($this->checkPermissionTo($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the model has all of the given permissions.
     *
     * @param PermissionInput ...$permissions
     */
    public function hasAllPermissions(mixed ...$permissions): bool
    {
        $permissions = collect($permissions)->flatten();

        foreach ($permissions as $permission) {
            if (! $this->checkPermissionTo($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the model has, via roles, the given permission.
     */
    protected function hasPermissionViaRole(Permission $permission): bool
    {
        if ($this instanceof Role) {
            return false;
        }

        /** @var Model&Permission $permission */
        return $this->hasRole(
            $this->relationCollection($permission, 'roles')
                ->reject(fn (Model $role): bool => $this->pivotIsDenied($role))
        );
    }

    /**
     * Determine if the model has the given permission.
     *
     * @param int|Permission|string|UnitEnum $permission
     *
     * @throws PermissionDoesNotExist
     */
    public function hasDirectPermission(mixed $permission): bool
    {
        $key = $this->requireModelKey($this->filterPermission($permission));

        $directPermission = $this->getCachedDirectPermissions()
            ->first(fn (Model $directPermission): bool => $this->requireModelKey($directPermission) === $key);

        return $directPermission !== null && ! $this->pivotIsDenied($directPermission);
    }

    /**
     * Return all the permissions the model has via roles.
     *
     * @return Collection<int, Model&Permission>
     */
    public function getPermissionsViaRoles(): Collection
    {
        $permissions = $this->getPermissionsViaRolesWithPivots();
        $deniedPermissionKeys = $this->deniedPermissionKeys($permissions);

        return $permissions
            ->reject(fn (Model $permission): bool => isset($deniedPermissionKeys[$this->permissionComparisonKey($permission)]))
            ->unique(fn (Model $permission): string => $this->permissionComparisonKey($permission))
            ->sort()
            ->values();
    }

    /**
     * Return all the permissions the model has, both directly and via roles.
     *
     * @return Collection<int, Model&Permission>
     */
    public function getAllPermissions(): Collection
    {
        $directPermissions = $this->directPermissionsForModelResult();
        $viaRolePermissions = $this->getPermissionsViaRolesWithPivots();
        $deniedPermissionKeys = $this->deniedPermissionKeys($directPermissions, $viaRolePermissions);

        return $directPermissions
            ->merge($viaRolePermissions)
            ->reject(fn (Model $permission): bool => isset($deniedPermissionKeys[$this->permissionComparisonKey($permission)]))
            ->unique(fn (Model $permission): string => $this->permissionComparisonKey($permission))
            ->sort()
            ->values();
    }

    /**
     * Return all the permissions the model is denied, both directly and via roles.
     *
     * @return Collection<int, Model&Permission>
     */
    public function getDeniedPermissions(): Collection
    {
        // concat() keeps every assignment; Eloquent's merge() would replace a direct deny with a role allow of the same key.
        return $this->directPermissionsForModelResult()
            ->concat($this->getPermissionsViaRolesWithPivots())
            ->filter(fn (Model $permission): bool => $this->pivotIsDenied($permission))
            ->unique(fn (Model $permission): string => $this->permissionComparisonKey($permission))
            ->values();
    }

    /**
     * Returns array of permissions ids.
     *
     * @param PermissionAssignment $permissions
     * @return list<int|string>
     */
    private function collectPermissions(
        mixed $permissions,
        ?PermissionPartition $partition,
    ): array {
        $keys = [];

        foreach (Arr::flatten(Arr::wrap($permissions)) as $permission) {
            if ($permission === null || $permission === '') {
                continue;
            }

            $permission = $this->getStoredPermission($permission, $partition);
            if (! $permission instanceof Permission) {
                continue;
            }

            // @phpstan-ignore argument.type (a collection is never a permission)
            $permissionKey = $this->requireModelKey($permission);

            if (! in_array($permissionKey, $keys, true)) {
                $this->ensureModelSharesGuard($permission);
                $keys[] = $permissionKey;
            }
        }

        return $keys;
    }

    /**
     * Get a required model key.
     */
    private function requireModelKey(Model $model): mixed
    {
        $key = $model->getKey();

        if ($key === null) {
            throw new MissingAttributeException($model, $model->getKeyName());
        }

        return $key;
    }

    /**
     * Read a permission name for a name-based lookup.
     */
    private function permissionName(Model $permission): mixed
    {
        if ($permission->exists && ! array_key_exists('name', $permission->getAttributes())) {
            throw new MissingAttributeException($permission, 'name');
        }

        return $permission->getAttribute('name');
    }

    /**
     * Grant the given permission(s) to the model.
     *
     * @param PermissionAssignment ...$permissions
     */
    public function givePermissionTo(array|Collection|int|Permission|string|UnitEnum|null ...$permissions): static
    {
        return $this->attachPermissions($permissions, false);
    }

    /**
     * Deny the given permission(s) for the model.
     *
     * @param PermissionAssignment ...$permissions
     */
    public function denyPermissionTo(array|Collection|int|Permission|string|UnitEnum|null ...$permissions): static
    {
        return $this->attachPermissions($permissions, true);
    }

    /**
     * Attach permissions with the given denied flag.
     *
     * @param array<array-key, PermissionAssignment> $permissions
     */
    private function attachPermissions(array $permissions, bool $isDenied): static
    {
        $model = $this;
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);
        $registrar->ensureMutationAllowed($context, $this->permissionAssignmentTable());
        $permissions = $this->collectPermissions($permissions, $context->partition);

        if ($permissions === []) {
            $this->dispatchPermissionAttachedEvent($permissions);

            return $this;
        }

        if (! $model->exists) {
            $this->queuePermissionAssignments(
                $permissions,
                $isDenied,
                $context,
                $registrar->getAssignmentPivotClass($this, 'permissions'),
            );
            $this->dispatchPermissionAttachedEvent($permissions);

            return $this;
        }

        $this->requireModelKey($model);

        $relation = $this->permissions();
        $context = $this->permissionRelationContext($relation);

        $changes = $this->synchronizePermissionAssignments(
            $isDenied ? [] : $permissions,
            $isDenied ? $permissions : [],
            $relation,
            $context,
            false,
        );
        if ($changes['attached'] === [] && $changes['updated'] === []) {
            $this->dispatchPermissionAttachedEvent($permissions);

            return $this;
        }

        $model->unsetRelation('permissions');
        $this->invalidatePermissionAssignmentCaches($registrar, $context);
        $this->dispatchPermissionAttachedEvent($permissions);

        return $this;
    }

    /**
     * Build permission assignment pivot attributes.
     *
     * @return array<string, mixed>
     */
    private function permissionAssignmentPivot(
        bool $isDenied,
        PermissionRelationContext $context,
    ): array {
        $registrar = $this->permissionRegistrar();

        $pivot = ['is_denied' => $isDenied];

        if ($context->partition) {
            $pivot[$context->partition->column] = $context->partition->value;
        }

        if ($context->teamScoped) {
            $pivot[$registrar->teamsKey] = $context->team;
        }

        return $pivot;
    }

    /**
     * Build the values for a bulk permission effect update.
     *
     * @param BelongsToMany<*, *, *, *> $relation
     * @return array<string, mixed>
     */
    private function permissionEffectUpdate(BelongsToMany $relation, bool $isDenied): array
    {
        $values = ['is_denied' => $isDenied];

        // Like updateExistingPivot(), keep a timestamped pivot's updated_at current.
        if (($updatedAt = $relation->getPivotUpdatedAtColumn()) !== null) {
            $values[$updatedAt] = $this->freshTimestamp();
        }

        return $values;
    }

    /**
     * Build a collision-safe assignment ID identity.
     */
    protected function assignmentIdIdentity(int|string $id): string
    {
        return PermissionPartition::encodeCacheSegment($id);
    }

    /**
     * Index assignment IDs by their collision-safe identities.
     *
     * @param array<int, int|string> $ids
     * @return array<string, int|string>
     */
    protected function indexAssignmentIds(array $ids): array
    {
        $indexed = [];

        foreach ($ids as $id) {
            $indexed[$this->assignmentIdIdentity($id)] = $id;
        }

        return $indexed;
    }

    /**
     * Normalize an ID read directly from an assignment pivot.
     *
     * @param BelongsToMany<*, *, *, *> $relation
     */
    protected function normalizeRelatedPivotId(BelongsToMany $relation, mixed $id): int|string
    {
        return in_array($relation->getRelated()->getKeyType(), ['int', 'integer'], true)
            ? (int) $id
            : (string) $id;
    }

    /**
     * Read current assignment pivots through their captured relation constraints.
     *
     * @param BelongsToMany<*, *, *, *> $relation
     * @param array<int, string> $columns
     * @param null|array<int, int|string> $ids
     * @return Collection<int, stdClass>
     */
    protected function readCurrentAssignmentPivots(
        BelongsToMany $relation,
        array $columns,
        ?array $ids = null,
    ): Collection {
        $query = $relation->newPivotQuery()->requireWriter()->select($columns);

        if ($ids !== null) {
            $query->whereIn($relation->getRelatedPivotKeyName(), $ids);
        }

        return $query->get();
    }

    /**
     * Synchronize direct permission assignment presence and effects.
     *
     * @param array<int, int|string> $allowed
     * @param array<int, int|string> $denied
     * @param BelongsToMany<*, *, *, *> $relation
     * @return array{attached: array<int, int|string>, detached: array<int, int|string>, updated: array<int, int|string>}
     */
    private function synchronizePermissionAssignments(
        array $allowed,
        array $denied,
        BelongsToMany $relation,
        PermissionRelationContext $context,
        bool $detaching,
    ): array {
        $desired = [];

        foreach ($this->indexAssignmentIds($allowed) as $identity => $permission) {
            $desired[$identity] = [
                'id' => $permission,
                'is_denied' => false,
            ];
        }

        foreach ($this->indexAssignmentIds($denied) as $identity => $permission) {
            $desired[$identity] = [
                'id' => $permission,
                'is_denied' => true,
            ];
        }

        return $this->permissionRegistrar()->getPermissionConnection()->transaction(function () use ($context, $desired, $detaching, $relation): array {
            $relatedPivotKey = $relation->getRelatedPivotKeyName();
            $pivots = $this->readCurrentAssignmentPivots(
                $relation,
                [$relatedPivotKey, 'is_denied'],
                $detaching ? null : array_column($desired, 'id'),
            );

            $current = [];

            foreach ($pivots as $pivot) {
                $id = $this->normalizeRelatedPivotId($relation, $pivot->{$relatedPivotKey});

                $current[$this->assignmentIdIdentity($id)] = [
                    'id' => $id,
                    'is_denied' => $this->permissionEffectIsDenied($pivot->is_denied),
                ];
            }

            $changes = [
                'attached' => [],
                'detached' => [],
                'updated' => [],
            ];
            $attachAllowed = [];
            $attachDenied = [];
            $updateAllowed = [];
            $updateDenied = [];

            if ($detaching) {
                foreach (array_diff_key($current, $desired) as $assignment) {
                    $changes['detached'][] = $assignment['id'];
                }
            }

            foreach ($desired as $identity => $assignment) {
                $currentAssignment = $current[$identity] ?? null;

                if ($currentAssignment === null) {
                    $changes['attached'][] = $assignment['id'];

                    if ($assignment['is_denied']) {
                        $attachDenied[] = $assignment['id'];
                    } else {
                        $attachAllowed[] = $assignment['id'];
                    }

                    continue;
                }

                if ($currentAssignment['is_denied'] !== $assignment['is_denied']) {
                    $changes['updated'][] = $assignment['id'];

                    if ($assignment['is_denied']) {
                        $updateDenied[] = $assignment['id'];
                    } else {
                        $updateAllowed[] = $assignment['id'];
                    }
                }
            }

            if ($changes['detached'] !== []) {
                $relation->detach($changes['detached'], false);
            }

            if ($attachAllowed !== []) {
                $relation->attach(
                    $attachAllowed,
                    $this->permissionAssignmentPivot(false, $context),
                    false,
                );
            }

            if ($attachDenied !== []) {
                $relation->attach(
                    $attachDenied,
                    $this->permissionAssignmentPivot(true, $context),
                    false,
                );
            }

            if ($updateAllowed !== []) {
                // Stock pivots update in bulk; custom pivots retain their casts and model events.
                if ($relation->getPivotClass() === Pivot::class) {
                    $relation->newPivotQuery()
                        ->whereIn($relatedPivotKey, $updateAllowed)
                        ->update($this->permissionEffectUpdate($relation, false));
                } else {
                    foreach ($updateAllowed as $id) {
                        $relation->updateExistingPivot($id, ['is_denied' => false], false);
                    }
                }
            }

            if ($updateDenied !== []) {
                if ($relation->getPivotClass() === Pivot::class) {
                    $relation->newPivotQuery()
                        ->whereIn($relatedPivotKey, $updateDenied)
                        ->update($this->permissionEffectUpdate($relation, true));
                } else {
                    foreach ($updateDenied as $id) {
                        $relation->updateExistingPivot($id, ['is_denied' => true], false);
                    }
                }
            }

            if ($changes['attached'] !== []
                || $changes['detached'] !== []
                || $changes['updated'] !== []) {
                $relation->touchIfTouching();
            }

            return $changes;
        });
    }

    /**
     * Queue permission assignments until the model is saved.
     *
     * Queuing a permission again replaces its queued effect.
     *
     * @param array<int, int|string> $permissions
     * @param class-string<Pivot> $pivotClass
     */
    protected function queuePermissionAssignments(
        array $permissions,
        bool $isDenied,
        PermissionRelationContext $context,
        string $pivotClass,
    ): void {
        if ($permissions === []) {
            return;
        }

        $identity = $context->identity();
        $this->queuedPermissionAssignments[$identity] ??= [
            'context' => $context,
            'pivotClass' => $pivotClass,
            'permissions' => [],
        ];

        foreach ($permissions as $permission) {
            $this->queuedPermissionAssignments[$identity]['permissions'][$this->assignmentIdIdentity($permission)] = [
                'id' => $permission,
                'is_denied' => $isDenied,
            ];
        }
    }

    /**
     * Replace the permission assignments queued for a captured context.
     *
     * @param array<int, int|string> $allowed
     * @param array<int, int|string> $denied
     * @param class-string<Pivot> $pivotClass
     */
    private function replaceQueuedPermissionAssignments(
        array $allowed,
        array $denied,
        PermissionRelationContext $context,
        string $pivotClass,
    ): void {
        unset($this->queuedPermissionAssignments[$context->identity()]);

        $this->queuePermissionAssignments($allowed, false, $context, $pivotClass);
        $this->queuePermissionAssignments($denied, true, $context, $pivotClass);
    }

    /**
     * Remove permission assignments queued for a captured context.
     *
     * @param array<int, int|string> $permissions
     */
    protected function removeQueuedPermissionAssignments(
        array $permissions,
        PermissionRelationContext $context,
    ): void {
        $identity = $context->identity();

        if (! isset($this->queuedPermissionAssignments[$identity])) {
            return;
        }

        foreach ($permissions as $permission) {
            unset($this->queuedPermissionAssignments[$identity]['permissions'][$this->assignmentIdIdentity($permission)]);
        }

        if ($this->queuedPermissionAssignments[$identity]['permissions'] === []) {
            unset($this->queuedPermissionAssignments[$identity]);
        }
    }

    private function hasQueuedPermissionAssignments(): bool
    {
        return $this->queuedPermissionAssignments !== [];
    }

    /**
     * Flush permission assignments queued before the model was saved.
     */
    protected function flushQueuedPermissionAssignments(): void
    {
        if (! $this->hasQueuedPermissionAssignments()) {
            return;
        }

        $assignments = $this->queuedPermissionAssignments;
        $registrar = $this->permissionRegistrar();

        $registrar->getPermissionConnection()->transaction(function () use ($assignments): void {
            $this->attachQueuedPermissionAssignments($assignments);
        });

        $this->queuedPermissionAssignments = [];
        $this->unsetRelation('permissions');

        foreach ($assignments as $assignment) {
            $this->invalidatePermissionAssignmentCaches($registrar, $assignment['context']);
        }
    }

    /**
     * Insert queued permission assignments, with one insert per context and effect.
     *
     * @param array<string, array{context: PermissionRelationContext, pivotClass: class-string<Pivot>, permissions: array<string, array{id: int|string, is_denied: bool}>}> $assignments
     */
    protected function attachQueuedPermissionAssignments(array $assignments): void
    {
        $registrar = $this->permissionRegistrar();

        foreach ($assignments as $assignment) {
            $registrar->withPartitionWriteContext($assignment['context']->partition, function () use ($assignment): void {
                $relation = $this->permissionAssignmentRelation($assignment['context']);

                if ($assignment['pivotClass'] !== Pivot::class) {
                    $relation->using($assignment['pivotClass']);
                }

                foreach ([false, true] as $isDenied) {
                    $permissions = [];

                    foreach ($assignment['permissions'] as $permission) {
                        if ($permission['is_denied'] === $isDenied) {
                            $permissions[] = $permission['id'];
                        }
                    }

                    if ($permissions !== []) {
                        $relation->attach($permissions, $this->permissionAssignmentPivot($isDenied, $assignment['context']), false);
                    }
                }

                $relation->touchIfTouching();
            });
        }
    }

    /**
     * Invalidate the caches a direct permission assignment change affects.
     */
    private function invalidatePermissionAssignmentCaches(
        PermissionRegistrar $registrar,
        PermissionRelationContext $context,
    ): void {
        if ($this instanceof Role) {
            $registrar->invalidatePermissionCatalogAfterMutation($context->partition);

            return;
        }

        $registrar->invalidateModelPermissionCacheAfterMutation($this, $context->partition, $context->team);
    }

    /**
     * Dispatch the permission attached event when enabled and listened for.
     *
     * @param array<int, int|string> $permissions
     */
    protected function dispatchPermissionAttachedEvent(array $permissions): void
    {
        if (! $this->permissionAttachedEventIsListenedFor()) {
            return;
        }

        $this->eventDispatcher()->dispatch(new PermissionAttachedEvent($this, $permissions));
    }

    /**
     * Determine whether the permission attached event has listeners.
     */
    protected function permissionAttachedEventIsListenedFor(): bool
    {
        return Config::eventsEnabled()
            && $this->eventDispatcher()->hasListeners(PermissionAttachedEvent::class);
    }

    /**
     * Forget the wildcard permission index.
     */
    public function forgetWildcardPermissionIndex(): void
    {
        $this->permissionRegistrar()->forgetWildcardPermissionIndex(
            $this instanceof Role ? null : $this,
        );
    }

    /**
     * Remove all current permissions and set the given ones.
     *
     * @param PermissionAssignment ...$permissions
     */
    public function syncPermissions(array|Collection|int|Permission|string|UnitEnum|null ...$permissions): static
    {
        $this->syncPermissionEffects($permissions);

        return $this;
    }

    /**
     * Remove all current permissions and set allowed and denied permissions.
     *
     * For unsaved models, assignments are queued until the model is saved and
     * the returned change set is empty because no database rows are changed yet.
     *
     * @param array<array-key, mixed>|Collection<array-key, mixed> $allowed
     * @param array<array-key, mixed>|Collection<array-key, mixed> $denied
     * @return array{attached: array<int, int|string>, detached: array<int, int|string>, updated: array<int, int|string>}
     */
    public function syncPermissionEffects(array|Collection $allowed = [], array|Collection $denied = []): array
    {
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);
        $registrar->ensureMutationAllowed($context, $this->permissionAssignmentTable());

        $allowedIds = $this->collectPermissions($allowed, $context->partition);
        $deniedIds = $this->collectPermissions($denied, $context->partition);
        $allowedIds = array_values(array_filter(
            $allowedIds,
            fn (int|string $allowedId): bool => ! in_array($allowedId, $deniedIds, true),
        ));
        $permissions = array_merge($allowedIds, $deniedIds);

        if (! $this->exists) {
            $this->replaceQueuedPermissionAssignments(
                $allowedIds,
                $deniedIds,
                $context,
                $registrar->getAssignmentPivotClass($this, 'permissions'),
            );
            $this->dispatchPermissionAttachedEvent($permissions);

            return ['attached' => [], 'detached' => [], 'updated' => []];
        }

        $this->requireModelKey($this);

        $relation = $this->permissions();
        $context = $this->permissionRelationContext($relation);
        $detachedPermissions = $this->permissionDetachedEventIsListenedFor()
            ? $relation->get()
            : new Collection;

        $changes = $this->synchronizePermissionAssignments(
            $allowedIds,
            $deniedIds,
            $relation,
            $context,
            true,
        );

        if ($changes['attached'] !== []
            || $changes['detached'] !== []
            || $changes['updated'] !== []) {
            $this->unsetRelation('permissions');
            $this->invalidatePermissionAssignmentCaches($registrar, $context);
        }

        if ($detachedPermissions->isNotEmpty()) {
            $this->dispatchPermissionDetachedEvent($detachedPermissions);
        }

        $this->dispatchPermissionAttachedEvent($permissions);

        return $changes;
    }

    /**
     * Revoke the given permission(s).
     *
     * @param PermissionSelection $permission
     */
    public function revokePermissionTo(array|Collection|int|Permission|string|UnitEnum $permission): static
    {
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);
        $registrar->ensureMutationAllowed($context, $this->permissionAssignmentTable());
        $storedPermission = $this->getStoredPermission($permission, $context->partition);
        $permissions = $this->collectPermissions($storedPermission, $context->partition);

        if ($permissions === []) {
            $this->dispatchPermissionDetachedEvent($storedPermission);

            return $this;
        }

        if (! $this->exists) {
            $this->removeQueuedPermissionAssignments($permissions, $context);
            $this->dispatchPermissionDetachedEvent($storedPermission);

            return $this;
        }

        $this->requireModelKey($this);

        $relation = $this->permissions();

        if ($relation->detach($permissions) > 0) {
            $this->invalidatePermissionAssignmentCaches($registrar, $this->permissionRelationContext($relation));
            $this->unsetRelation('permissions');
        }

        $this->dispatchPermissionDetachedEvent($storedPermission);

        return $this;
    }

    /**
     * Dispatch the permission detached event when enabled and listened for.
     */
    protected function dispatchPermissionDetachedEvent(mixed $permission): void
    {
        if (! $this->permissionDetachedEventIsListenedFor()) {
            return;
        }

        $this->eventDispatcher()->dispatch(new PermissionDetachedEvent($this, $permission));
    }

    /**
     * Determine whether the permission detached event has listeners.
     */
    protected function permissionDetachedEventIsListenedFor(): bool
    {
        return Config::eventsEnabled()
            && $this->eventDispatcher()->hasListeners(PermissionDetachedEvent::class);
    }

    /**
     * Determine if the model has an explicit denied direct permission.
     */
    public function hasDeniedPermission(int|Permission|string|UnitEnum $permission, ?string $guardName = null): bool
    {
        $guardName = $this->guardNameForPermissionMatch($permission, $guardName);

        return $this->getCachedDirectPermissions()
            ->contains(
                fn (Model $storedPermission): bool => $this->pivotIsDenied($storedPermission)
                && $this->storedPermissionMatches($storedPermission, $permission, $guardName)
            );
    }

    /**
     * Determine if the model has an explicit denied permission via roles.
     */
    public function hasDeniedPermissionViaRoles(int|Permission|string|UnitEnum $permission, ?string $guardName = null): bool
    {
        if ($this instanceof Role || $this instanceof Permission) {
            return false;
        }

        $registrar = $this->permissionRegistrar();

        // Loaded and unsaved models can have an empty role list without needing the catalog.
        $catalogFirst = $this->exists && ! $this->relationLoaded('roles');
        if ($catalogFirst) {
            if ($registrar::partitioningEnabled()) {
                // Skipping the role query must still reject a model from a different partition.
                $this->assignmentContext($registrar);
            }

            if (! $registrar->hasDeniedRolePermissions()) {
                return false;
            }
        }

        $roles = $this->getCachedRoles();

        if ($roles->isEmpty() || (! $catalogFirst && ! $registrar->hasDeniedRolePermissions())) {
            return false;
        }

        $guardName = $this->guardNameForPermissionMatch($permission, $guardName);
        $storedPermission = $this->permissionForMatch($permission, $guardName);

        if ($storedPermission === null) {
            return false;
        }

        $roleIds = $this->roleKeySet($roles);

        return $this->relationCollection($storedPermission, 'roles')
            ->contains(
                fn (Model $role): bool => isset($roleIds[(string) $role->getKey()])
                    && $this->pivotIsDenied($role)
            );
    }

    /**
     * Index the model's assigned role keys for matching against permission roles.
     *
     * @param Collection<array-key, Model> $roles
     * @return array<int|string, true>
     */
    private function roleKeySet(Collection $roles): array
    {
        $keys = [];
        foreach ($roles as $role) {
            $keys[(string) $this->requireModelKey($role)] = true;
        }

        return $keys;
    }

    /**
     * Return permissions granted through the model's roles with role-permission pivot data.
     *
     * @return Collection<int, Model&Permission>
     */
    protected function getPermissionsViaRolesWithPivots(): Collection
    {
        if ($this instanceof Role || $this instanceof Permission) {
            return collect();
        }

        if (! $this->exists) {
            return $this->loadPermissionsViaRolesWithPivots();
        }

        return $this->permissionRegistrar()->rememberModelViaRolePermissions(
            $this,
            fn (): Collection => $this->loadPermissionsViaRolesWithPivots(),
        );
    }

    /**
     * Load permissions granted through the model's roles with role-permission pivot data.
     *
     * @return Collection<int, Model&Permission>
     */
    protected function loadPermissionsViaRolesWithPivots(): Collection
    {
        if ($this instanceof Role || $this instanceof Permission) {
            return collect();
        }

        $roles = $this->getCachedRoles();

        if ($roles->isEmpty()) {
            return collect();
        }

        $roleIds = $this->roleKeySet($roles);
        $registrar = $this->permissionRegistrar();

        $permissions = [];

        foreach ($registrar->getPermissionsForRoles(array_keys($roleIds), $this->getPermissionClass()) as $permission) {
            foreach ($this->relationCollection($permission, 'roles') as $role) {
                if (isset($roleIds[(string) $role->getKey()])) {
                    $permissions[] = $this->permissionWithRolePivot($permission, $role, $registrar);
                }
            }
        }

        return new Collection($permissions);
    }

    /**
     * Resolve a permission for matching, returning null when it was not found.
     */
    protected function permissionForMatch(int|Permission|string|UnitEnum $permission, string $guardName): ?Model
    {
        $permissionKey = Guard::getModelKeyName($this->getPermissionClass());

        if ($permission instanceof Permission) {
            /** @var Model&Permission $permission */
            if (Guard::getRoleOrPermissionGuard($permission) !== $guardName) {
                return null;
            }

            return $this->permissionRegistrar()
                ->getPermissions([$permissionKey => $this->requireModelKey($permission), 'guard_name' => $guardName], true, $this->getPermissionClass())
                ->first();
        }

        $permission = enum_value($permission);
        $params = is_int($permission) || PermissionRegistrar::isUid($permission)
            ? [$permissionKey => $permission, 'guard_name' => $guardName]
            : ['name' => $permission, 'guard_name' => $guardName];

        return $this->permissionRegistrar()
            ->getPermissions($params, true, $this->getPermissionClass())
            ->first();
    }

    /**
     * Build lookup keys for denied permissions.
     *
     * @param Collection<array-key, Model> ...$permissionCollections
     * @return array<string, true>
     */
    protected function deniedPermissionKeys(Collection ...$permissionCollections): array
    {
        $keys = [];

        foreach ($permissionCollections as $permissions) {
            foreach ($permissions as $permission) {
                if ($this->pivotIsDenied($permission)) {
                    $keys[$this->permissionComparisonKey($permission)] = true;
                }
            }
        }

        return $keys;
    }

    /**
     * Build a permission comparison key.
     */
    protected function permissionComparisonKey(Model $permission): string
    {
        return Guard::getRoleOrPermissionGuard($permission) . ':' . $this->requireModelKey($permission);
    }

    /**
     * Clone a permission with the matching role-permission pivot.
     */
    protected function permissionWithRolePivot(
        Model $permission,
        Model $role,
        PermissionRegistrar $registrar,
    ): Model {
        $permission = clone $permission;
        /** @var Pivot $pivot */
        $pivot = clone $role->getRelation('pivot');

        // The cached pivot already has this assignment's attributes, table and partition constraint. Its related
        // model is not pointed at this permission, so the two don't reference each other and leave no cycle for the
        // garbage collector.
        $pivot->pivotParent = $role;
        $pivot->setPivotKeys($registrar->pivotRole, $registrar->pivotPermission);

        $permission->setRelation('pivot', $pivot);

        return $permission;
    }

    /**
     * Determine if a hydrated pivot marks the permission as denied.
     */
    protected function pivotIsDenied(Model $model): bool
    {
        return $model->relationLoaded('pivot')
            && $this->permissionEffectIsDenied($model->getRelation('pivot')->getAttribute('is_denied'));
    }

    /**
     * Normalize a permission assignment effect.
     */
    protected function permissionEffectIsDenied(mixed $value): bool
    {
        // Framework connectors disable stringified fetches, so booleans arrive as bool or 0/1.
        return (bool) $value;
    }

    /**
     * Get a hydrated relation collection.
     *
     * @return ($relation is 'permissions' ? Collection<int, Model&Permission> : ($relation is 'roles' ? Collection<int, Model&Role> : Collection<int, Model>))
     */
    protected function relationCollection(Model $model, string $relation): Collection
    {
        $registrar = $this->permissionRegistrar();

        if ($model->relationLoaded($relation)
            && ! $registrar->loadedRelationIsCurrent($model, $relation)) {
            $model->unsetRelation($relation);
        }

        if (! $model->relationLoaded($relation)) {
            $model->loadMissing($relation);
        }

        return $model->getRelation($relation);
    }

    /**
     * Determine if a stored permission matches an input permission.
     */
    protected function storedPermissionMatches(
        Model $storedPermission,
        int|Permission|string|UnitEnum $permission,
        ?string $guardName = null,
    ): bool {
        if ($guardName !== null && Guard::getRoleOrPermissionGuard($storedPermission) !== $guardName) {
            return false;
        }

        if ($permission instanceof Permission) {
            /** @var Model&Permission $permission */
            return $this->requireModelKey($storedPermission) === $this->requireModelKey($permission);
        }

        $permission = enum_value($permission);

        if (is_int($permission) || PermissionRegistrar::isUid($permission)) {
            return (string) $this->requireModelKey($storedPermission) === (string) $permission;
        }

        return $this->permissionName($storedPermission) === $permission;
    }

    /**
     * Resolve the guard to use when matching stored permissions.
     */
    protected function guardNameForPermissionMatch(int|Permission|string|UnitEnum $permission, ?string $guardName = null): string
    {
        if ($permission instanceof Permission) {
            $this->ensurePermissionMatchesPartition(
                $permission,
                $this->permissionRegistrar()->resolvePartition(),
            );
            /** @var Model&Permission $permission */
            $permissionGuard = Guard::getRoleOrPermissionGuard($permission);

            return $guardName ?? $permissionGuard;
        }

        return $guardName ?? $this->getDefaultGuardName();
    }

    /**
     * Get the permission names.
     *
     * @return Collection<int, string|UnitEnum>
     */
    public function getPermissionNames(): Collection
    {
        return $this->allowedDirectPermissions()->pluck('name');
    }

    /**
     * Get the stored permission models for the given permissions.
     *
     * @param PermissionSelection $permissions
     * @return Collection<array-key, PermissionValue>|(Model&Permission)
     */
    protected function getStoredPermission(
        mixed $permissions,
        ?PermissionPartition $partition = null,
    ): mixed {
        $partition ??= $this->permissionRegistrar()->resolvePartition();
        $permissions = enum_value($permissions);

        if (is_int($permissions) || PermissionRegistrar::isUid($permissions)) {
            $permission = $this->getPermissionClass()::findById($permissions, $this->getDefaultGuardName());
            $this->ensurePermissionMatchesPartition($permission, $partition);

            return $permission;
        }

        if (is_string($permissions)) {
            $permission = $this->getPermissionClass()::findByName($permissions, $this->getDefaultGuardName());
            $this->ensurePermissionMatchesPartition($permission, $partition);

            return $permission;
        }

        if (is_array($permissions)) {
            $ids = [];
            $names = [];

            foreach ($permissions as $permission) {
                if ($permission instanceof Permission) {
                    $this->ensurePermissionMatchesPartition($permission, $partition);
                    /** @var Model&Permission $permission */
                    $ids[] = $this->requireModelKey($permission);

                    continue;
                }

                $permission = enum_value($permission);

                if (is_int($permission) || PermissionRegistrar::isUid($permission)) {
                    $ids[] = $permission;
                } else {
                    $names[] = $permission;
                }
            }

            if ($ids === [] && $names === []) {
                return new EloquentCollection;
            }

            $permissionClass = $this->getPermissionClass();
            $query = $permissionClass::query();

            if ($ids !== [] && $names !== []) {
                $keyName = Guard::getModelKeyName($permissionClass);
                $defaultGuardName = $this->getDefaultGuardName();
                $guardNames = $this->getGuardNames();

                $query->where(
                    static fn (Builder $subQuery) => $subQuery
                        ->where(static fn (Builder $nameQuery) => $nameQuery
                            ->whereIn('name', $names)
                            ->where('guard_name', $defaultGuardName))
                        ->orWhere(static fn (Builder $idQuery) => $idQuery
                            ->whereIn($keyName, $ids)
                            ->whereIn('guard_name', $guardNames))
                );
            } elseif ($ids !== []) {
                $query->whereIn(Guard::getModelKeyName($permissionClass), $ids)
                    ->whereIn('guard_name', $this->getGuardNames());
            } else {
                $query->whereIn('name', $names)
                    ->where('guard_name', $this->getDefaultGuardName());
            }

            return $query->get();
        }

        if ($permissions instanceof Permission) {
            $this->ensurePermissionMatchesPartition($permissions, $partition);
        }

        return $permissions;
    }

    /**
     * Get the assignment table targeted by permission mutations on this model.
     */
    private function permissionAssignmentTable(): string
    {
        return $this instanceof Role
            ? Config::roleHasPermissionsTable()
            : Config::modelHasPermissionsTable();
    }

    /**
     * Capture the partition and team for a role or permission assignment operation.
     */
    private function assignmentContext(PermissionRegistrar $registrar): PermissionRelationContext
    {
        $partition = $registrar->resolvePartition();
        $permissionRecord = $this instanceof Role || $this instanceof Permission;

        if ($partition) {
            $attributes = $this->getAttributes();

            if ($permissionRecord
                || (array_key_exists($partition->column, $attributes)
                    && $attributes[$partition->column] !== null)) {
                $registrar->ensureModelMatchesPartition($this, $partition);
            }
        }

        // Role-permission assignments have no team column.
        $teamScoped = $registrar->teams && ! $permissionRecord;

        return new PermissionRelationContext(
            $partition,
            $teamScoped,
            $teamScoped ? $registrar->getPermissionsTeamId() : null,
        );
    }

    /**
     * Ensure a supplied permission belongs to the captured partition.
     */
    private function ensurePermissionMatchesPartition(
        Permission $permission,
        ?PermissionPartition $partition,
    ): void {
        if ($partition) {
            /** @var Model&Permission $permission */
            $this->permissionRegistrar()->ensureModelMatchesPartition($permission, $partition);
        }
    }

    /**
     * Ensure the given role or permission uses one of the model's guards.
     *
     * @throws GuardDoesNotMatch
     */
    protected function ensureModelSharesGuard(Permission|Role $roleOrPermission): void
    {
        /** @var Model&(Permission|Role) $roleOrPermission */
        $guard = Guard::getRoleOrPermissionGuard($roleOrPermission);
        $guards = $this->getGuardNames();

        if (! $guards->containsStrict($guard)) {
            throw GuardDoesNotMatch::create($guard, $guards);
        }
    }

    /**
     * Get the guard names for the model.
     *
     * @return Collection<array-key, string>
     */
    protected function getGuardNames(): Collection
    {
        return Guard::getNames($this);
    }

    /**
     * Get the default guard name for the model.
     */
    protected function getDefaultGuardName(): string
    {
        return Guard::getDefaultName($this);
    }

    /**
     * Forget the cached permissions.
     */
    public function forgetCachedPermissions(): void
    {
        $this->permissionRegistrar()->forgetCachedPermissions();
    }

    /**
     * Check if the model has All of the requested Direct permissions.
     *
     * @param PermissionInput ...$permissions
     */
    public function hasAllDirectPermissions(mixed ...$permissions): bool
    {
        $permissions = collect($permissions)->flatten();

        foreach ($permissions as $permission) {
            if (! $this->hasDirectPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if the model has Any of the requested Direct permissions.
     *
     * @param PermissionInput ...$permissions
     */
    public function hasAnyDirectPermission(mixed ...$permissions): bool
    {
        $permissions = collect($permissions)->flatten();

        foreach ($permissions as $permission) {
            if ($this->hasDirectPermission($permission)) {
                return true;
            }
        }

        return false;
    }
}
