<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Queue\Job as JobContract;
use Hypervel\Queue\Jobs\BeanstalkdJob;
use Hypervel\Support\Collection;
use Pheanstalk\Contract\JobIdInterface;
use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Exception\TubeNotFoundException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\Job;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\TubeName;
use Pheanstalk\Values\TubeStats;
use UnitEnum;

use function max;

class BeanstalkdQueue extends Queue
{
    /**
     * Create a new Beanstalkd queue instance.
     *
     * @param PheanstalkManagerInterface&PheanstalkPublisherInterface&PheanstalkSubscriberInterface $pheanstalk
     * @param string $default the name of the default tube
     * @param int $timeToRun the "time to run" for all pushed jobs
     * @param int<0, max> $blockFor the maximum number of seconds to block for a job
     */
    public function __construct(
        protected PheanstalkManagerInterface $pheanstalk,
        protected string $default,
        protected int $timeToRun,
        protected int $blockFor = 0,
        bool $dispatchAfterCommit = false
    ) {
        $this->dispatchAfterCommit = $dispatchAfterCommit;
    }

    /**
     * Get the size of the queue.
     */
    public function size(UnitEnum|string|null $queue = null): int
    {
        $stats = $this->tubeStats($queue);

        if ($stats === null) {
            return 0;
        }

        return $stats->currentJobsReady
            + $stats->currentJobsDelayed
            + $stats->currentJobsReserved;
    }

    /**
     * Get the number of pending jobs.
     */
    public function pendingSize(UnitEnum|string|null $queue = null): int
    {
        return $this->tubeStats($queue)->currentJobsReady ?? 0;
    }

    /**
     * Get the number of delayed jobs.
     */
    public function delayedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->tubeStats($queue)->currentJobsDelayed ?? 0;
    }

    /**
     * Get the number of reserved jobs.
     */
    public function reservedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->tubeStats($queue)->currentJobsReserved ?? 0;
    }

    /**
     * Get tube statistics, treating a tube that has not been created as empty.
     */
    protected function tubeStats(UnitEnum|string|null $queue): ?TubeStats
    {
        try {
            return $this->pheanstalk->statsTube(new TubeName($this->getQueue($queue)));
        } catch (TubeNotFoundException) {
            return null;
        }
    }

    /**
     * Get the number of jobs across every queue.
     */
    public function totalSize(): int
    {
        $stats = $this->pheanstalk->stats();

        return $stats->currentJobsReady
            + $stats->currentJobsDelayed
            + $stats->currentJobsReserved;
    }

    /**
     * Get the number of pending jobs across every queue.
     */
    public function totalPendingSize(): int
    {
        return $this->pheanstalk->stats()->currentJobsReady;
    }

    /**
     * Get the number of delayed jobs across every queue.
     */
    public function totalDelayedSize(): int
    {
        return $this->pheanstalk->stats()->currentJobsDelayed;
    }

    /**
     * Get the number of reserved jobs across every queue.
     */
    public function totalReservedSize(): int
    {
        return $this->pheanstalk->stats()->currentJobsReserved;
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
     */
    public function creationTimeOfOldestPendingJob(UnitEnum|string|null $queue = null): ?int
    {
        // Not supported by Beanstalkd...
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
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            null,
            static function (BeanstalkdQueue $owner, string $payload, ?string $queue) {
                return $owner->pushRaw($payload, $queue);
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     */
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        $this->pheanstalk->useTube(new TubeName($this->getQueue($queue)));

        return $this->pheanstalk->put(
            $payload,
            Pheanstalk::DEFAULT_PRIORITY,
            Pheanstalk::DEFAULT_DELAY,
            $this->timeToRun
        );
    }

    /**
     * Push a new job onto the queue after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data, $delay),
            $queue,
            $delay,
            static fn (self $owner, string $payload, ?string $queue, DateInterval|DateTimeInterface|int $delay) => $owner->laterRaw($delay, $payload, $queue)
        );
    }

    /**
     * Store a delayed payload on its selected tube.
     */
    protected function laterRaw(DateInterval|DateTimeInterface|int $delay, string $payload, ?string $queue): mixed
    {
        $this->pheanstalk->useTube(new TubeName($this->getQueue($queue)));

        return $this->pheanstalk->put($payload, Pheanstalk::DEFAULT_PRIORITY, max(0, $this->secondsUntil($delay)), $this->timeToRun);
    }

    /**
     * Preserve per-job transport overrides in custom queues.
     */
    protected function usesCustomBatchDelivery(): bool
    {
        return static::class !== self::class;
    }

    /**
     * Capture an enrolled job for sending through the live Beanstalkd connection.
     */
    protected function prepareBatchMember(object|string $job, mixed $data, ?string $queue, DateInterval|DateTimeInterface|int|null $delay, int $offset): Closure
    {
        $payload = $this->createPayload($job, $this->getQueue($queue), $data, $delay);
        return static fn (self $owner, BatchEnqueueAttempt $attempt) => $owner->enqueueNow(
            $job,
            $payload,
            $queue,
            $delay,
            static fn (self $sender, string $payload, ?string $queue) => $delay === null
                ? $sender->pushRaw($payload, $queue)
                : $sender->laterRaw($delay, $payload, $queue),
            $attempt,
            $offset,
        );
    }

    /**
     * Pop the next job off of the queue.
     */
    public function pop(UnitEnum|string|null $queue = null): ?JobContract
    {
        $this->pheanstalk->watch(
            $tube = new TubeName($queue = $this->getQueue($queue))
        );

        foreach ($this->pheanstalk->listTubesWatched() as $watched) {
            if ($watched->value !== $tube->value) {
                $this->pheanstalk->ignore($watched);
            }
        }

        $job = $this->pheanstalk->reserveWithTimeout($this->blockFor);

        if ($job instanceof JobIdInterface) {
            return new BeanstalkdJob(
                $this->container,
                $this->pheanstalk,
                $job,
                $this->connectionName,
                $queue
            );
        }

        return null;
    }

    /**
     * Delete a message from the Beanstalk queue.
     */
    public function deleteMessage(UnitEnum|string $queue, int|string $id): void
    {
        $this->pheanstalk->useTube(new TubeName($this->getQueue($queue)));

        $this->pheanstalk->delete(new Job(new JobId($id), ''));
    }

    /**
     * Get the queue or return the default.
     */
    public function getQueue(UnitEnum|string|null $queue): string
    {
        $queue = $this->normalizeQueue($queue);

        return $this->resolveQueue($queue === null || $queue === '' ? $this->default : $queue);
    }

    /**
     * Capture the logical destination before publication-time forwarding.
     */
    protected function resolveOutboxQueue(?string $queue): ?string
    {
        return $queue === null || $queue === '' ? $this->default : $queue;
    }

    /**
     * Prepare bulk payloads with the same hook destination as individual pushes.
     *
     * @param array<int, object|string> $jobs
     */
    protected function prepareBatchJobs(array $jobs, mixed $data, ?string $queue): array
    {
        return parent::prepareBatchJobs($jobs, $data, $this->getQueue($queue));
    }

    /**
     * Get the underlying Pheanstalk instance.
     *
     * @return PheanstalkManagerInterface&PheanstalkPublisherInterface&PheanstalkSubscriberInterface
     */
    public function getPheanstalk(): PheanstalkManagerInterface
    {
        return $this->pheanstalk;
    }
}
