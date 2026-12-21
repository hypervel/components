<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Queue;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Queue\Jobs\JobContext;
use Hypervel\Queue\Jobs\JobName;
use Hypervel\Queue\Queue;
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

use function class_exists;
use function is_a;
use function is_array;
use function is_string;

class TenantJobContext
{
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
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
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

        $contextKey = Queue::protocol()->logContextKey;
        $context = $payload[$contextKey] ?? null;

        if (! is_array($context)) {
            return [];
        }

        unset($context['data'][TenancyManager::LOG_CONTEXT_KEY]);

        return [$contextKey => $context];
    }

    /**
     * Isolate a queued job attempt from the caller's tenant state.
     *
     * @return Closure(): void
     */
    public function isolate(): Closure
    {
        $this->tenancy->pushState();
        $this->tenancy->restoreState(null);

        return $this->tenancy->popState(...);
    }

    /**
     * Establish tenant context before a queued attempt hydrates log context or unserializes its command.
     */
    public function establish(Job $job): void
    {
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

        $tenantKey = $notTenantAware || $this->isCentralConnection($job->getConnectionName())
            ? null
            : $this->tenantKey($payload);

        if ($tenantKey === null) {
            if ($tenantRequired) {
                $exception = TenantMissingForJobException::forRequiredJob(
                    $jobClass ?? $job->resolveName(),
                );
                $this->failJob($job, $exception);

                throw $exception;
            }

            return;
        }

        $tenant = $this->tenants->findByKey($tenantKey);

        if ($tenant === null) {
            $exception = TenantMissingForJobException::forJob(
                $jobClass ?? $job->resolveName(),
                $tenantKey,
            );
            $this->failJob($job, $exception);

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
            $this->failJob($job, $exception);

            throw $exception;
        }

        if ($this->events->hasListeners(TenantContextRestored::class)) {
            $this->events->dispatch(new TenantContextRestored($tenantKey));
        }
    }

    /**
     * Resolve the tenant scope for a job's unique, debounce, or overlap lock.
     */
    public function resolveLockScope(object $job, ?string $resolvedConnection): ?string
    {
        if ($job instanceof NotTenantAware) {
            return null;
        }

        $connection = $resolvedConnection ?? $this->config->nullableString('queue.default');

        if ($this->isCentralConnection($connection)) {
            return null;
        }

        return $this->tenancy->tenantKey();
    }

    /**
     * Return the direct queued command class when one is present.
     *
     * @param array<string, mixed> $payload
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
     * Fail the job once if it has not already been finalized.
     */
    protected function failJob(Job $job, Throwable $exception): void
    {
        if (! $job->hasFailed() && ! $job->isDeletedOrReleased()) {
            $job->fail($exception);
        }
    }

    /**
     * Return the serialized tenant key carried by Context.
     *
     * @param array<string, mixed> $payload
     */
    protected function tenantKey(array $payload): ?string
    {
        $serialized = $payload[Queue::protocol()->logContextKey]['data'][TenancyManager::LOG_CONTEXT_KEY] ?? null;

        if ($serialized === null) {
            return null;
        }

        if (! is_string($serialized)) {
            throw new TenancyException(
                'Queued tenant context must contain a serialized tenant key string. Redispatch the job from a valid tenant context.',
            );
        }

        $tenantKey = JobContext::value($payload, TenancyManager::LOG_CONTEXT_KEY);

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
