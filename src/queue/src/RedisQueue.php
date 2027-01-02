<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Queue\ClearableQueue;
use Hypervel\Contracts\Queue\IndexAwareQueue;
use Hypervel\Contracts\Queue\Job as JobContract;
use Hypervel\Contracts\Queue\PublishesOutboxMessages;
use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Queue\Concerns\EnqueuesPreparedBatches;
use Hypervel\Queue\Jobs\InspectedJob;
use Hypervel\Queue\Jobs\RedisJob;
use Hypervel\Queue\Outbox\OutboxBatchResult;
use Hypervel\Queue\Outbox\OutboxMessage;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use RuntimeException;
use Throwable;
use UnitEnum;

use function array_keys;
use function array_merge;
use function array_splice;
use function array_values;
use function bin2hex;
use function count;
use function intdiv;
use function is_int;
use function is_null;
use function json_decode;
use function preg_match;
use function random_bytes;
use function str_ends_with;
use function strlen;
use function substr;

/**
 * @phpstan-import-type PreparedBatchJob from Queue
 * @phpstan-type PopResult array{false, false, false, null}|array{string, string, false|int, ?string}
 */
class RedisQueue extends Queue implements ClearableQueue, IndexAwareQueue, PublishesOutboxMessages
{
    use EnqueuesPreparedBatches;

    public const int DEFAULT_RETRY_AFTER = 60;

    public const int DEFAULT_MIGRATION_BATCH_SIZE = -1;

    /**
     * Indicates if a secondary queue had a job available between checks of the primary queue.
     *
     * Only applicable when monitoring multiple named queues with a single instance.
     */
    protected bool $secondaryQueueHadJob = false;

    /**
     * Indicates if the connection is a Redis Cluster connection.
     */
    protected ?bool $isCluster = null;

    /**
     * Create a new Redis queue instance.
     *
     * @param Redis $redis the Redis factory implementation
     * @param string $default the connection name
     * @param null|string $connection the connection name
     * @param null|int $retryAfter the expiration time of a job
     * @param null|int $blockFor the maximum number of seconds to block for a job
     * @param int $migrationBatchSize The batch size to use when migrating delayed / expired jobs onto the primary queue. Negative values are infinite.
     */
    public function __construct(
        protected Redis $redis,
        protected string $default = 'default',
        protected ?string $connection = null,
        protected ?int $retryAfter = self::DEFAULT_RETRY_AFTER,
        protected ?int $blockFor = null,
        protected bool $dispatchAfterCommit = false,
        protected int $migrationBatchSize = self::DEFAULT_MIGRATION_BATCH_SIZE
    ) {
    }

    /**
     * Get the size of the queue.
     */
    public function size(UnitEnum|string|null $queue = null): int
    {
        $queue = $this->getQueueRedisKey($queue);

        return $this->getConnection()->ensureNotQueueing()->eval(
            LuaScripts::size(),
            3,
            $queue,
            $queue . ':delayed',
            $queue . ':reserved',
        );
    }

    /**
     * Get the number of pending jobs.
     */
    public function pendingSize(UnitEnum|string|null $queue = null): int
    {
        // @phpstan-ignore return.type (the command requires an immediate reply and the integer return type rejects a failure)
        return $this->getConnection()->ensureNotQueueing()->llen($this->getQueueRedisKey($queue));
    }

    /**
     * Get the number of delayed jobs.
     */
    public function delayedSize(UnitEnum|string|null $queue = null): int
    {
        // @phpstan-ignore return.type (the command requires an immediate reply and the integer return type rejects a failure)
        return $this->getConnection()->ensureNotQueueing()->zcard($this->getQueueRedisKey($queue) . ':delayed');
    }

    /**
     * Get the number of reserved jobs.
     */
    public function reservedSize(UnitEnum|string|null $queue = null): int
    {
        // @phpstan-ignore return.type (the command requires an immediate reply and the integer return type rejects a failure)
        return $this->getConnection()->ensureNotQueueing()->zcard($this->getQueueRedisKey($queue) . ':reserved');
    }

    /**
     * Get the number of jobs across every queue.
     */
    public function totalSize(): int
    {
        return $this->sumQueueSizes(static fn (RedisProxy $connection, string $queue): int => $connection->eval(
            LuaScripts::size(),
            3,
            $queue,
            $queue . ':delayed',
            $queue . ':reserved',
        ));
    }

    /**
     * Get the number of pending jobs across every queue.
     */
    public function totalPendingSize(): int
    {
        // @phpstan-ignore return.type (the command requires an immediate reply and the integer return type rejects a failure)
        return $this->sumQueueSizes(static fn (RedisProxy $connection, string $queue): int => $connection->llen($queue));
    }

    /**
     * Get the number of delayed jobs across every queue.
     */
    public function totalDelayedSize(): int
    {
        // @phpstan-ignore return.type (the command requires an immediate reply and the integer return type rejects a failure)
        return $this->sumQueueSizes(static fn (RedisProxy $connection, string $queue): int => $connection->zcard($queue . ':delayed'));
    }

    /**
     * Get the number of reserved jobs across every queue.
     */
    public function totalReservedSize(): int
    {
        // @phpstan-ignore return.type (the command requires an immediate reply and the integer return type rejects a failure)
        return $this->sumQueueSizes(static fn (RedisProxy $connection, string $queue): int => $connection->zcard($queue . ':reserved'));
    }

    /**
     * Sum the job counts across physical queues on one connection.
     *
     * @param Closure(RedisProxy, string): int $size
     */
    private function sumQueueSizes(Closure $size): int
    {
        $connection = $this->getConnection();

        return $connection->withPinnedConnection(function () use ($connection, $size): int {
            $total = 0;

            foreach ($this->allQueueNames() as $name) {
                // Forwarding discovered names again would count the destination twice.
                $total += $size($connection, $this->formatQueueRedisKey($name));
            }

            return $total;
        });
    }

    /**
     * Get the pending jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function pendingJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->inspectJobs($queue);
    }

    /**
     * Get the delayed jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function delayedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->inspectJobs($queue, ':delayed');
    }

    /**
     * Get the reserved jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function reservedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->inspectJobs($queue, ':reserved');
    }

    /**
     * Get all pending jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allPendingJobs(): Collection
    {
        return $this->inspectAllQueues();
    }

    /**
     * Get all delayed jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allDelayedJobs(): Collection
    {
        return $this->inspectAllQueues(':delayed');
    }

    /**
     * Get all reserved jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allReservedJobs(): Collection
    {
        return $this->inspectAllQueues(':reserved');
    }

    /**
     * Get the unique queue names.
     *
     * @return Collection<int, string>
     */
    protected function allQueueNames(): Collection
    {
        return $this->getConnection()->ensureNotQueueing()->withConnection(
            fn (RedisConnection $connection): Collection => $this->allQueueNamesUsing($connection),
            transform: false,
        );
    }

    /**
     * Get the unique queue names using an already-held raw connection.
     *
     * @return Collection<int, string>
     */
    protected function allQueueNamesUsing(RedisConnection $connection): Collection
    {
        $this->isCluster ??= $connection->isCluster();
        $names = [];

        foreach ($connection->safeScan('queues:*') as $key) {
            $name = substr($key, strlen('queues:'));

            foreach ([':delayed', ':reserved', ':notify'] as $storageSuffix) {
                if (str_ends_with($name, $storageSuffix)) {
                    $name = substr($name, 0, -strlen($storageSuffix));
                    break;
                }
            }

            // Cluster hash tags are routing syntax, so discovery reports the
            // canonical queue name. On standalone Redis, braces remain identity.
            if ($this->isCluster && preg_match('/^\{([^{}]+)\}$/', $name, $matches) === 1) {
                $name = $matches[1];
            }

            // Keep the string value because PHP converts numeric array keys to integers.
            $names[$name] = $name;
        }

        return new Collection(array_values($names));
    }

    /**
     * Inspect jobs from one queue while holding one Redis connection.
     *
     * @return Collection<int, InspectedJob>
     */
    protected function inspectJobs(UnitEnum|string|null $queue, string $suffix = ''): Collection
    {
        $queue = $this->normalizeQueue($queue);
        $name = $queue === null || $queue === '' ? $this->default : $queue;

        return $this->getConnection()->ensureNotQueueing()->withConnection(
            function (RedisConnection $connection) use ($name, $suffix): Collection {
                $this->isCluster ??= $connection->isCluster();

                return $this->inspectJobsUsing($connection, $name, $suffix);
            },
            transform: false,
        );
    }

    /**
     * Inspect jobs across every queue while holding one Redis connection.
     *
     * @return Collection<int, InspectedJob>
     */
    protected function inspectAllQueues(string $suffix = ''): Collection
    {
        // Scan results already name physical queues, including backlogs left before forwarding was configured.
        return $this->getConnection()->ensureNotQueueing()->withConnection(
            fn (RedisConnection $connection): Collection => $this->allQueueNamesUsing($connection)
                ->flatMap(fn (string $name): Collection => $this->inspectJobsAtKey($connection, $this->formatQueueRedisKey($name), $name, $suffix)),
            transform: false,
        );
    }

    /**
     * Inspect one Redis queue using an already-held raw connection.
     *
     * @return Collection<int, InspectedJob>
     */
    protected function inspectJobsUsing(RedisConnection $connection, string $name, string $suffix): Collection
    {
        return $this->inspectJobsAtKey($connection, $this->getQueueRedisKey($name), $name, $suffix);
    }

    /**
     * Inspect a formatted storage key while retaining the requested queue identity.
     *
     * @return Collection<int, InspectedJob>
     */
    protected function inspectJobsAtKey(RedisConnection $connection, string $key, string $name, string $suffix): Collection
    {
        $key .= $suffix;
        $payloads = $suffix === ''
            ? $connection->lrange($key, 0, -1)
            : $connection->zRange($key, 0, -1);

        return (new Collection($payloads ?: []))
            ->map(fn (string $payload): InspectedJob => InspectedJob::fromPayload($payload, queue: $name));
    }

    /**
     * Get the creation timestamp of the oldest pending job, excluding delayed jobs.
     */
    public function creationTimeOfOldestPendingJob(UnitEnum|string|null $queue = null): ?int
    {
        $payload = $this->getConnection()->ensureNotQueueing()->lindex($this->getQueueRedisKey($queue), 0);

        if (! $payload) {
            return null;
        }

        $data = json_decode($payload, true);

        return $data['createdAt'] ?? null;
    }

    /**
     * Prepare the payload and delay for each of the given jobs.
     *
     * @param array<int, object|string> $jobs
     * @return array<int, PreparedBatchJob>
     */
    protected function prepareBatchJobs(array $jobs, mixed $data, ?string $queue): array
    {
        return parent::prepareBatchJobs($jobs, $data, $this->getQueue($queue));
    }

    /**
     * Store a prepared batch and raise its queue lifecycle events.
     *
     * @param array<int, PreparedBatchJob> $jobs
     */
    protected function enqueueBatch(array $jobs, ?string $queue): void
    {
        $this->writePreparedJobs($jobs, $queue, null);
    }

    /**
     * Publish the group using the configured Redis writer.
     *
     * @param array<int, PreparedBatchJob> $jobs
     */
    protected function publishPreparedBatch(array $jobs, ?string $queue, ?BatchEnqueueAttempt $attempt): mixed
    {
        if ($attempt === null || $this->usesCustomBatchWriter(self::class, 'enqueueBatch')) {
            $attempt?->attempting(array_keys($jobs));
            $this->enqueueBatch(array_values($jobs), $queue);
            $attempt?->accepted(array_keys($jobs));
        } else {
            $this->writePreparedJobs($jobs, $queue, $attempt);
        }

        return null;
    }

    /**
     * Distinguish Redis acknowledgement from payload preparation and listener failures.
     *
     * @param array<int, PreparedBatchJob> $jobs
     */
    protected function writePreparedJobs(array $jobs, ?string $queue, ?BatchEnqueueAttempt $attempt): void
    {
        $sendAttempted = false;

        try {
            foreach ($jobs as $index => $job) {
                $jobs[$index]['payload'] = $this->finalizePayloadForQueueing(
                    $queue,
                    $job['job'],
                    $job['payload'],
                    $job['delay'],
                );
            }

            $connection = $this->getConnection()->ensureNotQueueing();
            foreach ($jobs as $index => $job) {
                $this->raiseJobQueueingEvent($queue, $job['job'], $job['payload'], $job['delay']);
                $jobs[$index]['storedPayload'] = $this->preparePayloadForPush(
                    $job['job'],
                    $job['payload'],
                    $queue,
                );
            }

            $arguments = [];

            foreach ($jobs as $job) {
                $arguments[] = $job['delay'] === null ? 'i' : $this->availableAt($job['delay']);
                $arguments[] = $job['storedPayload'];
            }

            $connection->ensureNotQueueing();
            $this->isCluster ??= $connection->isCluster();
            $queueKey = $this->getQueueRedisKey($queue);
            $sendAttempted = true;
            $attempt?->attempting(array_keys($jobs));
            $this->pushRawBatch($connection, $queueKey, $arguments);
            $attempt?->accepted(array_keys($jobs));
        } catch (Throwable $exception) {
            $this->notifyBatchMembersOfFailure(
                $jobs,
                fn (array $job) => $this->raiseJobQueueingFailedEvent($queue, $job['job'], $job['payload'], $job['delay'], $exception, $sendAttempted),
            );

            throw $exception;
        }

        foreach ($jobs as $job) {
            $this->acceptDispatchLocks($job['job']);
        }

        $exception = $this->notifyBatchMembers(
            $jobs,
            fn (array $job) => $this->handlePayloadPushed($job['storedPayload'], $queue),
            fn (array $job) => $this->raiseJobQueuedEvent($queue, null, $job['job'], $job['payload'], $job['delay']),
        );

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Publish stored outbox messages with one confirmed script per destination.
     *
     * @param list<OutboxMessage> $messages
     */
    public function publishOutboxMessages(array $messages): OutboxBatchResult
    {
        $accepted = [];
        $observerFailure = null;

        if ($messages === []) {
            return new OutboxBatchResult;
        }

        try {
            $connection = $this->getConnection()->ensureNotQueueing();
            $this->isCluster ??= $connection->isCluster();
            $groups = [];

            foreach ($messages as $message) {
                $groups[$this->getQueueRedisKey($message->queue)][] = $message;
            }

            foreach ($groups as $queueKey => $group) {
                $prepared = [];
                $arguments = [];
                $now = $this->currentTime();

                foreach ($group as $message) {
                    $payload = $this->preparePayloadForOutboxPublication($message->payload, $message->queue);
                    $prepared[] = ['payload' => $payload, 'queue' => $message->queue];
                    $arguments[] = $message->deliverAt !== null && $message->deliverAt > $now ? $message->deliverAt : 'i';
                    $arguments[] = $payload;
                }

                $this->pushRawBatch($connection->ensureNotQueueing(), $queueKey, $arguments);

                foreach ($group as $message) {
                    $accepted[] = $message->id;
                }

                // Observers report after publication, so they must not hold back later destinations.
                $failure = $this->notifyBatchMembers($prepared, fn (array $member) => $this->handlePayloadPushed($member['payload'], $member['queue']));
                $observerFailure ??= $failure;
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            if ($observerFailure !== null) {
                $this->reportSecondaryFailure($observerFailure);
            }

            return new OutboxBatchResult($accepted, failure: $exception);
        }

        return new OutboxBatchResult($accepted, failure: $observerFailure);
    }

    /**
     * Add publication-time metadata without recreating the stored job payload.
     */
    protected function preparePayloadForOutboxPublication(string $payload, ?string $queue): string
    {
        return $payload;
    }

    /**
     * Store alternating availability and payload arguments with exact confirmation.
     *
     * @param list<int|string> $arguments
     */
    protected function pushRawBatch(RedisProxy $connection, string $queueKey, array $arguments): void
    {
        $stored = $connection->evalWithShaCache(
            LuaScripts::bulk(),
            [$queueKey, $queueKey . ':notify', $queueKey . ':delayed'],
            $arguments,
        );

        if (! is_int($stored) || $stored !== intdiv(count($arguments), 2)) {
            throw new RuntimeException('Redis did not confirm every queued job in the batch.');
        }
    }

    /**
     * Push a new job onto the queue.
     */
    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            null,
            static function (RedisQueue $owner, string $payload, ?string $queue) {
                return $owner->pushRaw($payload, $queue);
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     */
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        $queue = $this->getQueueRedisKey($queue);

        $this->getConnection()->evalWithShaCache(
            LuaScripts::push(),
            [$queue, $queue . ':notify'],
            [$payload],
        );

        return json_decode($payload, true)['id'] ?? null;
    }

    /**
     * Push a new job onto the queue after a delay.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data, $delay),
            $queue,
            $delay,
            static function (
                RedisQueue $owner,
                string $payload,
                ?string $queue,
                DateInterval|DateTimeInterface|int $delay
            ) {
                return $owner->laterRaw($delay, $payload, $queue);
            }
        );
    }

    /**
     * Push a raw job onto the queue after (n) seconds.
     */
    protected function laterRaw(DateInterval|DateTimeInterface|int $delay, string $payload, ?string $queue = null): mixed
    {
        $queue = $this->getQueueRedisKey($queue);

        $this->getConnection()->evalWithShaCache(
            LuaScripts::later(),
            [$queue . ':delayed'],
            [$this->availableAt($delay), $payload],
        );

        return json_decode($payload, true)['id'] ?? null;
    }

    /**
     * Create a payload string from the given job and data.
     *
     * @param array<array-key, mixed>|object|string $job
     * @return array<string, mixed>
     */
    protected function createPayloadArray(array|object|string $job, ?string $queue, mixed $data = ''): array
    {
        return array_merge(parent::createPayloadArray($job, $queue, $data), [
            'id' => $this->getRandomId(),
            'attempts' => 0,
        ]);
    }

    /**
     * Pop the next job off of the queue.
     */
    public function pop(UnitEnum|string|null $queue = null, int $index = 0): ?JobContract
    {
        $queue = $this->normalizeQueue($queue);
        $prefixed = $this->getQueueRedisKey($queue);

        [$job, $reserved, $attempts, $token] = $this->reserveNextJob($prefixed, ! $this->secondaryQueueHadJob && $index === 0);

        if ($index === 0) {
            $this->secondaryQueueHadJob = false;
        }

        if ($reserved !== false) {
            if ($index > 0) {
                $this->secondaryQueueHadJob = true;
            }

            return new RedisJob(
                $this->container,
                $this,
                $job,
                $reserved,
                $this->connectionName,
                $queue === null || $queue === '' ? $this->default : $queue,
                $attempts === false ? null : $attempts,
                $token,
            );
        }

        return null;
    }

    /**
     * Migrate due jobs and reserve the next job.
     *
     * @return PopResult
     */
    protected function reserveNextJob(string $queue, bool $block): array
    {
        if (static::class === self::class) {
            return $this->migrateAndPop($queue, $block);
        }

        // A subclass may override the migration and retrieval hooks.
        $this->migrate($queue);

        return $this->retrieveNextJob($queue, $block);
    }

    /**
     * Migrate due jobs and reserve the next job in a single Redis script.
     *
     * @param null|Closure(list<string>, list<string>): void $afterMigration receives the delayed and expired jobs the script moved, before any blocking wait
     * @return PopResult
     */
    protected function migrateAndPop(string $queue, bool $block, ?Closure $afterMigration = null): array
    {
        $now = $this->currentTime();
        $token = bin2hex(random_bytes(12));
        $nextJob = $this->getConnection()->ensureNotQueueing()->evalWithShaCache(
            LuaScripts::migrateAndPop(),
            [$queue, $queue . ':reserved', $queue . ':notify', $queue . ':delayed'],
            [
                $this->availableAt($this->retryAfter),
                $now,
                $this->migrationBatchSize,
                (int) ($this->retryAfter !== null),
                (int) ($afterMigration !== null),
                $token,
            ],
        );

        if ($afterMigration !== null && ! empty($nextJob)) {
            $afterMigration(...array_splice($nextJob, 3));
        }

        return $this->resolvePopResult($queue, $nextJob, $block, $token);
    }

    /**
     * Migrate any delayed or expired jobs onto the primary queue.
     */
    protected function migrate(string $queue): void
    {
        $this->migrateExpiredJobs($queue . ':delayed', $queue);

        if (! is_null($this->retryAfter)) {
            $this->migrateExpiredJobs($queue . ':reserved', $queue);
        }
    }

    /**
     * Migrate the delayed jobs that are ready to the regular queue.
     *
     * @return list<string>
     */
    public function migrateExpiredJobs(string $from, string $to): array
    {
        return $this->getConnection()->ensureNotQueueing()->evalWithShaCache(
            LuaScripts::migrateExpiredJobs(),
            [$from, $to, $to . ':notify'],
            [$this->currentTime(), $this->migrationBatchSize],
        );
    }

    /**
     * Retrieve the next job from the queue.
     *
     * @return PopResult
     */
    protected function retrieveNextJob(string $queue, bool $block = true): array
    {
        $token = bin2hex(random_bytes(12));
        $nextJob = $this->getConnection()->ensureNotQueueing()->evalWithShaCache(
            LuaScripts::pop(),
            [$queue, $queue . ':reserved', $queue . ':notify'],
            [$this->availableAt($this->retryAfter), $token],
        );

        return $this->resolvePopResult($queue, $nextJob, $block, $token);
    }

    /**
     * Wait for a notification after an empty poll and retry without migrating again.
     *
     * @param array{false, false, false}|array{string, string, false|int}|array{}|false $nextJob
     * @return PopResult
     */
    private function resolvePopResult(string $queue, array|false $nextJob, bool $block, string $token): array
    {
        if (! empty($nextJob) && $nextJob[0] !== false) {
            return [$nextJob[0], $nextJob[1], $nextJob[2], $nextJob[2] === false ? null : $token];
        }

        if (! empty($nextJob) && $this->blockFor !== null && $block
            && $this->getConnection()->blpop([$queue . ':notify'], $this->blockFor)
        ) {
            return $this->retrieveNextJob($queue, false);
        }

        return [false, false, false, null];
    }

    /**
     * Delete a reserved job from the queue.
     */
    public function deleteReserved(string $queue, RedisJob $job): bool
    {
        $removed = $this->getConnection()->ensureNotQueueing()->zrem($this->getQueueRedisKey($queue) . ':reserved', $job->getReservedJob());

        return $this->reservationMatched($removed);
    }

    /**
     * Delete a reserved job from the reserved queue and release it.
     */
    public function deleteAndRelease(string $queue, RedisJob $job, DateInterval|DateTimeInterface|int $delay): bool
    {
        $queue = $this->getQueueRedisKey($queue);

        $released = $this->getConnection()->ensureNotQueueing()->evalWithShaCache(
            LuaScripts::release(),
            [$queue . ':delayed', $queue . ':reserved'],
            [$job->getReservedJob(), $this->availableAt($delay)],
        );

        return $this->reservationMatched($released);
    }

    private function reservationMatched(mixed $result): bool
    {
        return match ($result) {
            1 => true,
            0 => false,
            default => throw new RuntimeException('Redis did not confirm removal of the queue reservation.'),
        };
    }

    /**
     * Delete all of the jobs from the queue.
     */
    public function clear(UnitEnum|string|null $queue = null): int
    {
        $queue = $this->getQueueRedisKey($queue);

        return $this->getConnection()->ensureNotQueueing()
            ->eval(
                LuaScripts::clear(),
                4,
                $queue,
                $queue . ':delayed',
                $queue . ':reserved',
                $queue . ':notify',
            );
    }

    /**
     * Get a random ID string.
     */
    protected function getRandomId(): string
    {
        return Str::random(32);
    }

    /**
     * Get the queue or return the default.
     */
    public function getQueue(UnitEnum|string|null $queue): string
    {
        $queue = $this->normalizeQueue($queue);

        return 'queues:' . $this->resolveQueue($queue === null || $queue === '' ? $this->default : $queue);
    }

    /**
     * Capture the logical destination before publication-time forwarding.
     */
    protected function resolveOutboxQueue(?string $queue): ?string
    {
        return $queue === null || $queue === '' ? $this->default : $queue;
    }

    /**
     * Publish delayed Redis jobs immediately into their delayed set.
     */
    protected function availableAtForOutbox(?string $queue, ?int $deliverAt): int
    {
        return $this->currentTime();
    }

    /**
     * Get the cluster-safe Redis key for the given queue.
     *
     * Queue names are forwarded once before adding the storage prefix and hash tag.
     */
    protected function getQueueRedisKey(UnitEnum|string|null $queue = null): string
    {
        $queue = $this->normalizeQueue($queue);

        return $this->formatQueueRedisKey($this->resolveQueue($queue === null || $queue === '' ? $this->default : $queue));
    }

    /**
     * Format a physical queue name as a cluster-safe Redis key.
     *
     * Redis Cluster requires every key passed to a multi-key Lua script to live
     * on the same hash slot. Only storage keys are hash-tagged here.
     */
    protected function formatQueueRedisKey(string $queue): string
    {
        return $this->isClusterConnection() && ! RedisConnection::hasHashTag($queue)
            ? 'queues:{' . $queue . '}'
            : 'queues:' . $queue;
    }

    /**
     * Determine if the queue connection is a Redis Cluster connection.
     */
    protected function isClusterConnection(): bool
    {
        return $this->isCluster ??= $this->getConnection()->isCluster();
    }

    /**
     * Get the connection for the queue.
     */
    public function getConnection(): RedisProxy
    {
        return $this->redis->connection($this->connection)->ensurePrimaryReads('Queues');
    }

    /**
     * Get the underlying Redis instance.
     */
    public function getRedis(): Redis
    {
        return $this->redis;
    }
}
