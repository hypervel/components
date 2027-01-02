<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Queue\Jobs\RedisJob;
use WeakMap;

use function microtime;
use function round;

class Stopwatch
{
    /** @var WeakMap<RedisJob, float> */
    private readonly WeakMap $timers;

    public function __construct()
    {
        $this->timers = new WeakMap;
    }

    /**
     * Start a new timer.
     */
    public function start(RedisJob $job): void
    {
        $this->timers[$job] = microtime(true);
    }

    /**
     * Check a given timer and get the elapsed time in milliseconds.
     */
    public function check(RedisJob $job): ?float
    {
        return isset($this->timers[$job])
            ? round((microtime(true) - $this->timers[$job]) * 1000, 2)
            : null;
    }

    /**
     * Forget a given timer.
     */
    public function forget(RedisJob $job): void
    {
        unset($this->timers[$job]);
    }
}
