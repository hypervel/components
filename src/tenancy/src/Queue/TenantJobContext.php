<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Queue;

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

use function class_exists;
use function is_a;
use function is_array;
use function is_string;
use function unserialize;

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
        $this->tenancy->pushState($job);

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
        $this->tenancy->popState($job);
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
