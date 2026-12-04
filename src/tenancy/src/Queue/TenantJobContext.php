<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Queue;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Queue\Jobs\JobName;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Contracts\TenantRequired;
use Hypervel\Tenancy\Events\TenantContextRestored;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantMissingForJobException;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyState;
use Hypervel\Tenancy\TenantRepository;
use Throwable;

class TenantJobContext
{
    protected const string STACK_CONTEXT_KEY = '__tenancy.queue_stack';

    protected const string MALFORMED_STACK_MESSAGE = 'Tenant queue context stack is malformed. Clear the current coroutine context before processing another job.';

    /**
     * Create the tenant job-context handler.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TenantRepository $tenants,
        protected Repository $config,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Remove tenancy from payloads that must execute centrally.
     */
    public function filterPayload(
        ?string $connection,
        ?string $queue,
        array $payload,
    ): array {
        // Only the dispatched job controls policy; a string handler's data can use the same field names.
        $command = JobName::hasJobObject($payload) ? $payload['data']['command'] : null;
        $notTenantAware = $command instanceof NotTenantAware;
        $tenantRequired = $command instanceof TenantRequired;

        if ($notTenantAware && $tenantRequired) {
            throw MisconfigurationException::because(
                'A queued job cannot implement both NotTenantAware and TenantRequired. Remove one marker so its tenancy policy is unambiguous.',
            );
        }

        if (! $notTenantAware && ! $this->isCentralConnection($connection)) {
            return [];
        }

        $context = $payload['illuminate:log:context'] ?? null;

        if (! is_array($context)) {
            return [];
        }

        unset($context['data'][TenancyManager::LOG_CONTEXT_KEY]);

        return ['illuminate:log:context' => $context];
    }

    /**
     * Establish tenant context before a queued command is unserialized.
     */
    public function handleProcessing(Job $job, string $connection): void
    {
        $this->push($job);

        try {
            $payload = $job->payload();
            $jobClass = $this->jobClass($payload);
            $notTenantAware = $jobClass !== null
                && is_a($jobClass, NotTenantAware::class, true);
            $tenantRequired = $jobClass !== null
                && is_a($jobClass, TenantRequired::class, true);

            if ($notTenantAware && $tenantRequired) {
                throw MisconfigurationException::because(
                    "Queued job [{$jobClass}] implements both NotTenantAware and TenantRequired. Remove one marker so its tenancy policy is unambiguous.",
                );
            }

            $tenantKey = $notTenantAware || $this->isCentralConnection($connection)
                ? null
                : $this->tenantKey($payload);

            if ($tenantKey === null) {
                $this->tenancy->restoreState(null);

                if ($tenantRequired) {
                    $exception = TenantMissingForJobException::forRequiredJob(
                        $jobClass ?? $job->resolveName(),
                    );
                    $job->fail($exception);

                    throw $exception;
                }

                return;
            }

            $tenant = $this->tenants->findByKey($tenantKey);

            if ($tenant === null) {
                $this->tenancy->restoreState(null);
                $exception = TenantMissingForJobException::forJob(
                    $jobClass ?? $job->resolveName(),
                    $tenantKey,
                );
                $job->fail($exception);

                throw $exception;
            }
        } catch (Throwable $exception) {
            $this->tenancy->restoreState(null);

            throw $exception;
        }

        $this->tenancy->restoreState(new TenancyState(
            tenantKey: $tenant->getTenantKey(),
            tenant: $tenant,
        ));

        if (! $tenant->getTenantStatus()->processesBackgroundWork()) {
            $exception = TenantMissingForJobException::forJob(
                $jobClass ?? $job->resolveName(),
                $tenantKey,
            );
            $job->fail($exception);

            throw $exception;
        }

        if ($this->events->hasListeners(TenantContextRestored::class)) {
            $this->events->dispatch(new TenantContextRestored($tenantKey));
        }
    }

    /**
     * Restore the caller's exact tenant frame after a job attempt.
     */
    public function handleAttempted(Job $job): void
    {
        $stack = CoroutineContext::get(self::STACK_CONTEXT_KEY, []);

        if (! is_array($stack) || ! array_is_list($stack)) {
            throw new TenancyException(self::MALFORMED_STACK_MESSAGE);
        }

        $jobId = spl_object_id($job);
        $matchingIndex = null;
        $hasDuplicateMatch = false;

        foreach ($stack as $index => $entry) {
            if (
                ! is_array($entry)
                || ! array_key_exists('state', $entry)
                || ! is_int($entry['job'] ?? null)
                || (
                    $entry['state'] !== null
                    && ! $entry['state'] instanceof TenancyState
                )
            ) {
                throw new TenancyException(
                    'Tenant queue context stack contains a malformed frame. Clear the current coroutine context before processing another job.',
                );
            }

            if ($entry['job'] === $jobId) {
                if ($matchingIndex === null) {
                    $matchingIndex = $index;
                } else {
                    $hasDuplicateMatch = true;
                }
            }
        }

        if ($hasDuplicateMatch) {
            throw new TenancyException(
                "Tenant queue context stack contains duplicate restoration frames for job [{$job->resolveName()}]. Ensure each JobProcessing event is paired with one propagated JobAttempted event, then clear the current coroutine context before processing another job.",
            );
        }

        if ($matchingIndex === null) {
            return;
        }

        if ($matchingIndex !== array_key_last($stack)) {
            throw new TenancyException(
                'Tenant queue context stack was restored out of order. Nested jobs must complete in last-in, first-out order.',
            );
        }

        $entry = array_pop($stack);

        if ($stack === []) {
            CoroutineContext::forget(self::STACK_CONTEXT_KEY);
        } else {
            CoroutineContext::set(self::STACK_CONTEXT_KEY, $stack);
        }

        $this->tenancy->restoreState($entry['state']);
    }

    /**
     * Push the caller's tenant frame for one delivery.
     */
    protected function push(Job $job): void
    {
        $stack = CoroutineContext::get(self::STACK_CONTEXT_KEY, []);

        if (! is_array($stack)) {
            throw new TenancyException(self::MALFORMED_STACK_MESSAGE);
        }

        $stack[] = [
            'job' => spl_object_id($job),
            'state' => $this->tenancy->captureState(),
        ];

        CoroutineContext::set(self::STACK_CONTEXT_KEY, $stack);
    }

    /**
     * Return the direct queued command class when one is present.
     */
    protected function jobClass(array $payload): ?string
    {
        if (! JobName::hasJobObject($payload)) {
            return null;
        }

        $jobClass = $payload['data']['commandName'] ?? null;

        return is_string($jobClass) && class_exists($jobClass)
            ? $jobClass
            : null;
    }

    /**
     * Return the serialized tenant key carried by Context.
     */
    protected function tenantKey(array $payload): ?string
    {
        $serialized = $payload['illuminate:log:context']['data'][
            TenancyManager::LOG_CONTEXT_KEY
        ] ?? null;

        if ($serialized === null) {
            return null;
        }

        if (! is_string($serialized)) {
            throw new TenancyException(
                'Queued tenant context must contain a serialized tenant key string. Redispatch the job from a valid tenant context.',
            );
        }

        $tenantKey = unserialize(
            $serialized,
            ['allowed_classes' => false],
        );

        if (! is_string($tenantKey) || $tenantKey === '') {
            throw new TenancyException(
                'Queued tenant context must resolve to a non-empty tenant key. Redispatch the job from a valid tenant context.',
            );
        }

        return $tenantKey;
    }

    /**
     * Determine whether a queue connection is tenantless by policy.
     */
    protected function isCentralConnection(?string $connection): bool
    {
        return $connection !== null
            && $this->config->boolean("queue.connections.{$connection}.central", false);
    }
}
