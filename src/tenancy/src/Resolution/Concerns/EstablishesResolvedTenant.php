<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution\Concerns;

use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tenancy\Events\TenantResolved;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;

/**
 * @property AuthFactory $auth
 * @property Dispatcher $events
 * @property TenancyManager $tenancy
 */
trait EstablishesResolvedTenant
{
    /**
     * Establish one checked tenant-resolution outcome.
     */
    protected function establishResolvedTenant(
        ResolutionOutcome $outcome,
    ): void {
        $this->tenancy->establish($outcome);
        $this->auth->shouldUse($outcome->role->guard);

        if ($this->events->hasListeners(TenantResolved::class)) {
            $this->events->dispatch(
                new TenantResolved($outcome->tenant, $outcome),
            );
        }
    }
}
