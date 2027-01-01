<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Horizon\Stopwatch;
use Hypervel\Queue\Jobs\RedisJob;
use Hypervel\Tests\Horizon\UnitTestCase;
use JMac\Testing\Double;

use function usleep;

class StopwatchTest extends UnitTestCase
{
    public function testTimeBetweenChecksCanBeMeasured(): void
    {
        $stopwatch = new Stopwatch;
        $job = Double::for(RedisJob::class)->strict();
        $stopwatch->start($job);
        usleep(10 * 1000);
        $difference = $stopwatch->check($job);

        $this->assertGreaterThan(0, $difference);
    }

    public function testOverlappingAttemptsHaveIndependentTimers(): void
    {
        $stopwatch = new Stopwatch;
        $first = Double::for(RedisJob::class)->strict();
        $second = Double::for(RedisJob::class)->strict();
        $stopwatch->start($first);
        $stopwatch->start($second);
        $stopwatch->forget($first);

        $this->assertNull($stopwatch->check($first));
        $this->assertNotNull($stopwatch->check($second));
    }
}
