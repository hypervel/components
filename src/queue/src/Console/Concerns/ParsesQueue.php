<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console\Concerns;

use function explode;
use function str_contains;
use function trim;

trait ParsesQueue
{
    /**
     * Split a queue target into its connection and queue name.
     *
     * A target is a queue name on the default connection, or `connection:queue`. Only the first
     * colon separates the two, so a queue name may contain one. Names are used exactly as written.
     * A blank part fails the command: the manager and the drivers read a blank name as their own
     * default, which is not the queue that was typed.
     *
     * @return array{string, string}
     */
    protected function parseQueue(string $target, string $defaultConnection): array
    {
        [$connection, $queue] = str_contains($target, ':')
            ? explode(':', $target, 2)
            : [$defaultConnection, $target];

        if (trim($connection) === '' || trim($queue) === '') {
            $this->fail("The queue [{$target}] must be a queue name or [connection:queue], with neither part blank.");
        }

        return [$connection, $queue];
    }
}
