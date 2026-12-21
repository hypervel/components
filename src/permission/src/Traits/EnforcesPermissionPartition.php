<?php

declare(strict_types=1);

namespace Hypervel\Permission\Traits;

use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Exceptions\PermissionPartitionViolation;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\PermissionRelationContext;
use Hypervel\Support\Collection;

use function array_key_exists;
use function array_replace;

trait EnforcesPermissionPartition
{
    protected PermissionRegistrar $permissionPartitionRegistrar;

    protected PermissionRelationContext $permissionRelationContext;

    protected ?ConnectionInterface $permissionPivotConnection = null;

    /**
     * Initialize the permission partition relation state.
     */
    protected function initializePermissionPartitionRelation(
        PermissionRegistrar $registrar,
        PermissionRelationContext $context,
    ): void {
        $this->permissionPartitionRegistrar = $registrar;
        $this->permissionRelationContext = $context;
    }

    /**
     * Get the relation's captured permission context.
     */
    public function getPermissionRelationContext(): PermissionRelationContext
    {
        return $this->permissionRelationContext;
    }

    /**
     * Get the connection that owns permission pivots.
     */
    protected function getPivotConnection(): ConnectionInterface
    {
        // newPivot() asks for this once per hydrated pivot, and resolving it constructs a permission model.
        return $this->permissionPivotConnection ??= $this->permissionPartitionRegistrar->getPermissionConnection();
    }

    /**
     * Format attachment records once for the batch after verifying mutation permissions.
     *
     * @param array<array-key, mixed> $ids
     * @param array<string, mixed> $attributes
     * @return list<array<string, mixed>>
     */
    protected function formatAttachRecords(array $ids, array $attributes): array
    {
        $this->ensureMutationAllowedForPivot();

        return parent::formatAttachRecords($ids, $attributes);
    }

    /**
     * Format an attachment record without allowing partition overrides.
     */
    protected function formatAttachRecord(
        int|string $key,
        mixed $value,
        array $attributes,
        bool $hasTimestamps,
    ): array {
        $partition = $this->permissionRelationContext->partition;

        if (! $partition) {
            return parent::formatAttachRecord($key, $value, $attributes, $hasTimestamps);
        }

        [, $mergedAttributes] = $this->extractAttachIdAndAttributes($key, $value, $attributes);
        $this->ensurePivotMatchesPermissionPartition($mergedAttributes);

        return array_replace(
            parent::formatAttachRecord($key, $value, $attributes, $hasTimestamps),
            [$partition->column => $partition->value],
        );
    }

    /**
     * Update an existing pivot without allowing partition movement.
     */
    public function updateExistingPivot(mixed $id, array $attributes, bool $touch = true): int
    {
        $this->ensureMutationAllowedForPivot();
        $partition = $this->permissionRelationContext->partition;

        if (! $partition) {
            return parent::updateExistingPivot($id, $attributes, $touch);
        }

        $this->ensurePivotMatchesPermissionPartition($attributes);
        unset($attributes[$partition->column]);

        return parent::updateExistingPivot($id, $attributes, $touch);
    }

    /**
     * Detach pivot records within the captured permission context.
     */
    public function detach(mixed $ids = null, bool $touch = true): int
    {
        $this->ensureMutationAllowedForPivot();

        return parent::detach($ids, $touch);
    }

    /**
     * Get and mark lazily loaded relation results.
     */
    public function getResults(): Collection
    {
        $results = parent::getResults();

        if ($this->relationName !== null) {
            $this->permissionPartitionRegistrar->markLoadedRelation(
                $this->parent,
                $this->relationName,
                $results,
                $this->permissionRelationContext,
            );
        }

        return $results;
    }

    /**
     * Match and mark eager-loaded relation collections.
     *
     * @param array<int, Model> $models
     * @return array<int, Model>
     */
    public function match(array $models, EloquentCollection $results, string $relation): array
    {
        $models = parent::match($models, $results, $relation);

        // Models without results keep the empty collection initRelation() gave them, so they are marked too.
        foreach ($models as $model) {
            $this->permissionPartitionRegistrar->markLoadedRelation(
                $model,
                $relation,
                $model->getRelation($relation),
                $this->permissionRelationContext,
            );
        }

        return $models;
    }

    /**
     * Reject conflicting caller-supplied partition attributes.
     *
     * @param array<string, mixed> $attributes
     */
    protected function ensurePivotMatchesPermissionPartition(array $attributes): void
    {
        $partition = $this->permissionRelationContext->partition;

        if ($partition
            && array_key_exists($partition->column, $attributes)
            && ! $partition->matches($attributes[$partition->column])) {
            throw PermissionPartitionViolation::forPivot(
                $partition,
                $attributes[$partition->column],
            );
        }
    }

    /**
     * Ensure a pivot mutation is allowed for the captured partition and team.
     */
    private function ensureMutationAllowedForPivot(): void
    {
        $this->permissionPartitionRegistrar->ensureMutationAllowed(
            $this->permissionRelationContext,
            $this->table,
        );
    }
}
