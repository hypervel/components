<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Http\Controllers;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use stdClass;

use function json_decode;

class CompletedJobsController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @param JobRepository $jobs the job repository implementation
     */
    public function __construct(
        public JobRepository $jobs
    ) {
        parent::__construct();
    }

    /**
     * Get all of the completed jobs.
     *
     * @return array{jobs: Collection<int, stdClass>, total: int}
     */
    public function index(Request $request): array
    {
        $startingAt = $request->query->get('starting_at') ?: -1;

        $jobs = $this->jobs->getCompleted((int) $startingAt)->map(function ($job) {
            $job->payload = json_decode($job->payload);

            return $job;
        })->values();

        return [
            'jobs' => $jobs,
            'total' => $this->jobs->countCompleted(),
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
