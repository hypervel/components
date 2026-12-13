<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Http\Controllers;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\Repositories\RedisJobRepository;
use Hypervel\Horizon\WaitTimeCalculator;
use Hypervel\Support\Collection;

class DashboardStatsController extends Controller
{
    /**
     * Get the key performance stats for the dashboard.
     *
     * @return array{
     *     failedJobs: int,
     *     jobsPerMinute: float,
     *     pausedMasters: int,
     *     periods: array{failedJobs: int, recentJobs: int},
     *     processes: int,
     *     queueWithMaxRuntime: ?string,
     *     queueWithMaxThroughput: ?string,
     *     recentJobs: int,
     *     status: string,
     *     wait: Collection<string, float>
     * }
     */
    public function index(): array
    {
        $failedJobRetention = config()->integer(
            'horizon.trim.failed',
            RedisJobRepository::DEFAULT_FAILED_JOB_RETENTION,
        );

        return [
            'failedJobs' => app(JobRepository::class)->countRecentlyFailed(),
            'jobsPerMinute' => app(MetricsRepository::class)->jobsProcessedPerMinute(),
            'pausedMasters' => $this->totalPausedMasters(),
            'periods' => [
                'failedJobs' => config()->integer('horizon.trim.recent_failed', $failedJobRetention),
                'recentJobs' => config()->integer(
                    'horizon.trim.recent',
                    RedisJobRepository::DEFAULT_RECENT_JOB_RETENTION,
                ),
            ],
            'processes' => $this->totalProcessCount(),
            'queueWithMaxRuntime' => app(MetricsRepository::class)->queueWithMaximumRuntime(),
            'queueWithMaxThroughput' => app(MetricsRepository::class)->queueWithMaximumThroughput(),
            'recentJobs' => app(JobRepository::class)->countRecent(),
            'status' => $this->currentStatus(),
            'wait' => collect(app(WaitTimeCalculator::class)->calculate())->take(1),
        ];
    }

    /**
     * Get the total process count across all supervisors.
     */
    protected function totalProcessCount(): int
    {
        $supervisors = app(SupervisorRepository::class)->all();

        return collect($supervisors)->reduce(function ($carry, $supervisor) {
            return $carry + collect($supervisor->processes)->sum();
        }, 0);
    }

    /**
     * Get the current status of Horizon.
     */
    protected function currentStatus(): string
    {
        if (! $masters = app(MasterSupervisorRepository::class)->all()) {
            return 'inactive';
        }

        return collect($masters)->every(function ($master) {
            return $master->status === 'paused';
        }) ? 'paused' : 'running';
    }

    /**
     * Get the number of master supervisors that are currently paused.
     */
    protected function totalPausedMasters(): int
    {
        if (! $masters = app(MasterSupervisorRepository::class)->all()) {
            return 0;
        }

        return collect($masters)->filter(function ($master) {
            return $master->status === 'paused';
        })->count();
    }
}
