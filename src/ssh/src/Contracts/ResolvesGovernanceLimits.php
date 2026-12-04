<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Contracts;

use Hypervel\Ssh\Concurrency\GovernanceLimits;

interface ResolvesGovernanceLimits
{
    /**
     * Resolve SSH governance limits for the target and neutral group key.
     */
    public function resolveGovernanceLimits(SshTarget $target, ?string $group): ?GovernanceLimits;
}
