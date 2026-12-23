<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Http\Controllers;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use stdClass;

use function json_decode;

class PendingJobsController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        public JobRepository $jobs
    ) {
        parent::__construct();
    }

    /**
     * Get all of the pending jobs.
     *
     * @return array{jobs: Collection<int, stdClass>, total: int}
     */
    public function index(Request $request): array
    {
        $startingAt = $request->query->get('starting_at') ?: -1;

        $jobs = $this->jobs->getPending((int) $startingAt)->map(function ($job) {
            $job->payload = json_decode($job->payload);

            return $job;
        })->values();

        return [
            'jobs' => $jobs,
            'total' => $this->jobs->countPending(),
        ];
    }

    /**
     * Decode the given job.
     *
     * @param stdClass $job
     * @return stdClass
     */
    protected function decode(object $job): object
    {
        $job->payload = json_decode($job->payload);

        return $job;
    }
}
