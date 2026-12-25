<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Exception;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Horizon\Listeners\ForgetJobTimer;
use Hypervel\Horizon\Stopwatch;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Tests\Horizon\UnitTestCase;
use JMac\Testing\Double;

class ForgetJobTimerTest extends UnitTestCase
{
    public function testFailureOfAJobWithAnIntegerIdClearsItsTimer(): void
    {
        $job = Double::for(Job::class)->strict();
        $job->expects('getJobId')->returns(42);
        $watch = new Stopwatch;
        $watch->start('42');

        (new ForgetJobTimer($watch))->handle(new JobFailed('custom', $job, new Exception));

        $this->assertNull($watch->check('42'));
    }
}
