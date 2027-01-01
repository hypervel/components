<?php

declare(strict_types=1);

namespace Hypervel\Permission\Traits;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Permission\Contracts\Permission;
use Hypervel\Permission\Contracts\Role;
use Hypervel\Permission\Events\RoleAttachedEvent;
use Hypervel\Permission\Events\RoleDetachedEvent;
use Hypervel\Permission\Guard;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Relations\DisabledTeamsMorphToMany;
use Hypervel\Permission\Support\Config;
use Hypervel\Permission\Support\PermissionPartition;
use Hypervel\Permission\Support\PermissionRelationContext;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use UnitEnum;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function str_contains;
use function str_replace;
use function strlen;
use function substr;
use function trim;

/**
 * @phpstan-type RoleValue int|(Model&Role)|string|UnitEnum
 * @phpstan-type RoleSelection RoleValue|array<array-key, RoleValue>|Collection<array-key, RoleValue>
 * @phpstan-type RoleInput RoleValue|array<array-key, RoleInput>|Collection<array-key, RoleInput>
 * @phpstan-type RoleAssignment null|RoleValue|array<array-key, RoleAssignment>|Collection<array-key, RoleAssignment>
 * @phpstan-type TeamSelection int|Model|string|array<array-key, int|Model|string>|Collection<array-key, int|Model|string>
 */
trait HasRoles
{
    use HasPermissions;

    /** @var null|class-string<Model&Role> */
    private ?string $roleClass = null;

    /**
     * @var array<string, array{roles: array<int, int|string>, context: PermissionRelationContext, pivotClass: class-string<Pivot>}>
     */
    private array $queuedRoleAssignments = [];

    /**
     * Boot role cleanup.
     */
    public static function bootHasRoles(): void
    {
        static::deleted(function (Model $model): void {
            if (! static::shouldDeletePermissionAssignments($model)) {
                return;
            }

            $registrar = Container::getInstance()->make(PermissionRegistrar::class);
            $modelKey = $model->getKey();

            if ($model instanceof Permission) {
                $partition = static::permissionRecordDeletionPartition($model, $registrar);

                $registrar->runPermissionStorageMutationAfterSubjectCommit(
                    $model->getConnection(),
                    static fn () => $registrar->getPermissionConnection()->transaction(
                        static fn () => static::deletePermissionRecordAssignments(
                            $modelKey,
                            Config::modelHasPermissionsTable(),
                            $registrar->pivotPermission,
                            $partition,
                        ),
                    ),
                );

                return;
            }

            if ($model instanceof Role) {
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
                                Config::modelHasRolesTable(),
                            );

                            if ($contexts === null) {
                                $registrar->invalidateModelRoleCacheForIdentityAfterMutation(
                                    $morphType,
                                    (string) $modelKey,
                                    null,
                                    null,
                                );

                                return;
                            }

                            foreach ($contexts as $context) {
                                $registrar->invalidateModelRoleCacheForIdentityAfterMutation(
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

            $registrar->forgetLoadedRelationProvenance($model, 'roles');
        });
    }

    /**
     * Get the role model class.
     *
     * @return class-string<Model&Role>
     */
    public function getRoleClass(): string
    {
        if (! $this->roleClass) {
            $this->roleClass = $this->permissionRegistrar()->getRoleClass();
        }

        return $this->roleClass;
    }

    /**
     * A model may have multiple roles.
     *
     * @return BelongsToMany<Model&Role, $this, *>
     */
    public function roles(): BelongsToMany
    {
        return $this->roleAssignmentRelation();
    }

    /**
     * Build the role assignment relation for a captured context.
     *
     * @return BelongsToMany<Model&Role, $this, *>
     */
    protected function roleAssignmentRelation(
        ?PermissionRelationContext $context = null,
    ): BelongsToMany {
        $registrar = $this->permissionRegistrar();
        $teamScoped = $registrar->teams && ! $this instanceof Permission;

        $relation = $this->permissionMorphToMany(
            Config::roleModel(),
            Config::modelHasRolesTable(),
            Config::morphKey(),
            $registrar->pivotRole,
            'roles',
            teamScoped: $teamScoped,
            context: $context,
        );

        if (! $teamScoped) {
            return $relation;
        }

        $teamField = Config::rolesTable() . '.' . $registrar->teamsKey;
        $team = $context === null
            ? $registrar->getPermissionsTeamId()
            : $context->team;

        return $relation->where(
            fn ($query) => $query->whereNull($teamField)->orWhere($teamField, $team),
        );
    }

    /**
     * Get cached role assignments for this model.
     *
     * @return Collection<int, Model&Role>
     */
    protected function getCachedRoles(): Collection
    {
        $model = $this;
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);

        $this->forgetStalePermissionRelation($registrar, 'roles');

        if ($this instanceof Permission || ! $model->exists || $this->relationLoaded('roles')) {
            return $this->relationCollection($this, 'roles');
        }

        $roleKey = Guard::getModelKeyName($this->getRoleClass());
        $assignments = $registrar->rememberModelRoleAssignments(
            $model,
            fn (): array => $this->roleAssignmentRelation($context)
                ->get()
                ->map(fn (Model $role): array => [$roleKey => $role->getKey()])
                ->values()
                ->all(),
        );

        if ($assignments === [] && $this->getRoleClass() === $registrar->getRoleClass()) {
            return new EloquentCollection;
        }

        // @phpstan-ignore return.type (the registrar returns models of the validated role class)
        return $registrar
            ->getRoles([$roleKey => array_column($assignments, $roleKey)], false, $this->getRoleClass())
            ->values();
    }

    /**
     * Scope the model query to certain roles only.
     *
     * @param Builder<static> $query
     * @param RoleSelection $roles
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (callers can apply the role filter directly to a builder)
    public function scopeRole(
        Builder $query,
        array|Collection|int|Role|string|UnitEnum $roles,
        ?string $guard = null,
        bool $without = false,
    ): Builder {
        if ($roles instanceof Collection) {
            /** @var array<array-key, RoleValue> $roles */
            $roles = $roles->all();
        }

        $partition = $this->permissionRegistrar()->resolvePartition();

        $roles = array_map(function ($role) use ($guard, $partition) {
            if ($role instanceof Role) {
                $this->ensureRoleMatchesPartition($role, $partition);

                return $role;
            }

            $role = enum_value($role);

            $method = is_int($role) || PermissionRegistrar::isUid($role) ? 'findById' : 'findByName';

            $role = $this->getRoleClass()::{$method}(
                $role,
                $guard === null || $guard === '' ? $this->getDefaultGuardName() : $guard
            );
            $this->ensureRoleMatchesPartition($role, $partition);

            return $role;
        }, Arr::wrap($roles));

        $key = Guard::getModelKeyName($this->getRoleClass());
        $roleIds = array_map(
            // @phpstan-ignore argument.type (an enum is never a role model)
            fn ($role) => $this->requireModelKey($role),
            $roles,
        );

        return $query->{! $without ? 'whereHas' : 'whereDoesntHave'}(
            'roles',
            fn (Builder $subQuery) => $subQuery
                ->whereIn(Config::rolesTable() . ".{$key}", $roleIds)
        );
    }

    /**
     * Scope the model query to only those without certain roles.
     *
     * @param Builder<static> $query
     * @param RoleSelection $roles
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (callers can exclude roles directly on a supplied builder)
    public function scopeWithoutRole(Builder $query, array|Collection|int|Role|string|UnitEnum $roles, ?string $guard = null): Builder
    {
        return $this->scopeRole($query, $roles, $guard, true);
    }

    /**
     * A model may be part of multiple teams.
     *
     * When the teams feature is disabled this returns an empty BelongsToMany so
     * tooling that introspects model relations (e.g. ide-helper:models) does not
     * break. Querying it is a no-op and produces no rows, and attaching, detaching,
     * syncing, saving or creating through it throws.
     *
     * @return BelongsToMany<covariant Model, $this, *, *>
     */
    public function teams(): BelongsToMany
    {
        if (! Config::teamsEnabled()) {
            // Reusing permissions() with a false predicate would still let pivot writes change direct permissions.
            $permission = $this->newRelatedInstance(Config::permissionModel());

            $relation = new DisabledTeamsMorphToMany(
                $permission->newQuery(),
                $this,
                Config::MORPH_NAME,
                Config::modelHasPermissionsTable(),
                Config::morphKey(),
                $this->permissionRegistrar()->pivotPermission,
                $this->getKeyName(),
                $permission->getKeyName(),
                'teams',
            );

            $relation->whereRaw('1 = 0');

            return $relation;
        }

        $relation = $this->permissionMorphToMany(
            Config::teamModel(),
            Config::modelHasRolesTable(),
            Config::morphKey(),
            Config::teamForeignKey(),
            'teams',
        );

        $relation->distinct();

        return $relation;
    }

    /**
     * Scope the model query to certain teams only.
     *
     * @param Builder<static> $query
     * @param TeamSelection $teams
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (callers can apply the team filter directly to a builder)
    public function scopeTeam(Builder $query, array|Collection|int|Model|string $teams, bool $without = false): Builder
    {
        $teamModel = Config::teamModel();

        if ($teams instanceof Collection) {
            $teams = $teams->all();
        }

        $teamIds = array_map(
            fn ($team) => $team instanceof $teamModel ? $this->requireModelKey($team) : $team,
            Arr::wrap($teams),
        );

        $pivotTable = Config::modelHasRolesTable();
        $morphKey = Config::morphKey();
        $teamsKey = Config::teamForeignKey();
        $partition = $this->permissionRegistrar()->resolvePartition();

        $query->{! $without ? 'whereExists' : 'whereNotExists'}(
            function ($subQuery) use ($pivotTable, $morphKey, $query, $teamsKey, $teamIds, $partition) {
                $subQuery->from($pivotTable)
                    ->whereColumn($morphKey, $query->qualifyColumn($query->getModel()->getQualifiedKeyName()))
                    ->where(Config::MORPH_TYPE, $query->getModel()->getMorphClass())
                    ->whereIn($teamsKey, $teamIds);

                if ($partition) {
                    $subQuery->where($partition->column, $partition->value);
                }
            }
        );

        return $query;
    }

    /**
     * Scope the model query to those without certain teams.
     *
     * @param Builder<static> $query
     * @param TeamSelection $teams
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (callers can exclude teams directly on a supplied builder)
    public function scopeWithoutTeam(Builder $query, array|Collection|int|Model|string $teams): Builder
    {
        return $this->scopeTeam($query, $teams, true);
    }

    /**
     * Returns array of role ids.
     *
     * @param RoleAssignment $roles
     * @return list<int|string>
     */
    private function collectRoles(
        mixed $roles,
        ?PermissionPartition $partition,
    ): array {
        $keys = [];

        foreach (Arr::flatten(Arr::wrap($roles)) as $role) {
            if ($role === null || $role === '') {
                continue;
            }

            $role = $this->getStoredRole($role, $partition);
            $roleKey = $this->requireModelKey($role);

            if (! in_array($roleKey, $keys, true)) {
                $this->ensureModelSharesGuard($role);
                $keys[] = $roleKey;
            }
        }

        return $keys;
    }

    /**
     * Assign the given role to the model.
     *
     * @param RoleAssignment ...$roles
     * @return $this
     */
    public function assignRole(array|Collection|int|Role|string|UnitEnum|null ...$roles): static
    {
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);
        $registrar->ensureMutationAllowed($context, $this->roleAssignmentTable());
        $roles = $this->collectRoles($roles, $context->partition);

        if ($roles === []) {
            $this->dispatchRoleAttachedEvent($roles);

            return $this;
        }

        if (! $this->exists) {
            $this->queueRoleAssignments($roles, $context, $registrar->getAssignmentPivotClass($this, 'roles'));
            $this->dispatchRoleAttachedEvent($roles);

            return $this;
        }

        $this->requireModelKey($this);

        $relation = $this->roles();
        $context = $this->permissionRelationContext($relation);
        $relatedPivotKey = $relation->getRelatedPivotKeyName();

        $currentRoles = $this->readCurrentAssignmentPivots($relation, [$relatedPivotKey], $roles)
            ->map(fn (object $pivot): int|string => $this->normalizeRelatedPivotId(
                $relation,
                $pivot->{$relatedPivotKey},
            ))
            ->all();
        $attachedRoles = array_values(array_filter(
            $roles,
            fn (int|string $role): bool => ! in_array($role, $currentRoles, true),
        ));

        if ($attachedRoles === []) {
            $this->dispatchRoleAttachedEvent($roles);

            return $this;
        }

        $relation->attach($attachedRoles, $this->roleAssignmentPivot($context));
        $this->unsetRelation('roles');
        $this->invalidateRoleAssignmentCaches($registrar, $context);
        $this->dispatchRoleAttachedEvent($roles);

        return $this;
    }

    /**
     * Queue role assignments until the model is saved.
     *
     * @param array<int, int|string> $roles
     * @param class-string<Pivot> $pivotClass
     */
    protected function queueRoleAssignments(
        array $roles,
        PermissionRelationContext $context,
        string $pivotClass,
    ): void {
        $identity = $context->identity();
        $queuedRoles = $this->queuedRoleAssignments[$identity]['roles'] ?? [];

        foreach ($roles as $role) {
            if (! in_array($role, $queuedRoles, true)) {
                $queuedRoles[] = $role;
            }
        }

        $this->queuedRoleAssignments[$identity] = [
            'roles' => $queuedRoles,
            'context' => $context,
            'pivotClass' => $pivotClass,
        ];
    }

    /**
     * Replace role assignments queued for a captured context.
     *
     * @param array<int, int|string> $roles
     * @param class-string<Pivot> $pivotClass
     */
    protected function replaceQueuedRoleAssignments(
        array $roles,
        PermissionRelationContext $context,
        string $pivotClass,
    ): void {
        unset($this->queuedRoleAssignments[$context->identity()]);

        if ($roles !== []) {
            $this->queueRoleAssignments($roles, $context, $pivotClass);
        }
    }

    /**
     * Remove role assignments queued for a captured context.
     *
     * @param array<int, int|string> $roles
     */
    protected function removeQueuedRoleAssignments(
        array $roles,
        PermissionRelationContext $context,
    ): void {
        $identity = $context->identity();

        if (! isset($this->queuedRoleAssignments[$identity])) {
            return;
        }

        $remainingRoles = array_values(array_filter(
            $this->queuedRoleAssignments[$identity]['roles'],
            fn (int|string $role): bool => ! in_array($role, $roles, true),
        ));

        if ($remainingRoles === []) {
            unset($this->queuedRoleAssignments[$identity]);

            return;
        }

        $this->queuedRoleAssignments[$identity]['roles'] = $remainingRoles;
    }

    private function hasQueuedPermissionAssignments(): bool
    {
        return $this->queuedRoleAssignments !== [] || $this->queuedPermissionAssignments !== [];
    }

    /**
     * Flush all assignments queued before the model was saved.
     */
    protected function flushQueuedPermissionAssignments(): void
    {
        if (! $this->hasQueuedPermissionAssignments()) {
            return;
        }

        $roleAssignments = $this->queuedRoleAssignments;
        $permissionAssignments = $this->queuedPermissionAssignments;
        $registrar = $this->permissionRegistrar();

        $registrar->getPermissionConnection()->transaction(function () use ($registrar, $roleAssignments, $permissionAssignments): void {
            foreach ($roleAssignments as $assignment) {
                $registrar->withPartitionWriteContext($assignment['context']->partition, function () use ($assignment): void {
                    $relation = $this->roleAssignmentRelation($assignment['context']);

                    if ($assignment['pivotClass'] !== Pivot::class) {
                        $relation->using($assignment['pivotClass']);
                    }

                    $relation->attach($assignment['roles'], $this->roleAssignmentPivot($assignment['context']));
                });
            }

            $this->attachQueuedPermissionAssignments($permissionAssignments);
        });

        $this->queuedRoleAssignments = [];
        $this->queuedPermissionAssignments = [];

        if ($roleAssignments !== []) {
            $this->unsetRelation('roles');
        }

        if ($permissionAssignments !== []) {
            $this->unsetRelation('permissions');
        }

        foreach ($roleAssignments as $assignment) {
            $this->invalidateRoleAssignmentCaches($registrar, $assignment['context']);
        }

        foreach ($permissionAssignments as $assignment) {
            $this->invalidatePermissionAssignmentCaches($registrar, $assignment['context']);
        }
    }

    /**
     * Invalidate the caches a role assignment change affects.
     */
    private function invalidateRoleAssignmentCaches(
        PermissionRegistrar $registrar,
        PermissionRelationContext $context,
    ): void {
        if ($this instanceof Permission) {
            $registrar->invalidatePermissionCatalogAfterMutation($context->partition);

            return;
        }

        $registrar->invalidateModelRoleCacheAfterMutation($this, $context->partition, $context->team);
    }

    /**
     * Dispatch the role attached event when enabled and listened for.
     *
     * @param array<int, int|string> $roles
     */
    protected function dispatchRoleAttachedEvent(array $roles): void
    {
        if (! $this->roleAttachedEventIsListenedFor()) {
            return;
        }

        $this->eventDispatcher()->dispatch(new RoleAttachedEvent($this, $roles));
    }

    /**
     * Determine whether the role attached event has listeners.
     */
    protected function roleAttachedEventIsListenedFor(): bool
    {
        return Config::eventsEnabled()
            && $this->eventDispatcher()->hasListeners(RoleAttachedEvent::class);
    }

    /**
     * Revoke the given role from the model.
     *
     * @param RoleAssignment ...$role
     * @return $this
     */
    public function removeRole(array|Collection|int|Role|string|UnitEnum|null ...$role): static
    {
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);
        $registrar->ensureMutationAllowed($context, $this->roleAssignmentTable());
        $roles = $this->collectRoles($role, $context->partition);

        if ($roles === []) {
            $this->dispatchRoleDetachedEvent($roles);

            return $this;
        }

        if (! $this->exists) {
            $this->removeQueuedRoleAssignments($roles, $context);
            $this->dispatchRoleDetachedEvent($roles);

            return $this;
        }

        $this->requireModelKey($this);

        $relation = $this->roles();

        if ($relation->detach($roles) > 0) {
            $this->unsetRelation('roles');
            $this->invalidateRoleAssignmentCaches($registrar, $this->permissionRelationContext($relation));
        }

        $this->dispatchRoleDetachedEvent($roles);

        return $this;
    }

    /**
     * Dispatch the role detached event when enabled and listened for.
     *
     * @param array<int, int|string> $roles
     */
    protected function dispatchRoleDetachedEvent(array $roles): void
    {
        if (! $this->roleDetachedEventIsListenedFor()) {
            return;
        }

        $this->eventDispatcher()->dispatch(new RoleDetachedEvent($this, $roles));
    }

    /**
     * Determine whether the role detached event has listeners.
     */
    protected function roleDetachedEventIsListenedFor(): bool
    {
        return Config::eventsEnabled()
            && $this->eventDispatcher()->hasListeners(RoleDetachedEvent::class);
    }

    /**
     * Remove all current roles and set the given ones.
     *
     * @param RoleAssignment ...$roles
     * @return $this
     */
    public function syncRoles(array|Collection|int|Role|string|UnitEnum|null ...$roles): static
    {
        $registrar = $this->permissionRegistrar();
        $context = $this->assignmentContext($registrar);
        $registrar->ensureMutationAllowed($context, $this->roleAssignmentTable());
        $roles = $this->collectRoles($roles, $context->partition);

        if (! $this->exists) {
            $this->replaceQueuedRoleAssignments($roles, $context, $registrar->getAssignmentPivotClass($this, 'roles'));
            $this->dispatchRoleAttachedEvent($roles);

            return $this;
        }

        $this->requireModelKey($this);

        $relation = $this->roles();
        $context = $this->permissionRelationContext($relation);
        $relatedPivotKey = $relation->getRelatedPivotKeyName();
        $currentRoles = $this->readCurrentAssignmentPivots($relation, [$relatedPivotKey])
            ->map(fn (object $pivot): int|string => $this->normalizeRelatedPivotId(
                $relation,
                $pivot->{$relatedPivotKey},
            ))
            ->all();
        $currentRolesByIdentity = $this->indexAssignmentIds($currentRoles);
        $desiredRolesByIdentity = $this->indexAssignmentIds($roles);
        $rolesToDetach = array_values(array_diff_key($currentRolesByIdentity, $desiredRolesByIdentity));
        $rolesToAttach = array_values(array_diff_key($desiredRolesByIdentity, $currentRolesByIdentity));
        $detachedEventRoles = $this->roleDetachedEventIsListenedFor() ? $currentRoles : [];

        if ($rolesToDetach !== [] || $rolesToAttach !== []) {
            $registrar->getPermissionConnection()->transaction(function () use ($context, $relation, $rolesToAttach, $rolesToDetach): void {
                if ($rolesToDetach !== []) {
                    $relation->detach($rolesToDetach, false);
                }

                if ($rolesToAttach !== []) {
                    $relation->attach($rolesToAttach, $this->roleAssignmentPivot($context), false);
                }

                $relation->touchIfTouching();
            });

            $this->unsetRelation('roles');
            $this->invalidateRoleAssignmentCaches($registrar, $context);
        }

        if ($detachedEventRoles !== []) {
            $this->dispatchRoleDetachedEvent($detachedEventRoles);
        }

        $this->dispatchRoleAttachedEvent($roles);

        return $this;
    }

    /**
     * Determine if the model has (one of) the given role(s).
     *
     * @param RoleInput $roles
     */
    public function hasRole(array|Collection|int|Role|string|UnitEnum $roles, ?string $guard = null): bool
    {
        if (is_string($roles) && str_contains($roles, '|')) {
            $roles = $this->convertPipeToArray($roles);
        }

        if (is_array($roles)) {
            foreach ($roles as $role) {
                if ($this->hasRole($role, $guard)) {
                    return true;
                }
            }

            return false;
        }

        if ($roles instanceof Collection && ! $roles instanceof EloquentCollection) {
            return $this->hasRole($roles->all(), $guard);
        }

        $roleCollection = $this->getCachedRoles();
        $hasGuard = $guard !== null && $guard !== '';

        if ($roles instanceof EloquentCollection) {
            // @phpstan-ignore argument.type (an Eloquent collection holds models, never nested lists)
            $this->ensureRoleCollectionMatchesPartition($roles);

            return $roles->intersect(
                $hasGuard ? $roleCollection->whereStrict('guard_name', $guard) : $roleCollection
            )->isNotEmpty();
        }

        // An enum names a role, even when its value is an integer or a UUID.
        $byKey = $roles instanceof Role || is_int($roles) || PermissionRegistrar::isUid($roles);
        if ($roles instanceof Role) {
            /** @var Model&Role $roles */
            $this->ensureRoleMatchesPartition($roles, $this->permissionRegistrar()->resolvePartition());
            $expected = (string) $this->requireModelKey($roles);
        } else {
            $expected = (string) enum_value($roles);
        }

        foreach ($roleCollection as $role) {
            if ($hasGuard && $this->roleAttribute($role, 'guard_name') !== $guard) {
                continue;
            }

            $value = $byKey ? $this->requireModelKey($role) : $this->roleAttribute($role, 'name');
            if ((string) $value === $expected) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read a role attribute as pluck and whereStrict would.
     */
    private function roleAttribute(Model $role, string $key): mixed
    {
        return enum_value($role[$key] ?? null);
    }

    /**
     * Determine if the model has any of the given role(s).
     *
     * Alias to hasRole() but without Guard controls
     *
     * @param RoleInput ...$roles
     */
    public function hasAnyRole(array|Collection|int|Role|string|UnitEnum ...$roles): bool
    {
        return $this->hasRole($roles);
    }

    /**
     * Determine if the model has all of the given role(s).
     *
     * @param array<array-key, (Model&Role)|string|UnitEnum>|Collection<array-key, (Model&Role)|string|UnitEnum>|(Model&Role)|string|UnitEnum $roles
     */
    public function hasAllRoles(array|Collection|Role|string|UnitEnum $roles, ?string $guard = null): bool
    {
        if (is_string($roles) && str_contains($roles, '|')) {
            $roles = $this->convertPipeToArray($roles);
        }

        // Enums reach the name comparison below unconverted. Converting one here would
        // send a UUID value to hasRole() as a string, which it looks up as a role key.
        if (is_string($roles) || $roles instanceof Role) {
            return $this->hasRole($roles, $guard);
        }

        if ($roles instanceof UnitEnum) {
            $roles = [$roles];
        }

        $this->ensureRoleCollectionMatchesPartition($roles);

        $names = [];
        foreach ($roles as $role) {
            if ($role instanceof Role) {
                if (! $this->hasRole($role, $guard)) {
                    return false;
                }
            } else {
                $names[(string) enum_value($role)] = true;
            }
        }

        if ($names === []) {
            return true;
        }

        if ($guard !== null && $guard !== '') {
            foreach ($this->getCachedRoles() as $role) {
                if ($role->guard_name === $guard) {
                    unset($names[(string) enum_value($role->name)]);
                }
            }
        } else {
            foreach ($this->getRoleNames() as $name) {
                unset($names[(string) enum_value($name)]);
            }
        }

        return $names === [];
    }

    /**
     * Determine if the model has exactly all of the given role(s).
     *
     * @param array<array-key, (Model&Role)|string|UnitEnum>|Collection<array-key, (Model&Role)|string|UnitEnum>|(Model&Role)|string|UnitEnum $roles
     */
    public function hasExactRoles(array|Collection|Role|string|UnitEnum $roles, ?string $guard = null): bool
    {
        $roleCollection = $this->getCachedRoles();

        if ($guard !== null && $guard !== '') {
            $roleCollection = $roleCollection->whereStrict('guard_name', $guard);
        }

        if (is_string($roles) && str_contains($roles, '|')) {
            $roles = $this->convertPipeToArray($roles);
        }

        if (! is_array($roles) && ! $roles instanceof Collection) {
            $roles = [$roles];
        }

        $this->ensureRoleCollectionMatchesPartition($roles);

        $count = count($roles);
        if ($roleCollection->count() !== $count || ! $this->hasAllRoles($roles, $guard)) {
            return false;
        }

        if ($count <= 1) {
            return true;
        }

        // A role model and a name can both match the same assignment. Match each assignment only once.
        $keys = $names = [];
        foreach ($roles as $role) {
            if ($role instanceof Role) {
                /** @var Model&Role $role */
                $key = $this->requireModelKey($role);
                if (isset($keys[$key])) {
                    return false;
                }
                $keys[$key] = true;
            } else {
                $name = (string) enum_value($role);
                $names[$name] = ($names[$name] ?? 0) + 1;
            }
        }

        foreach ($roleCollection as $role) {
            if ($keys !== []) {
                $key = $this->requireModelKey($role);
                if (isset($keys[$key])) {
                    unset($keys[$key]);
                    continue;
                }
            }

            $name = (string) enum_value($role->name);
            if (($names[$name] ?? 0) === 0) {
                return false;
            }

            --$names[$name];
        }

        return true;
    }

    /**
     * Return allowed permissions directly assigned to the model.
     *
     * @return Collection<int, Model&Permission>
     */
    public function getDirectPermissions(): Collection
    {
        return $this->directPermissionsForModelResult()
            ->reject(fn (Model $permission): bool => $this->pivotIsDenied($permission))
            ->values();
    }

    /**
     * Get the role names.
     *
     * @return Collection<int, string|UnitEnum>
     */
    public function getRoleNames(): Collection
    {
        return $this->getCachedRoles()->pluck('name');
    }

    /**
     * Get the assignment table targeted by role mutations on this model.
     */
    private function roleAssignmentTable(): string
    {
        return $this instanceof Permission
            ? Config::roleHasPermissionsTable()
            : Config::modelHasRolesTable();
    }

    /**
     * Get a stored role instance.
     *
     * @return Model&Role
     */
    protected function getStoredRole(
        int|Role|string|UnitEnum $role,
        ?PermissionPartition $partition = null,
    ): Role {
        $partition ??= $this->permissionRegistrar()->resolvePartition();
        $role = enum_value($role);

        if (is_int($role) || PermissionRegistrar::isUid($role)) {
            $role = $this->getRoleClass()::findById($role, $this->getDefaultGuardName());
            $this->ensureRoleMatchesPartition($role, $partition);

            return $role;
        }

        if (is_string($role)) {
            $role = $this->getRoleClass()::findByName($role, $this->getDefaultGuardName());
            $this->ensureRoleMatchesPartition($role, $partition);

            return $role;
        }

        $this->ensureRoleMatchesPartition($role, $partition);

        return $role;
    }

    /**
     * Build role assignment pivot attributes for a captured context.
     *
     * @return array<string, null|int|string>
     */
    private function roleAssignmentPivot(PermissionRelationContext $context): array
    {
        $pivot = [];

        if ($context->partition) {
            $pivot[$context->partition->column] = $context->partition->value;
        }

        if ($context->teamScoped) {
            $pivot[$this->permissionRegistrar()->teamsKey] = $context->team;
        }

        return $pivot;
    }

    /**
     * Ensure a supplied role belongs to the captured partition.
     */
    private function ensureRoleMatchesPartition(Role $role, ?PermissionPartition $partition): void
    {
        if ($partition) {
            /** @var Model&Role $role */
            $this->permissionRegistrar()->ensureModelMatchesPartition($role, $partition);
        }
    }

    /**
     * Ensure supplied Role models belong to the current permission partition.
     *
     * @param array<array-key, RoleValue>|Collection<array-key, RoleValue> $roles
     */
    private function ensureRoleCollectionMatchesPartition(array|Collection $roles): void
    {
        if (! PermissionRegistrar::partitioningEnabled()) {
            return;
        }

        foreach ($roles as $role) {
            if ($role instanceof Role) {
                $partition ??= $this->permissionRegistrar()->resolvePartition();
                $this->ensureRoleMatchesPartition($role, $partition);
            }
        }
    }

    /**
     * Convert a pipe-delimited role string to an array.
     *
     * @return list<string>
     */
    protected function convertPipeToArray(string $pipeString): array
    {
        $pipeString = trim($pipeString);

        if (strlen($pipeString) <= 2) {
            return [str_replace('|', '', $pipeString)];
        }

        $quoteCharacter = substr($pipeString, 0, 1);
        $endCharacter = substr($pipeString, -1, 1);

        if ($quoteCharacter !== $endCharacter) {
            return explode('|', $pipeString);
        }

        if (! in_array($quoteCharacter, ["'", '"'], true)) {
            return explode('|', $pipeString);
        }

        return explode('|', trim($pipeString, $quoteCharacter));
    }
}
