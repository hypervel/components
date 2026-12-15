<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use __PHP_Incomplete_Class;
use Exception;
use Hypervel\Bus\Batch;
use Hypervel\Bus\Batchable;
use Hypervel\Bus\BatchRepository;
use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\Queueable;
use Hypervel\Bus\UniqueLock;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Pipeline\Pipeline;
use Hypervel\Queue\Events\JobDebounced;
use Hypervel\Queue\Jobs\JobContext;
use RuntimeException;
use Throwable;

use function array_merge;
use function is_a;
use function is_null;
use function is_string;
use function json_encode;
use function method_exists;
use function str_starts_with;
use function unserialize;

class CallQueuedHandler
{
    /**
     * The context key for the job being failed because its command's models are missing.
     */
    protected const string MISSING_MODEL_FAILURE_CONTEXT_KEY = '__queue.missing_model_failure';

    /**
     * The command currently being processed.
     */
    protected mixed $runningCommand = null;

    /**
     * Create a new handler instance.
     */
    public function __construct(
        protected Dispatcher $dispatcher,
        protected Container $container
    ) {
    }

    /**
     * Handle the queued job.
     *
     * @param array<string, mixed> $data
     */
    public function call(Job $job, array $data): void
    {
        try {
            $command = $this->setJobInstanceIfNecessary(
                $job,
                $this->getCommand($data)
            );
        } catch (ModelNotFoundException $e) {
            $this->handleModelNotFound($job, $e);
            return;
        }

        if ($this->commandShouldBeDebounced($command, $job)) {
            $this->deleteDebouncedJob($job, $command);

            return;
        }

        $this->runningCommand = $command;

        try {
            $this->dispatchThroughMiddleware($job, $command);
        } finally {
            // Keep the command available for timeout notification before publishing success.
            // If another job timed out, this job may wait for its own notification until process exit.
            try {
                $interruption = CoroutineContext::get(Worker::TIMEOUT_INTERRUPTION_CONTEXT_KEY);
                $interrupted = $interruption !== null && $interruption['job'] === $job;
                if ($interrupted) {
                    $interruption['notification']?->wait();
                }
            } finally {
                // Worker teardown can cancel the wait.
                $this->runningCommand = null;
            }
        }

        // Leave the attempt to the worker's timeout policy if the command caught cancellation and returned.
        if ($interrupted && ! $job->isDeletedOrReleased() && ! $job->hasFailed()) {
            return;
        }

        if (! $job->isReleased() && ! $this->commandShouldBeUniqueUntilProcessing($command)) {
            $this->ensureUniqueJobLockIsReleased($command, job: $job);
        }

        if (! $job->hasFailed() && ! $job->isReleased()) {
            $this->ensureNextJobInChainIsDispatched($command);
            $this->ensureSuccessfulBatchJobIsRecorded($command);
        }

        if (! $job->isDeletedOrReleased()) {
            $job->delete();
        }
    }

    /**
     * Get the command from the given payload.
     *
     * @param array<string, mixed> $data
     * @throws RuntimeException
     */
    protected function getCommand(array $data): mixed
    {
        if (str_starts_with($data['command'], 'O:')) {
            return unserialize($data['command']);
        }

        if ($this->container->bound(Encrypter::class)) {
            return unserialize(
                $this->container->make(Encrypter::class)->decrypt($data['command'])
            );
        }

        throw new RuntimeException('Unable to extract job payload.');
    }

    /**
     * Dispatch the given job / command through its specified middleware.
     */
    protected function dispatchThroughMiddleware(Job $job, mixed $command): mixed
    {
        if ($command instanceof __PHP_Incomplete_Class) {
            throw new Exception('Job is incomplete class: ' . json_encode($command));
        }

        $lockReleased = false;

        return (new Pipeline($this->container))
            ->send($command)
            ->through(array_merge(method_exists($command, 'middleware') ? $command->middleware() : [], $command->middleware ?? []))
            ->finally(function ($command) use ($job, &$lockReleased) {
                if (! $lockReleased && $this->commandShouldBeUniqueUntilProcessing($command) && ! $job->isReleased() && $this->uniqueJobLockShouldBeReleased($job, $command)) { /* @phpstan-ignore booleanNot.alwaysTrue ($lockReleased is set in then() which runs before finally()) */
                    $this->ensureUniqueJobLockIsReleased($command, job: $job);
                }
            })
            ->then(function ($command) use ($job, &$lockReleased) {
                if ($this->commandShouldBeUniqueUntilProcessing($command) && $this->uniqueJobLockShouldBeReleased($job, $command)) {
                    $this->ensureUniqueJobLockIsReleased($command, job: $job);

                    $lockReleased = true;
                }

                if (($command->debounceOwner ?? '') !== '') {
                    $this->releaseDebounceMaxWait($command, $job);
                }

                return $this->dispatcher->dispatchNow(
                    $command,
                    $this->resolveHandler($job, $command)
                );
            });
    }

    /**
     * Resolve the handler for the given command.
     */
    protected function resolveHandler(Job $job, mixed $command): mixed
    {
        $handler = $this->dispatcher->getCommandHandler($command) ?: null;

        if ($handler && isset(class_uses_recursive($handler)[InteractsWithQueue::class])) {
            // Mapped handlers may be worker-shared container instances. Clone the
            // configured handler before injecting the job owned by this execution.
            $handler = clone $handler;
            $handler->setJob($job);
        }

        return $handler;
    }

    /**
     * Set the job instance of the given class if necessary.
     */
    protected function setJobInstanceIfNecessary(Job $job, mixed $instance): mixed
    {
        $uses = class_uses_recursive($instance);

        if (isset($uses[InteractsWithQueue::class])) {
            $instance->setJob($job);
        } elseif (isset($uses[Batchable::class]) && ($instance->batchId ?? '') !== '' && ! isset($instance->batchPositionId)) {
            Batch::rememberJobIdForCommand($instance, $job);
        }

        return $instance;
    }

    /**
     * Ensure the next job in the chain is dispatched if applicable.
     */
    protected function ensureNextJobInChainIsDispatched(mixed $command): void
    {
        if (method_exists($command, 'dispatchNextJobInChain')) {
            $command->dispatchNextJobInChain();
        }
    }

    /**
     * Ensure the batch is notified of the successful job completion.
     */
    protected function ensureSuccessfulBatchJobIsRecorded(mixed $command): void
    {
        // Unlike Laravel, a batched command without InteractsWithQueue is counted too, so its batch can finish.
        if (! isset(class_uses_recursive($command)[Batchable::class])) {
            return;
        }

        if (($batch = $command->batch()) && ($jobId = Batch::jobIdForCommand($command)) !== null) {
            $batch->recordSuccessfulJob($jobId);
        }
    }

    /**
     * Determine if the unique job lock should be released.
     */
    protected function uniqueJobLockShouldBeReleased(Job $job, mixed $command): bool
    {
        // Middleware may retain the original lock for a retry. An owner token
        // allows cleanup on that retry without releasing a newer dispatch's lock.
        return $job->attempts() <= 1 || $this->getUniqueJobLockOwner($job, $command) !== '';
    }

    /**
     * Resolve the unique lock owner carried by the command or its queued payload.
     */
    protected function getUniqueJobLockOwner(Job $job, mixed $command): string
    {
        if (isset(class_uses_recursive($command)[Queueable::class])) {
            return $command->uniqueLockOwner;
        }

        // Jobs without Queueable carry ownership in their payload. Ambient
        // context may have been replaced by a nested synchronous dispatch.
        $owner = JobContext::hidden($job->payload(), 'laravel_unique_job_lock_owner');

        return is_string($owner) ? $owner : '';
    }

    /**
     * Ensure the lock for a unique job is released.
     *
     * @param null|Job $job the queued job carrying ownership for commands without Queueable state
     */
    protected function ensureUniqueJobLockIsReleased(mixed $command, bool $onlyOwned = false, ?Job $job = null): void
    {
        if (! $this->commandShouldBeUnique($command)) {
            return;
        }

        if ($job !== null) {
            $payload = $job->payload();
            $key = JobContext::hidden($payload, 'laravel_unique_job_key');

            if (is_string($key) && $key !== '') {
                $owner = $this->getUniqueJobLockOwner($job, $command);

                if ($owner === '' && $onlyOwned) {
                    return;
                }

                $store = JobContext::hidden($payload, 'laravel_unique_job_cache_store');
                $cache = $this->resolveRecordedLockCache($store, $command, 'uniqueVia');

                UniqueLock::releaseOwned($cache, $key, $owner);

                return;
            }
        }

        (new UniqueLock($this->container->make(Cache::class), $job?->getConnectionName()))->release(
            $command,
            $onlyOwned,
            $job === null ? '' : $this->getUniqueJobLockOwner($job, $command),
        );
    }

    /**
     * Resolve the cache repository and key recorded for a debounced job payload, if present.
     *
     * @return null|array{Cache, string}
     */
    protected function resolveRecordedDebounceLock(mixed $command, Job $job): ?array
    {
        $payload = $job->payload();
        $key = JobContext::hidden($payload, 'hypervel_debounced_job_key');

        if (! is_string($key) || $key === '') {
            return null;
        }

        $store = JobContext::hidden($payload, 'hypervel_debounced_job_cache_store');

        return [$this->resolveRecordedLockCache($store, $command, 'debounceVia'), $key];
    }

    /**
     * Resolve the cache repository for a recorded dispatch lock, preserving custom unnamed stores.
     */
    private function resolveRecordedLockCache(bool|float|int|string|null $store, mixed $command, string $viaMethod): Cache
    {
        if (is_string($store) && $store !== '' && $this->container->bound(CacheFactory::class)) {
            return $this->container->make(CacheFactory::class)->store($store);
        }

        return method_exists($command, $viaMethod)
            ? ($command->{$viaMethod}() ?? $this->container->make(Cache::class))
            : $this->container->make(Cache::class);
    }

    /**
     * Determine if the debounced command was superseded by a newer dispatch.
     */
    protected function commandShouldBeDebounced(mixed $command, ?Job $job = null): bool
    {
        $owner = $command->debounceOwner ?? '';

        if ($owner === '') {
            return false;
        }

        $recorded = $job === null ? null : $this->resolveRecordedDebounceLock($command, $job);

        /** @var null|string $currentOwner */
        $currentOwner = $recorded !== null
            ? $recorded[0]->get($recorded[1])
            : (new DebounceLock($this->container->make(Cache::class), $job?->getConnectionName()))->getCurrentOwner($command);

        // Fail open if the lock was evicted or expired before execution.
        if ($currentOwner === null) {
            return false;
        }

        return $currentOwner !== $owner;
    }

    /**
     * Release the maximum debounce wait timestamp for the given command.
     */
    protected function releaseDebounceMaxWait(mixed $command, Job $job): void
    {
        $recorded = $this->resolveRecordedDebounceLock($command, $job);

        if ($recorded !== null) {
            DebounceLock::releaseMaxWaitKey($recorded[0], $recorded[1]);

            return;
        }

        (new DebounceLock($this->container->make(Cache::class), $job->getConnectionName()))->releaseMaxWait($command);
    }

    /**
     * Handle a debounced job by firing an event and deleting it.
     */
    protected function deleteDebouncedJob(Job $job, mixed $command): void
    {
        if ($this->container->bound('events')) {
            /** @var EventDispatcher $events */
            $events = $this->container->make('events');

            if ($events->hasListeners(JobDebounced::class)) {
                $events->dispatch(new JobDebounced($job->getConnectionName(), $job, $command));
            }
        }

        $job->delete();
    }

    /**
     * Determine if the given command should be unique.
     */
    protected function commandShouldBeUnique(mixed $command): bool
    {
        return $command instanceof ShouldBeUnique
            || ($command instanceof CallQueuedListener && $command->shouldBeUnique());
    }

    /**
     * Determine if the given command should be unique until processing begins.
     */
    protected function commandShouldBeUniqueUntilProcessing(mixed $command): bool
    {
        return $command instanceof ShouldBeUniqueUntilProcessing
            || ($command instanceof CallQueuedListener && $command->shouldBeUniqueUntilProcessing());
    }

    /**
     * Handle a model not found exception.
     */
    protected function handleModelNotFound(Job $job, Throwable $e): void
    {
        $payload = $job->payload();

        if ($payload['deleteWhenMissingModels'] ?? false) {
            $this->ensureUniqueJobLockIsReleasedForMissingModel($job, $payload, beforeProcessing: true);
            $this->ensureSuccessfulBatchJobIsRecordedForMissingModel($job, $job->resolveQueuedJobClass());

            $job->delete();

            return;
        }

        // failed() releases the unique lock; the marker tells it this attempt never began processing.
        $previous = CoroutineContext::get(self::MISSING_MODEL_FAILURE_CONTEXT_KEY);
        CoroutineContext::set(self::MISSING_MODEL_FAILURE_CONTEXT_KEY, $job);

        try {
            $job->fail($e);
        } finally {
            if ($previous === null) {
                CoroutineContext::forget(self::MISSING_MODEL_FAILURE_CONTEXT_KEY);
            } else {
                CoroutineContext::set(self::MISSING_MODEL_FAILURE_CONTEXT_KEY, $previous);
            }
        }
    }

    /**
     * Release the unique lock of a job whose command cannot be restored because its models are missing.
     *
     * @param array<string, mixed> $payload the job's payload, or a partial payload containing only its data when the job is unavailable
     * @param bool $beforeProcessing whether this attempt failed before its command began processing
     */
    protected function ensureUniqueJobLockIsReleasedForMissingModel(?Job $job, array $payload, bool $beforeProcessing): void
    {
        if ($job === null) {
            $owner = ContextRepository::hasInstance()
                ? ContextRepository::getInstance()->getHidden('laravel_unique_job_lock_owner')
                : null;

            if ((is_string($owner) && $owner !== '')
                || $this->ownerlessUniqueLockMayBeReleasedForMissingModel(null, $payload, false)
            ) {
                $this->ensureUniqueJobLockIsReleasedViaContext();
            }

            return;
        }

        // The payload identifies this job's lock even when the ambient context belongs to
        // another job, such as in the worker's timeout monitor.
        $store = JobContext::hidden($payload, 'laravel_unique_job_cache_store');
        $key = JobContext::hidden($payload, 'laravel_unique_job_key');
        $owner = JobContext::hidden($payload, 'laravel_unique_job_lock_owner');

        if (! is_string($store) || $store === ''
            || ! is_string($key) || $key === ''
            || ! $this->container->bound(CacheFactory::class)
        ) {
            return;
        }

        $owner = is_string($owner) ? $owner : '';

        if ($owner === '' && ! $this->ownerlessUniqueLockMayBeReleasedForMissingModel($job, $payload, $beforeProcessing)) {
            return;
        }

        UniqueLock::releaseOwned($this->container->make(CacheFactory::class)->store($store), $key, $owner);
    }

    /**
     * Determine if an ownerless unique lock still belongs to a job whose models are missing.
     *
     * @param array<string, mixed> $payload the job's payload, or a partial payload containing only its data when the job is unavailable
     * @param bool $beforeProcessing whether this attempt failed before its command began processing
     */
    protected function ownerlessUniqueLockMayBeReleasedForMissingModel(?Job $job, array $payload, bool $beforeProcessing): bool
    {
        $class = $payload['data']['commandName'] ?? null;

        // Queued listeners take their uniqueness from the listener class named in the payload.
        if (is_string($class) && is_a($class, CallQueuedListener::class, true)) {
            $class = $payload['displayName'] ?? null;
        }

        // A regular unique lock is held until the job finishes. An until-processing lock is released when
        // an attempt begins processing, so after that an ownerless one may belong to a replacement dispatch.
        if (is_string($class)
            && is_a($class, ShouldBeUnique::class, true)
            && ! is_a($class, ShouldBeUniqueUntilProcessing::class, true)
        ) {
            return true;
        }

        return $beforeProcessing && $job !== null && $job->attempts() <= 1;
    }

    /**
     * Ensure the lock for a unique job is released via context.
     *
     * This is required when we can't unserialize the job due to missing models.
     */
    protected function ensureUniqueJobLockIsReleasedViaContext(): void
    {
        if (! ContextRepository::hasInstance()
            || ! $this->container->bound(CacheFactory::class)
        ) {
            return;
        }

        $context = ContextRepository::getInstance();

        // IMPORTANT: Uses Laravel's keys for cross-framework queue interoperability.
        [$store, $key, $owner] = [
            $context->getHidden('laravel_unique_job_cache_store'),
            $context->getHidden('laravel_unique_job_key'),
            $context->getHidden('laravel_unique_job_lock_owner'),
        ];

        if ($store && $key) {
            $cache = $this->container->make(CacheFactory::class)->store($store);

            if (is_string($owner) && $owner !== '' && $cache->supportsLocks()) {
                $cache->restoreLock($key, $owner)->release();
            } elseif ($owner === null || $owner === '') {
                $cache->lock($key)
                    ->forceRelease();
            }
        }
    }

    /**
     * Record a potentially batched job as successful when deleted because models were missing.
     */
    protected function ensureSuccessfulBatchJobIsRecordedForMissingModel(Job $job, string $class): void
    {
        if (! isset(class_uses_recursive($class)[Batchable::class])) {
            return;
        }

        if (! $this->container->bound(BatchRepository::class)) {
            return;
        }

        $data = $job->payload()['data'] ?? [];
        $batchId = $data['batchId'] ?? null;
        $jobId = $data['batchPositionId'] ?? Batch::jobIdFor($job);

        if ((! is_string($batchId) || $batchId === '')
            || ! is_string($jobId) || $jobId === ''
        ) {
            return;
        }

        if ($batch = $this->container->make(BatchRepository::class)->find($batchId)) {
            $batch->recordSuccessfulJob($jobId);
        }
    }

    /**
     * Call the failed method on the job instance.
     *
     * The exception that caused the failure will be passed.
     *
     * @param array<string, mixed> $data
     */
    public function failed(array $data, ?Throwable $e, string $uuid, ?Job $job = null): void
    {
        try {
            $command = $this->getCommand($data);
        } catch (ModelNotFoundException $exception) {
            $payload = $job === null ? ['data' => $data] : $job->payload();
            $this->ensureUniqueJobLockIsReleasedForMissingModel(
                $job,
                $payload,
                beforeProcessing: $job !== null && CoroutineContext::get(self::MISSING_MODEL_FAILURE_CONTEXT_KEY) === $job,
            );

            // Horizon carries the original batch job ID at the top level of a retry payload.
            if (isset($payload['batchJobId'])) {
                $data['batchJobId'] = $payload['batchJobId'];
            }
            $this->ensureFailedBatchJobIsRecordedForMissingModel($uuid, $data, $e);

            throw $exception;
        }

        if (! is_null($job)) {
            $command = $this->setJobInstanceIfNecessary($job, $command);
        }

        $this->ensureUniqueJobLockIsReleased(
            $command,
            onlyOwned: $this->commandShouldBeUniqueUntilProcessing($command),
            job: $job,
        );

        if ($command instanceof __PHP_Incomplete_Class) {
            return;
        }

        $this->ensureFailedBatchJobIsRecorded($uuid, $command, $e);
        $this->ensureChainCatchCallbacksAreInvoked($uuid, $command, $e);

        if (method_exists($command, 'failed')) {
            $command->failed($e);
        }
    }

    /**
     * Ensure the batch is notified of the failed job.
     */
    protected function ensureFailedBatchJobIsRecorded(string $uuid, mixed $command, ?Throwable $e): void
    {
        if (! isset(class_uses_recursive($command)[Batchable::class])) {
            return;
        }

        if ($batch = $command->batch()) {
            $jobId = Batch::jobIdForCommand($command) ?? $uuid;
            $batch->recordFailedJob($jobId, $e, $jobId === $uuid ? null : $uuid);
        }
    }

    /**
     * Record a potentially batched job as failed when its models are missing.
     *
     * @param array<string, mixed> $data
     */
    protected function ensureFailedBatchJobIsRecordedForMissingModel(string $uuid, array $data, ?Throwable $e): void
    {
        if (! $this->container->bound(BatchRepository::class)) {
            return;
        }

        $batchId = $data['batchId'] ?? null;

        if ((! is_string($batchId) || $batchId === '') || $uuid === '') {
            return;
        }

        if ($batch = $this->container->make(BatchRepository::class)->find($batchId)) {
            $jobId = $data['batchPositionId'] ?? $data['batchJobId'] ?? $uuid;
            $batch->recordFailedJob($jobId, $e, $jobId === $uuid ? null : $uuid);
        }
    }

    /**
     * Ensure the chained job catch callbacks are invoked.
     */
    protected function ensureChainCatchCallbacksAreInvoked(string $uuid, mixed $command, ?Throwable $e): void
    {
        if (method_exists($command, 'invokeChainCatchCallbacks')) {
            $command->invokeChainCatchCallbacks($e);
        }
    }

    /**
     * Get the command currently being processed.
     */
    public function getRunningCommand(): mixed
    {
        return $this->runningCommand;
    }
}
