<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Actions;

use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\CarbonImmutable;
use InvalidArgumentException;

class CleanActivityLogAction
{
    public function __construct(
        protected ActivityLogConfiguration $configuration,
    ) {
    }

    /**
     * Delete activities older than the given number of days.
     */
    public function execute(int $maxAgeInDays, ?string $logName = null): int
    {
        if ($maxAgeInDays < 1) {
            throw new InvalidArgumentException('The maximum age in days must be at least 1.');
        }

        $cutOffDate = $this->getCutOffDate($maxAgeInDays);

        return $this->deleteOldActivities($cutOffDate, $logName);
    }

    /**
     * Delete activities older than the given number of days for command maintenance.
     */
    public function executeForMaintenance(int $maxAgeInDays, ?string $logName = null): int
    {
        return $this->execute($maxAgeInDays, $logName);
    }

    /**
     * Get the activity cutoff date.
     */
    protected function getCutOffDate(int $maxAgeInDays): string
    {
        $activity = $this->configuration->activityModelInstance();

        /** @var string $cutOffDate */
        $cutOffDate = $activity->fromDateTime(
            CarbonImmutable::now()->subDays($maxAgeInDays),
        );

        return $cutOffDate;
    }

    /**
     * Delete old activities in bounded batches.
     */
    protected function deleteOldActivities(string $cutOffDate, ?string $logName): int
    {
        $activity = $this->configuration->activityModelInstance();
        $createdAtColumn = $activity->getCreatedAtColumn()
            ?? throw InvalidConfiguration::activityModelDoesNotHaveCreatedAtColumn(
                $activity::class,
            );
        $key = $activity->hasPrimaryKey()
            ? $activity->getKeyName()
            : throw InvalidConfiguration::activityModelDoesNotHavePrimaryKey($activity::class);
        $batchSize = $this->configuration->cleanBatchSize();

        $deleted = 0;

        while (true) {
            $ids = $this->newEligibleQuery(
                $activity,
                $createdAtColumn,
                $cutOffDate,
                $logName,
            )
                ->requireWriter()
                ->orderBy($createdAtColumn)
                ->orderBy($key)
                ->limit($batchSize)
                ->pluck($key);

            if ($ids->isEmpty()) {
                break;
            }

            $deleted += $this->newEligibleQuery(
                $activity,
                $createdAtColumn,
                $cutOffDate,
                $logName,
            )
                ->whereKey($ids->all())
                ->delete();
        }

        return $deleted;
    }

    /**
     * Create a fresh query for activities eligible for deletion.
     *
     * @return Builder<Model>
     */
    protected function newEligibleQuery(
        Model $activity,
        string $createdAtColumn,
        string $cutOffDate,
        ?string $logName,
    ): Builder {
        $query = $activity->newQuery()
            ->where($createdAtColumn, '<', $cutOffDate);

        if ($logName !== null) {
            // Custom activity models implement the storage contract and may have no inLog scope.
            $query->where('log_name', $logName);
        }

        return $query;
    }
}
