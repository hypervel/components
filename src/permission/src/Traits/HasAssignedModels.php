<?php

declare(strict_types=1);

namespace Hypervel\Permission\Traits;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Query\Builder;
use Hypervel\Permission\Guard;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Permission\Support\PermissionPartition;
use Hypervel\Permission\Support\PermissionRelationContext;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;

use function array_diff;
use function count;
use function in_array;

trait HasAssignedModels
{
    use BuildsPermissionRelations;

    /**
     * Assign this role to the given models without removing existing assignments.
     *
     * @param array<int, int|Model|string>|Collection<int, int|Model|string>|int|Model|string $models
     * @param null|class-string<Model> $modelClass
     * @return $this
     */
    public function assignToModels(array|Collection|Model|int|string $models, ?string $modelClass = null): static
    {
        if (! $this->exists) {
            return $this;
        }

        $registrar = Container::getInstance()->make(PermissionRegistrar::class);
        $context = $this->assignedModelRelationContext($registrar);
        $registrar->ensureMutationAllowed($context, Config::modelHasRolesTable());
        $groupedModels = $this->groupModelsByMorphClass($models, $modelClass, $registrar, $context->partition);

        if ($groupedModels !== []) {
            $assignGroups = function () use ($context, $groupedModels): void {
                foreach ($groupedModels as $groupedModelClass => $ids) {
                    $relation = $this->relationForModel($groupedModelClass, $context);
                    $existingIds = $relation->newPivotQuery()
                        ->requireWriter()
                        ->whereIn(Config::morphKey(), $ids)
                        ->pluck(Config::morphKey())
                        ->all();
                    $missingIds = array_diff($ids, $existingIds);

                    if ($missingIds !== []) {
                        $relation->attach($missingIds);
                    }
                }
            };

            if (count($groupedModels) === 1) {
                $assignGroups();
            } else {
                $registrar->getPermissionConnection()->transaction($assignGroups);
            }
        }

        foreach ($groupedModels as $groupedModelClass => $ids) {
            $this->forgetAssignedModelCaches($registrar, $groupedModelClass, $ids, $context);
        }

        $this->unsetRelation('users');

        return $this;
    }

    /**
     * Remove this role from the given models.
     *
     * @param array<int, int|Model|string>|Collection<int, int|Model|string>|int|Model|string $models
     * @param null|class-string<Model> $modelClass
     * @return $this
     */
    public function removeFromModels(array|Collection|Model|int|string $models, ?string $modelClass = null): static
    {
        if (! $this->exists) {
            return $this;
        }

        $registrar = Container::getInstance()->make(PermissionRegistrar::class);
        $context = $this->assignedModelRelationContext($registrar);
        $registrar->ensureMutationAllowed($context, Config::modelHasRolesTable());
        $groupedModels = $this->groupModelsByMorphClass($models, $modelClass, $registrar, $context->partition);

        if ($groupedModels !== []) {
            $removeGroups = function () use ($context, $groupedModels): void {
                foreach ($groupedModels as $groupedModelClass => $ids) {
                    $this->relationForModel($groupedModelClass, $context)->detach($ids);
                }
            };

            if (count($groupedModels) === 1) {
                $removeGroups();
            } else {
                $registrar->getPermissionConnection()->transaction($removeGroups);
            }
        }

        foreach ($groupedModels as $groupedModelClass => $ids) {
            $this->forgetAssignedModelCaches($registrar, $groupedModelClass, $ids, $context);
        }

        $this->unsetRelation('users');

        return $this;
    }

    /**
     * Remove all current model associations and set the given ones.
     *
     * @param array<int, int|Model|string>|Collection<int, int|Model|string>|int|Model|string $models
     * @param null|class-string<Model> $modelClass
     * @return $this
     */
    public function syncModels(array|Collection|Model|int|string $models, ?string $modelClass = null): static
    {
        if (! $this->exists) {
            return $this;
        }

        $registrar = Container::getInstance()->make(PermissionRegistrar::class);
        $context = $this->assignedModelRelationContext($registrar);
        $registrar->ensureMutationAllowed($context, Config::modelHasRolesTable());
        $groupedModels = $this->groupModelsByMorphClass($models, $modelClass, $registrar, $context->partition);

        $registrar->getPermissionConnection()->transaction(function () use ($context, $groupedModels, $registrar): void {
            $registrar->rotateModelAssignmentCacheTokenAfterMutation($context->partition);

            $this->newPivotQueryForRole($context)->delete();

            foreach ($groupedModels as $groupedModelClass => $ids) {
                $this->relationForModel($groupedModelClass, $context)->attach($ids);
            }
        });

        $this->unsetRelation('users');

        return $this;
    }

    /**
     * Build a morphedByMany relation pointing to a specific model class.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $modelClass
     * @return MorphToMany<TRelatedModel, $this>
     */
    protected function relationForModel(
        string $modelClass,
        ?PermissionRelationContext $context = null,
    ): MorphToMany {
        return $this->permissionMorphToMany(
            $modelClass,
            Config::modelHasRolesTable(),
            Container::getInstance()->make(PermissionRegistrar::class)->pivotRole,
            Config::morphKey(),
            'users',
            inverse: true,
            teamScoped: Config::teamsEnabled(),
            context: $context,
        );
    }

    /**
     * Group the given models by class, deduplicating IDs within each class.
     *
     * @param array<int, int|Model|string>|Collection<int, int|Model|string>|int|Model|string $models
     * @param null|class-string<Model> $modelClass
     * @return array<class-string<Model>, list<int|string>>
     */
    private function groupModelsByMorphClass(
        array|Collection|Model|int|string $models,
        ?string $modelClass,
        PermissionRegistrar $registrar,
        ?PermissionPartition $partition,
    ): array {
        $grouped = [];

        foreach (Arr::flatten(Arr::wrap($models)) as $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if ($value instanceof Model) {
                if ($partition && isset($value->getAttributes()[$partition->column])) {
                    $registrar->ensureModelMatchesPartition($value, $partition);
                }

                $class = $value::class;
                $id = $this->requireAssignedModelKey($value);
            } else {
                $class = $defaultModelClass ??= $this->resolveDefaultModelClass($modelClass);
                $id = $value;
            }

            if (! in_array($id, $grouped[$class] ?? [], strict: true)) {
                $grouped[$class][] = $id;
            }
        }

        return $grouped;
    }

    /**
     * Get a required key for a reverse-assignment model.
     */
    private function requireAssignedModelKey(Model $model): mixed
    {
        $key = $model->getKey();

        if ($key === null) {
            throw new MissingAttributeException($model, $model->getKeyName());
        }

        return $key;
    }

    /**
     * Resolve the model class to use when raw ids are passed.
     *
     * @param null|class-string<Model> $modelClass
     * @return class-string<Model>
     */
    private function resolveDefaultModelClass(?string $modelClass): string
    {
        // @phpstan-ignore return.type (a guard without a user model fails on the return type)
        return $modelClass
            ?? Config::defaultModel()
            ?? getModelForGuard(Guard::getRoleOrPermissionGuard($this));
    }

    /**
     * Validate the owning role and capture its reverse assignment context.
     */
    private function assignedModelRelationContext(PermissionRegistrar $registrar): PermissionRelationContext
    {
        $this->requireAssignedModelKey($this);

        $partition = $registrar->resolvePartition();

        if ($partition) {
            $registrar->ensureModelMatchesPartition($this, $partition);
        }

        $teamScoped = Config::teamsEnabled();

        return new PermissionRelationContext(
            $partition,
            $teamScoped,
            $teamScoped ? $registrar->getPermissionsTeamId() : null,
        );
    }

    /**
     * Forget the exact role caches affected by a reverse assignment operation.
     *
     * @param class-string<Model> $modelClass
     * @param list<int|string> $ids
     */
    private function forgetAssignedModelCaches(
        PermissionRegistrar $registrar,
        string $modelClass,
        array $ids,
        PermissionRelationContext $context,
    ): void {
        $morphType = (new $modelClass)->getMorphClass();

        foreach ($ids as $id) {
            $registrar->invalidateModelRoleCacheForIdentityAfterMutation(
                $morphType,
                $id,
                $context->partition,
                $context->team,
            );
        }
    }

    /**
     * Build the raw pivot query used to replace this role's assignments.
     */
    private function newPivotQueryForRole(PermissionRelationContext $context): Builder
    {
        $registrar = Container::getInstance()->make(PermissionRegistrar::class);
        $query = $registrar->getPermissionConnection()
            ->table(Config::modelHasRolesTable())
            ->where($registrar->pivotRole, $this->getKey());

        if ($context->partition) {
            $query->where($context->partition->column, $context->partition->value);
        }

        if ($context->teamScoped) {
            $query->where(Config::teamForeignKey(), $context->team);
        }

        return $query;
    }
}
