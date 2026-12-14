<?php

declare(strict_types=1);

namespace Hypervel\Queue\Concerns;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Queue\BatchEnqueueAttempt;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Outbox\OutboxDispatcher;
use Hypervel\Support\Str;
use JsonException;
use LogicException;
use Throwable;

use function array_fill_keys;
use function array_keys;
use function array_values;
use function is_array;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function max;

trait StagesOutboxJobs
{
    protected const string OUTBOX_FORWARDED_CONTEXT_KEY = '__queue.outbox.forwarded';

    /**
     * Whether this connection stages jobs through the outbox by default.
     */
    protected bool $dispatchViaOutbox = false;

    /**
     * Determine whether the job selects outbox delivery.
     */
    protected function shouldDispatchViaOutbox(object|string $job): bool
    {
        $selected = $job->viaOutbox ?? ($job instanceof ShouldQueueViaOutbox || $this->dispatchViaOutbox);

        return $selected && (CoroutineContext::get(self::OUTBOX_FORWARDED_CONTEXT_KEY)['job'] ?? null) !== $job;
    }

    /**
     * Run a child attempt or handler with its own forwarding context.
     *
     * @param null|array{job: object|string, afterCommitHandled: bool, onFailure?: Closure(?bool): void} $forwarded
     */
    protected function withOutboxForwarding(?array $forwarded, callable $callback): mixed
    {
        $previous = CoroutineContext::get(self::OUTBOX_FORWARDED_CONTEXT_KEY);

        if ($previous === $forwarded) {
            return $callback();
        }

        $forwarded === null
            ? CoroutineContext::forget(self::OUTBOX_FORWARDED_CONTEXT_KEY)
            : CoroutineContext::set(self::OUTBOX_FORWARDED_CONTEXT_KEY, $forwarded);

        try {
            return $callback();
        } finally {
            $previous === null
                ? CoroutineContext::forget(self::OUTBOX_FORWARDED_CONTEXT_KEY)
                : CoroutineContext::set(self::OUTBOX_FORWARDED_CONTEXT_KEY, $previous);
        }
    }

    /**
     * Report a known single-send outcome to the failover attempt handling this job.
     *
     * @param array<array-key, mixed>|object|string $job
     */
    protected function reportForwardedFailure(array|object|string $job, bool $queued): void
    {
        if (is_object($job) && isset($job->batchId)) {
            $forwarded = CoroutineContext::get(self::OUTBOX_FORWARDED_CONTEXT_KEY);
            if (($forwarded['job'] ?? null) === $job && isset($forwarded['onFailure'])) {
                ($forwarded['onFailure'])($queued);
            }
        }
    }

    /**
     * Determine whether this driver needs SQL staging for the selected job.
     */
    protected function shouldStageViaOutbox(object|string $job): bool
    {
        return $this->shouldDispatchViaOutbox($job);
    }

    /**
     * Select an explicit transaction for a local or failover after-commit fallback.
     */
    protected function resolveOutboxCommitConnection(DatabaseTransactionsManager $transactions, object|string $job): ?string
    {
        if (! $this->shouldDispatchViaOutbox($job) || ($database = $job->outboxDatabase ?? null) === null) {
            return null;
        }

        /** @var ConnectionResolverInterface $resolver */
        $resolver = $this->container->make('db');
        $owner = $resolver->connection($database)->getNameWithReadWriteType() ?? '';
        $active = $transactions->callbackApplicableTransactions();

        if ($active->isNotEmpty() && ! $transactions->hasApplicableTransaction($owner)) {
            throw new LogicException("Outbox database [{$database}] does not own an active transaction.");
        }

        return $owner;
    }

    /**
     * Stage a single job through its normal guarded enqueue lifecycle.
     */
    protected function enqueueViaOutbox(object|string $job, string $payload, ?string $queue, DateInterval|DateTimeInterface|int|null $delay): string
    {
        $sendAttempted = false;

        try {
            $dispatcher = $this->container->make(OutboxDispatcher::class);
            $connection = $dispatcher->databaseFor($job);
            $payload = $this->finalizePayloadForQueueing($queue, $job, $payload, $delay);
            $row = $this->prepareOutboxRow($job, $payload, $queue, $delay);
            $this->raiseJobQueueingEvent($queue, $job, $payload, $delay);
            $sendAttempted = true;
            $dispatcher->store($connection, [$row], [$job]);
        } catch (Throwable $exception) {
            $this->raiseJobQueueingFailedEvent($queue, $job, $payload, $delay, $exception, $sendAttempted);

            throw $exception;
        }

        $this->acceptDispatchLocks($job);
        $this->raiseJobQueuedEvent($queue, $row['uuid'], $job, $payload, $delay);

        return $row['uuid'];
    }

    /**
     * Stage selected jobs in owner groups and return the direct remainder.
     *
     * @param array<int, object|string> $jobs
     * @return array<int, object|string>
     */
    protected function stageOutboxJobs(array $jobs, mixed $data, ?string $queue, ?BatchEnqueueAttempt $attempt = null): array
    {
        $direct = $jobs;
        $selected = [];

        foreach ($jobs as $index => $job) {
            if ($this->shouldStageViaOutbox($job)) {
                $selected[$index] = $job;
                unset($direct[$index]);
            }
        }

        if ($direct !== []) {
            $this->validateBulkJobs($direct, $queue);
        }
        if ($selected === []) {
            return $jobs;
        }

        $dispatcher = $this->container->make(OutboxDispatcher::class);
        $prepared = $this->prepareBatchJobsWithOffsets($selected, $data, $queue);
        $groups = [];
        $attempted = [];

        try {
            // Resolve every owner before finalization or insertion of any group.
            foreach ($prepared as $index => $member) {
                $connection = $dispatcher->databaseFor($member['job']);
                $name = $connection->getNameWithReadWriteType() ?? '';
                $groups[$name]['connection'] = $connection;
                $groups[$name]['members'][] = $index;
            }

            foreach ($groups as $group) {
                $rows = [];
                $groupJobs = [];

                foreach ($group['members'] as $index) {
                    $member = &$prepared[$index];
                    $member['payload'] = $this->finalizePayloadForQueueing($queue, $member['job'], $member['payload'], $member['delay']);
                    $rows[] = $this->prepareOutboxRow($member['job'], $member['payload'], $queue, $member['delay']);
                    $groupJobs[] = $member['job'];
                    unset($member);
                }

                foreach ($group['members'] as $index) {
                    $member = $prepared[$index];
                    $this->raiseJobQueueingEvent($queue, $member['job'], $member['payload'], $member['delay']);
                }

                $attempted = array_fill_keys($group['members'], true);
                $dispatcher->store($group['connection'], $rows, $groupJobs);
                $attempt?->accepted($group['members']);
                $accepted = [];

                foreach ($group['members'] as $position => $index) {
                    $member = $prepared[$index];
                    $this->acceptDispatchLocks($member['job']);
                    $member['uuid'] = $rows[$position]['uuid'];
                    $accepted[] = $member;
                    unset($prepared[$index]);
                }

                $failure = $this->notifyBatchMembers($accepted, function (array $member) use ($queue): void {
                    $this->raiseJobQueuedEvent($queue, $member['uuid'], $member['job'], $member['payload'], $member['delay']);
                });

                if ($failure !== null) {
                    throw $failure;
                }
            }
        } catch (Throwable $exception) {
            // Stored groups were removed, so only the group whose store failed was attempted.
            $this->notifyBatchMembersOfFailure(array_keys($prepared), function (int $index) use ($prepared, $attempted, $queue, $exception): void {
                $member = $prepared[$index];
                $this->raiseJobQueueingFailedEvent($queue, $member['job'], $member['payload'], $member['delay'], $exception, isset($attempted[$index]));
            });

            throw $exception;
        }

        return $attempt === null ? array_values($direct) : $direct;
    }

    /**
     * Build a byte-preserving row from a finalized payload.
     *
     * @return array<string, mixed>
     */
    protected function prepareOutboxRow(object|string $job, string $payload, ?string $queue, DateInterval|DateTimeInterface|int|null $delay): array
    {
        $storedPayload = $this->preparePayloadForOutbox($job, $payload);

        try {
            $decoded = json_decode($storedPayload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidPayloadException('Unable to decode the outbox payload: ' . $exception->getMessage(), $storedPayload);
        }

        if (! is_array($decoded) || ! is_string($decoded['uuid'] ?? null) || ! Str::isUuid($decoded['uuid'])) {
            throw new InvalidPayloadException('The outbox payload must contain a valid job UUID.', $storedPayload);
        }

        $queue = $this->resolveOutboxQueue($queue);
        $now = $this->currentTime();
        // Even an already-due timer overrides SQS's queue-level delay.
        $deliverAt = empty($delay) ? null : max($this->availableAt($delay), $now);
        $options = $this->prepareOutboxOptions($job, $queue, $storedPayload);

        return [
            'uuid' => $decoded['uuid'],
            'connection' => $this->connectionName,
            'queue' => $queue,
            'payload' => $storedPayload,
            'options' => $options === [] ? null : json_encode($options, JSON_THROW_ON_ERROR),
            'deliver_at' => $deliverAt,
            'attempts' => 0,
            'available_at' => $this->availableAtForOutbox($queue, $deliverAt),
            'lease_token' => null,
            'last_error' => null,
            'created_at' => $now,
        ];
    }

    /**
     * Expand the logical destination without applying publication-time forwarding.
     */
    protected function resolveOutboxQueue(?string $queue): ?string
    {
        return $queue;
    }

    /**
     * Add metadata required while the original job is still available.
     */
    protected function preparePayloadForOutbox(object|string $job, string $payload): string
    {
        return $payload;
    }

    /**
     * Capture transport options that cannot be recovered from the stored envelope.
     *
     * @return array<string, mixed>
     */
    protected function prepareOutboxOptions(object|string $job, ?string $queue, string $payload): array
    {
        return [];
    }

    /**
     * Determine when a stored message may first be published.
     */
    protected function availableAtForOutbox(?string $queue, ?int $deliverAt): int
    {
        return $deliverAt ?? $this->currentTime();
    }
}
