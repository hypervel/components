<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Integrations\Tenancy;

use Hypervel\ActivityLog\Actions\CleanActivityLogAction;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\TenancyManager;

use function array_keys;
use function array_push;
use function is_string;

class TenantCleanActivityLogAction extends CleanActivityLogAction
{
    public function __construct(
        ActivityLogConfiguration $configuration,
        protected TenancyManager $tenancy,
        protected TenancyIntegration $tenancyIntegration,
    ) {
        parent::__construct($configuration);
    }

    /**
     * Delete expired activities for console maintenance under the selected tenant or central bypass.
     */
    public function executeForMaintenance(int $maxAgeInDays, ?string $logName = null): int
    {
        if ($this->tenancy->hasTenant()) {
            if ($this->tenancy->isBypassed()) {
                return $this->tenancy->forTenant(
                    $this->tenancy->tenantOrFail(),
                    fn (): int => $this->execute($maxAgeInDays, $logName),
                );
            }

            return $this->execute($maxAgeInDays, $logName);
        }

        return $this->tenancy->withoutTenantScope(
            fn (): int => $this->execute($maxAgeInDays, $logName),
        );
    }

    /**
     * Delete old activities in bounded batches while respecting tenant write freezes.
     */
    protected function deleteOldActivities(string $cutOffDate, ?string $logName): int
    {
        $activity = $this->configuration->activityModelInstance();

        if (! $this->tenancy->isBypassed()) {
            if ($this->tenancy->hasTenant()) {
                $this->tenancy->ensureTenantWriteAllowed($activity::class);
            }

            return parent::deleteOldActivities($cutOffDate, $logName);
        }

        if ($this->tenancyIntegration->sharesTenantDatabase($activity->getConnection())) {
            return parent::deleteOldActivities($cutOffDate, $logName);
        }

        return $this->deleteOldActivitiesOnSeparateConnection($activity, $cutOffDate, $logName);
    }

    /**
     * Create a fresh query for activities eligible for deletion.
     *
     * @return EloquentBuilder<Model>
     */
    protected function newEligibleQuery(
        Model $activity,
        string $createdAtColumn,
        string $cutOffDate,
        ?string $logName,
    ): EloquentBuilder {
        $query = parent::newEligibleQuery($activity, $createdAtColumn, $cutOffDate, $logName);

        if (! $this->tenancy->isBypassed()) {
            return $query;
        }

        $tenantModel = $this->tenancyIntegration->newTenantModel();
        $tenantTable = $tenantModel->getTable();
        $tenantKey = $tenantModel->getKeyName();
        $activityTenantColumn = $activity->qualifyColumn('tenant_id');

        $query->whereExists(static function (QueryBuilder $subquery) use (
            $tenantTable,
            $tenantKey,
            $activityTenantColumn,
        ): void {
            $subquery->selectRaw('1')
                ->from($tenantTable)
                ->whereColumn("{$tenantTable}.{$tenantKey}", $activityTenantColumn)
                ->where("{$tenantTable}.status", '!=', TenantStatus::Archived->value)
                ->whereNull("{$tenantTable}.purge_started_at")
                ->where(static function (QueryBuilder $nested) use ($tenantTable): void {
                    $nested->where("{$tenantTable}.status", '!=', TenantStatus::Provisioning->value)
                        ->orWhereNull("{$tenantTable}.imported_manifest_hash");
                });
        });

        return $query;
    }

    /**
     * Clean expired activities on a separate database connection using raw cursor pages and locked owner checks.
     */
    protected function deleteOldActivitiesOnSeparateConnection(
        Model $activity,
        string $cutOffDate,
        ?string $logName,
    ): int {
        $createdAtColumn = $activity->getCreatedAtColumn()
            ?? throw InvalidConfiguration::activityModelDoesNotHaveCreatedAtColumn(
                $activity::class,
            );
        $key = $activity->getKeyName()
            ?? throw InvalidConfiguration::activityModelDoesNotHavePrimaryKey($activity::class);
        $batchSize = $this->configuration->cleanBatchSize();
        $connection = $activity->getConnection();
        $qualifiedCreatedAt = $activity->qualifyColumn($createdAtColumn);
        $qualifiedKey = $activity->qualifyColumn($key);
        $qualifiedTenant = $activity->qualifyColumn('tenant_id');

        $deleted = 0;
        $cursor = null;

        while (true) {
            $cursorQuery = parent::newEligibleQuery(
                $activity,
                $createdAtColumn,
                $cutOffDate,
                $logName,
            )
                ->useWritePdo()
                ->toBase();

            if ($cursor !== null) {
                $cursorQuery->where(static function (QueryBuilder $nested) use (
                    $qualifiedCreatedAt,
                    $qualifiedKey,
                    $cursor,
                ): void {
                    $nested->where($qualifiedCreatedAt, '>', $cursor->__cursor_created_at)
                        ->orWhere(static function (QueryBuilder $tiebreaker) use (
                            $qualifiedCreatedAt,
                            $qualifiedKey,
                            $cursor,
                        ): void {
                            $tiebreaker->where($qualifiedCreatedAt, '=', $cursor->__cursor_created_at)
                                ->where($qualifiedKey, '>', $cursor->__cursor_key);
                        });
                });
            }

            $rows = $cursorQuery
                ->reorder($qualifiedCreatedAt)
                ->orderBy($qualifiedKey)
                ->limit($batchSize)
                ->select([
                    "{$qualifiedCreatedAt} as __cursor_created_at",
                    "{$qualifiedKey} as __cursor_key",
                    "{$qualifiedTenant} as __cursor_tenant_id",
                ])
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            $cursor = $rows->last();

            /** @var array<string, list<mixed>> $idsByOwner */
            $idsByOwner = [];

            foreach ($rows as $row) {
                $owner = $row->__cursor_tenant_id;

                if (is_string($owner) && $owner !== '') {
                    $idsByOwner[$owner][] = $row->__cursor_key;
                }
            }

            if ($idsByOwner === []) {
                continue;
            }

            $deleted += $this->tenancyIntegration->withinOwnerTransaction(
                $connection,
                $activity::class,
                array_keys($idsByOwner),
                function (array $writableOwners) use ($activity, $createdAtColumn, $cutOffDate, $logName, $idsByOwner): int {
                    $deletableIds = [];

                    foreach ($writableOwners as $ownerKey => $_tenant) {
                        array_push($deletableIds, ...$idsByOwner[$ownerKey]);
                    }

                    if ($deletableIds === []) {
                        return 0;
                    }

                    return parent::newEligibleQuery(
                        $activity,
                        $createdAtColumn,
                        $cutOffDate,
                        $logName,
                    )
                        ->whereKey($deletableIds)
                        ->delete();
                },
                requireAllWritable: false,
                coLocated: false,
            );
        }

        return $deleted;
    }
}
