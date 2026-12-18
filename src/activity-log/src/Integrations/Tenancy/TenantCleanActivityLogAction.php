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
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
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
     * Delete old activities in bounded cursor pages while locking owners through commit.
     */
    protected function deleteOldActivities(string $cutOffDate, ?string $logName): int
    {
        $activity = $this->configuration->activityModelInstance();
        $central = $this->tenancy->isBypassed();

        if (! $central && ! $this->tenancy->hasTenant()) {
            throw TenantContextMissingException::forQuery($activity::class);
        }

        if (! $central) {
            $this->tenancy->ensureTenantWriteAllowed($activity::class);
        }

        $createdAtColumn = $activity->getCreatedAtColumn()
            ?? throw InvalidConfiguration::activityModelDoesNotHaveCreatedAtColumn(
                $activity::class,
            );
        $key = $activity->getKeyName()
            ?? throw InvalidConfiguration::activityModelDoesNotHavePrimaryKey($activity::class);
        $batchSize = $this->configuration->cleanBatchSize();
        $connection = $activity->getConnection();
        $coLocated = $this->tenancyIntegration->sharesTenantDatabase($connection);
        $qualifiedCreatedAt = $activity->qualifyColumn($createdAtColumn);
        $qualifiedKey = $activity->qualifyColumn($key);
        $qualifiedTenant = $activity->qualifyColumn('tenant_id');

        $deleted = 0;
        $cursor = null;

        while (true) {
            $eligible = $this->newEligibleQuery(
                $activity,
                $createdAtColumn,
                $cutOffDate,
                $logName,
            );

            if ($central && $coLocated) {
                $this->whereWritableTenantExists($eligible, $qualifiedTenant);
            }

            $cursorQuery = $eligible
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

                    return $this->newEligibleQuery(
                        $activity,
                        $createdAtColumn,
                        $cutOffDate,
                        $logName,
                    )
                        ->whereKey($deletableIds)
                        ->delete();
                },
                requireAllWritable: ! $central,
                coLocated: $coLocated,
            );
        }

        return $deleted;
    }

    /**
     * Restrict a co-located central candidate query to currently writable owners so frozen history is skipped in SQL.
     *
     * @param EloquentBuilder<Model> $query
     */
    protected function whereWritableTenantExists(EloquentBuilder $query, string $activityTenantColumn): void
    {
        $tenantModel = $this->tenancyIntegration->newTenantModel();
        $tenantTable = $tenantModel->getTable();
        $tenantKey = $tenantModel->getKeyName();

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
    }
}
