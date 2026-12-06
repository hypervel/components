<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Exceptions\TenancyException;

use function array_column;
use function array_key_last;
use function array_keys;
use function array_pop;
use function count;
use function spl_object_id;

/**
 * Caller frames belong to the execution that will restore them.
 *
 * @internal
 */
class TenancyStateStack implements NonCopyableContext
{
    /** @var list<array{state: ?TenancyState, job: ?int}> */
    private array $frames = [];

    /**
     * Save the caller's frame for a callback or job attempt.
     */
    public function push(?TenancyState $state, ?Job $job): void
    {
        $this->frames[] = ['state' => $state, 'job' => $job === null ? null : spl_object_id($job)];
    }

    /**
     * Return the saved frame, or false for a job whose processing event never ran.
     */
    public function pop(?Job $job): TenancyState|false|null
    {
        if ($job !== null) {
            $matches = array_keys(array_column($this->frames, 'job'), spl_object_id($job), true);
            if ($matches === []) {
                return false;
            }
            if (count($matches) > 1) {
                throw new TenancyException("Tenant queue context stack contains duplicate restoration frames for job [{$job->resolveName()}].");
            }
            if ($matches[0] !== array_key_last($this->frames)) {
                throw new TenancyException('Tenant queue context stack was restored out of order. Nested jobs must complete in last-in, first-out order.');
            }
        }

        return array_pop($this->frames)['state'];
    }

    /**
     * Refresh snapshots of this tenant in the callers that will resume.
     */
    public function refreshTenant(Tenant&Model $tenant): void
    {
        $key = $tenant->getTenantKey();
        foreach ($this->frames as $index => $frame) {
            $state = $frame['state'];
            if ($state !== null && $state->tenantKey === $key) {
                $this->frames[$index]['state'] = $state->withTenant($tenant);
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
