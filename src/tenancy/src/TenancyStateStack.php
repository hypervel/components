<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Context\NonCopyableContext;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;

use function array_pop;

/**
 * Caller frames belong to the execution that will restore them.
 *
 * @internal
 */
class TenancyStateStack implements NonCopyableContext
{
    /** @var list<?TenancyState> */
    private array $frames = [];

    /**
     * Save the caller's frame for a nested scope or job attempt.
     */
    public function push(?TenancyState $state): void
    {
        $this->frames[] = $state;
    }

    /**
     * Return the most recently saved caller frame.
     */
    public function pop(): ?TenancyState
    {
        return array_pop($this->frames);
    }

    /**
     * Refresh snapshots of this tenant in the callers that will resume.
     */
    public function refreshTenant(Tenant&Model $tenant): void
    {
        $key = $tenant->getTenantKey();
        foreach ($this->frames as $index => $state) {
            if ($state !== null && $state->tenantKey === $key) {
                $this->frames[$index] = $state->withTenant($tenant);
            }
        }
    }

    /**
     * Determine whether every caller has resumed.
     */
    public function isEmpty(): bool
    {
        return $this->frames === [];
    }
}
