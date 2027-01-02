<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Horizon\Events\JobDeleted;
use Hypervel\Horizon\Listeners\UpdateJobMetrics;
use Hypervel\Horizon\Repositories\RedisMetricsRepository;
use Hypervel\Horizon\Stopwatch;
use Hypervel\Queue\Jobs\RedisJob;
use Hypervel\Tests\Horizon\UnitTestCase;
use JMac\Testing\Double;
use JMac\Testing\Matching\Argument;
use RuntimeException;

use function json_encode;

class UpdateJobMetricsTest extends UnitTestCase
{
    public function testQueueMetricFailureStillReleasesTheStopwatchEntry(): void
    {
        $exception = new RuntimeException('queue metrics failed');
        $metrics = Double::for(MetricsRepository::class)->strict();
        $metrics->expects('incrementQueue')->with('critical', 1.5)->throws($exception);
        $metrics->expects('incrementJob')->never();

        $event = $this->event();
        $watch = Double::for(Stopwatch::class)->strict();
        $watch->expects('check')->with(Argument::same($event->job))->returns(1.5);
        $watch->expects('forget')->with(Argument::same($event->job));

        try {
            (new UpdateJobMetrics($metrics, $watch))->handle($event);
            $this->fail('Expected the metrics failure to propagate.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($exception, $thrown);
        }
    }

    public function testJobMetricFailureInARedisSubclassStillReleasesTheStopwatchEntry(): void
    {
        $exception = new RuntimeException('job metrics failed');
        $metrics = Double::for(RedisMetricsRepository::class)->strict();
        $metrics->expects('incrementQueue')->with('critical', 1.5);
        $metrics->expects('incrementJob')->with('ExampleJob', 1.5)->throws($exception);

        $event = $this->event();
        $watch = Double::for(Stopwatch::class)->strict();
        $watch->expects('check')->with(Argument::same($event->job))->returns(1.5);
        $watch->expects('forget')->with(Argument::same($event->job));

        try {
            (new UpdateJobMetrics($metrics, $watch))->handle($event);
            $this->fail('Expected the metrics failure to propagate.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($exception, $thrown);
        }
    }

    private function event(): JobDeleted
    {
        $job = Double::for(RedisJob::class)->strict();
        $job->expects('hasFailed')->returns(false);
        $job->expects('getQueue')->returns('critical');

        return new JobDeleted(
            $job,
            json_encode([
                'id' => 'job-id',
                'displayName' => 'ExampleJob',
            ]),
        );
    }
}
