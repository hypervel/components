<?php

declare(strict_types=1);

namespace Hypervel\Ai\Integrations\Tenancy;

use Closure;
use Hypervel\Ai\AiManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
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
                fn (): string => $this->tenancy->tenantKey()
                    ?? throw TenantContextMissingException::forCurrentTenant(),
            );
        } catch (LogicException $exception) {
            throw MisconfigurationException::because(
                'Tenancy partitions AI conversations by [tenant_id]. Remove competing Ai::resolveConversationPartitionUsing() calls.',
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
        $this->tenancy->tenantOrFail();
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
        $capturedTenant = $captured?->tenant();

        if ($capturedTenant === null) {
            return function (Closure $callback) use ($captured): mixed {
                $state = $this->tenancy->captureState();

                if ($state === null || ($state === $captured && ! $state->bypassed)) {
                    return $this->runPreservingState($callback);
                }

                return $this->tenancy->withoutTenant($callback);
            };
        }

        $capturedKey = $capturedTenant->getTenantKey();

        if ($capturedTenant->exists) {
            $resolveTenant = $this->tenancy->lazyTenantResolver($capturedKey);
        } else {
            $unsavedTenant = $captured->replicate()->tenant() ?? $capturedTenant;
            $resolveTenant = static fn (): TenantContract&Model => $unsavedTenant;
        }

        return function (Closure $callback) use ($capturedKey, $resolveTenant): mixed {
            $state = $this->tenancy->captureState();

            if ($state !== null && $state->tenantKey === $capturedKey) {
                if (! $state->bypassed && ! $state->externalStateCleanup) {
                    return $this->runPreservingState($callback);
                }

                // Drop bypass or cleanup privileges while keeping the current frame's refreshed tenant model.
                return $this->tenancy->forTenant($state->tenant() ?? $resolveTenant(), $callback);
            }

            return $this->tenancy->forTenant($resolveTenant(), $callback);
        };
    }

    /**
     * Run a callback while keeping the active frame on entry and restoring it on exit.
     */
    protected function runPreservingState(Closure $callback): mixed
    {
        $this->tenancy->pushState();

        try {
            return $callback();
        } finally {
            $this->tenancy->popState();
        }
    }
}
