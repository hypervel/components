<?php

declare(strict_types=1);

namespace QueueMonitor;

use Hypervel\Queue\QueueManager;
use Hypervel\Support\Facades\Queue;

function listen(QueueManager $manager, callable $listener): void
{
    $manager->before($listener);
    $manager->exceptionOccurred($listener);
    Queue::stopping($listener);
    $manager->starting($listener);
    $manager->whenJobRunsLongerThan(100, $listener);
}
