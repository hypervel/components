<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console\Concerns;

use function array_pad;
use function explode;

trait ParsesQueue
{
    /**
     * Parse the queue argument into connection and queue name.
     *
     * @return array{string, string}
     */
    protected function parseQueue(string $queue): array
    {
        [$connection, $queue] = array_pad(explode(':', $queue, 2), -2, null);

        return [
            $connection === null || $connection === '' ? $this->hypervel->make('config')->string('queue.default') : $connection,
            $queue === null || $queue === '' ? 'default' : $queue,
        ];
    }
}
