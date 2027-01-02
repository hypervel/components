<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Events;

use Hypervel\Queue\Jobs\RedisJob;

class JobReserved extends RedisEvent
{
    public function __construct(public readonly RedisJob $job)
    {
        parent::__construct($job->getReservedJob());
    }
}
