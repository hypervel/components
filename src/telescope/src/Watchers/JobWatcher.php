<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Bus\BatchRepository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Jobs\JobName;
use Hypervel\Queue\Queue;
use Hypervel\Support\Arr;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\EntryUpdate;
use Hypervel\Telescope\ExceptionContext;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

use function array_merge;
use function get_class;
use function in_array;
use function is_string;

class JobWatcher extends Watcher
{
    /**
     * The list of ignored jobs classes.
     *
     * @var array<int, class-string>
     */
    protected array $ignoredJobClasses = [
        \Hypervel\Telescope\Jobs\ProcessPendingUpdates::class,
    ];

    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        Queue::createPayloadUsing(function ($connection, $queue, $payload) {
            return ['telescope_uuid' => $this->recordJob($connection, $queue, $payload)?->uuid];
        });

        $app->make(Dispatcher::class)
            ->listen(JobProcessed::class, [$this, 'recordProcessedJob']);
        $app->make(Dispatcher::class)
            ->listen(JobFailed::class, [$this, 'recordFailedJob']);
    }

    /**
     * Record a job being created.
     *
     * @param array<string, mixed> $payload
     */
    public function recordJob(string $connection, ?string $queue, array $payload): ?IncomingEntry
    {
        if (! Telescope::isRecording()) {
            return null;
        }

        $hasJobObject = JobName::hasJobObject($payload);
        $job = $hasJobObject
            ? get_class($payload['data']['command'])
            : $payload['job'];

        if (in_array($job, $this->ignoredJobClasses, true)) {
            return null;
        }

        $encrypted = $hasJobObject && Queue::jobShouldBeEncrypted($payload['data']['command']);
        $content = array_merge([
            'status' => 'pending',
        ], $this->defaultJobData($connection, $queue, $payload, $encrypted ? [] : $this->data($payload)));

        // Store dispatch-time context so pending jobs have visibility.
        // Overwritten with runtime context in recordProcessedJob/recordFailedJob.
        $content['context'] = $this->facadeContext();

        Telescope::recordJob(
            $entry = IncomingEntry::make($content)
                ->withFamilyHash($this->batchId($payload))
                ->tags($encrypted ? [] : $this->tags($payload))
        );

        return $entry;
    }

    /**
     * Record a queued job was processed.
     */
    public function recordProcessedJob(JobProcessed $event): void
    {
        if (! Telescope::isRecording()) {
            return;
        }

        $payload = $event->job->payload();
        $uuid = $payload['telescope_uuid'] ?? null;
        if (! $uuid) {
            return;
        }

        // Overwrite dispatch-time context with runtime context, which includes
        // any data added during job execution (e.g. tenant ID, trace context).
        // Always set the key to ensure stale dispatch-time context is cleared.
        $update = [
            'status' => 'processed',
            'context' => $this->facadeContext(),
            'exception' => null,
        ];

        Telescope::recordUpdate(EntryUpdate::make(
            $uuid,
            EntryType::JOB,
            $update
        )->removeTags(['failed']));

        $this->updateBatch($payload);
    }

    /**
     * Record a queue job has failed.
     */
    public function recordFailedJob(JobFailed $event): void
    {
        if (! Telescope::isRecording()) {
            return;
        }

        try {
            $payload = $event->job->payload();
            $uuid = $payload['telescope_uuid'] ?? null;
        } catch (InvalidPayloadException) {
            return;
        }

        if (! $uuid) {
            return;
        }

        // Overwrite dispatch-time context with runtime context, which includes
        // any data added during job execution (e.g. tenant ID, trace context).
        // Always set the key to ensure stale dispatch-time context is cleared.
        $update = [
            'status' => 'failed',
            'context' => $this->facadeContext(),
            'exception' => [
                'message' => $event->exception->getMessage(),
                'trace' => collect($event->exception->getTrace())->map(fn ($trace) => Arr::except($trace, ['args']))->all(),
                'line' => $event->exception->getLine(),
                'line_preview' => ExceptionContext::get($event->exception),
            ],
        ];

        Telescope::recordUpdate(EntryUpdate::make(
            $uuid,
            EntryType::JOB,
            $update
        )->addTags(['failed']));

        $this->updateBatch($payload);
    }

    /**
     * Get the default entry data for the given job.
     *
     * @param array<string, mixed> $payload
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    protected function defaultJobData(string $connection, ?string $queue, array $payload, array $data): array
    {
        return [
            'connection' => $connection,
            'queue' => $queue === null || $queue === '' ? 'default' : $queue,
            'name' => $payload['displayName'],
            'tries' => $payload['maxTries'],
            'timeout' => $payload['timeout'],
            'data' => $data,
        ];
    }

    /**
     * Extract the job "data" from the job payload.
     *
     * @param array<string, mixed> $payload
     * @return array<array-key, mixed>
     */
    protected function data(array $payload): array
    {
        if (! JobName::hasJobObject($payload)) {
            // String handlers accept arbitrary JSON data; the entry's display contract requires an array.
            return Arr::wrap($this->redactor->snapshot($payload['data']));
        }

        return $this->redactor->properties($payload['data']['command']);
    }

    /**
     * Extract the tags from the job payload.
     *
     * @param array<string, mixed> $payload
     * @return array<array-key, string>
     */
    protected function tags(array $payload): array
    {
        if (! JobName::hasJobObject($payload)) {
            return [];
        }

        return $this->extractTags->fromJob($payload['data']['command']);
    }

    /** @param array<string, mixed> $payload */
    private function batchId(array $payload): ?string
    {
        $id = JobName::hasJobObject($payload) ? ($payload['data']['batchId'] ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @param array<string, mixed> $payload */
    protected function updateBatch(array $payload): void
    {
        $batchId = $this->batchId($payload);
        if ($batchId === null) {
            return;
        }

        $batch = app(BatchRepository::class)->find($batchId)?->loadMissingJobCounts();
        if ($batch !== null) {
            Telescope::recordUpdate(EntryUpdate::make($batchId, EntryType::BATCH, $batch->toArray()));
        }
    }
}
