<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Http\Controllers;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Contracts\TagRepository;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use stdClass;

use function array_reverse;
use function json_decode;
use function mb_convert_encoding;

class FailedJobsController extends Controller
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
     * Get all of the failed jobs.
     *
     * @return array{jobs: Collection<int, stdClass>, total: int}
     */
    public function index(Request $request): array
    {
        $tag = $request->query->getString('tag');
        $hasTag = $tag !== '';

        $jobs = ! $hasTag
                ? $this->paginate($request)
                : $this->paginateByTag($request, $tag);

        $total = $hasTag
                ? $this->tags->count('failed:' . $tag)
                : $this->jobs->countFailed();

        return [
            'jobs' => $jobs,
            'total' => $total,
        ];
    }

    /**
     * Paginate the failed jobs for the request.
     *
     * @return Collection<int, stdClass>
     */
    protected function paginate(Request $request): Collection
    {
        $startingAt = $request->query->get('starting_at') ?: -1;

        return $this->jobs->getFailed((int) $startingAt)->map(function ($job) {
            return $this->decode($job);
        });
    }

    /**
     * Paginate the failed jobs for the request and tag.
     *
     * @return Collection<int, stdClass>
     */
    protected function paginateByTag(Request $request, string $tag): Collection
    {
        $startingAt = (int) ($request->query->get('starting_at') ?: -1) + 1;

        $jobIds = $this->tags->paginate(
            'failed:' . $tag,
            $startingAt,
            50
        );

        return $this->jobs->getJobs($jobIds, $startingAt)->map(function ($job) {
            return $this->decode($job);
        });
    }

    /**
     * Get a failed job instance.
     *
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return (array) $this->jobs->getJobs([$id])->map(function ($job) {
            return $this->decode($job);
        })->first();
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

        $job->exception = mb_convert_encoding($job->exception, 'UTF-8');

        $job->context = json_decode($job->context ?? '');

        // Entries are appended in order, even when retries share a timestamp.
        $job->retried_by = collect(empty($job->retried_by) ? [] : array_reverse(json_decode($job->retried_by)));

        return $job;
    }
}
