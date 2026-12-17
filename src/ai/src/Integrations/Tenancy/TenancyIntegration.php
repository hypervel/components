<?php

declare(strict_types=1);

namespace Hypervel\Ai\Integrations\Tenancy;

use Closure;
use Hypervel\Ai\AiManager;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyManager;
use LogicException;

class TenancyIntegration
{
    /**
     * Create the AI tenancy integration.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Attach conversation partitioning, embeddings cache scoping, and stream context capture.
     *
     * On the shared AI manager, these settings persist for the worker lifetime.
     */
    #[BootOnly]
    public function configure(AiManager $manager): void
    {
        if ($manager->usesTenancyIntegration()) {
            return;
        }

        try {
            $manager->resolveConversationPartitionUsing(
                'tenant_id',
                fn (): ?string => $this->tenancy->tenantKey(),
            );
        } catch (LogicException $exception) {
            throw MisconfigurationException::because(
                'AI conversation partitioning must be registered by tenancy before conversations are used. Remove competing Ai::resolveConversationPartitionUsing() calls and register TenancyServiceProvider before code that uses AI conversations.',
                $exception,
            );
        }

        $manager->useTenancyIntegration($this);
    }

    /**
     * Resolve the current tenant key for embeddings cache scoping.
     */
    public function embeddingsCacheScope(): ?string
    {
        return $this->tenancy->tenantKey();
    }

    /**
     * Guard a partitioned conversation write against the active tenant lifecycle.
     */
    public function ensureWriteAllowed(string $target): void
    {
        $this->tenancy->ensureTenantWriteAllowed($target);
    }

    /**
     * Capture a runner that restores the current ordinary tenant or central scope.
     *
     * @return Closure(Closure): mixed
     */
    public function captureContext(): Closure
    {
        $captured = $this->tenancy->captureState();
        $capturedTenant = $captured?->tenant() === null
            ? null
            : $captured->replicate()->tenant();

        if ($capturedTenant === null) {
            return function (Closure $callback): mixed {
                if ($this->tenancy->captureState() === null) {
                    return $callback();
                }

                return $this->tenancy->withoutTenant($callback);
            };
        }

        $capturedKey = $capturedTenant->getTenantKey();

        return function (Closure $callback) use ($capturedTenant, $capturedKey): mixed {
            $state = $this->tenancy->captureState();

            if ($state !== null && $state->tenantKey === $capturedKey) {
                if (! $state->bypassed && ! $state->externalStateCleanup) {
                    return $callback();
                }

                // Drop bypass or cleanup privileges while keeping the current frame's refreshed tenant model.
                return $this->tenancy->forTenant($state->tenant() ?? $capturedTenant, $callback);
            }

            return $this->tenancy->forTenant($capturedTenant, $callback);
        };
    }
}
