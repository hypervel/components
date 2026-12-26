<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Http\Controllers;

use Hypervel\Bus\Batch;
use Hypervel\Bus\BatchRepository;
use Hypervel\Bus\DatabaseBatchRepository;
use Hypervel\Database\QueryException;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Jobs\RetryFailedJob;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\DB;
use ReflectionMethod;
use stdClass;

use function array_slice;
use function array_values;
use function count;
use function str_replace;
use function trim;

class BatchesController extends Controller
{
    private const int PER_PAGE = 50;

    /**
     * Create a new controller instance.
     *
     * @param BatchRepository $batches the job repository implementation
     */
    public function __construct(
        public BatchRepository $batches
    ) {
        parent::__construct();
    }

    /**
     * Get all of the batches.
     *
     * @return array{batches: array<array-key, Batch>, next_before_id: ?string}
     */
    public function index(Request $request): array
    {
        try {
            $query = $request->query->getString('query');
            if (trim($query) !== '') {
                return $this->searchBatches($request, $query);
            }

            $before = $request->query('before_id');
            if ($this->inheritsDatabaseMethod('get')) {
                [$batches, $next] = $this->batches->getPage(self::PER_PAGE, $before);
            } else {
                $batches = $this->batches->get(self::PER_PAGE + 1, $before);
                $hasMore = count($batches) > self::PER_PAGE;
                $batches = array_values(array_slice($batches, 0, self::PER_PAGE));
                $next = $hasMore ? $batches[self::PER_PAGE - 1]->id : null;
            }
        } catch (QueryException $e) {
            $batches = [];
            $next = null;
        }

        return [
            'batches' => $batches,
            'next_before_id' => $next,
        ];
    }

    /**
     * Search the batches by name or ID.
     *
     * @return array{batches: array<int, Batch>, next_before_id: ?string}
     */
    private function searchBatches(Request $request, string $query): array
    {
        $pattern = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $query
        ) . '%';

        $beforeId = $request->query('before_id');

        $ids = DB::connection(Config::nullableString('queue.batching.database'))
            ->table(Config::string('queue.batching.table'))
            ->where(function ($q) use ($pattern) {
                $q->whereRaw("lower(name) like lower(?) escape '!'", [$pattern])
                    ->orWhereRaw("lower(id) like lower(?) escape '!'", [$pattern]);
            })
            ->orderByDesc('id')
            ->limit(self::PER_PAGE + 1)
            ->when($beforeId !== null && $beforeId !== '', fn ($q) => $q->where('id', '<', $beforeId))
            ->pluck('id');

        // Advance past the candidates we examined even if find() hides the last one.
        $hasMore = $ids->count() > self::PER_PAGE;
        $ids = $ids->take(self::PER_PAGE);

        // A repository that customizes find() keeps deciding which batches a search may return.
        if ($this->inheritsDatabaseMethod('find')) {
            $batches = $this->batches->findMany($ids->all());
        } else {
            // Load progress here so a batch deleted before the response is serialized is left out.
            $batches = $ids->map(fn ($id) => $this->batches->find($id)?->loadMissingJobCounts())
                ->filter()
                ->values()
                ->all();
        }

        return [
            'batches' => $batches,
            'next_before_id' => $hasMore ? $ids->last() : null,
        ];
    }

    /**
     * Determine whether the repository uses the database implementation of a lookup.
     *
     * @phpstan-assert-if-true =DatabaseBatchRepository $this->batches
     */
    private function inheritsDatabaseMethod(string $method): bool
    {
        return $this->batches instanceof DatabaseBatchRepository
            && (new ReflectionMethod($this->batches, $method))->getDeclaringClass()->getName() === DatabaseBatchRepository::class;
    }

    /**
     * Get the details of a batch by ID.
     *
     * @return array{batch: ?Batch, failedJobs: null|Collection<int, stdClass>}
     */
    public function show(string $id): array
    {
        $batch = $this->batches->find($id)?->loadMissingJobCounts();

        if ($batch) {
            $failedJobs = app(JobRepository::class)
                ->getJobs($batch->failedJobIds);
        }

        return [
            'batch' => $batch,
            'failedJobs' => $failedJobs ?? null,
        ];
    }

    /**
     * Retry the given batch.
     */
    public function retry(string $id): void
    {
        $batch = $this->batches->find($id);

        if ($batch) {
            // Each outstanding job has one delivery ID, which may itself be a failed Horizon retry.
            foreach ($batch->failedJobIds as $jobId) {
                dispatch(new RetryFailedJob($jobId));
            }
        }
    }
}
