<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Http\Controllers;

use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Support\Collection;
use stdClass;

use function round;
use function urldecode;

class JobMetricsController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        public MetricsRepository $metrics
    ) {
        parent::__construct();
    }

    /**
     * Get all of the measured jobs.
     *
     * @return list<string>
     */
    public function index(): array
    {
        return $this->metrics->measuredJobs();
    }

    /**
     * Get metrics for a given job.
     *
     * @return Collection<int, stdClass>
     */
    public function show(string $id): Collection
    {
        return collect($this->metrics->snapshotsForJob(urldecode($id)))->map(function ($record) {
            $record->runtime = round($record->runtime / 1000, 3);
            $record->throughput = (int) $record->throughput;

            return $record;
        });
    }
}
