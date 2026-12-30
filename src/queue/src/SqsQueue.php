<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Aws\Command;
use Aws\ResultInterface;
use Aws\Sqs\Exception\SqsException;
use Aws\Sqs\SqsClient;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Queue\ClearableQueue;
use Hypervel\Contracts\Queue\Job as JobContract;
use Hypervel\Contracts\Queue\PublishesOutboxMessages;
use Hypervel\Coroutine\Coroutine;
use Hypervel\ObjectPool\PoolErrorReporter;
use Hypervel\Queue\Concerns\EnqueuesPreparedBatches;
use Hypervel\Queue\Jobs\SqsJob;
use Hypervel\Queue\Outbox\OutboxBatchResult;
use Hypervel\Queue\Outbox\OutboxMessage;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;
use UnitEnum;

use function array_column;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_values;
use function call_user_func;
use function count;
use function filter_var;
use function is_callable;
use function is_null;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function method_exists;
use function min;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function strlen;

/**
 * @phpstan-import-type PreparedBatchJob from Queue
 * @phpstan-type SqsBatchEntry array{Id: decimal-int-string, MessageBody: string, ...<string, mixed>}
 */
class SqsQueue extends Queue implements ClearableQueue, PublishesOutboxMessages
{
    use EnqueuesPreparedBatches;

    /**
     * The maximum SQS payload size in bytes (1 MB).
     */
    public const int MAX_SQS_PAYLOAD_SIZE = 1048576;

    /**
     * The maximum number of messages allowed per SendMessageBatch request.
     */
    public const int MAX_MESSAGES_PER_BATCH = 10;

    /**
     * The cache key prefix for extended SQS payloads.
     */
    public const string EXTENDED_PAYLOAD_CACHE_PREFIX = 'hypervel:sqs-payloads:';

    /**
     * The overflow storage options for large payload offloading.
     *
     * @var array<string, mixed>
     */
    protected array $overflowStorage;

    /**
     * Create a new Amazon SQS queue instance.
     *
     * @param SqsClient $sqs the Amazon SQS instance
     * @param string $default the name of the default queue
     * @param string $prefix the queue URL prefix
     * @param string $suffix the queue name suffix
     * @param array<string, mixed> $overflowStorage
     */
    public function __construct(
        protected SqsClient $sqs,
        protected string $default,
        protected string $prefix = '',
        protected string $suffix = '',
        bool $dispatchAfterCommit = false,
        array $overflowStorage = [],
    ) {
        $this->dispatchAfterCommit = $dispatchAfterCommit;
        $this->overflowStorage = $overflowStorage;
    }

    /**
     * Get the size of the queue.
     */
    public function size(UnitEnum|string|null $queue = null): int
    {
        $response = $this->sqs->getQueueAttributes([
            'QueueUrl' => $this->getQueue($queue),
            'AttributeNames' => [
                'ApproximateNumberOfMessages',
                'ApproximateNumberOfMessagesDelayed',
                'ApproximateNumberOfMessagesNotVisible',
            ],
        ]);

        $a = $response['Attributes'];

        return (int) $a['ApproximateNumberOfMessages']
            + (int) $a['ApproximateNumberOfMessagesDelayed']
            + (int) $a['ApproximateNumberOfMessagesNotVisible'];
    }

    /**
     * Get the number of pending jobs.
     */
    public function pendingSize(UnitEnum|string|null $queue = null): int
    {
        $response = $this->sqs->getQueueAttributes([
            'QueueUrl' => $this->getQueue($queue),
            'AttributeNames' => ['ApproximateNumberOfMessages'],
        ]);

        return (int) ($response['Attributes']['ApproximateNumberOfMessages'] ?? 0);
    }

    /**
     * Get the number of delayed jobs.
     */
    public function delayedSize(UnitEnum|string|null $queue = null): int
    {
        $response = $this->sqs->getQueueAttributes([
            'QueueUrl' => $this->getQueue($queue),
            'AttributeNames' => ['ApproximateNumberOfMessagesDelayed'],
        ]);

        return (int) ($response['Attributes']['ApproximateNumberOfMessagesDelayed'] ?? 0);
    }

    /**
     * Get the number of reserved jobs.
     */
    public function reservedSize(UnitEnum|string|null $queue = null): int
    {
        $response = $this->sqs->getQueueAttributes([
            'QueueUrl' => $this->getQueue($queue),
            'AttributeNames' => ['ApproximateNumberOfMessagesNotVisible'],
        ]);

        return (int) ($response['Attributes']['ApproximateNumberOfMessagesNotVisible'] ?? 0);
    }

    /**
     * Get the number of jobs across every queue.
     */
    public function totalSize(): int
    {
        return 0;
    }

    /**
     * Get the number of pending jobs across every queue.
     */
    public function totalPendingSize(): int
    {
        return 0;
    }

    /**
     * Get the number of delayed jobs across every queue.
     */
    public function totalDelayedSize(): int
    {
        return 0;
    }

    /**
     * Get the number of reserved jobs across every queue.
     */
    public function totalReservedSize(): int
    {
        return 0;
    }

    /**
     * Get the pending jobs for the given queue.
     */
    public function pendingJobs(UnitEnum|string|null $queue = null): Collection
    {
        return new Collection;
    }

    /**
     * Get the delayed jobs for the given queue.
     */
    public function delayedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return new Collection;
    }

    /**
     * Get the reserved jobs for the given queue.
     */
    public function reservedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return new Collection;
    }

    /**
     * Get all pending jobs across every queue.
     */
    public function allPendingJobs(): Collection
    {
        return new Collection;
    }

    /**
     * Get all delayed jobs across every queue.
     */
    public function allDelayedJobs(): Collection
    {
        return new Collection;
    }

    /**
     * Get all reserved jobs across every queue.
     */
    public function allReservedJobs(): Collection
    {
        return new Collection;
    }

    /**
     * Get the creation timestamp of the oldest pending job, excluding delayed jobs.
     *
     * Not supported by SQS, returns null.
     */
    public function creationTimeOfOldestPendingJob(UnitEnum|string|null $queue = null): ?int
    {
        // Not supported by SQS...
        return null;
    }

    /**
     * Push a new job onto the queue.
     */
    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload(
                $job,
                $this->queueForPush($job, $queue),
                $data
            ),
            $queue,
            null,
            static function (SqsQueue $owner, string $payload, ?string $queue) use ($job) {
                return $owner->pushRaw($payload, $queue, $owner->getQueueableOptions($job, $queue, $payload));
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     */
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        $queueUrl = $this->getQueue($queue);

        if ($this->willOverflow($payload)) {
            $overflowPayload = $payload;
            [$path, $payload] = $this->prepareOverflowPayload($payload);
            $store = $this->overflowStore();

            try {
                $this->storeOverflowPayload($store, $path, $overflowPayload);
            } catch (Throwable $exception) {
                try {
                    $this->cleanupOverflowPayloads($store, [$path]);
                } catch (Throwable $cleanupException) {
                    if (! Coroutine::causedByCancellation($exception)) {
                        throw $cleanupException;
                    }

                    PoolErrorReporter::report($cleanupException);
                }

                throw $exception;
            }
        }

        // The SDK retries connection failures, so a later error may follow an attempt SQS accepted.
        // Retain the overflow payload on every failure because publication is never provably rejected here.
        return $this->sqs->sendMessage([
            'QueueUrl' => $queueUrl, 'MessageBody' => $payload, ...$options,
        ])->get('MessageId');
    }

    /**
     * Push a new job onto the queue after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload(
                $job,
                $this->queueForPush($job, $queue, $delay),
                $data,
                $delay
            ),
            $queue,
            $delay,
            static function (
                SqsQueue $owner,
                string $payload,
                ?string $queue,
                DateInterval|DateTimeInterface|int $delay
            ) use ($job) {
                return $owner->pushRaw(
                    $payload,
                    $queue,
                    $owner->getQueueableOptions($job, $queue, $payload, $delay),
                );
            }
        );
    }

    private function queueForPush(object|string $job, ?string $queue, DateInterval|DateTimeInterface|int|null $delay = null): string
    {
        try {
            $target = $this->resolveQueueName($queue);
            if ($delay !== null && ! $this->shouldStageViaOutbox($job) && self::isFifo($target, $this->suffix)) {
                $this->ensureNoFifoDelay($delay);
            }

            return $target;
        } catch (Throwable $failure) {
            $this->reportForwardedFailure($job, false);
            throw $failure;
        }
    }

    /**
     * Ensure the jobs do not request unsupported FIFO delays.
     *
     * @param array<int, object|string> $jobs
     */
    protected function validateBulkJobs(array $jobs, ?string $queue): void
    {
        $queue = $this->resolveQueueName($queue);

        if (! self::isFifo($queue, $this->suffix)) {
            return;
        }

        foreach ($jobs as $job) {
            $this->ensureNoFifoDelay($this->getJobDelay($job));
        }
    }

    /**
     * Reuse SQS payload preparation for set-based outbox staging.
     *
     * @param array<int, object|string> $jobs
     * @return array<int, PreparedBatchJob>
     */
    protected function prepareBatchJobs(array $jobs, mixed $data, ?string $queue): array
    {
        return $this->prepareBatchMessages($jobs, $data, $queue);
    }

    /**
     * Create the payload for each of the given jobs.
     *
     * Payloads are created at dispatch time, even for jobs deferred until after the transaction commits.
     *
     * @param array<int, object|string> $jobs
     * @return array<int, PreparedBatchJob>
     */
    protected function prepareBatchMessages(array $jobs, mixed $data, ?string $queue): array
    {
        $queueName = $this->resolveQueueName($queue);

        return (new Collection($jobs))
            ->map(function ($job) use ($data, $queueName) {
                $delay = $this->getJobDelay($job);

                return [
                    'job' => $job,
                    'delay' => $delay,
                    'payload' => $this->createPayload(
                        $job,
                        $queueName,
                        $data,
                        $delay,
                    ),
                ];
            })
            ->all();
    }

    /**
     * Build entries, dispatch chunks, and raise queued events with SQS message IDs.
     *
     * @param array<int, PreparedBatchJob> $messages
     * @throws SqsException
     * @throws Throwable
     */
    protected function sendBatchedMessages(array $messages, ?string $queue): void
    {
        $this->writePreparedMessages($messages, $queue, null);
    }

    /**
     * Preserve custom SQS batch senders and report the built-in sender's per-entry results.
     *
     * @param array<int, PreparedBatchJob> $jobs
     */
    protected function publishPreparedBatch(array $jobs, ?string $queue, ?BatchEnqueueAttempt $attempt): mixed
    {
        if ($attempt === null || $this->usesCustomBatchWriter(self::class, 'sendBatchedMessages')) {
            $attempt?->attempting(array_keys($jobs));
            $this->sendBatchedMessages(array_values($jobs), $queue);
            $attempt?->accepted(array_keys($jobs));
        } else {
            $this->writePreparedMessages($jobs, $queue, $attempt);
        }

        return null;
    }

    /**
     * Send prepared chunks and preserve each entry's confirmed outcome.
     *
     * @param array<int, PreparedBatchJob> $messages
     */
    protected function writePreparedMessages(array $messages, ?string $queue, ?BatchEnqueueAttempt $attempt): void
    {
        $outstandingMessageIds = array_fill_keys(array_keys($messages), true);
        $attemptedMessageIds = [];

        try {
            foreach ($messages as $id => $message) {
                $messages[$id]['payload'] = $this->finalizePayloadForQueueing(
                    $queue,
                    $message['job'],
                    $message['payload'],
                    $message['delay'],
                );
            }

            $entries = [];
            $overflow = [];

            foreach ($messages as $id => $message) {
                $message['payload'] = $messages[$id]['storedPayload'] = $this->preparePayloadForPush(
                    $message['job'],
                    $message['payload'],
                    $queue,
                );
                $entry = $this->prepareSendMessageBatchEntry($id, $message, $queue);

                if ($this->willOverflow($message['payload'])) {
                    [$path, $entry['MessageBody']] = $this->prepareOverflowPayload($message['payload']);
                    $overflow[(string) $id] = ['path' => $path, 'payload' => $message['payload']];
                }

                $entries[] = $entry;
            }

            $queueUrl = $this->getQueue($queue);
            $store = $overflow === [] ? null : $this->overflowStore();
            $chunks = $this->chunkBatchEntries($entries);
        } catch (Throwable $exception) {
            $this->raiseBatchFailedEvents($messages, $outstandingMessageIds, $attemptedMessageIds, $queue, $exception);

            throw $exception;
        }

        // Dispatch chunks serially so later messages cannot arrive ahead of an unsent failed chunk...
        foreach ($chunks as $chunk) {
            try {
                foreach ($chunk as $entry) {
                    $message = $messages[$entry['Id']];

                    $this->raiseJobQueueingEvent($queue, $message['job'], $message['payload'], $message['delay']);
                }

                // Overflow storage is part of the send, as in pushRaw().
                $attemptedMessageIds += array_fill_keys(array_column($chunk, 'Id'), true);

                if ($store !== null) {
                    $this->storeBatchOverflowPayloads($chunk, $overflow, $store);
                }
            } catch (Throwable $exception) {
                $this->raiseBatchFailedEvents($messages, $outstandingMessageIds, $attemptedMessageIds, $queue, $exception);

                throw $exception;
            }

            // A thrown request is ambiguous for the whole chunk, so retain its pointers.
            // Only sender-fault entries below are treated as rejected.
            try {
                $attempt?->attempting(array_column($chunk, 'Id'));
                $result = $this->sqs->sendMessageBatch([
                    'QueueUrl' => $queueUrl,
                    'Entries' => $chunk,
                ]);
            } catch (Throwable $exception) {
                $this->raiseBatchFailedEvents($messages, $outstandingMessageIds, $attemptedMessageIds, $queue, $exception);

                throw $exception;
            }

            $attempt?->accepted(array_column($result['Successful'] ?? [], 'Id'));
            $attempt?->rejected(array_column(array_filter($result['Failed'] ?? [], $this->isSenderFaultRejection(...)), 'Id'));
            $accepted = [];

            foreach ($result['Successful'] ?? [] as $success) {
                if (! isset($outstandingMessageIds[$success['Id']])) {
                    continue;
                }

                $message = $messages[$success['Id']];
                unset($outstandingMessageIds[$success['Id']]);
                $this->acceptDispatchLocks($message['job']);
                $accepted[] = $success;
            }

            // Cleanup and notification throw only cancellation, which must not skip
            // the accepted messages' queued events or the outstanding messages' outcomes.
            $exception = null;
            $notificationFailure = null;
            $cancellation = null;

            if (! empty($result['Failed'])) {
                $exception = $this->batchRejectionException($queueUrl, $chunk, $result);

                if ($store !== null) {
                    $rejectedPaths = [];

                    foreach ($result['Failed'] as $rejected) {
                        if (isset($overflow[$rejected['Id']]) && $this->isSenderFaultRejection($rejected)) {
                            $rejectedPaths[] = $overflow[$rejected['Id']]['path'];
                        }
                    }

                    try {
                        $this->cleanupOverflowPayloads($store, $rejectedPaths);
                    } catch (Throwable $throwable) {
                        $cancellation = $throwable;
                    }
                }
            }

            try {
                $notificationFailure = $this->notifyBatchMembers(
                    $accepted,
                    fn (array $success) => $this->handlePayloadPushed($messages[$success['Id']]['storedPayload'], $queue),
                    function (array $success) use ($messages, $queue): void {
                        $message = $messages[$success['Id']];
                        $this->raiseJobQueuedEvent($queue, $success['MessageId'], $message['job'], $message['payload'], $message['delay']);
                    },
                );
            } catch (Throwable $throwable) {
                $cancellation = Coroutine::preferCancellation($cancellation, $throwable);
            }

            $failure = $exception ?? $notificationFailure ?? $cancellation;

            if ($failure === null) {
                continue;
            }

            // A rejection stays the outcome of the messages it left unsent. A canceled
            // notification or report must not hide the failures still to be reported.
            try {
                $this->raiseBatchFailedEvents($messages, $outstandingMessageIds, $attemptedMessageIds, $queue, $failure);
            } catch (Throwable $throwable) {
                $cancellation = Coroutine::preferCancellation($cancellation, $throwable);
            }

            if ($exception !== null && $notificationFailure !== null) {
                try {
                    $this->reportSecondaryFailure($notificationFailure);
                } catch (Throwable $throwable) {
                    $cancellation = Coroutine::preferCancellation($cancellation, $throwable);
                }
            }

            throw $cancellation === null ? $failure : FailureReporter::preferCancellation($failure, $cancellation);
        }
    }

    /**
     * Publish stored SQS messages with attempt-owned overflow payloads.
     *
     * @param list<OutboxMessage> $messages
     */
    public function publishOutboxMessages(array $messages): OutboxBatchResult
    {
        $accepted = [];

        try {
            $groups = [];

            foreach ($messages as $message) {
                $groups[$this->getQueue($message->queue)][$message->id] = $message;
            }

            foreach ($groups as $queueUrl => $group) {
                $entries = [];
                $overflow = [];

                foreach ($group as $message) {
                    $payload = $message->payload;

                    if ($this->willOverflow($payload)) {
                        $path = static::EXTENDED_PAYLOAD_CACHE_PREFIX . $message->uuid . ':' . $message->leaseToken;
                        $overflow[$message->id] = ['path' => $path, 'payload' => $payload];
                        $payload = json_encode(['@pointer' => $path], JSON_THROW_ON_ERROR);
                    }

                    $entries[] = [
                        'Id' => (string) $message->id,
                        'MessageBody' => $payload,
                        ...($message->options['transport']['sqs'] ?? []),
                    ];
                }

                $store = $overflow === [] ? null : $this->overflowStore();
                $fifo = str_ends_with($queueUrl, '.fifo');

                // @phpstan-ignore argument.type (the stored options only add delay and FIFO fields)
                foreach ($this->chunkBatchEntries($entries) as $chunk) {
                    if ($store !== null) {
                        $this->storeBatchOverflowPayloads($chunk, $overflow, $store);
                    }
                    $now = $this->currentTime();

                    if (! $fifo) {
                        foreach ($chunk as &$entry) {
                            $deliverAt = $group[$entry['Id']]->deliverAt;

                            if ($deliverAt !== null) {
                                $entry['DelaySeconds'] = min(900, max(0, $deliverAt - $now));
                            }
                        }

                        unset($entry);
                    }

                    // SDK failures are ambiguous; only sender-fault rejects are cleaned up.
                    $result = $this->sqs->sendMessageBatch(['QueueUrl' => $queueUrl, 'Entries' => $chunk]);
                    $chunkIds = array_fill_keys(array_column($chunk, 'Id'), true);

                    foreach ($result['Successful'] ?? [] as $success) {
                        if (isset($chunkIds[$success['Id']])) {
                            $accepted[] = (int) $success['Id'];
                        }
                    }

                    if (! empty($result['Failed'])) {
                        if ($store !== null) {
                            $paths = [];

                            foreach ($result['Failed'] as $rejected) {
                                if (isset($chunkIds[$rejected['Id']], $overflow[$rejected['Id']]) && $this->isSenderFaultRejection($rejected)) {
                                    $paths[] = $overflow[$rejected['Id']]['path'];
                                }
                            }

                            $this->cleanupOverflowPayloads($store, $paths);
                        }

                        throw $this->batchRejectionException($queueUrl, $chunk, $result);
                    }
                }
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return new OutboxBatchResult($accepted, failure: $exception);
        }

        return new OutboxBatchResult($accepted);
    }

    /**
     * Describe explicit SQS rejects while retaining the complete response.
     *
     * @param list<SqsBatchEntry> $chunk
     */
    protected function batchRejectionException(string $queueUrl, array $chunk, ResultInterface $result): SqsException
    {
        $failure = $result['Failed'][0];

        return new SqsException(
            sprintf(
                'SQS SendMessageBatch rejected [%d] of [%d] messages. First failure [%s]: %s',
                count($result['Failed']),
                count($chunk),
                $failure['Code'] ?? 'Unknown',
                $failure['Message'] ?? '',
            ),
            new Command('SendMessageBatch', ['QueueUrl' => $queueUrl, 'Entries' => $chunk]),
            [
                'code' => $failure['Code'] ?? null,
                'message' => $failure['Message'] ?? null,
                'result' => $result,
            ],
        );
    }

    /**
     * Determine if a failed batch entry's overflow payload may be cleaned up.
     *
     * Treat explicit sender-fault entries as rejected. SDK retries can make
     * server-fault responses ambiguous, so those payloads are retained.
     *
     * @param array<string, mixed> $failure
     */
    protected function isSenderFaultRejection(array $failure): bool
    {
        return ($failure['SenderFault'] ?? false) === true;
    }

    /**
     * Raise queueing-failed or canceled events for every outstanding message.
     *
     * @param array<int, PreparedBatchJob> $messages
     * @param array<int, true> $outstandingMessageIds
     * @param array<array-key, true> $attemptedMessageIds
     */
    protected function raiseBatchFailedEvents(
        array $messages,
        array $outstandingMessageIds,
        array $attemptedMessageIds,
        ?string $queue,
        Throwable $exception,
    ): void {
        $this->notifyBatchMembersOfFailure(
            array_keys($outstandingMessageIds),
            function (int $id) use ($messages, $attemptedMessageIds, $queue, $exception): void {
                $message = $messages[$id];
                $this->raiseJobQueueingFailedEvent(
                    $queue,
                    $message['job'],
                    $message['payload'],
                    $message['delay'],
                    $exception,
                    isset($attemptedMessageIds[$id]),
                );
            },
        );
    }

    /**
     * Build the SendMessageBatch entry for a prepared message.
     *
     * @param PreparedBatchJob $message
     * @return SqsBatchEntry
     */
    protected function prepareSendMessageBatchEntry(int $id, array $message, ?string $queue): array
    {
        return [
            'Id' => (string) $id,
            'MessageBody' => $message['payload'],
            ...$this->getQueueableOptions(
                $message['job'],
                $queue,
                $message['payload'],
                $message['delay'],
            ),
        ];
    }

    /**
     * Chunk batch entries by SQS count and payload-size limits.
     *
     * @param list<SqsBatchEntry> $entries
     * @return list<non-empty-list<SqsBatchEntry>>
     */
    protected function chunkBatchEntries(array $entries): array
    {
        [$chunks, $currentChunk, $currentBytes] = [[], [], 0];

        foreach ($entries as $entry) {
            $bytes = strlen($entry['MessageBody']);
            $wouldExceedCount = count($currentChunk) >= static::MAX_MESSAGES_PER_BATCH;
            $wouldExceedBytes = $currentBytes + $bytes > static::MAX_SQS_PAYLOAD_SIZE;

            if ($currentChunk !== [] && ($wouldExceedCount || $wouldExceedBytes)) {
                $chunks[] = $currentChunk;
                $currentChunk = [];
                $currentBytes = 0;
            }

            $currentChunk[] = $entry;
            $currentBytes += $bytes;
        }

        if ($currentChunk !== []) {
            $chunks[] = $currentChunk;
        }

        return $chunks;
    }

    /**
     * Determine if the payload should be stored in cache.
     */
    protected function willOverflow(string $payload): bool
    {
        if (! Arr::get($this->overflowStorage, 'enabled', false)) {
            return false;
        }

        return Arr::get($this->overflowStorage, 'always', false)
            || strlen($payload) >= static::MAX_SQS_PAYLOAD_SIZE;
    }

    /**
     * Build the cache path and pointer for an overflow payload.
     *
     * @return array{string, string}
     */
    protected function prepareOverflowPayload(string $payload): array
    {
        $decoded = json_decode($payload);
        $uuid = is_object($decoded)
            && isset($decoded->uuid)
            && is_string($decoded->uuid)
            && $decoded->uuid !== ''
            ? $decoded->uuid
            : (string) Str::uuid();
        $path = static::EXTENDED_PAYLOAD_CACHE_PREFIX . $uuid;

        return [$path, json_encode(['@pointer' => $path], JSON_THROW_ON_ERROR)];
    }

    /**
     * Store an overflow payload.
     */
    protected function storeOverflowPayload(CacheRepository $store, string $path, string $payload): void
    {
        if (! $store->put($path, $payload)) {
            throw new RuntimeException("Unable to store the SQS overflow payload [{$path}].");
        }
    }

    /**
     * Store one chunk's overflow payloads, cleaning every attempted write on failure.
     *
     * @param list<SqsBatchEntry> $chunk
     * @param array<array-key, array{path: string, payload: string}> $overflow
     */
    protected function storeBatchOverflowPayloads(array $chunk, array $overflow, CacheRepository $store): void
    {
        $paths = [];

        try {
            foreach ($chunk as $entry) {
                if (! isset($overflow[$entry['Id']])) {
                    continue;
                }

                $payload = $overflow[$entry['Id']];
                $paths[] = $payload['path'];
                $this->storeOverflowPayload($store, $payload['path'], $payload['payload']);
            }
        } catch (Throwable $exception) {
            if ($paths !== []) {
                try {
                    $this->cleanupOverflowPayloads($store, $paths);
                } catch (Throwable $cleanupException) {
                    if (! Coroutine::causedByCancellation($exception)) {
                        throw $cleanupException;
                    }

                    PoolErrorReporter::report($cleanupException);
                }
            }

            throw $exception;
        }
    }

    /**
     * Remove unpublished overflow payloads without hiding the primary failure.
     *
     * @param list<string> $paths
     */
    protected function cleanupOverflowPayloads(CacheRepository $store, array $paths): void
    {
        $cancellation = null;

        foreach ($paths as $path) {
            try {
                if (! $store->forget($path)) {
                    throw new RuntimeException("Unable to delete the SQS overflow payload [{$path}].");
                }
            } catch (Throwable $exception) {
                if ($cancellation === null && Coroutine::causedByCancellation($exception)) {
                    $cancellation = $exception;
                } else {
                    try {
                        $this->reportSecondaryFailure($exception);
                    } catch (Throwable $reportingCancellation) {
                        $cancellation = Coroutine::preferCancellation($cancellation, $reportingCancellation);
                    }
                }
            }
        }

        if ($cancellation !== null) {
            throw $cancellation;
        }
    }

    /**
     * Get the cache store for overflow payloads.
     */
    protected function overflowStore(): CacheRepository
    {
        /** @var CacheFactory $cache */
        $cache = $this->container->make('cache');
        /** @var ?string $store */
        $store = Arr::get($this->overflowStorage, 'store');

        return $cache->store($store);
    }

    /**
     * Pop the next job off of the queue.
     */
    public function pop(UnitEnum|string|null $queue = null): ?JobContract
    {
        $response = $this->sqs->receiveMessage([
            'QueueUrl' => $queue = $this->getQueue($queue),
            'MessageSystemAttributeNames' => ['ApproximateReceiveCount'],
        ]);

        if (! is_null($response['Messages']) && count($response['Messages']) > 0) {
            return new SqsJob(
                $this->container,
                $this->sqs,
                $response['Messages'][0],
                $this->connectionName,
                $queue,
                $this->overflowStorage,
            );
        }

        return null;
    }

    /**
     * Delete all of the jobs from the queue.
     */
    public function clear(UnitEnum|string|null $queue = null): int
    {
        return tap($this->size($queue), function () use ($queue): void {
            $this->sqs->purgeQueue([
                'QueueUrl' => $this->getQueue($queue),
            ]);

            if (Arr::get($this->overflowStorage, 'enabled')
                && Arr::get($this->overflowStorage, 'flush_on_clear')
                && ! $this->overflowStore()->getStore()->flush()) {
                throw new RuntimeException('Unable to clear the SQS overflow payload store.');
            }
        });
    }

    /**
     * Get the queueable options from the job.
     *
     * @return array{DelaySeconds?: int, MessageGroupId?: string, MessageDeduplicationId?: string}
     */
    public function getQueueableOptions(object|string $job, UnitEnum|string|null $queue, string $payload, DateInterval|DateTimeInterface|int|null $delay = null): array
    {
        // Make sure we have a queue name to properly determine if it's a FIFO queue...
        $queue = $this->resolveQueueName($queue);

        $isFifo = self::isFifo($queue, $this->suffix);
        if ($isFifo) {
            $this->ensureNoFifoDelay($delay);
        }

        $isObject = is_object($job);

        $options = [];

        // FIFO queues reject per-message DelaySeconds even when the value is zero.
        if (! empty($delay) && ! $isFifo) {
            $options['DelaySeconds'] = max(0, $this->secondsUntil($delay));
        }

        // If the job is a string job on a standard queue, there are no more options...
        if (! $isObject && ! $isFifo) {
            return $options;
        }

        $transformToString = fn ($value) => (string) $value;

        // The message group ID is required for FIFO queues and is optional for
        // standard queues. Job objects contain a group ID. With string jobs
        // sent to FIFO queues, assign these to the same message group ID.
        $messageGroupId = null;

        if ($isObject) {
            $messageGroupId = transform($job->messageGroup ?? (method_exists($job, 'messageGroup') ? $job->messageGroup() : null), $transformToString);
        }

        if ($isFifo && is_null($messageGroupId)) {
            $messageGroupId = transform($queue, $transformToString);
        }

        $options['MessageGroupId'] = $messageGroupId;

        // The message deduplication ID is only valid for FIFO queues. Every job
        // without the method will be considered unique. To use content-based
        // deduplication enable it in AWS and have the method return empty.
        $messageDeduplicationId = null;

        if ($isFifo) {
            $messageDeduplicationId = match (true) {
                $isObject && isset($job->deduplicator) && is_callable($job->deduplicator) => transform(call_user_func($job->deduplicator, $payload, $queue), $transformToString),
                $isObject && method_exists($job, 'deduplicationId') => transform($job->deduplicationId($payload, $queue), $transformToString),
                default => (string) Str::orderedUuid(),
            };
        }

        $options['MessageDeduplicationId'] = $messageDeduplicationId;

        return array_filter($options, static fn ($value) => $value !== null);
    }

    /**
     * @internal full queue URLs bypass the connection suffix
     */
    public static function isFifo(string $queue, string $suffix): bool
    {
        return str_ends_with($queue, '.fifo')
            || (str_ends_with($suffix, '.fifo') && filter_var($queue, FILTER_VALIDATE_URL) === false);
    }

    private function ensureNoFifoDelay(DateInterval|DateTimeInterface|int|null $delay): void
    {
        if ($delay !== null && $this->secondsUntil($delay) > 0) {
            throw new LogicException('SQS FIFO queues do not support per-message delays.');
        }
    }

    /**
     * Resolve the effective queue name.
     */
    protected function resolveQueueName(UnitEnum|string|null $queue): string
    {
        return self::resolveDestination(
            $this->queueRoutes(),
            $this->connectionName ?? null,
            $this->resolveOutboxQueue($this->normalizeQueue($queue)),
        );
    }

    /** @internal Also used to check durable routes before opening a connection. */
    public static function resolveDestination(QueueRoutes $routes, ?string $connection, ?string $queue): string
    {
        if ($queue === null || $queue === '') {
            $name = $connection === null ? '' : " [{$connection}]";
            throw new InvalidArgumentException("SQS connection{$name} requires a non-empty default queue.");
        }

        $target = $routes->forwardedQueue($queue, $connection);
        if ($target === '') {
            throw new InvalidArgumentException("SQS queue [{$queue}] requires a non-empty forwarding target.");
        }

        return $target;
    }

    /**
     * Get the queue or return the default.
     */
    public function getQueue(UnitEnum|string|null $queue): string
    {
        $queue = $this->resolveQueueName($queue);

        return filter_var($queue, FILTER_VALIDATE_URL) === false
            ? $this->suffixQueue($queue, $this->suffix)
            : $queue;
    }

    /**
     * Capture the logical destination before publication-time forwarding.
     */
    protected function resolveOutboxQueue(?string $queue): ?string
    {
        return $queue === null || $queue === '' ? $this->default : $queue;
    }

    /**
     * Capture FIFO options once while the original job and callbacks are available.
     *
     * @return array<string, mixed>
     */
    protected function prepareOutboxOptions(object|string $job, ?string $queue, string $payload): array
    {
        $options = $this->getQueueableOptions($job, $queue, $payload);

        return $options === [] ? [] : ['transport' => ['sqs' => $options]];
    }

    /**
     * Keep a delayed job staged until SQS can honor its remaining delay.
     */
    protected function availableAtForOutbox(?string $queue, ?int $deliverAt): int
    {
        $now = $this->currentTime();

        if ($deliverAt === null) {
            return $now;
        }

        return self::isFifo($this->resolveQueueName($queue), $this->suffix)
            ? $deliverAt
            : max($now, $deliverAt - 900);
    }

    /**
     * Add the given suffix to the given queue name.
     */
    protected function suffixQueue(string $queue, string $suffix = ''): string
    {
        $fifo = str_ends_with($queue, '.fifo') || str_ends_with($suffix, '.fifo');
        if ($fifo) {
            $queue = Str::chopEnd($queue, '.fifo');
            $suffix = Str::chopEnd($suffix, '.fifo');
        }

        return rtrim($this->prefix, '/') . '/' . Str::finish($queue, $suffix) . ($fifo ? '.fifo' : '');
    }

    /**
     * Get the underlying SQS instance.
     */
    public function getSqs(): SqsClient
    {
        return $this->sqs;
    }
}
