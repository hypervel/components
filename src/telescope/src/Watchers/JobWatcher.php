<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Bus\BatchRepository;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Jobs\JobName;
use Hypervel\Queue\Queue;
use Hypervel\Support\Arr;
use Hypervel\Support\Str;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\EntryUpdate;
use Hypervel\Telescope\ExceptionContext;
use Hypervel\Telescope\ExtractProperties;
use Hypervel\Telescope\ExtractTags;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\JsonNormalizer;
use Hypervel\Telescope\Telescope;
use RuntimeException;

use function array_merge;
use function get_class;
use function in_array;
use function is_array;
use function is_null;
use function preg_match;
use function unserialize;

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
            return ['telescope_uuid' => optional($this->recordJob($connection, $queue, $payload))->uuid];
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

        $content = array_merge([
            'status' => 'pending',
        ], $this->defaultJobData($connection, $queue, $payload, $this->data($payload)));

        // Store dispatch-time context so pending jobs have visibility.
        // Overwritten with runtime context in recordProcessedJob/recordFailedJob.
        $content['context'] = $this->facadeContext();

        Telescope::recordJob(
            $entry = IncomingEntry::make($content)
                ->withFamilyHash($hasJobObject ? ($content['data']['batchId'] ?? null) : null)
                ->tags($this->tags($payload))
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

        $uuid = $event->job->payload()['telescope_uuid'] ?? null;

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

        $this->updateBatch($event->job->payload());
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
            $uuid = $event->job->payload()['telescope_uuid'] ?? null;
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

        $this->updateBatch($event->job->payload());
    }

    /**
     * Get the current facade context for the job entry.
     *
     * Returns both visible and hidden context since jobs receive both,
     * and "hidden" only means hidden from log output, not from Telescope.
     * Returns null when no context exists.
     *
     * @return null|array{data: array<array-key, mixed>, hidden: array<array-key, mixed>}
     */
    protected function facadeContext(): ?array
    {
        if (! ContextRepository::hasInstance()) {
            return null;
        }

        $repository = ContextRepository::getInstance();
        $data = $repository->all();
        $hidden = $repository->allHidden();

        if (! $data && ! $hidden) {
            return null;
        }

        return [
            'data' => $data,
            'hidden' => $hidden,
        ];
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
            return is_array($payload['data'])
                ? $payload['data']
                : Arr::wrap(JsonNormalizer::normalize($payload['data']));
        }

        return ExtractProperties::from(
            $payload['data']['command']
        );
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

        return ExtractTags::fromJob(
            $payload['data']['command']
        );
    }

    /**
     * Update the batch.
     *
     * @param array<string, mixed> $payload
     */
    protected function updateBatch(array $payload): void
    {
        if (! JobName::hasJobObject($payload)) {
            return;
        }

        $batchId = Telescope::withoutRecording(
            fn () => $this->getBatchId($payload['data']),
        );

        if (! is_null($batchId)) {
            $batch = app(BatchRepository::class)->find($batchId)?->loadMissingJobCounts();

            if (is_null($batch)) {
                return;
            }

            Telescope::recordUpdate(EntryUpdate::make(
                $batchId,
                EntryType::BATCH,
                $batch->toArray()
            ));
        }
    }

    /**
     * Get the command from the given payload.
     *
     * @param array{command: string, ...} $data
     * @throws RuntimeException
     */
    protected function getCommand(array $data): mixed
    {
        if (Str::startsWith($data['command'], 'O:')) {
            return unserialize($data['command']);
        }

        if (app()->has(Encrypter::class)) {
            return unserialize(app(Encrypter::class)->decrypt($data['command']));
        }

        throw new RuntimeException('Unable to extract job payload.');
    }

    /**
     * Get the batch ID from the given payload.
     *
     * @param array{command: string, ...} $data
     * @throws RuntimeException
     */
    protected function getBatchId(array $data): ?string
    {
        try {
            $command = $this->getCommand($data);

            $properties = ExtractProperties::from($command);

            return $properties['batchId'] ?? null;
        } catch (ModelNotFoundException $e) {
            if (preg_match('/"batchId";s:\d+:"([^"]+)"/', $data['command'], $matches)) {
                return $matches[1];
            }
        }

        return null;
    }
}
