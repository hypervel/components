<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use __PHP_Incomplete_Class;
use DateTimeInterface;
use Generator;
use Hypervel\Console\Command;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\Attributes\RetryFor;
use Hypervel\Queue\Events\JobRetryRequested;
use Hypervel\Queue\Failed\FailedJobProviderInterface;
use Hypervel\Queue\Jobs\JobName;
use Hypervel\Queue\QueuePoolProxy;
use Hypervel\Queue\SqsQueue;
use Hypervel\Support\Enumerable;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\LazyCollection;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_filter;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function is_null;
use function is_object;
use function json_decode;
use function json_encode;
use function method_exists;
use function preg_match;
use function range;
use function str_starts_with;
use function unserialize;

#[AsCommand(name: 'queue:retry')]
class RetryCommand extends Command
{
    use InteractsWithTime;
    use ReadsQueueAttributes;

    /**
     * The console command signature.
     */
    protected ?string $signature = 'queue:retry
                            {id?* : The ID of the failed job or "all" to retry all jobs}
                            {--queue= : Retry all of the failed jobs for the specified queue}
                            {--range=* : Range of job IDs (numeric) to be retried (e.g. 1-5)}';

    /**
     * The console command description.
     */
    protected string $description = 'Retry a failed queue job';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $jobsFound = count($ids = $this->getJobIds()) > 0;

        if ($jobsFound) {
            $this->components->info('Pushing failed queue jobs back onto the queue.');
        }

        /** @var FailedJobProviderInterface $failer */
        $failer = $this->hypervel->make('queue.failer');

        foreach ($ids as $id) {
            $found = $failer->find($id);

            if (is_null($found)) {
                $this->components->error("Unable to find failed job with ID [{$id}].");

                continue;
            }

            if (! $found instanceof Enumerable) {
                // A generator preserves numeric-string IDs that array keys would coerce.
                $found = new LazyCollection(fn (): Generator => yield $id => $found);
            }

            // Checking isEmpty() first would start a lazy provider's supplier twice.
            $resolvedAny = false;

            foreach ($found as $id => $job) {
                $resolvedAny = true;

                /** @var Dispatcher $events */
                $events = $this->hypervel->make('events');

                if ($events->hasListeners(JobRetryRequested::class)) {
                    $events->dispatch(new JobRetryRequested($job));
                }

                $this->components->task((string) $id, fn () => $this->retryJob($job));

                $failer->forget($id);
            }

            if (! $resolvedAny) {
                $this->components->error("Unable to find any failed jobs with ID [{$id}].");
            }
        }

        $jobsFound ? $this->newLine() : $this->components->info('No retryable jobs found.');
    }

    /**
     * Get the job IDs to be retried.
     *
     * @return list<int|string>
     */
    protected function getJobIds(): array
    {
        $ids = (array) $this->argument('id');

        if (count($ids) === 1 && $ids[0] === 'all') {
            /** @var FailedJobProviderInterface $failer */
            $failer = $this->hypervel->make('queue.failer');

            return $failer->ids();
        }

        $queue = $this->option('queue');

        // A queue named "0" is valid; only an omitted or empty option means no queue.
        if ($queue !== null && $queue !== '') {
            return $this->getJobIdsByQueue($queue);
        }

        if ($ranges = (array) $this->option('range')) {
            $ids = array_merge($ids, $this->getJobIdsByRanges($ranges));
        }

        // Nonempty IDs, including "0", must reach the provider for a result or not-found message.
        return array_values(array_filter(array_unique($ids), static fn (int|string $id): bool => $id !== ''));
    }

    /**
     * Get the job IDs by queue, if applicable.
     *
     * @return list<int|string>
     */
    protected function getJobIdsByQueue(string $queue): array
    {
        /** @var FailedJobProviderInterface $failer */
        $failer = $this->hypervel->make('queue.failer');

        $ids = $failer->ids($queue);

        if (count($ids) === 0) {
            $this->components->error("Unable to find failed jobs for queue [{$queue}].");
        }

        return $ids;
    }

    /**
     * Get the job IDs ranges, if applicable.
     *
     * @param array<int, string> $ranges
     * @return list<int|string>
     */
    protected function getJobIdsByRanges(array $ranges): array
    {
        $ids = [];

        foreach ($ranges as $range) {
            if (preg_match('/^[0-9]+\-[0-9]+$/', $range)) {
                $ids = array_merge($ids, range(...explode('-', $range)));
            }
        }

        return $ids;
    }

    /**
     * Retry the queue job.
     */
    protected function retryJob(stdClass $job): void
    {
        $queue = $this->hypervel->make('queue')->connection($job->connection);

        $queue->pushRaw(
            $this->refreshRetryUntil($this->resetAttempts($job->payload)),
            $job->queue,
            $this->getQueueableOptions($queue, $job),
        );
    }

    /**
     * Reset the payload attempts.
     *
     * Applicable to Redis and other jobs which store attempts in their payload.
     */
    protected function resetAttempts(string $payload): string
    {
        $payload = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        if (isset($payload['attempts'])) {
            $payload['attempts'] = 0;
        }

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * Refresh the "retry until" timestamp for the job.
     *
     * @throws RuntimeException
     */
    protected function refreshRetryUntil(string $payload): string
    {
        $payload = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        if (! JobName::hasJobObject($payload)) {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        }

        try {
            $instance = $this->getInstanceFromPayload($payload);
        } catch (ModelNotFoundException) {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        }

        if (! is_object($instance) || $instance instanceof __PHP_Incomplete_Class) {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        }

        if (method_exists($instance, 'retryUntil')) {
            $retryUntil = $instance->retryUntil();
        } elseif ($instance instanceof CallQueuedListener && method_exists($instance->class, 'retryUntil')) {
            // Unlike Laravel, a queued listener's deadline is recalculated too, from its method as dispatch does.
            $retryUntil = (new ReflectionClass($instance->class))
                ->newInstanceWithoutConstructor()
                ->retryUntil(...array_values($instance->data));
        } elseif ($instance instanceof CallQueuedListener && ! is_null($instance->retryFor)) {
            // Dispatch keeps the listener's RetryFor window on the job so it can be refreshed here.
            $retryUntil = $this->availableAt($instance->retryFor);
        } elseif (! isset($instance->retryUntil) && ! is_null($retryFor = $this->getAttributeValue($instance, RetryFor::class))) {
            // Unlike Laravel, a retryUntil property keeps its absolute deadline, as it does at dispatch.
            $retryUntil = $this->availableAt($retryFor);
        } else {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        }

        $payload['retryUntil'] = $retryUntil instanceof DateTimeInterface
            ? $retryUntil->getTimestamp()
            : $retryUntil;

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * Get the queueable options from the job.
     *
     * @return array<string, mixed>
     */
    protected function getQueueableOptions(Queue $queue, stdClass $job): array
    {
        if (! $queue instanceof SqsQueue
            && (! $queue instanceof QueuePoolProxy || $queue->getDefinition()->resourceType !== 'sqs')
        ) {
            return [];
        }

        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);

        try {
            $instance = JobName::hasJobObject($payload)
                ? $this->getInstanceFromPayload($payload)
                : $payload['job'];
        } catch (ModelNotFoundException) {
            $instance = null;
        }

        // Unrestorable jobs still need the driver's string-job defaults, including required FIFO message options.
        if ($instance === null || $instance instanceof __PHP_Incomplete_Class) {
            $instance = $payload['data']['commandName'] ?? $payload['job'];
        }

        $getOptions = fn (SqsQueue $queue) => $queue->getQueueableOptions(
            $instance,
            $job->queue,
            $job->payload,
        );

        return $queue instanceof QueuePoolProxy
            ? $queue->withConnection($getOptions)
            : $getOptions($queue);
    }

    /**
     * Get the job instance from the given payload.
     *
     * @param array<string, mixed> $payload
     * @throws RuntimeException
     */
    protected function getInstanceFromPayload(array $payload): mixed
    {
        if (str_starts_with($payload['data']['command'], 'O:')) {
            return unserialize($payload['data']['command']);
        }

        if ($this->hypervel->has(Encrypter::class)) {
            return unserialize($this->hypervel->make(Encrypter::class)->decrypt($payload['data']['command']));
        }

        throw new RuntimeException('Unable to extract job payload.');
    }
}
