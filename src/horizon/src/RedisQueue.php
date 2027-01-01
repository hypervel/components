<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use DateInterval;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Horizon\Events\JobDeleted;
use Hypervel\Horizon\Events\JobPending;
use Hypervel\Horizon\Events\JobPushed;
use Hypervel\Horizon\Events\JobReleased;
use Hypervel\Horizon\Events\JobReserved;
use Hypervel\Horizon\Events\JobsMigrated;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Jobs\RedisJob;
use Hypervel\Queue\RedisQueue as BaseQueue;
use Hypervel\Support\Str;
use Override;
use UnitEnum;

class RedisQueue extends BaseQueue
{
    protected const string POPPING_QUEUE_CONTEXT_KEY = '__horizon.queue.popping';

    /**
     * Get the number of queue jobs that are ready to process.
     */
    public function readyNow(UnitEnum|string|null $queue = null): int
    {
        return $this->pendingSize($queue);
    }

    /**
     * Push a new job onto the queue.
     */
    #[Override]
    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            null,
            static function (BaseQueue $owner, string $payload, ?string $queue) {
                /** @var self $owner */
                return $owner->pushPreparedPayload($payload, $queue);
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     */
    #[Override]
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        $payload = (new JobPayload($payload))->prepare(null);

        if ($this->hasEventListeners(JobPending::class)) {
            $this->event($this->getQueue($queue), new JobPending($payload->value));
        }

        $this->pushPreparedPayload($payload->value, $queue, $options);
        $this->handlePayloadPushed($payload->value, $this->normalizeQueue($queue));

        return $payload->id();
    }

    /**
     * Store a prepared payload without running Horizon's raw-push lifecycle again.
     *
     * @param array<array-key, mixed> $options
     */
    protected function pushPreparedPayload(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        return parent::pushRaw($payload, $queue, $options);
    }

    /**
     * Create a payload string from the given job and data.
     *
     * @param array<array-key, mixed>|object|string $job
     * @return array<string, mixed>
     */
    #[Override]
    protected function createPayloadArray(array|object|string $job, ?string $queue, mixed $data = ''): array
    {
        $payload = parent::createPayloadArray($job, $queue, $data);

        $payload['id'] = $payload['uuid'];

        return $payload;
    }

    /**
     * Classify a staged job without recording it as pending in Redis.
     */
    protected function preparePayloadForOutbox(object|string $job, string $payload): string
    {
        return (new JobPayload($payload))->prepareForQueueing($job)->value;
    }

    /**
     * Stamp a relayed payload and record its pending state before publication.
     */
    #[Override]
    protected function preparePayloadForOutboxPublication(string $payload, ?string $queue): string
    {
        $payload = (new JobPayload($payload))->markAsPushed()->value;

        if ($this->hasEventListeners(JobPending::class)) {
            $this->event($this->getQueue($queue), new JobPending($payload));
        }

        return $payload;
    }

    /**
     * Prepare a payload and record its pending state before publication.
     */
    #[Override]
    protected function preparePayloadForPush(object|string $job, string $payload, ?string $queue): string
    {
        $payload = (new JobPayload($payload))->prepare($job)->value;

        if ($this->hasEventListeners(JobPending::class)) {
            $this->event($this->getQueue($queue), new JobPending($payload));
        }

        return $payload;
    }

    /**
     * Notify Horizon after the queue has accepted the payload.
     */
    #[Override]
    protected function handlePayloadPushed(string $payload, ?string $queue): void
    {
        if ($this->hasEventListeners(JobPushed::class)) {
            $this->event($this->getQueue($queue), new JobPushed($payload));
        }
    }

    /**
     * Pop the next job off of the queue.
     */
    #[Override]
    public function pop(UnitEnum|string|null $queue = null, int $index = 0): ?Job
    {
        $name = $this->getQueue($queue);

        CoroutineContext::set(static::POPPING_QUEUE_CONTEXT_KEY, $name);

        try {
            $result = parent::pop($queue, $index);
        } finally {
            CoroutineContext::forget(static::POPPING_QUEUE_CONTEXT_KEY);
        }

        return tap($result, function ($result) use ($name) {
            /** @var null|RedisJob $result */
            if ($result && $this->hasEventListeners(JobReserved::class)) {
                try {
                    $event = new JobReserved($result);
                } catch (InvalidPayloadException) {
                    return;
                }

                $this->event($name, $event);
            }
        });
    }

    /**
     * Migrate due jobs and reserve the next job.
     */
    #[Override]
    protected function reserveNextJob(string $queue, bool $block): array
    {
        if (static::class !== self::class) {
            return parent::reserveNextJob($queue, $block);
        }

        if (! $this->hasEventListeners(JobsMigrated::class)) {
            return $this->migrateAndPop($queue, $block);
        }

        // One Redis call reserves the job before JobsMigrated runs. A throwing listener leaves it reserved.
        return $this->migrateAndPop($queue, $block, function (array $delayed, array $expired) use ($queue): void {
            $name = CoroutineContext::get(static::POPPING_QUEUE_CONTEXT_KEY, $queue);

            $this->event($name, new JobsMigrated($delayed));

            if ($this->retryAfter !== null) {
                $this->event($name, new JobsMigrated($expired));
            }
        });
    }

    /**
     * Migrate the delayed jobs that are ready to the regular queue.
     *
     * @param string $from the formatted Redis source key, already resolved through queue forwarding
     * @param string $to the formatted Redis destination key, already resolved through queue forwarding
     * @return list<string>
     */
    #[Override]
    public function migrateExpiredJobs(string $from, string $to): array
    {
        return tap(parent::migrateExpiredJobs($from, $to), function ($jobs) use ($to) {
            if ($this->hasEventListeners(JobsMigrated::class)) {
                // Pop migrates through storage keys, which can carry a Cluster hash tag or a
                // getQueueRedisKey() override, so its events report the resolved queue name.
                $this->event(CoroutineContext::get(static::POPPING_QUEUE_CONTEXT_KEY, $to), new JobsMigrated($jobs));
            }
        });
    }

    /**
     * Delete a reserved job from the queue.
     */
    #[Override]
    public function deleteReserved(string $queue, RedisJob $job): bool
    {
        if (! parent::deleteReserved($queue, $job)) {
            return false;
        }

        if (! $this->hasEventListeners(JobDeleted::class)) {
            return true;
        }

        try {
            $event = new JobDeleted($job, $job->getReservedJob());
        } catch (InvalidPayloadException) {
            return true;
        }

        $this->event($this->getQueue($queue), $event);

        return true;
    }

    /**
     * Delete a reserved job from the reserved queue and release it.
     */
    #[Override]
    public function deleteAndRelease(string $queue, RedisJob $job, DateInterval|DateTimeInterface|int $delay): bool
    {
        if (! parent::deleteAndRelease($queue, $job, $delay)) {
            return false;
        }

        if (! $this->hasEventListeners(JobReleased::class)) {
            return true;
        }

        try {
            $event = new JobReleased($job->getReservedJob(), $this->secondsUntil($delay));
        } catch (InvalidPayloadException) {
            return true;
        }

        $this->event($this->getQueue($queue), $event);

        return true;
    }

    /**
     * Fire the given event if a dispatcher is bound.
     */
    protected function event(string $queue, mixed $event): void
    {
        if ($this->container->bound(Dispatcher::class)) {
            $queue = Str::replaceFirst('queues:', '', $queue);

            $this->container->make(Dispatcher::class)->dispatch(
                $event->connection($this->getConnectionName())->queue($queue)
            );
        }
    }

    /**
     * Determine if the given Horizon event has listeners.
     */
    protected function hasEventListeners(string $event): bool
    {
        return $this->container->bound(Dispatcher::class)
            && $this->container->make(Dispatcher::class)->hasListeners($event);
    }
}
