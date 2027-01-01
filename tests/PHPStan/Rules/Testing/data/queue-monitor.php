<?php

declare(strict_types=1);

namespace QueueMonitor;

use Hypervel\Contracts\Queue\Monitor;
use Hypervel\Queue\QueueManager;
use Hypervel\Support\Facades\Queue;

function listen(QueueManager $manager, Monitor $monitor, callable $listener): void
{
    $manager->before($listener);
    $monitor->exceptionOccurred($listener);
    Queue::stopping($listener);
    $monitor->whenJobRunsLongerThan(100, $listener);
}
