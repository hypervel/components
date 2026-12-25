<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Http\Controllers;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Contracts\TagRepository;
use Hypervel\Horizon\Jobs\MonitorTag;
use Hypervel\Horizon\Jobs\StopMonitoringTag;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use stdClass;

use function json_decode;

class MonitoringController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        public JobRepository $jobs,
        public TagRepository $tags
    ) {
        parent::__construct();
    }

    /**
     * Get all of the monitored tags and their job counts.
     *
     * @return Collection<int, array{tag: string, count: int}>
     */
    public function index(): Collection
    {
        return collect($this->tags->monitoring())->map(function ($tag) {
            return [
                'tag' => $tag,
                'count' => $this->tags->count($tag) + $this->tags->count('failed:' . $tag),
            ];
        })->sortBy('tag')->values();
    }

    /**
     * Paginate the jobs for a given tag.
     *
     * @return array{jobs: Collection<int, stdClass>, total: int}
     */
    public function paginate(Request $request, string $tag): array
    {
        $jobIds = $this->tags->paginate(
            $tag,
            $startingAt = (int) $request->query->get('starting_at'),
            (int) $request->query->get('limit') ?: 25
        );

        return [
            'jobs' => $this->getJobs($jobIds, $startingAt),
            'total' => $this->tags->count($tag),
        ];
    }

    /**
     * Get the jobs for the given IDs.
     *
     * @param array<int, string> $jobIds
     * @return Collection<int, stdClass>
     */
    protected function getJobs(array $jobIds, int $startingAt = 0): Collection
    {
        return $this->jobs->getJobs($jobIds, $startingAt)->map(function ($job) {
            $job->payload = json_decode($job->payload);

            return $job;
        })->values();
    }

    /**
     * Start monitoring the given tag.
     */
    public function store(Request $request): void
    {
        dispatch(new MonitorTag($request->input('tag')));
    }

    /**
     * Stop monitoring the given tag.
     */
    public function destroy(string $tag): void
    {
        dispatch(new StopMonitoringTag($tag));
    }
}
